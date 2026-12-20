<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;
use Pushery\Webhooks\Models\WebhookSubscription;

/**
 * Fired when an option the host declares on an endpoint takes another value, naming who changed it and which options
 * changed.
 *
 * An option is the host's own setting on an endpoint, such as whether it receives imported events, so an audit asks
 * about it as it asks about a changed URL, which {@see WebhookEndpointUpdated} reports. The model's own `updated` event
 * cannot answer it: it carries no actor, and it fires on every failure count and health score the package writes as
 * well.
 *
 * `$changed` names the options, never their values: the subscription carries the values now. An option set to the
 * value the endpoint already read, its default included, is no change.
 *
 * The actor is null whenever no user is authenticated — see {@see WebhookEndpointRegistered}.
 *
 * Fired inside a database transaction, it reaches its listeners once that transaction commits, and never if it rolls
 * back. The portal's endpoint form saves inside the transaction that locks and compares the endpoint's row, so a
 * listener reads the change as it was stored.
 */
final readonly class WebhookEndpointOptionsUpdated implements ShouldDispatchAfterCommit
{
    use SerializesModels;

    /**
     * @param  list<string>  $changed  the names of the options whose value changed
     */
    public function __construct(
        public WebhookSubscription $subscription,
        public array $changed,
        public ?Authenticatable $actor,
    ) {}
}
