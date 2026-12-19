<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Pushery\SQLens\Attributes\NoSqlOnDriver;
use Pushery\Webhooks\Database\DatabaseRequirement;
use Pushery\Webhooks\Database\Dialect\Dialect;
use Pushery\Webhooks\Database\OwnerKeyType;
use Pushery\Webhooks\Support\TableLookup;
use Pushery\Webhooks\Support\WebhookConnection;

/**
 * Pins `webhook_delivery_hourly.owner_id` to the case- and accent-sensitive collation on an
 * existing MySQL rollup table whose owners are keyed by uuid or ulid.
 *
 * The column is the second one of the rollup's unique index, and as a CHAR column it inherited
 * the table's collation, which for a Blueprint-created table comes from the connection config.
 * Laravel ships utf8mb4_unicode_ci there. `webhooks:preflight` then failed a table this package
 * had created, and told the host that the shipped schema declared a collation it did not. The
 * create migration declares it now, which covers a fresh install and nothing else; this file
 * brings a table migrated before that into the same shape.
 *
 * MySQL only, uuid and ulid only, and only when the collation is actually wrong: an
 * `ALTER TABLE ... MODIFY` rewrites the table, and the rollup can be large. A column without a
 * collation is not a string column, whatever the config says now, and is left alone. The column
 * holds derived data that `webhooks:refresh-metrics` rebuilds, so no content is at risk here.
 */
return new
#[NoSqlOnDriver('pgsql', reason: 'the collation of the rollup table is a MySQL question; on PostgreSQL the rollup is a materialized view')]
#[NoSqlOnDriver('mysql', reason: 'the create migration pins the collation of a fresh rollup table, so only a table migrated before it is altered here')]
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
        DatabaseRequirement::ensure($this->getConnection());

        if (Dialect::for($this->getConnection()) !== Dialect::MySql) {
            return;
        }

        $ownerKeyType = OwnerKeyType::fromConfig();

        if ($ownerKeyType === OwnerKeyType::Bigint) {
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
            ."WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'webhook_delivery_hourly' AND c.COLUMN_NAME = 'owner_id'",
        );

        $current = $rows[0]->collation_name ?? null;
        $pad = $rows[0]->pad_attribute ?? null;

        // Not a string column at all? Leave it.
        if (! is_string($current)) {
            return;
        }

        // Already distinguishing? Leave it. A binary collation that does not pad, such as
        // utf8mb4_0900_bin, tells two owners apart wherever the shipped one does, and rewriting a
        // large table to swap one correct collation for another is cost without a result. The
        // older binary collations such as utf8mb4_bin pad with spaces and are pinned like any other.
        if ($pad !== 'PAD SPACE' && (str_ends_with($current, '_as_cs') || str_ends_with($current, '_bin'))) {
            return;
        }

        $connection->statement(sprintf(
            "ALTER TABLE webhook_delivery_hourly MODIFY owner_id %s COLLATE utf8mb4_0900_as_cs NOT NULL DEFAULT '%s'",
            $ownerKeyType->rawType(Dialect::MySql),
            $ownerKeyType->sentinelId(),
        ));
    }

    /**
     * Deliberately empty. Down would have to put back a collation this package never chose —
     * whatever the host's database default happened to be — and guessing it wrong is worse than
     * leaving a column stricter than it was.
     */
    public function down(): void {}
};
