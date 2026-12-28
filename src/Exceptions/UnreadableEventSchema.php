<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when the JSON Schema declared for an event type in the event catalog cannot be read, and
 * payload validation is enabled. It is raised before any delivery is created. The fault is in the
 * application's catalog rather than in the payload, so this is not an InvalidPayloadException.
 *
 * The previous exception is the one the schema library failed with. `webhooks:preflight` names a
 * fault that shows without a payload ahead of dispatch. A `$ref` without a target, for one, shows
 * only where a payload reaches it.
 */
final class UnreadableEventSchema extends RuntimeException
{
    private function __construct(public readonly string $eventType, Throwable $previous)
    {
        parent::__construct(
            sprintf(
                'The schema of webhook event "%s" in webhooks.platform.catalog cannot be read: %s',
                $eventType,
                $previous->getMessage(),
            ),
            previous: $previous,
        );
    }

    public static function forEvent(string $eventType, Throwable $previous): self
    {
        return new self($eventType, $previous);
    }
}
