<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Platform\Tenancy;

use Closure;
use Pushery\Webhooks\Models\WebhookSubscription;
use Pushery\Webhooks\Server\Data\WebhookDeliveryData;
use Pushery\Webhooks\Server\Delivery\DeliveryContext;
use Pushery\Webhooks\Server\Exceptions\DeliveryContextUnavailable;
use Pushery\Webhooks\Support\Settings;
use Throwable;

/**
 * Reads and writes the rows of a delivery in the context of the tenant whose context shows its endpoint, under
 * `webhooks.platform.tenant_scope`.
 *
 * A policy as {@see OutboundTenantScope} describes shows the endpoint of a tenant only in that tenant's context. The
 * outbox relay makes the first attempt of an entry in the context the event was raised in, and every later one from the
 * `webhooks:outbox` sweep, which runs in no tenant's context and would read the endpoint as deleted. So the endpoint is
 * looked up on the connection as it is first, then in the context of the tenant that showed it last, then in the
 * context of each other tenant the scope lists, in its order, until one shows it. An endpoint no context shows was
 * deleted, and its delivery is read on the connection as it is, where the gate refuses it.
 *
 * @internal
 */
final class TenantDeliveryContext implements DeliveryContext
{
    /**
     * The tenant whose context showed each endpoint last, by the endpoint's key.
     *
     * @var array<int|string, string>
     */
    private array $lastShownIn = [];

    public function of(WebhookDeliveryData $data): ?string
    {
        $scope = OutboundTenants::scope();
        $endpoint = $data->meta['subscription_id'] ?? null;

        if (! $scope instanceof OutboundTenantScope || (! is_int($endpoint) && ! is_string($endpoint)) || $this->shows($endpoint)) {
            return null;
        }

        /** @var list<string> $unreached */
        $unreached = [];

        foreach ($this->candidates($scope, $endpoint) as $tenant) {
            try {
                $shown = $scope->run($tenant, fn (): bool => $this->shows($endpoint));
            } catch (Throwable $failure) {
                // As in the scheduled sweeps: a tenant whose context cannot be entered is reported and passed over, and
                // an exception the host names under `core.passes_through` ends the attempt.
                if ((new Settings)->passesThrough($failure)) {
                    throw $failure;
                }

                report($failure);
                $unreached[] = $tenant;

                continue;
            }

            if ($shown) {
                $this->lastShownIn[$endpoint] = $tenant;

                return $tenant;
            }
        }

        unset($this->lastShownIn[$endpoint]);

        // A context that could not be entered may show the endpoint, so its delivery waits rather than being refused as
        // one to a deleted endpoint.
        if ($unreached !== []) {
            throw DeliveryContextUnavailable::tenantsUnreached($endpoint, $unreached);
        }

        return null;
    }

    /**
     * Run the work through the tenant scope in the context of the tenant the key names, or on the connection as it is
     * for null and while no scope is set.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return mixed what `$work` returns, whatever its type
     *
     * @phpstan-return TResult
     */
    public function run(?string $context, Closure $work): mixed
    {
        if ($context === null) {
            return $work();
        }

        $scope = OutboundTenants::scope();

        return $scope instanceof OutboundTenantScope ? $scope->run($context, $work) : $work();
    }

    /**
     * The tenants to look for the endpoint in: the one that showed it last, then every other one the scope lists.
     *
     * @return iterable<int, string>
     */
    private function candidates(OutboundTenantScope $scope, int|string $endpoint): iterable
    {
        $last = $this->lastShownIn[$endpoint] ?? null;

        if ($last !== null) {
            yield $last;
        }

        foreach ($scope->tenants() as $tenant) {
            if ((string) $tenant !== $last) {
                yield (string) $tenant;
            }
        }
    }

    /**
     * Whether the endpoint can be seen in the context the connection is in, read as the gate reads it. The answer
     * depends on that context, so it is read anew on every call.
     *
     * @phpstan-impure
     */
    private function shows(int|string $endpoint): bool
    {
        return WebhookSubscription::model()::query()->whereKey($endpoint)->exists();
    }
}
