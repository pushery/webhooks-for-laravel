<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Delivery;

use Closure;
use Pushery\Webhooks\Server\Data\WebhookDeliveryData;
use Pushery\Webhooks\Server\Exceptions\DeliveryContextUnavailable;

/**
 * The context in which the rows an attempt of a delivery reads and writes can be seen: the endpoint the gate reads
 * again, and the log row and the health the events of the attempt update.
 *
 * The outbox relay asks it for the context of a delivery, enters that context around the gate and the start of the
 * attempt, and enters it again around the outcome. The request runs between the two, outside it, so a context that
 * opens a transaction holds none across the request. The Server layer binds the open context, which is the connection
 * as it is, and the Platform layer binds the one that finds the tenant whose context shows the endpoint, under
 * `webhooks.platform.tenant_scope`.
 *
 * @internal
 */
interface DeliveryContext
{
    /**
     * The context the delivery's rows are seen in, as a key run() takes, or null for the connection as it is.
     *
     * @throws DeliveryContextUnavailable when the context cannot be told now
     */
    public function of(WebhookDeliveryData $data): ?string;

    /**
     * Run the work in the context the key names, or on the connection as it is for null, and hand back what it returns.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return mixed what `$work` returns, whatever its type
     *
     * @phpstan-return TResult
     */
    public function run(?string $context, Closure $work): mixed;
}
