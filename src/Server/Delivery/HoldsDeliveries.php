<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Delivery;

use Pushery\Webhooks\Server\Data\WebhookDeliveryData;

/**
 * A gate that can also hold a delivery back for a while, without refusing it.
 *
 * Asked after {@see DeliveryGate::refusalFor()}, the moment before a delivery is sent. A sibling of that contract rather
 * than a method on it, because an application can implement `DeliveryGate`, and a method added to it would break that
 * implementation. The Platform layer's gate holds the deliveries of an endpoint whose attempts keep failing.
 *
 * It is bound on its own and resolved apart from the gate the delivery job is handed, so an application that wraps
 * `DeliveryGate` with `extend()` to refuse more deliveries, or binds a gate of its own, keeps the hold. The Server layer
 * binds the open gate, which holds nothing, and the Platform layer binds its own gate.
 *
 * @internal
 */
interface HoldsDeliveries
{
    /**
     * How many seconds this delivery waits before it is tried, or null when it may go now.
     */
    public function holdFor(WebhookDeliveryData $data): ?int;
}
