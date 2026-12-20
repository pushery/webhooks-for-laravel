<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Signing;

use Illuminate\Support\Facades\Crypt;
use Pushery\Webhooks\Core\Signing\SecretSet;
use Pushery\Webhooks\Server\Data\SealedValue;
use Pushery\Webhooks\Server\Data\WebhookDeliveryData;
use RuntimeException;

/**
 * The default resolver: the secret travels through the queue sealed with the app
 * encrypter and is unsealed here, at handle time — never at rest in cleartext.
 * Use {@see self::seal()} when building the delivery data to encrypt a SecretSet.
 *
 * @internal
 */
final class EncryptedSecretResolver implements SecretResolver
{
    public function resolveFor(WebhookDeliveryData $data): ?SecretSet
    {
        if ($data->doNotSign || $data->encryptedSecret === null) {
            return null;
        }

        $tokens = SealedValue::withoutObjects($data->encryptedSecret);

        if (! is_array($tokens) || ! isset($tokens['current']) || ! is_string($tokens['current'])) {
            throw new RuntimeException('The sealed webhook signing secret is malformed.');
        }

        $secrets = SecretSet::fromCurrent($tokens['current']);

        if (isset($tokens['previous']) && is_string($tokens['previous'])) {
            return $secrets->withPrevious($tokens['previous']);
        }

        return $secrets;
    }

    /**
     * Seal a SecretSet for safe transit through the queue store.
     */
    public static function seal(SecretSet $secrets): string
    {
        return Crypt::encrypt($secrets->all());
    }
}
