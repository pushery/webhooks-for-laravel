<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;
use Pushery\Webhooks\Core\Payload\PayloadStore;
use Pushery\Webhooks\Database\Concerns\HasZonedTimestamps;
use Pushery\Webhooks\Database\Concerns\Replaceable;
use Pushery\Webhooks\Database\Concerns\SavesUnlessTerminal;
use Pushery\Webhooks\Database\Concerns\ScopesByTimestamp;
use Pushery\Webhooks\Database\Concerns\UsesWebhookConnection;
use Pushery\Webhooks\Database\Factories\WebhookDeliveryFactory;
use Pushery\Webhooks\Database\OwnerKeyType;
use Pushery\Webhooks\Enums\DeliveryStatus;
use Pushery\Webhooks\Support\Settings;

/**
 * A single delivery-log entry: one event sent to one subscription.
 *
 * @property string $id
 * @property int $subscription_id
 * @property string|null $owner_type
 * @property int|string|null $owner_id
 * @property string $event_type
 * @property string $event_id
 * @property array<string, mixed> $payload
 * @property string|null $payload_disk
 * @property string|null $payload_path
 * @property string|null $body_sha256
 * @property array<string, bool|float|int|string>|null $envelope
 * @property DeliveryStatus $status
 * @property int $attempt
 * @property int|null $response_code
 * @property int|null $duration_ms
 * @property string|null $error
 * @property Carbon $created_at
 * @property Carbon|null $delivered_at
 * @property-read string|null $payload_type
 * @property-read WebhookSubscription $subscription
 */
class WebhookDelivery extends Model
{
    /** @use HasFactory<WebhookDeliveryFactory> */
    use HasFactory;

    use HasUuids;
    use HasZonedTimestamps;
    use Replaceable;
    use SavesUnlessTerminal;
    use ScopesByTimestamp;
    use UsesWebhookConnection;

    /**
     * The log is append-then-update-in-place; it tracks created_at and
     * delivered_at, but has no updated_at column.
     */
    public const UPDATED_AT = null;

    protected $table = 'webhook_deliveries';

    /**
     * Only the event-content columns are mass-assignable. The tenant/identity columns
     * (subscription_id, owner_type, owner_id) and the delivery-outcome columns
     * (status, attempt, response_code, duration_ms, delivered_at, error) are written
     * exclusively by the engine via forceFill(), so a stray create()/fill() from host
     * code can never re-own a log row or forge its outcome.
     *
     * @var list<string>
     */
    protected $fillable = [
        'event_type',
        'event_id',
        'payload',
        'payload_disk',
        'payload_path',
        'body_sha256',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'envelope' => 'array',
            'status' => DeliveryStatus::class,
            // owner_id follows the configured owner_key_type: an integer cast for the bigint
            // default, a plain string for a uuid/ulid owner (which must not be numeric-coerced).
            'owner_id' => OwnerKeyType::fromConfig() === OwnerKeyType::Bigint ? 'integer' : 'string',
            'attempt' => 'integer',
            'response_code' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * The full logged payload. A delivery whose over-sized payload was offloaded to
     * a Storage disk keeps only a pointer in the row; this reads the original array
     * back on demand so a redelivery re-sends the exact event. An inline delivery
     * returns its stored payload untouched.
     *
     * @return array<array-key, mixed>
     */
    public function rehydratedPayload(): array
    {
        if ($this->payload_disk === null || $this->payload_path === null) {
            return $this->payload;
        }

        $decoded = json_decode(
            app(PayloadStore::class)->rehydrate($this->payload_disk, $this->payload_path),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        if (is_array($decoded)) {
            return $decoded;
        }

        return [];
    }

    /**
     * The fields the event's envelope carried beside `id`, `type`, `created_at` and `data`, in the
     * order they were given: what a redelivery sends again. Empty for an envelope of the four alone,
     * and for a delivery read from a log whose `envelope` column is not migrated yet.
     *
     * @return array<string, bool|float|int|string>
     */
    public function envelopeFields(): array
    {
        $stored = array_key_exists('envelope', $this->getAttributes()) ? $this->getAttribute('envelope') : null;

        if (! is_array($stored)) {
            return [];
        }

        $fields = [];

        foreach ($stored as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $fields[$name] = $value;
            }
        }

        return $fields;
    }

    /**
     * @return BelongsTo<WebhookSubscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(WebhookSubscription::model(), 'subscription_id');
    }

    protected static function newFactory(): WebhookDeliveryFactory
    {
        return WebhookDeliveryFactory::new();
    }

    /**
     * Deliveries that have been waiting to send since at least $moment: still Pending and
     * created at or before it. This is the health-check query — "are deliveries piling up
     * undelivered because no worker is running?" — expressed so a host cannot bind a naive,
     * session-zone-resolved timestamp by accident (see {@see ScopesByTimestamp}).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePendingSince(Builder $query, DateTimeInterface $moment): Builder
    {
        return $query
            ->where('status', DeliveryStatus::Pending->value)
            ->where('created_at', '<=', $this->boundTimestamp($moment));
    }

    /**
     * Scope a save to the row's partition as well as its id.
     *
     * The table is PARTITION BY RANGE (created_at) and its primary key is
     * (id, created_at). Eloquent would update WHERE id = ?, which the planner cannot
     * prune with, so every write to the delivery log would touch the primary-key index
     * of every partition that exists — and each delivery is written three times on the
     * engine's hot path. Adding the partition key sends each write straight to the one
     * partition that holds the row.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Override]
    protected function setKeysForSaveQuery($query): Builder
    {
        $query->where($this->getKeyName(), '=', $this->getKeyForSaveQuery());

        // Bound verbatim, never re-derived, and the difference is a whole engine.
        //
        // getRawOriginal() hands back the column's own literal — the exact bytes the row holds.
        // Sending them back is an identity comparison and needs no timezone rule at all. Passing
        // them through fromDateTime() looked equivalent and was not: that is the write path, whose
        // whole job is to read a value under the caller's rule, and its own docblock warns against
        // exactly this confusion. On MySQL it resolved the naive column string against
        // app.timezone, so on any host not running UTC the UPDATE asked for an instant offset by
        // the zone and matched zero rows — while save() still answered true and the in-memory model
        // still looked written. Every delivery would have stayed at status=pending, attempt=0, for
        // ever, with the dashboard, the health score and the circuit breaker all reading that as
        // fact.
        //
        // PostgreSQL never showed it: the stored literal carries its offset, so both
        // spellings name the same instant and timestamptz compares by instant.
        $createdAt = $this->getRawOriginal('created_at');

        if (is_string($createdAt) && $createdAt !== '') {
            $query->where('created_at', '=', $createdAt);
        }

        return $query;
    }

    /**
     * Bound a lookup to the rows retention can still be holding, so the planner may prune.
     *
     * This is for a single-row lookup by id, and without it such a lookup reads every partition.
     * `webhook_deliveries` is PARTITION BY RANGE (created_at) with PRIMARY KEY (id, created_at): an
     * id alone does not say which partition, so PostgreSQL probes the primary index of all of them,
     * and the count grows with every month the log survives. The package states that invariant in
     * several places and three click paths in the operator surfaces did not hold it.
     *
     * It costs nothing in reachable rows. The bound is one month below the retention floor —
     * partitions are dropped whole and only once entirely older than it, so between two
     * maintenance runs a partition just past the floor can still exist, and cutting exactly at
     * the floor could hide a row that is genuinely still there.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithinRetention(Builder $query): Builder
    {
        $months = new Settings()->retentionMonths();

        return $query->createdAfter(
            CarbonImmutable::now('UTC')->startOfMonth()->subMonths($months + 1),
        );
    }

    /**
     * Narrow to the delivery a key from outside names, such as an id a browser sent with an
     * action, and to nothing when the key cannot be a delivery's id.
     *
     * The id column is a uuid on PostgreSQL, which answers any other text with an error (22P02)
     * rather than with no row. Looked up unchecked, such a key is a server error on PostgreSQL
     * and not found on MySQL, whose char(36) column holds no such id. Checked here first,
     * it is not found on both, like an id that is absent.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWhereSubmittedKey(Builder $query, string $key): Builder
    {
        if (! $this->isValidUniqueId($key)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereKey($key);
    }
}
