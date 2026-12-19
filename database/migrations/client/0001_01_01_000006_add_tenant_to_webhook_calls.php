<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Webhooks\Database\DatabaseRequirement;
use Pushery\Webhooks\Database\Dialect\Dialect;
use Pushery\Webhooks\Support\TableLookup;
use Pushery\Webhooks\Support\WebhookConnection;

/**
 * Adds `tenant` to webhook_calls: the key of the tenant a delivery was addressed to, written for a config with a
 * `tenant_resolver` and null on every other delivery.
 *
 * Nullable and without a default, so neither engine rewrites the table to add it. It carries no index: the package
 * reads a delivery by its id and dedupes on (source, webhook_id), and a host whose row level security policy reads
 * the column adds the index its own queries need.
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

        if (Schema::hasColumn(TableLookup::qualified('webhook_calls'), 'tenant')) {
            return;
        }

        $previous = $this->boundLocks();

        try {
            Schema::table('webhook_calls', function (Blueprint $table): void {
                $table->string('tenant', 191)->nullable()->after('source');
            });
        } finally {
            $this->releaseLocks($previous);
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn(TableLookup::qualified('webhook_calls'), 'tenant')) {
            return;
        }

        // up() leaves the column standing where it already existed, so a rollback cannot know it removes only what its
        // own up() added. The tenant is the record of whom a received call was for, so the rollback refuses while any
        // call carries one, and drops the column of a table that holds none.
        $tenanted = Schema::getConnection()->table('webhook_calls')->whereNotNull('tenant')->count();

        if ($tenanted > 0) {
            throw new RuntimeException(sprintf(
                'Refusing to roll back the tenant of webhook calls: %d call(s) record the tenant they were for, and dropping the column would delete that record. Export the calls and remove the column by hand if it has to go.',
                $tenanted,
            ));
        }

        $previous = $this->boundLocks();

        try {
            Schema::table('webhook_calls', function (Blueprint $table): void {
                $table->dropColumn('tenant');
            });
        } finally {
            $this->releaseLocks($previous);
        }
    }

    /**
     * The table takes deliveries all the time, so the short exclusive lock the ALTER needs is waited for three seconds
     * at most: the migration fails rather than holding every insert behind it, and running it again is the remedy. On
     * PostgreSQL the bound ends with the migration's transaction. MySQL has no such scope and keeps it for the session,
     * which every later migration of the same run and every seeder of `migrate --seed` share, so the value the session
     * had is read first and put back by releaseLocks() once the ALTER is done. Under `migrate --pretend` nothing runs,
     * so nothing is read.
     *
     * @return int|null the lock wait the MySQL session had before, or null where there is nothing to put back
     */
    private function boundLocks(): ?int
    {
        $connection = Schema::getConnection();

        if (Dialect::for($this->getConnection()) === Dialect::MySql) {
            $previous = $connection->pretending() ? null : $connection->scalar('select @@session.lock_wait_timeout');
            $connection->statement('SET SESSION lock_wait_timeout = 3');

            return is_numeric($previous) ? (int) $previous : null;
        }

        $connection->statement("SET LOCAL lock_timeout = '3s'");
        $connection->statement("SET LOCAL statement_timeout = '30s'");

        return null;
    }

    /** Put back the lock wait the MySQL session had before boundLocks(), whether the ALTER succeeded or not. */
    private function releaseLocks(?int $previous): void
    {
        if ($previous !== null) {
            Schema::getConnection()->statement('SET SESSION lock_wait_timeout = ?', [$previous]);
        }
    }
};
