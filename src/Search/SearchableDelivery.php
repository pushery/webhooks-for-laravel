<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Search;

use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Str;
use Laravel\Scout\Builder;
use Laravel\Scout\Engines\DatabaseEngine;
use Laravel\Scout\Searchable;
use LogicException;
use Pushery\Webhooks\Core\Http\ErrorMessageRedactor;
use Pushery\Webhooks\Database\OwnerKeyType;
use Pushery\Webhooks\Support\Settings;

/**
 * Makes an outbound delivery-log model searchable through Laravel Scout, indexing
 * only queryable fields, and the body only where a host opts in. Apply it to a WebhookDelivery model — the
 * shipped {@see SearchableWebhookDelivery} already does — after installing
 * laravel/scout (a Composer suggestion) and pointing webhooks.dashboard.source_model
 * at the searchable model. Indexing stays gated by webhooks.search.enabled, so
 * nothing is written to an index until search is switched on.
 */
trait SearchableDelivery
{
    use Searchable {
        search as protected searchThroughScout;
    }

    /**
     * The queryable projection of a delivery for the search index. Only
     * filterable fields are always indexed: the event type, the endpoint
     * URL without its userinfo and query, the status, the owner/tenant morph
     * pair (owner_type + owner_id), the timestamp, and a short payload excerpt —
     * never the full logged payload. The whole morph pair is indexed so a
     * tenant-scoped search can filter both columns: owner_id alone conflates two
     * tenants that share an id under different owner types. A payload that was
     * offloaded to a Storage disk is not read back or indexed; its excerpt is
     * empty, so a large body is never copied into the index.
     *
     * @return array<string, scalar|null>
     */
    public function toSearchableArray(): array
    {
        return [
            'event_type' => $this->event_type,
            // By the rule the delivery's error text is stored with: an index is shared and kept
            // outside the application, and a URL is where hosts put credentials.
            'url' => ErrorMessageRedactor::url($this->subscription->url),
            'status' => $this->status->value,
            'owner_type' => $this->owner_type,
            'owner_id' => $this->owner_id,
            // No `?->` here, and the asymmetry with SearchableCall is deliberate:
            // `webhook_deliveries.created_at` is NOT NULL while `webhook_calls.created_at` is
            // nullable. A nullsafe call would state that a delivery may have no timestamp,
            // which the schema forbids — and it would swallow the one case that really does
            // produce null here, a caller hydrating this model through a narrowed select that
            // omitted the column. That is a caller error and should surface as one.
            'created_at' => $this->created_at->toIso8601String(),
            'payload_excerpt' => $this->searchablePayloadExcerpt(),
        ];
    }

    /**
     * Loads the endpoint of every delivery in a batch with one query before the batch is indexed.
     *
     * The projection above reads the endpoint's URL. Scout passes every batch through this method:
     * on an import, in its queued indexing job, and before the collection engine filters a search.
     * Without it each delivery would load its endpoint on its own, one query per row, and a host
     * that prevents lazy loading would get an exception instead. The whole endpoint row is loaded,
     * as reading the relation does, because the models keep it: unless Scout queues, a delivery a
     * host saves is indexed as that same model.
     *
     * @param  BaseCollection<array-key, mixed>  $models
     * @return BaseCollection<array-key, mixed>
     */
    public function makeSearchableUsing(BaseCollection $models): BaseCollection
    {
        if ($models instanceof EloquentCollection) {
            $models->loadMissing('subscription');
        }

        return $models;
    }

    /**
     * Whether this row should be written to the search index. Gated by
     * webhooks.search.enabled, so with search off nothing is ever indexed.
     */
    public function shouldBeSearchable(): bool
    {
        return new Settings()->searchEnabled();
    }

    /**
     * Starts a Scout search over the delivery log.
     *
     * Scout's database engine searches the table columns that toSearchableArray() names, and the
     * projection above holds the endpoint's URL and a payload excerpt, which are no columns of the
     * log. A search through that engine is refused here with that reason, rather than failing
     * where the engine reads the projection of an empty model.
     *
     * @return Builder<static>
     *
     * @throws LogicException when the model is searched through Scout's database engine
     */
    public static function search(string $query = '', ?Closure $callback = null): Builder
    {
        $search = static::searchThroughScout($query, $callback);

        if ($search->model->searchableUsing() instanceof DatabaseEngine) {
            throw new LogicException(
                "Scout's database engine cannot search the delivery log. It searches the table columns "
                .'that toSearchableArray() names, and the log indexes the endpoint\'s URL and a payload '
                .'excerpt, which are no columns of its table. Use an engine that keeps its own index, such '
                .'as Meilisearch, or the collection engine for a small log.',
            );
        }

        return $search;
    }

    /**
     * A tenant-scoped search: every query is constrained to the whole owner morph pair
     * (owner_type + owner_id), so one tenant can never see another tenant's deliveries
     * even when the underlying index is shared — cross-tenant isolation holds only
     * because both columns are matched; the owner_id alone conflates two tenants that
     * share an id under different owner types. Pass an empty query to list an owner's
     * rows, or a term to full-text search within them.
     *
     * @return Builder<static>
     */
    public static function searchForOwner(string $ownerType, int|string $ownerId, string $query = ''): Builder
    {
        return static::search($query)
            ->where('owner_type', $ownerType)
            ->where('owner_id', OwnerKeyType::fromConfig()->bound($ownerId));
    }

    /**
     * A short, index-safe excerpt of the payload. An offloaded payload is never read
     * back or indexed verbatim — its excerpt is empty; an inline payload is
     * truncated to the configured character budget.
     */
    private function searchablePayloadExcerpt(): string
    {
        // The body is only indexed where a host has said so. An index is shared across
        // every reader and retained outside the application, so the per-request
        // `view-webhook-payload` ability cannot govern it — see the note on
        // `search.index_payload` in the shipped config.
        if (! new Settings()->searchIndexPayload()) {
            return '';
        }

        if ($this->payload_disk !== null) {
            return '';
        }

        // The `?: ''` is never reached: json_encode only answers false on
        // INF/NAN or invalid UTF-8, neither of which survives a jsonb column, and no successful
        // encoding of an array is falsy — `[]` encodes to '[]'. So nothing reaches the fallback.
        //
        // It stays because Str::limit is typed for a string: the moment that assumption stops
        // holding, the choice is an empty excerpt or a TypeError while indexing.
        return Str::limit(
            json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '',
            new Settings()->searchPayloadExcerptChars(),
            '',
        );
    }
}
