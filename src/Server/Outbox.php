<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use JsonException;
use Pushery\Webhooks\Core\Http\ErrorMessageRedactor;
use Pushery\Webhooks\Enums\OutboxEntryState;
use Pushery\Webhooks\Server\Data\WebhookDeliveryData;
use Pushery\Webhooks\Server\Exceptions\OutboxUnavailable;
use Pushery\Webhooks\Server\Jobs\RelayOutboxJob;
use Pushery\Webhooks\Server\Models\WebhookOutboxEntry;
use Pushery\Webhooks\Support\Settings;
use Pushery\Webhooks\Support\WebhookConnection;
use Pushery\Webhooks\Testing\FakedWebhook;
use Pushery\Webhooks\Testing\WebhookFake;

/**
 * The transactional outbox: a webhook written in the transaction of the change it reports, and
 * sent once that transaction has committed.
 *
 * A webhook dispatched from inside a transaction is queued after the commit, so a rollback sends
 * nothing. What that cannot cover is the moment after the commit: a queue that refuses the job, or
 * a process that dies before it pushes it, loses the webhook while the change stays. The outbox
 * closes that gap. The entry is a row in the same transaction as the change, so the two exist
 * together or not at all, and a row that never got its job is found by the `webhooks:outbox`
 * sweep, which the Server layer schedules every minute.
 *
 *     DB::transaction(function () use ($order, $endpoint, $outbox): void {
 *         $order->markPaid();
 *
 *         $outbox->record(
 *             WebhookSender::to($endpoint->url)
 *                 ->payload(['order' => $order->id, 'status' => 'paid'])
 *                 ->useSecret($endpoint->secret)
 *                 ->orderedBy("order:{$order->id}"),
 *         );
 *     });
 *
 * Every attempt sends the same bytes under the same message id, so a receiver recognizes a repeat
 * by its `webhook-id`. The outbox itself decides when an attempt is repeated: one attempt per
 * turn through the delivery engine, then a retry after the delivery's backoff, until the receiver
 * takes it, refuses it for good, or webhooks.server.outbox.max_attempts runs out.
 *
 * Resolve it from the container, or construct it; it holds no state of its own.
 */
final readonly class Outbox
{
    /** The counters that hand out each stream's next sequence, one row per stream. */
    public const string STREAMS_TABLE = 'webhook_outbox_streams';

    /**
     * Write the webhook into the outbox, in the transaction that is open on the connection the
     * package stores its tables on, and return the entry.
     *
     * It goes out once that transaction commits: a job for it is queued after the commit, onto the
     * queue and connection the Server layer is configured with, and the scheduled sweep sends what
     * such a job missed. A rollback takes the entry with it, and nothing is sent. A webhook told to
     * wait with `delayInSeconds()` is due that many seconds after it was recorded, and goes out then.
     *
     * An ordering key puts the entry into a stream with every other entry to the same URL under
     * the same key. The entries of a stream go out in the order their transactions committed, each
     * once every earlier one was delivered or skipped, and two transactions recording into one
     * stream take turns at its counter until the first one ends.
     *
     * A test that switched the fake on records the delivery here and writes no entry, the way
     * `dispatch()` records one and queues nothing. The entry handed back is then unsaved.
     *
     * @throws OutboxUnavailable when the outbox is switched off, or no transaction is open on the package's connection
     * @throws JsonException
     */
    public function record(PendingWebhook $webhook): WebhookOutboxEntry
    {
        if (! Config::boolean('webhooks.server.outbox.enabled', false)) {
            throw OutboxUnavailable::notEnabled();
        }

        if (WebhookConnection::db()->transactionLevel() < 1) {
            throw OutboxUnavailable::outsideTransaction(WebhookConnection::name());
        }

        $data = $webhook->toDeliveryData();
        $fake = WebhookFake::active();

        if ($fake instanceof WebhookFake) {
            $fake->record(FakedWebhook::sentThroughTheServer($data));

            return $this->entryFor($data, null, $webhook->delaySeconds());
        }

        $stream = $data->stream();
        $entry = $this->entryFor($data, $stream === null ? null : $this->nextSequence($stream), $webhook->delaySeconds());
        $entry->save();

        $this->relay($entry, $webhook->delaySeconds());

        return $entry;
    }

    /**
     * Send an entry again from the start: pending, no attempt counted and no alarm raised yet. An
     * entry of a stream takes its own place again, so the entries behind it wait for it as before.
     *
     * Given a webhook, the entry goes out with that webhook's delivery instead of the one it was
     * written with: a corrected body under the entry's message id, at the entry's place in its
     * stream. Give the webhook the entry's id with `useMessageId($entry->message_id)`. A webhook
     * with another message id, or one whose URL and ordering key belong to another stream, is
     * refused, because the entry would no longer be the message its receiver and its stream know.
     *
     *     $outbox->resend($entry, WebhookSender::to($endpoint->url)
     *         ->payload($corrected)
     *         ->useSecret($endpoint->secret)
     *         ->orderedBy("order:{$order->id}")
     *         ->useMessageId($entry->message_id));
     *
     * The entry is due $after seconds from now, at once by default, and the relay's turn for it
     * waits as long. A test that switched the fake on records the given delivery and writes
     * nothing, the way `record()` does.
     *
     * @throws OutboxUnavailable when the webhook carries another message id or belongs to another stream
     * @throws InvalidArgumentException when $after is negative
     * @throws JsonException
     */
    public function resend(WebhookOutboxEntry $entry, ?PendingWebhook $webhook = null, int $after = 0): void
    {
        if ($after < 0) {
            throw new InvalidArgumentException("An outbox entry is sent again after 0 seconds or more, not after {$after}.");
        }

        $delivery = [];

        if ($webhook instanceof PendingWebhook) {
            $data = $webhook->toDeliveryData();

            if ($data->messageId !== $entry->message_id) {
                throw OutboxUnavailable::resentUnderAnotherMessageId($entry->message_id, $data->messageId);
            }

            if ($data->stream() !== $entry->stream) {
                throw OutboxUnavailable::resentIntoAnotherStream($entry->message_id);
            }

            $fake = WebhookFake::active();

            if ($fake instanceof WebhookFake) {
                $fake->record(FakedWebhook::sentThroughTheServer($data));

                return;
            }

            $delivery = [
                'url' => ErrorMessageRedactor::url($data->url),
                'event_type' => $data->eventType,
                'meta' => $data->meta,
                'delivery' => Crypt::encrypt($data),
            ];
        }

        $entry->forceFill([
            ...$delivery,
            'state' => OutboxEntryState::Pending,
            'attempts' => 0,
            'next_attempt_at' => Date::now()->addSeconds($after),
            'claimed_by' => null,
            'last_status' => null,
            'last_error' => null,
            'alarmed_at' => null,
            'ended_at' => null,
        ])->save();

        $this->relay($entry, $after);
    }

    /**
     * Take an entry out of its stream unsent, so the entries behind it go out. A delivered entry
     * stays delivered.
     */
    public function skip(WebhookOutboxEntry $entry): void
    {
        if ($entry->state === OutboxEntryState::Delivered) {
            return;
        }

        $entry->forceFill([
            'state' => OutboxEntryState::Skipped,
            'next_attempt_at' => null,
            'claimed_by' => null,
            'ended_at' => Date::now(),
        ])->save();

        if ($entry->stream !== null) {
            $this->relay($entry);
        }
    }

    /**
     * Queue a turn of the relay for the entry: for its stream when it has one, for the entry alone
     * when it has none. The job leaves after the open transaction commits, and with it when it is
     * rolled back.
     */
    private function relay(WebhookOutboxEntry $entry, int $delay = 0): void
    {
        $settings = new Settings;
        // The message id goes along for a worker still running an earlier release, whose turn finds the entry by it.
        $job = $entry->stream === null
            ? new RelayOutboxJob(null, $entry->message_id, $entry->id)
            : new RelayOutboxJob($entry->stream, null);

        // An entry of the Platform layer carries one of its deliveries, and its turn goes where that
        // delivery would go as a queued job, as it already takes that delivery's tries. A slow
        // endpoint of a subscription then holds up no turn of the queue the outbox keeps for itself.
        // A stream has one address and one key, so its entries all belong to one layer, and the
        // turn follows the entry that starts it.
        $platform = is_string($entry->meta['delivery_id'] ?? null);
        $job->onQueue($platform ? $settings->queue() : $settings->outboxQueue());
        $job->onConnection($platform ? $settings->connection() : $settings->outboxConnection());

        // A turn before the entry is due would find nothing to send, so it waits as long as the entry does.
        if ($delay > 0) {
            $job->delay($delay);
        }

        dispatch($job);
    }

    /**
     * The next sequence of the stream, in commit order.
     *
     * The counter row is updated in the open transaction, which keeps it locked until that
     * transaction ends: a second transaction recording into the same stream waits at the update
     * and reads the counter the first one committed. So a sequence is handed out only after every
     * lower one of its stream is committed or rolled back, and the relay cannot send an entry
     * while an earlier one of its stream is still being written.
     *
     * The row of a stream in which no entry stands can be deleted by pruneEmptyStreams() between the
     * two statements. The update then counts nothing, and the stream starts again at 1, as a new
     * stream does: no entry is left in it that a lower number could stand before.
     */
    private function nextSequence(string $stream): int
    {
        $connection = WebhookConnection::db();

        $connection->table(self::STREAMS_TABLE)->insertOrIgnore(['stream' => $stream, 'last_sequence' => 0]);

        if ($connection->table(self::STREAMS_TABLE)->where('stream', $stream)->increment('last_sequence') === 0) {
            $connection->table(self::STREAMS_TABLE)->insertOrIgnore(['stream' => $stream, 'last_sequence' => 0]);
            $connection->table(self::STREAMS_TABLE)->where('stream', $stream)->increment('last_sequence');
        }

        $sequence = $connection->table(self::STREAMS_TABLE)->where('stream', $stream)->value('last_sequence');

        return is_numeric($sequence) ? (int) $sequence : 1;
    }

    /**
     * Delete the counter row of every stream in which no entry stands any more, and return how many
     * went. The scheduled prune of the entries calls it after them, so the counters do not outgrow
     * the entries they numbered.
     *
     * Each row is locked before its stream is read, with the lock nextSequence() takes to count. A
     * stream that receives an entry meanwhile keeps its row: either the recording transaction holds
     * the row and the prune reads its entry once that transaction commits, or the prune holds the
     * row and the recording transaction finds it gone and starts the stream again at 1.
     *
     * @internal
     */
    public function pruneEmptyStreams(int $chunkSize = 1000): int
    {
        $connection = WebhookConnection::db();
        $entries = WebhookOutboxEntry::model()::query()->getModel()->getTable();
        $deleted = 0;
        $after = '';

        do {
            $empty = [];

            $streams = $connection->table(self::STREAMS_TABLE)
                ->where('stream', '>', $after)
                ->whereNotExists(static function (Builder $query) use ($entries): void {
                    $query->selectRaw('1')->from($entries)->whereColumn($entries.'.stream', self::STREAMS_TABLE.'.stream');
                })
                ->orderBy('stream')
                ->limit($chunkSize)
                ->pluck('stream');

            foreach ($streams as $stream) {
                if (is_string($stream)) {
                    $empty[] = $stream;
                }
            }

            foreach ($empty as $stream) {
                $gone = $connection->transaction(static function () use ($connection, $entries, $stream): int {
                    if ($connection->table(self::STREAMS_TABLE)->where('stream', $stream)->lockForUpdate()->value('stream') === null) {
                        return 0;
                    }

                    if ($connection->table($entries)->where('stream', $stream)->exists()) {
                        return 0;
                    }

                    return $connection->table(self::STREAMS_TABLE)->where('stream', $stream)->delete();
                });

                $deleted += $gone;
                $after = $stream;
            }
        } while (count($streams) === $chunkSize);

        return $deleted;
    }

    /**
     * A new, unsaved entry for the delivery: pending and due after its delay, at once without one, with
     * the delivery sealed under the application key and the URL stored without the credentials it may carry.
     */
    private function entryFor(WebhookDeliveryData $data, ?int $sequence, int $delay): WebhookOutboxEntry
    {
        $entry = WebhookOutboxEntry::resolve();

        $entry->forceFill([
            'message_id' => $data->messageId,
            'stream' => $data->stream(),
            'sequence' => $sequence,
            'url' => ErrorMessageRedactor::url($data->url),
            'event_type' => $data->eventType,
            'meta' => $data->meta,
            'delivery' => Crypt::encrypt($data),
            'state' => OutboxEntryState::Pending,
            'attempts' => 0,
            'next_attempt_at' => Date::now()->addSeconds($delay),
        ]);

        return $entry;
    }
}
