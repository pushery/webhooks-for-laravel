<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Events;

use Illuminate\Queue\SerializesModels;
use Pushery\Webhooks\Models\WebhookDelivery;

/**
 * Fired after a delivery is accepted by the endpoint (a 2xx response).
 */
final readonly class WebhookDeliverySucceeded
{
    use SerializesModels;

    public function __construct(
        public WebhookDelivery $delivery,
    ) {}
}
