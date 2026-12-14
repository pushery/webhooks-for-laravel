<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Dashboard\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Pushery\Webhooks\Dashboard\DashboardScope;
use Pushery\Webhooks\Models\WebhookDelivery;

/**
 * Row-level authorization for dashboard actions. The panels already scope every
 * query by the resolved owner, so a cross-tenant row never loads; this policy is
 * the second, defense-in-depth check on the action itself.
 *
 * Redelivery is allowed when the delivery belongs to the acting tenant and — when a
 * host has defined a finer-grained 'webhooks.manage' ability — that ability passes.
 * With no such ability defined, tenant ownership alone authorizes, so the dashboard
 * works without further setup while a host can still tighten it.
 *
 * Across tenants that default is reversed. The ability that opens the cross-tenant scope
 * is a read ability, granted to support staff so they can see what was sent, and a replay
 * sends it again to another customer's endpoint. So there 'webhooks.manage' must be
 * defined and pass; left undefined, the replay is refused rather than inherited from the
 * right to read.
 */
final class WebhookDeliveryPolicy
{
    public function redeliver(Authenticatable $user, WebhookDelivery $delivery): bool
    {
        $scope = DashboardScope::current();

        return $scope->includes($delivery->owner_type, $delivery->owner_id)
            && $this->hasManageAbility($user, $scope->coversAllTenants());
    }

    private function hasManageAbility(Authenticatable $user, bool $acrossTenants): bool
    {
        if (! Gate::has('webhooks.manage')) {
            return ! $acrossTenants;
        }

        return Gate::forUser($user)->allows('webhooks.manage');
    }
}
