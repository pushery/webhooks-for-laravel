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
 * Adds `options` to webhook_subscriptions: the values of the options a host declares on an endpoint under
 * `webhooks.platform.endpoint_options`, by name. Null on an endpoint no save set an option on, which reads the
 * declared defaults.
 *
 * Nullable and without a default, so neither engine rewrites the table to add it.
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

        if (Schema::hasColumn(TableLookup::qualified('webhook_subscriptions'), 'options')) {
            return;
        }

        MigrationLocks::bound();

        Schema::table('webhook_subscriptions', static function (Blueprint $table): void {
            $table->jsonb('options')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn(TableLookup::qualified('webhook_subscriptions'), 'options')) {
            return;
        }

        // The options are what the owner of an endpoint chose for it, and nothing else holds them. So the rollback
        // refuses while any endpoint stores one, and drops the column where none does.
        if (Schema::getConnection()->table('webhook_subscriptions')->whereNotNull('options')->exists()) {
            throw new RuntimeException('Refusing to roll back the options of webhook endpoints: an endpoint stores options its owner chose, and the rollback would drop them. Export the endpoints and remove the column by hand if it has to go.');
        }

        MigrationLocks::bound();

        Schema::table('webhook_subscriptions', static function (Blueprint $table): void {
            $table->dropColumn('options');
        });
    }
};
