<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Delivery;

use Closure;
use Pushery\Webhooks\Server\Data\WebhookDeliveryData;

/**
 * The Server layer's own context: the rows of every delivery are read on the connection as it is. The Server layer
 * keeps no registry of endpoints and knows no tenants, and the Platform layer replaces this binding with one that does.
 *
 * @internal
 */
final class OpenDeliveryContext implements DeliveryContext
{
    public function of(WebhookDeliveryData $data): ?string
    {
        return null;
    }

    /**
     * Run the work on the connection as it is, which is the only context this one knows.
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
        return $work();
    }
}
