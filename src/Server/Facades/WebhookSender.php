<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Facades;

use Pushery\Webhooks\Server\PendingWebhook;

/**
 * A thin, discoverable entry point to the {@see PendingWebhook} builder. The builder
 * class is the full API; this exists so `WebhookSender::to($url)` reads well and
 * shows up in IDE autocompletion.
 */
final class WebhookSender
{
    public static function create(): PendingWebhook
    {
        return PendingWebhook::create();
    }

    public static function to(string $url): PendingWebhook
    {
        return PendingWebhook::create()->url($url);
    }
}
