<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Platform\Tenancy;

use Closure;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Throwable;

/**
 * Runs work on the endpoints and the deliveries once on the connection as it is, then once in the context of each
 * tenant the scope of `webhooks.platform.tenant_scope` lists.
 *
 * @internal
 */
final class OutboundTenants
{
    /**
     * The scope `webhooks.platform.tenant_scope` names, or null when it names none.
     *
     * @throws InvalidArgumentException when the value is not the class-string of an OutboundTenantScope, or the
     *                                  container hands back something else for it
     */
    public static function scope(): ?OutboundTenantScope
    {
        $class = Config::get('webhooks.platform.tenant_scope');

        if ($class === null || $class === '') {
            return null;
        }

        if (! is_string($class) || ! is_a($class, OutboundTenantScope::class, true)) {
            throw new InvalidArgumentException('webhooks.platform.tenant_scope is invalid; expected an OutboundTenantScope class-string, or null.');
        }

        $scope = app()->make($class);

        return $scope instanceof OutboundTenantScope
            ? $scope
            : throw new InvalidArgumentException("The tenant scope [{$class}] of webhooks.platform.tenant_scope did not resolve to an OutboundTenantScope.");
    }

    /**
     * Run the work on the connection as it is, then in the context of each tenant the scope lists, and hand back what
     * each run returned, the run on the connection first.
     *
     * A tenant's run that throws ends the visits, unless $failed takes the failure: it is called with the tenant and
     * the exception, the run hands back nothing, and the visits go on with the next tenant.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @param  (Closure(string, Throwable): void)|null  $failed
     * @return list<TResult>
     */
    public static function each(Closure $work, ?Closure $failed = null): array
    {
        $scope = self::scope();
        $results = [$work()];

        if (! $scope instanceof OutboundTenantScope) {
            return $results;
        }

        foreach ($scope->tenants() as $tenant) {
            $tenant = (string) $tenant;

            try {
                $results[] = $scope->run($tenant, $work);
            } catch (Throwable $failure) {
                if (! $failed instanceof Closure) {
                    throw $failure;
                }

                $failed($tenant, $failure);
            }
        }

        return $results;
    }

    /**
     * The count the work returns, added up over the run on the connection and the run of each tenant.
     *
     * @param  Closure(): int  $count
     */
    public static function sum(Closure $count): int
    {
        $total = 0;

        foreach (self::each($count) as $part) {
            $total += $part;
        }

        return $total;
    }
}
