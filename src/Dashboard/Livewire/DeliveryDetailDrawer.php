<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Dashboard\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\View as ViewFactory;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Pushery\Webhooks\Dashboard\DashboardScope;
use Pushery\Webhooks\Dashboard\Livewire\Concerns\InteractsWithDashboard;
use Pushery\Webhooks\Dashboard\PayloadVisibility;
use Pushery\Webhooks\Models\WebhookDelivery;
use stdClass;

/**
 * The slide-in detail drawer for one delivery: payload, the attempt count and a
 * replay action. Opened by a 'show-delivery' event from the deliveries table and
 * always tenant-scoped, so a foreign delivery id resolves to nothing.
 *
 * The body is gated separately from the rest of the drawer — reading that a delivery
 * failed and reading whose order it was are different permission levels. See
 * {@see PayloadVisibility}.
 *
 * The delivery is held in a protected property that {@see self::render()} fills, and the body
 * shown is a computed property. Livewire serializes public properties into its snapshot and
 * neither of these, so neither the delivery nor its body ever travels to the browser. A
 * request cannot reach the delivery by name either, whichever Livewire release runs.
 * Promoting one of them to a public property for convenience would put the payload back on
 * the wire and turn the view-level gate into decoration, and a computed property that returns
 * the delivery would let a request read it again.
 *
 * @property-read string $payloadMode
 * @property-read string|null $payloadNotice
 * @property-read string|null $payloadJson
 */
final class DeliveryDetailDrawer extends Component
{
    use InteractsWithDashboard;

    public ?string $deliveryId = null;

    /**
     * The open delivery, for the view. Protected, so a request can neither read nor set it.
     */
    protected ?WebhookDelivery $delivery = null;

    #[On('show-delivery')]
    public function show(string $deliveryId): void
    {
        $this->deliveryId = $deliveryId;
    }

    public function close(): void
    {
        $this->deliveryId = null;
    }

    /**
     * The selected delivery for the acting tenant, or null when nothing is open, the id
     * belongs to another tenant or the id cannot name a delivery at all.
     */
    private function selectedDelivery(): ?WebhookDelivery
    {
        $deliveryId = $this->deliveryId;

        if ($deliveryId === null) {
            return null;
        }

        [$ownerSql, $ownerBindings] = DashboardScope::current()->condition();

        return $this->sourceModel()
            ->newQuery()
            ->whereRaw($ownerSql, $ownerBindings)
            // withinRetention() is what lets the planner prune. The table is partitioned on
            // created_at with PRIMARY KEY (id, created_at), so an id alone does not name a
            // partition and PostgreSQL probes the primary index of every one of them — a count
            // that grows with each month the log survives. It hides no reachable row: the bound
            // sits a month below the retention floor.
            ->withinRetention()
            ->whereSubmittedKey($deliveryId)
            ->first();
    }

    /**
     * How much of the body this user may see — see {@see PayloadVisibility}.
     */
    #[Computed]
    public function payloadMode(): string
    {
        return PayloadVisibility::current();
    }

    /**
     * The line explaining why the values are missing, or null when the body is shown in full.
     *
     * The view asks for this rather than comparing modes itself, so a published drawer view
     * never names an internal class — and a host that publishes it keeps working if the
     * mechanism behind the decision is reshaped.
     */
    #[Computed]
    public function payloadNotice(): ?string
    {
        return match ($this->payloadMode) {
            PayloadVisibility::MODE_FULL => null,
            PayloadVisibility::MODE_HIDDEN => $this->line('webhooks::dashboard.drawer.payload_hidden'),
            default => $this->line('webhooks::dashboard.drawer.payload_redacted'),
        };
    }

    /**
     * The line saying the body was offloaded, or null when it is stored inline.
     *
     * Without it the drawer misleads in the most expensive direction. Past
     * `server.large_payload.threshold` the manager writes only a stub into the row — the event
     * type, or nothing — and moves the body to a disk. The drawer renders that stub, so a
     * delivery large enough to be offloaded appears as the smallest one in the log, and an
     * operator reads it as "this payload was tiny" when the opposite is true.
     *
     * The payload gate makes it worse rather than better: under `redacted` the stub renders as
     * `{"type":"[string]"}`, and now two different explanations — "redacted" and "there was
     * barely anything here" — produce the same picture, both wrong.
     *
     * Deliberately a notice and not a rehydrate. Fetching the body from the disk on every open
     * would undo the reason the operator turned offloading on, and it would be a second read
     * path over the same data that the payload ability would have to cover as well. Saying what
     * happened costs nothing and removes the false reading.
     */
    #[Computed]
    public function payloadOffloadNotice(): ?string
    {
        $delivery = $this->delivery;

        if (! $delivery instanceof WebhookDelivery || $delivery->payload_disk === null) {
            return null;
        }

        return $this->line('webhooks::dashboard.drawer.payload_offloaded', ['disk' => $delivery->payload_disk]);
    }

    /**
     * One translated line, narrowed to a string.
     *
     * A translation lookup is typed as string|array|null because a key can resolve to a
     * group. A host that publishes the language files could make this one an array by
     * accident, and Blade would then render nothing — costing the drawer exactly the
     * explanation this guard depends on for not looking like a defect. Falling back to the
     * key keeps something visible and points at the cause.
     *
     * @param  array<string, string>  $replace
     */
    private function line(string $key, array $replace = []): string
    {
        $line = __($key, $replace);

        return is_string($line) ? $line : $key;
    }

    /**
     * The body as it should be rendered, or null when nothing is open or the mode hides it.
     *
     * Computed on purpose, and that is load-bearing rather than stylistic: a computed property
     * is not serialized into Livewire's snapshot, so a body the user may not see never travels
     * to the browser at all. Were this a public property, the full payload would ride along
     * with every request and the check in the view would be a curtain rather than a boundary.
     */
    #[Computed]
    public function payloadJson(): ?string
    {
        $delivery = $this->delivery;

        if (! $delivery instanceof WebhookDelivery || $this->payloadMode === PayloadVisibility::MODE_HIDDEN) {
            return null;
        }

        $payload = $this->payloadMode === PayloadVisibility::MODE_FULL
            ? $delivery->payload
            : PayloadVisibility::redact($delivery->payload);

        // A payload is a JSON object, and PHP writes an empty array as a list, so an event without
        // data is written as `{}`, the object a receiver gets. Only the outermost level changes: an
        // empty list further inside a payload is data and stays `[]`.
        if ($payload === []) {
            $payload = new stdClass;
        }

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        // The false branch is never taken: json_encode fails on INF/NAN or invalid UTF-8,
        // and neither can come out of a jsonb column, so no input reaches the false branch.
        // It stays because the alternative is returning `false` from a `?string` method — a
        // TypeError rather than an empty drawer — the moment that assumption stops holding.
        return $json === false ? null : $json;
    }

    public function render(): View
    {
        $this->delivery = $this->selectedDelivery();

        return ViewFactory::make('webhooks::dashboard.livewire.delivery-detail-drawer');
    }
}
