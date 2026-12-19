<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Exceptions;

use RuntimeException;

/**
 * The context in which the rows of a delivery can be seen could not be told, so its attempt waits: an entry of the
 * outbox keeps its claim and is tried again once the claim has run out.
 */
final class DeliveryContextUnavailable extends RuntimeException
{
    /**
     * @param  list<string>  $tenants
     */
    public static function tenantsUnreached(int|string $endpoint, array $tenants): self
    {
        return new self(sprintf(
            'No context that could be entered shows endpoint %s, and the context of %d tenant(s) could not be entered: %s. Its delivery waits rather than being refused as one to a deleted endpoint.',
            $endpoint,
            count($tenants),
            implode(', ', $tenants),
        ));
    }
}
