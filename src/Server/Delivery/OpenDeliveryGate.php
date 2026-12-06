<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Delivery;

use Pushery\Webhooks\Server\Data\WebhookDeliveryData;

/**
 * The Server layer's own gate: everything the engine was asked to send, it sends, and holds none of it back.
 * A consumer driving `Pushery\Webhooks\Server\PendingWebhook` directly owns the decision
 * to enqueue, and the engine has no registry of endpoints to re-check it against.
 * The Platform layer replaces this binding with one that does.
 *
 * @internal
 */
final class OpenDeliveryGate implements DeliveryGate, HoldsDeliveries
{
    public function refusalFor(WebhookDeliveryData $data): ?string
    {
        return null;
    }

    public function holdFor(WebhookDeliveryData $data): ?int
    {
        return null;
    }
}
