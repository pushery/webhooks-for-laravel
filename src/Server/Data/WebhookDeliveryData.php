<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Data;

use Closure;
use Illuminate\Support\Facades\Date;
use Pushery\Webhooks\Core\Signing\SecretSet;
use Pushery\Webhooks\Core\Signing\SignatureScheme;
use Pushery\Webhooks\Server\Backoff\BackoffStrategy;
use Pushery\Webhooks\Server\Delivery\ResolvesBearerTokens;
use Pushery\Webhooks\Server\Jobs\CallWebhookJob;
use Pushery\Webhooks\Server\Signing\EncryptedSecretResolver;
use Pushery\Webhooks\Server\Signing\ResolvesDeliverySecrets;
use RuntimeException;

/**
 * The immutable, queue-serializable context for one webhook delivery. Carries
 * everything the {@see CallWebhookJob} needs — but not the
 * raw signing secret: that travels as {@see self::$encryptedSecret}, sealed via the
 * app encrypter and unsealed at handle time, so a signing secret is never at rest in
 * cleartext in the queue store.
 *
 * The {@see self::$messageId} is stable across attempts (the Standard Webhooks
 * `webhook-id`), so a retry re-signs with the same id and the receiver dedupes.
 *
 * {@see self::$attemptOffset} and {@see self::$retryAfterDeferrals} carry the parts of
 * a delivery's history that a queue release cannot: releasing a job re-pushes its
 * original payload, so state mutated on the job object is lost. A delivery that honors
 * an endpoint's long Retry-After is therefore re-dispatched as a fresh job carrying
 * these two counters — how many requests it has already made, and how many of those
 * ended in a rate-limit wait that must not be charged to its retry budget.
 *
 * {@see self::$orderingKey} puts the delivery into a stream with every other delivery to
 * the same URL under the same key, {@see self::$retryForSeconds} replaces the number of
 * tries with a time to keep trying, and {@see self::$retryUntil} is the moment that time
 * ends. {@see self::$retryableProblemTypes} names the problem types a 4xx answer is retried
 * for, {@see self::$finalProblemTypes} the ones a 4xx is final for, and {@see self::$secretsResolver}
 * the class each attempt asks for its secrets in place of the sealed ones. {@see self::$encryptedBearerToken} is the bearer token every attempt sends,
 * sealed like the secret, and {@see self::$bearerTokenResolver} the class each attempt asks for one
 * instead. A job queued by an earlier version carries none of these eight, nor
 * {@see self::$streamWaits}: a readonly property the serialized job never had stays
 * uninitialized when it is unserialized, so they are read through the methods below, which
 * answer the defaults for such a job instead of throwing in the worker.
 */
final readonly class WebhookDeliveryData
{
    /**
     * @param  class-string<SignatureScheme>  $schemeClass
     * @param  array<string, scalar|null>  $meta
     * @param  list<string>  $tags
     * @param  array<string, string>  $headers
     * @param  ?string  $orderingKey  the key of the stream the delivery goes out in, or null for none
     * @param  ?int  $retryForSeconds  how long the delivery keeps trying, or null to count tries instead
     * @param  ?int  $retryUntil  the Unix time that keeping-trying ends at, or null
     * @param  ?int  $streamWaits  how often the delivery has waited for an earlier one of its stream, null for never
     * @param  ?list<string>  $retryableProblemTypes  the problem types a 4xx answer is retried for, null for none
     * @param  ?class-string<ResolvesDeliverySecrets>  $secretsResolver  the class each attempt asks for its secrets, or
     *                                                                   null to sign with the sealed ones
     * @param  ?string  $encryptedBearerToken  the bearer token every attempt sends, sealed, or null for none
     * @param  ?class-string<ResolvesBearerTokens>  $bearerTokenResolver  the class each attempt asks for its bearer
     *                                                                    token, or null to send the sealed one
     * @param  ?list<string>  $finalProblemTypes  the problem types a 4xx answer is final for, null where every 4xx is
     */
    public function __construct(
        public string $messageId,
        public string $url,
        public string $rawBody,
        public string $schemeClass,
        public BackoffStrategy $backoff,
        public DeliveryOptions $options,
        public int $maxTries = 3,
        public ?string $eventType = null,
        public ?string $encryptedSecret = null,
        public bool $doNotSign = false,
        public array $meta = [],
        public array $tags = [],
        public array $headers = [],
        public int $attemptOffset = 0,
        public int $retryAfterDeferrals = 0,
        public ?string $orderingKey = null,
        public ?int $retryForSeconds = null,
        public ?int $retryUntil = null,
        public ?int $streamWaits = null,
        public ?array $retryableProblemTypes = null,
        public ?string $secretsResolver = null,
        public ?string $encryptedBearerToken = null,
        public ?string $bearerTokenResolver = null,
        public ?array $finalProblemTypes = null,
    ) {}

    /**
     * The key of the stream this delivery goes out in, or null when it goes out on its own.
     */
    public function orderingKey(): ?string
    {
        return $this->orderingKey ?? null;
    }

    /**
     * The stream this delivery belongs to: its URL and its ordering key, hashed into one value
     * of fixed width, or null when it has no ordering key. Two deliveries share a stream only
     * when both the URL and the key are the same.
     */
    public function stream(): ?string
    {
        $key = $this->orderingKey();

        return $key === null ? null : hash('sha256', $this->url."\n".$key);
    }

    /**
     * How long this delivery keeps trying once it is due, in seconds, or null when its number
     * of tries decides instead.
     */
    public function retryForSeconds(): ?int
    {
        return $this->retryForSeconds ?? null;
    }

    /**
     * The Unix time this delivery stops trying at, or null when its number of tries decides.
     */
    public function retryUntil(): ?int
    {
        return $this->retryUntil ?? null;
    }

    /**
     * How often this delivery has waited for an earlier delivery of its stream.
     */
    public function streamWaits(): int
    {
        return $this->streamWaits ?? 0;
    }

    /**
     * The problem types a 4xx answer of this delivery is retried for, beside the statuses the
     * configuration retries: the `type` of an `application/problem+json` body.
     *
     * @return list<string>
     */
    public function retryableProblemTypes(): array
    {
        return $this->retryableProblemTypes ?? [];
    }

    /**
     * The problem types a 4xx answer of this delivery is final for, each as written or, ending in `*`, a prefix. Empty
     * where the delivery names none, and then every 4xx the configuration does not retry is final.
     *
     * @return list<string>
     */
    public function finalProblemTypes(): array
    {
        return $this->finalProblemTypes ?? [];
    }

    /**
     * The class each attempt of this delivery asks for the secrets it signs with, or null where it signs with the
     * secrets it was queued with.
     *
     * @return ?class-string<ResolvesDeliverySecrets>
     */
    public function secretsResolver(): ?string
    {
        return $this->secretsResolver ?? null;
    }

    /**
     * The bearer token this delivery was queued with, sealed with the application key, or null where it sends none
     * or asks {@see self::bearerTokenResolver()} for one at each attempt.
     */
    public function encryptedBearerToken(): ?string
    {
        return $this->encryptedBearerToken ?? null;
    }

    /**
     * The class each attempt of this delivery asks for the bearer token it sends, or null where it sends the one it
     * was queued with, or none.
     *
     * @return ?class-string<ResolvesBearerTokens>
     */
    public function bearerTokenResolver(): ?string
    {
        return $this->bearerTokenResolver ?? null;
    }

    /**
     * The secrets this delivery carries, unsealed: the current one and, during a rotation window, the previous one
     * beside it. Null for an unsigned delivery and for one whose {@see self::secretsResolver()} names a class, which
     * carries no secret and signs each attempt with what that class returns.
     *
     * A consumer reads them here to check what a delivery signs with, without knowing how they are sealed.
     *
     * @throws RuntimeException when the sealed value is not a set of secrets
     */
    public function sealedSecrets(): ?SecretSet
    {
        return new EncryptedSecretResolver()->resolveFor($this);
    }

    /**
     * The same delivery, continued in a fresh job after a Retry-After wait longer than
     * the queue can hold: the requests made so far are remembered, and this wait is
     * recorded as a deferral so it is not charged against the retry budget.
     */
    public function deferred(int $attemptsMade): self
    {
        return $this->continued(
            $attemptsMade,
            $this->retryAfterDeferrals + 1,
            $this->streamWaits(),
            $this->retryUntil(),
            $this->encryptedSecret,
            $this->encryptedBearerToken(),
            $this->options,
        );
    }

    /**
     * The same delivery, back in the queue after waiting $delay seconds for an earlier delivery
     * of its stream. It has made no request yet, so its time to keep trying starts once the wait
     * is over rather than when it was dispatched.
     */
    public function waited(int $delay): self
    {
        $seconds = $this->retryForSeconds();

        return $this->continued(
            $this->attemptOffset,
            $this->retryAfterDeferrals,
            $this->streamWaits() + 1,
            $seconds === null ? null : Date::now()->getTimestamp() + $delay + $seconds,
            $this->encryptedSecret,
            $this->encryptedBearerToken(),
            $this->options,
        );
    }

    /**
     * The same delivery, back in the queue after its endpoint was held for $delay seconds: the requests made so far are
     * remembered, and its time to keep trying is moved by the wait, so the hold is charged to neither its tries nor its
     * time.
     */
    public function heldBack(int $attemptsMade, int $delay): self
    {
        $until = $this->retryUntil();

        return $this->continued(
            $attemptsMade,
            $this->retryAfterDeferrals,
            $this->streamWaits(),
            $until === null ? null : $until + $delay,
            $this->encryptedSecret,
            $this->encryptedBearerToken(),
            $this->options,
        );
    }

    /**
     * The same delivery, sent again from the start: no request made, no deferral and no wait
     * counted, and the whole time to keep trying ahead of it again.
     */
    public function restarted(): self
    {
        $seconds = $this->retryForSeconds();

        return $this->continued(
            0,
            0,
            0,
            $seconds === null ? null : Date::now()->getTimestamp() + $seconds,
            $this->encryptedSecret,
            $this->encryptedBearerToken(),
            $this->options,
        );
    }

    /**
     * The same delivery with each value it carries sealed with the application key replaced by
     * what $reseal returns for it: the signing secrets, the bearer token, and the proxy and the client
     * certificate's passphrase of its options. Everything else stays as it is, the progress of its attempts
     * included.
     *
     * A value sealed under a key that has left `app.previous_keys` can no longer be opened, so a
     * delivery kept at rest across a key rotation is sealed again under the current key before
     * the old one goes.
     *
     * @param  Closure(string): string  $reseal
     */
    public function resealed(Closure $reseal): self
    {
        $token = $this->encryptedBearerToken();

        return $this->continued(
            $this->attemptOffset,
            $this->retryAfterDeferrals,
            $this->streamWaits(),
            $this->retryUntil(),
            $this->encryptedSecret === null ? null : $reseal($this->encryptedSecret),
            $token === null ? null : $reseal($token),
            $this->options->resealed($reseal),
        );
    }

    private function continued(
        int $attemptOffset,
        int $retryAfterDeferrals,
        int $streamWaits,
        ?int $retryUntil,
        ?string $encryptedSecret,
        ?string $encryptedBearerToken,
        DeliveryOptions $options,
    ): self {
        return new self(
            messageId: $this->messageId,
            url: $this->url,
            rawBody: $this->rawBody,
            schemeClass: $this->schemeClass,
            backoff: $this->backoff,
            options: $options,
            maxTries: $this->maxTries,
            eventType: $this->eventType,
            encryptedSecret: $encryptedSecret,
            doNotSign: $this->doNotSign,
            meta: $this->meta,
            tags: $this->tags,
            headers: $this->headers,
            attemptOffset: $attemptOffset,
            retryAfterDeferrals: $retryAfterDeferrals,
            orderingKey: $this->orderingKey(),
            retryForSeconds: $this->retryForSeconds(),
            retryUntil: $retryUntil,
            streamWaits: $streamWaits,
            retryableProblemTypes: $this->retryableProblemTypes(),
            secretsResolver: $this->secretsResolver(),
            encryptedBearerToken: $encryptedBearerToken,
            bearerTokenResolver: $this->bearerTokenResolver(),
            finalProblemTypes: $this->finalProblemTypes(),
        );
    }
}
