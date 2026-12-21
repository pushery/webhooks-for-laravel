<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Platform\Tenancy;

use Closure;

/**
 * Runs the package's scheduled work on a tenant's endpoints and deliveries in the host's context for that tenant.
 *
 * Set as `webhooks.platform.tenant_scope` when `webhook_subscriptions` and `webhook_deliveries` sit under a row level
 * security policy in one database. `webhooks:revoke-rotated-secrets`, `webhooks:refresh-endpoint-health`,
 * `webhooks:reencrypt`, `webhooks:prune-orphaned-payloads` and `DeliveryEngineCheck` then read the rows twice over:
 * once on the connection as it is, which reaches the rows of no tenant, and once inside run() for each tenant tenants()
 * lists. The check adds its counts up over those passes, so the policy has to show each row in exactly one of them: a
 * row of a tenant only in that tenant's context, and a row of no tenant only outside every tenant's context.
 *
 * `webhooks:outbox` sends a delivery whose endpoint the connection as it is does not show in the context of the tenant
 * whose context shows it. It looks for the endpoint inside run() for the tenant that showed it last, then for each
 * tenant tenants() lists, and enters run() for that tenant twice per attempt, before the request and after it, so the
 * request runs outside any transaction run() opens.
 *
 * run() opens a transaction on the package's connection and sets what the policy reads, local to that transaction, so
 * the context ends with it and never carries over to the next transaction a pooled connection serves:
 *
 *     public function run(string $tenant, Closure $work): mixed
 *     {
 *         $db = WebhookConnection::db();
 *
 *         return $db->transaction(function () use ($db, $tenant, $work): mixed {
 *             $db->statement("select set_config('app.account_scope', ?, true)", [$tenant]);
 *
 *             return $work();
 *         });
 *     }
 */
interface OutboundTenantScope
{
    /**
     * Run the work in the context of the tenant and hand back what it returns.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return mixed what `$work` returns, whatever its type
     *
     * @phpstan-return TResult
     */
    public function run(string $tenant, Closure $work): mixed;

    /**
     * Every tenant whose endpoints and deliveries the scheduled work reaches, one run() each, by the key run() takes.
     * An integer key is passed to run() as its string.
     *
     * @return iterable<int|string>
     */
    public function tenants(): iterable;
}
