<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Listeners;

use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Pushery\Webhooks\Core\Http\ErrorMessageRedactor;
use Pushery\Webhooks\Enums\DeliveryStatus;
use Pushery\Webhooks\Server\Data\WebhookDeliveryData;
use Pushery\Webhooks\Server\Events\WebhookAttemptFailed;
use Pushery\Webhooks\Server\Events\WebhookAttemptRetrying;
use Pushery\Webhooks\Server\Events\WebhookAttemptsExhausted;
use Pushery\Webhooks\Server\Events\WebhookAttemptStarting;
use Pushery\Webhooks\Server\Events\WebhookAttemptSucceeded;
use Pushery\Webhooks\Server\Events\WebhookDeliveryDispatching;
use Pushery\Webhooks\Server\Exceptions\DeliveryRefused;
use Pushery\Webhooks\Server\Models\WebhookServerDelivery;
use Pushery\Webhooks\Support\WebhookConnection;
use Throwable;

/**
 * The standalone counterpart to the Platform delivery-log subscriber: it maps the
 * six Server delivery events onto a single webhook_server_deliveries row per
 * message, so an app driving the Server layer without the Platform layer still gets
 * a persisted, prunable record of every delivery.
 *
 * Every handler locates its row by the stable message id and is idempotent: a row
 * already in a terminal state (Succeeded or Exhausted) is never touched again, so a
 * duplicated or out-of-order event — the known at-least-once queue edge case —
 * can neither downgrade a success nor reopen a finished delivery. Registered only
 * when webhooks.server.persistence.enabled; while off, nothing here ever runs.
 *
 * @internal
 */
final class PersistServerDelivery
{
    private const string DEFAULT_ERROR = 'Webhook delivery failed.';

    /** The width of the url column on MySQL, in characters. PostgreSQL stores it as text. */
    private const int URL_LENGTH = 2048;

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(WebhookDeliveryDispatching::class, self::onDispatching(...));
        $events->listen(WebhookAttemptStarting::class, self::onDelivering(...));
        $events->listen(WebhookAttemptSucceeded::class, self::onSucceeded(...));
        $events->listen(WebhookAttemptFailed::class, self::onFailed(...));
        $events->listen(WebhookAttemptRetrying::class, self::onRetrying(...));
        $events->listen(WebhookAttemptsExhausted::class, self::onFailedFinally(...));
    }

    public function onDispatching(WebhookDeliveryDispatching $event): void
    {
        $this->record($event->data, DeliveryStatus::Pending);
    }

    public function onDelivering(WebhookAttemptStarting $event): void
    {
        $this->record($event->data, DeliveryStatus::Pending, ['attempt' => $event->attempt]);
    }

    public function onSucceeded(WebhookAttemptSucceeded $event): void
    {
        $this->record($event->data, DeliveryStatus::Succeeded, [
            'attempt' => $event->attempt,
            'http_status' => $event->response->status,
            'duration_ms' => $event->response->durationMs,
            'delivered_at' => Date::now(),
            'error' => null,
        ]);
    }

    public function onFailed(WebhookAttemptFailed $event): void
    {
        $this->record($event->data, DeliveryStatus::Failed, [
            'attempt' => $event->attempt,
            'http_status' => $event->response?->status,
            'duration_ms' => $event->response?->durationMs,
            'error' => $this->errorFrom($event->exception),
        ]);
    }

    public function onRetrying(WebhookAttemptRetrying $event): void
    {
        // A retry is queued; reopen the row to pending while keeping the recorded
        // attempt and last error until the next attempt overwrites them.
        $this->record($event->data, DeliveryStatus::Pending, ['attempt' => $event->attempt]);
    }

    public function onFailedFinally(WebhookAttemptsExhausted $event): void
    {
        // The standalone log makes the same distinction the Platform log does: a delivery the
        // gate refused was never sent, so nothing about the endpoint can be read from it.
        $this->record($event->data, $event->exception instanceof DeliveryRefused
            ? DeliveryStatus::Refused
            : DeliveryStatus::Exhausted, [
                'attempt' => $event->attempt,
                'http_status' => $event->response?->status,
                'duration_ms' => $event->response?->durationMs,
                'error' => $this->errorFrom($event->exception),
            ]);
    }

    /**
     * Upsert the row for a message: create it on first sight, otherwise update it in
     * place — but never disturb a delivery already in a terminal state.
     *
     * @param  array<string, scalar|DeliveryStatus|DateTimeInterface|null>  $attributes
     */
    private function record(WebhookDeliveryData $data, DeliveryStatus $status, array $attributes = [], bool $retry = true): void
    {
        $delivery = WebhookServerDelivery::model()::query()->firstOrNew(['message_id' => $data->messageId]);

        if ($delivery->exists && $delivery->status->isTerminal()) {
            return;
        }

        // Column by column through setAttribute(), which reads no guard: the status and the outcome
        // columns are the engine's, and the model keeps them out of mass assignment.
        $columns = [
            'url' => $this->storableUrl($data->url),
            'event_type' => $data->eventType,
            'tags' => $data->tags,
            'status' => $status,
            ...$attributes,
        ];

        foreach ($columns as $column => $value) {
            $delivery->setAttribute($column, $value);
        }

        // An existing row is updated by primary key and can never race the unique
        // message_id. The check above read it a moment ago, and a second worker holding a
        // duplicate of this job can have finished the delivery since, so the update carries
        // that check in its WHERE and leaves a finished row as it is. A fresh row is inserted
        // inside a nested transaction, so a lost insert race raises a catchable unique
        // violation that rolls back only the savepoint — never a surrounding transaction — and
        // is then recovered as an in-place update of the row that won the race.
        if ($delivery->exists) {
            $delivery->saveUnlessTerminal();

            return;
        }

        try {
            WebhookConnection::db()->transaction(static fn () => $delivery->save());
        } catch (QueryException $exception) {
            if (! $retry || ! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            $this->record($data, $status, $attributes, retry: false);
        }
    }

    /**
     * The endpoint URL as the log stores it: without its userinfo, query and fragment, where a
     * credential travels, by the rule the error column beside it is redacted with, and at most
     * URL_LENGTH characters long on every engine.
     *
     * The row is written while dispatch() runs, before the job is queued, so a path past the MySQL
     * column refused there would refuse the delivery in the host's request, on one engine and not
     * the other. A longer URL is logged shortened instead, ending in `…` so a reader sees it was
     * cut. The delivery itself goes to the whole URL.
     */
    private function storableUrl(string $url): string
    {
        $redacted = ErrorMessageRedactor::url($url);

        return mb_strlen($redacted) <= self::URL_LENGTH
            ? $redacted
            : mb_substr($redacted, 0, self::URL_LENGTH - 1).'…';
    }

    /**
     * Whether a query failure is a unique-constraint violation — a lost insert race on the
     * unique message_id, not a real error. Laravel marshals a duplicate-key error into
     * UniqueConstraintViolationException on both PostgreSQL and MySQL, so that is the portable
     * signal. The explicit 23505 string comparison is kept alongside it, not replaced: a driver
     * that reports the SQLSTATE as an integer (rather than the string Laravel's own detector
     * requires) is still recognized and recovered rather than surfacing as a hard write error.
     */
    private function isUniqueViolation(QueryException $exception): bool
    {
        return $exception instanceof UniqueConstraintViolationException
            || (string) $exception->getCode() === '23505';
    }

    /**
     * The persisted text, with any credential in the failed URL taken out of it first.
     *
     * The redaction is this package's, not guzzle's, because guzzle's differs between the
     * two psr7 majors the composer constraint allows — see {@see ErrorMessageRedactor}.
     */
    private function errorFrom(?Throwable $exception): string
    {
        $message = $exception?->getMessage();

        return $message === null || $message === ''
            ? self::DEFAULT_ERROR
            : ErrorMessageRedactor::redact($message);
    }
}
