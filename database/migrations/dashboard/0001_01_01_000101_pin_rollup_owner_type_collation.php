<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Pushery\SQLens\Attributes\NoSqlOnDriver;
use Pushery\Webhooks\Database\DatabaseRequirement;
use Pushery\Webhooks\Database\Dialect\Dialect;
use Pushery\Webhooks\Support\TableLookup;
use Pushery\Webhooks\Support\WebhookConnection;

/**
 * Pins `webhook_delivery_hourly.owner_type` to the case- and accent-sensitive collation on an
 * existing MySQL rollup table.
 *
 * The create migration carries the collation now, which covers a fresh install and nothing else:
 * a host that already migrated will never re-run it. Without this file the fix would reach only
 * new installations — and `webhooks:preflight` would then fail for every existing host whose
 * database default is case-insensitive, over a column they have no way to correct from here.
 *
 * MySQL only, and only when the collation is actually wrong. On PostgreSQL the question does not
 * arise; on a host that already runs a case-sensitive database default, or a binary one that does
 * not pad, the column is already right and this is a no-op, which matters because an
 * `ALTER TABLE ... MODIFY` rewrites the table and the rollup can be large.
 *
 * The column is derived data — `webhooks:refresh-metrics` rebuilds every row — so no content is
 * at risk here. What the ALTER protects is the unique index the refresh inserts against.
 */
return new
#[NoSqlOnDriver('pgsql', reason: 'the collation of the rollup table is a MySQL question; on PostgreSQL the rollup is a materialized view')]
class extends Migration
{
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

    public function up(): void
    {
        // Default-deny: every migration in this package states which engines it is willing to run
        // against, and one that guards with neither fails with a raw driver error on the wrong
        // one. DatabaseRequirement rather than PostgresRequirement, because this file is the
        // MySQL half — it has to be allowed to run there.
        DatabaseRequirement::ensure($this->getConnection());

        if (Dialect::for($this->getConnection()) !== Dialect::MySql) {
            return;
        }

        $connection = DB::connection();

        if (! TableLookup::exists('webhook_delivery_hourly')) {
            return;
        }

        /** @var list<object{collation_name: string|null, pad_attribute: string|null}> $rows */
        $rows = $connection->select(
            'SELECT c.COLLATION_NAME AS collation_name, k.PAD_ATTRIBUTE AS pad_attribute FROM information_schema.COLUMNS c '
            .'LEFT JOIN information_schema.COLLATIONS k ON k.COLLATION_NAME = c.COLLATION_NAME '
            ."WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'webhook_delivery_hourly' AND c.COLUMN_NAME = 'owner_type'",
        );

        $current = $rows[0]->collation_name ?? null;
        $pad = $rows[0]->pad_attribute ?? null;

        // Already distinguishing? Leave it. A binary collation that does not pad, such as
        // utf8mb4_0900_bin, tells two owners apart wherever the shipped one does, and rewriting a
        // large table to swap one correct collation for another is cost without a result. The
        // older binary collations such as utf8mb4_bin pad with spaces and are pinned like any other.
        if (is_string($current) && $pad !== 'PAD SPACE' && (str_ends_with($current, '_as_cs') || str_ends_with($current, '_bin'))) {
            return;
        }

        $connection->statement(
            "ALTER TABLE webhook_delivery_hourly MODIFY owner_type VARCHAR(255) COLLATE utf8mb4_0900_as_cs NOT NULL DEFAULT ''",
        );
    }

    /**
     * Deliberately empty. Down would have to put back a collation this package never chose —
     * whatever the host's database default happened to be — and guessing it wrong is worse than
     * leaving a column stricter than it was.
     */
    public function down(): void {}
};
