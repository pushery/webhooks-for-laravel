<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Gives a row its public uuid when it is created, whoever creates it.
 *
 * The hook lives in a trait and not in `booted()`, because a subclass replaces `booted()` when it
 * writes its own.
 *
 * @internal
 *
 * @phpstan-require-extends Model
 */
trait AssignsPublicUuid
{
    protected static function bootAssignsPublicUuid(): void
    {
        static::creating(static function (self $delivery): void {
            $uuid = $delivery->getAttribute('uuid');

            if (! is_string($uuid) || $uuid === '') {
                $delivery->uuid = (string) Str::uuid7();
            }
        });
    }
}
