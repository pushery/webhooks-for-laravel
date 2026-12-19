<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Webhooks\Database\DatabaseRequirement;
use Pushery\Webhooks\Support\MigrationLocks;
use Pushery\Webhooks\Support\TableLookup;
use Pushery\Webhooks\Support\WebhookConnection;

/**
 * Adds `envelope` to webhook_deliveries: the fields an event's envelope carried beside `id`, `type`,
 * `created_at` and `data`, such as `origin`, which a redelivery and the event feed send again. Null
 * on a delivery whose envelope held the four alone.
 *
 * Nullable and without a default, so neither engine rewrites the table to add it. On PostgreSQL the
 * column is added to the partitioned table, and every partition takes it with the table.
 *
 * The fields are kept as JSON text rather than in a JSON column: `jsonb` on PostgreSQL and `json` on
 * MySQL both store the keys of an object in an order of their own, and the order of the fields is
 * part of the signed body a redelivery sends again.
 */
return new class extends Migration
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

        if (Schema::hasColumn(TableLookup::qualified('webhook_deliveries'), 'envelope')) {
            return;
        }

        MigrationLocks::bound();

        Schema::table('webhook_deliveries', static function (Blueprint $table): void {
            $table->text('envelope')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn(TableLookup::qualified('webhook_deliveries'), 'envelope')) {
            return;
        }

        // The fields are part of the signed body a receiver got, and a redelivery reads them from this
        // column. So the rollback refuses while any delivery carries one, and drops the column of a log
        // that holds none.
        if (Schema::getConnection()->table('webhook_deliveries')->whereNotNull('envelope')->exists()) {
            throw new RuntimeException('Refusing to roll back the envelope fields of webhook deliveries: a delivery carries fields its receiver got in the signed body, and a redelivery would send it without them. Export the deliveries and remove the column by hand if it has to go.');
        }

        MigrationLocks::bound();

        Schema::table('webhook_deliveries', static function (Blueprint $table): void {
            $table->dropColumn('envelope');
        });
    }
};
