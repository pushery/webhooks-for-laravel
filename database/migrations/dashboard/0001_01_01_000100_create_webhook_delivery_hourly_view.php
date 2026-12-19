<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pushery\Webhooks\Dashboard\Metrics\TdigestExtension;
use Pushery\Webhooks\Database\DatabaseRequirement;
use Pushery\Webhooks\Database\Dialect\Dialect;
use Pushery\Webhooks\Database\OwnerKeyType;
use Pushery\Webhooks\Support\WebhookConnection;

return new class extends Migration
{
    public function up(): void
    {
        DatabaseRequirement::ensure($this->getConnection());

        if (Dialect::for($this->getConnection()) === Dialect::MySql) {
            $this->createMySql();

            return;
        }

        $this->createPostgres();
    }

    /**
     * The connection the package's tables live on. Laravel's migrator resolves this name, to the
     * connection's direct endpoint where it has one, and makes the result the default connection
     * while up() and down() run. So the statements and lookups below use the default connection:
     * this name alone would reach the connection the application runs on.
     */
    public function getConnection(): ?string
    {
        return WebhookConnection::name();
    }

    public function down(): void
    {
        if (Dialect::for($this->getConnection()) === Dialect::MySql) {
            Schema::dropIfExists('webhook_delivery_hourly');

            return;
        }

        DB::statement('DROP MATERIALIZED VIEW IF EXISTS webhook_delivery_hourly');
    }

    public function createPostgres(): void
    {
        // The hourly rollup that powers the dashboard's stacked-activity chart and
        // its latency-trend line. Counts are additive, so any window's KPI totals
        // are a sum over the hourly buckets; the per-hour p50/p95 drive the trend
        // line only — never a window-level percentile, which is computed live over
        // the raw rows (averaging per-hour percentiles is statistically wrong).
        //
        // The view is bounded to the last 35 days so a refresh never scans the full
        // history, and it is created WITH NO DATA: the schedule's
        // webhooks:refresh-metrics command populates it. Status filters map to the
        // real DeliveryStatus enum stored in webhook_deliveries.status: 'succeeded'
        // is a delivered attempt, and 'failed', 'exhausted' and 'refused' are all
        // failures. 'retried' counts attempts past the first (the column is attempt,
        // not attempts).
        //
        // 'refused' has to be in that list, and leaving it out is not a rounding error: the buckets
        // are what the dashboard sums, so a status in none of them makes delivered + pending +
        // failed stop adding up to total. An operator then reads a screen whose own numbers
        // disagree, with nothing saying which one is short. A delivery refused because its endpoint
        // was switched off did not arrive, which is what this rollup is asked about; the health
        // score answers a different question about the endpoint and deliberately excludes it.
        //
        // A per-bucket latency_digest column is added only when the optional tdigest
        // extension is installed. It stores each hour's duration distribution as a
        // t-digest so the Tier-2 percentile driver can merge them across a window with
        // the extension's tdigest(tdigest) aggregate in O(buckets). The whole column is
        // guarded behind the extension check, so this migration still runs on a stock
        // box without tdigest — the view omits the digest and the default 'live'
        // driver keeps working.
        $bucket = $this->bucketExpression();
        $digest = TdigestExtension::isInstalled()
            ? ",\n                tdigest(duration_ms, 100)                                   AS latency_digest"
            : '';

        // Grouped by the whole morph pair (owner_type, owner_id) — not owner_id alone —
        // so two tenants that share an owner_id under different owner types never share a
        // rollup row, and a window read that filters the pair sees only its own tenant.
        DB::statement(<<<SQL
            CREATE MATERIALIZED VIEW webhook_delivery_hourly AS
            SELECT
                owner_type,
                owner_id,
                {$bucket} AS bucket,
                count(*)                                                    AS total,
                count(*) FILTER (WHERE status = 'succeeded')                AS delivered,
                count(*) FILTER (WHERE status = 'pending')                  AS pending,
                count(*) FILTER (WHERE status IN ('failed', 'exhausted', 'refused')) AS failed,
                count(*) FILTER (WHERE attempt > 1)                         AS retried,
                percentile_cont(0.50) WITHIN GROUP (ORDER BY duration_ms)   AS p50,
                percentile_cont(0.95) WITHIN GROUP (ORDER BY duration_ms)   AS p95{$digest}
            FROM webhook_deliveries
            WHERE created_at >= now() - interval '35 days'
            GROUP BY owner_type, owner_id, bucket
            WITH NO DATA
            SQL);

        // Required for REFRESH ... CONCURRENTLY, and it makes the per-tenant window
        // reads an index scan rather than a full view scan. Keyed by the full morph
        // pair so it uniquely identifies each rollup row.
        DB::statement('CREATE UNIQUE INDEX webhook_delivery_hourly_uidx ON webhook_delivery_hourly (owner_type, owner_id, bucket)');

        // The first populate must be non-concurrent: CONCURRENTLY cannot run against
        // a view that has never held data.
        DB::statement('REFRESH MATERIALIZED VIEW webhook_delivery_hourly');
    }

    /**
     * MySQL has no materialized view, so the rollup is a real InnoDB table with the same name and
     * columns, refreshed in place by webhooks:refresh-metrics (an atomic recompute in a
     * transaction, so readers always see a whole snapshot). The owner columns carry a non-null
     * sentinel — '' for owner_type and the owner_key_type's zero value for owner_id (0 for bigint,
     * the nil UUID/ULID otherwise) — because a unique index treats NULLs as distinct on both
     * engines, so a nullable owner pair would never collide and the owner-less (global) rollup row
     * would be duplicated on every refresh. There is no latency_digest column: MySQL has no
     * tdigest, and the Tier-2 driver refuses to run there.
     *
     * The owner pair and the bucket are the table's PRIMARY KEY, the key the view's unique index
     * is on PostgreSQL. A server with sql_require_primary_key on, the default of some managed
     * MySQL offerings and a requirement of Group Replication, refuses to create a table without
     * one.
     */
    public function createMySql(): void
    {
        $ownerKeyType = OwnerKeyType::fromConfig();

        // The same collation the three other tables pin on their identity columns, and this one
        // was the exception. A Blueprint column with no collation inherits the table's, which for
        // a Blueprint-created table comes from the connection config — and Laravel's shipped
        // config/database.php names utf8mb4_unicode_ci there, which is case- and
        // accent-insensitive. So the leading column of the table's key compared
        // more loosely than the raw rows it aggregates, on any host that had not changed it.
        //
        // A connection that names utf8mb4_0900_as_cs hid it, because the column inherited the
        // right thing there and the wrong thing everywhere else. `webhooks:preflight` reads it
        // from the live schema, which is the check that does not depend on the connection the
        // migration happened to run on.
        //
        // owner_id is the second column of that index, and under a uuid or ulid owner key it is a
        // CHAR column that inherited the same way. It declares the same collation for the same
        // reason; a bigint owner id has no collation to declare.
        $cs = 'utf8mb4_0900_as_cs';

        Schema::create('webhook_delivery_hourly', function (Blueprint $table) use ($cs, $ownerKeyType): void {
            $table->string('owner_type')->collation($cs)->default('');
            $ownerId = $ownerKeyType->blueprintColumn($table, 'owner_id')->default($ownerKeyType->sentinelId());

            if ($ownerKeyType !== OwnerKeyType::Bigint) {
                $ownerId->collation($cs);
            }
            $table->dateTime('bucket', 6);
            $table->unsignedBigInteger('total')->default(0);
            $table->unsignedBigInteger('delivered')->default(0);
            $table->unsignedBigInteger('pending')->default(0);
            $table->unsignedBigInteger('failed')->default(0);
            $table->unsignedBigInteger('retried')->default(0);
            $table->double('p50')->nullable();
            $table->double('p95')->nullable();

            $table->primary(['owner_type', 'owner_id', 'bucket']);
        });
    }

    /**
     * The hourly bucket expression over created_at. date_bin (PostgreSQL 14+) is the
     * primary path; on PostgreSQL 13 it does not exist, so an epoch-floor expression
     * yields the identical whole-hour boundary.
     *
     * The date_bin origin carries an explicit +00 offset, not a bare '2000-01-01' — a bare
     * timestamptz literal is resolved against the database session time zone, so under a
     * sub-hour-offset session zone (Asia/Kolkata +05:30, say) the origin instant would land at
     * :30 past the hour and every bucket boundary would shift with it, diverging from both the
     * epoch-floor fallback below and MySQL's whole-hour DATE_FORMAT truncation. Pinning it to a
     * UTC hour boundary keeps all three engines' buckets on :00 whatever the session zone is.
     */
    private function bucketExpression(): string
    {
        $connection = DB::connection();
        $reported = $connection->scalar("SELECT current_setting('server_version_num')");

        // An unreadable version falls back to the epoch-floor expression, which yields the
        // same whole-hour boundary on every supported server.
        $version = is_numeric($reported) ? (int) $reported : 0;

        if ($version >= 140000) {
            return "date_bin('1 hour', created_at, TIMESTAMPTZ '2000-01-01 00:00:00+00')";
        }

        return 'to_timestamp(floor(extract(epoch FROM created_at) / 3600) * 3600)';
    }
};
