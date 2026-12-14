<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server\Delivery;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Crypt;
use Pushery\Webhooks\Core\Http\Exceptions\HostUnresolvable;
use Pushery\Webhooks\Core\Http\Exceptions\NonRetryable;
use Pushery\Webhooks\Core\Http\HttpTransport;
use Pushery\Webhooks\Core\Signing\SecretSet;
use Pushery\Webhooks\Core\Signing\SignatureScheme;
use Pushery\Webhooks\Core\Signing\WebhookMessage;
use Pushery\Webhooks\Core\Ssrf\SsrfGuard;
use Pushery\Webhooks\Server\Data\WebhookDeliveryData;
use Pushery\Webhooks\Server\Exceptions\UnknownBearerTokenResolver;
use Pushery\Webhooks\Server\Exceptions\UnknownSecretsResolver;
use Pushery\Webhooks\Server\Exceptions\UnknownSignatureScheme;
use Pushery\Webhooks\Server\Signing\ResolvesDeliverySecrets;
use Pushery\Webhooks\Server\Signing\SecretResolver;
use Pushery\Webhooks\Support\Settings;
use Throwable;

/**
 * Runs a single delivery attempt end-to-end and returns a typed {@see AttemptOutcome}
 * — no queue awareness, no events, so the whole decision surface is unit-testable.
 *
 * Each attempt RE-resolves and RE-pins the destination (anti-rebind) and RE-signs
 * at send time (queue dwell never expires a legitimate signature), using the stable
 * message id so retries carry the same `webhook-id`. A blocked destination is a
 * non-retryable final failure; every transport failure — connection, timeout, TLS,
 * DNS, reset, partial transfer — is retryable, and none of them may escape as an
 * exception: an escaping transport error would bypass the lifecycle events that own
 * the delivery's fate and strand its log row.
 *
 * @internal
 */
final readonly class DeliveryPipeline
{
    public function __construct(
        private SsrfGuard $guard,
        private SecretResolver $secrets,
        private HttpTransport $transport,
        private ResponseClassifier $classifier,
        private Container $container,
    ) {}

    public function attempt(WebhookDeliveryData $data): AttemptOutcome
    {
        try {
            $endpoint = $this->guard->resolveAndPin($data->url);
            $headers = $this->headersFor($data);
        } catch (HostUnresolvable $exception) {
            // Caught by its own type rather than by a wide net. A bare `catch (Throwable)`
            // here would also swallow the signing faults raised a line below — an unknown
            // scheme, a missing key — and turn a configuration error into a delivery that
            // retries for hours instead of saying what is wrong.
            return AttemptOutcome::retryable(null, $exception);
        } catch (NonRetryable $exception) {
            return AttemptOutcome::finalFailure(null, $exception);
        }

        try {
            $response = $this->transport->send(
                $endpoint,
                $data->rawBody,
                $headers,
                $data->options->toTransportOptions(),
            );
        } catch (NonRetryable $exception) {
            // The one transport failure a retry cannot bridge: the endpoint answered, and
            // what it answered contradicts itself about where the body ends. The next attempt
            // reaches the same endpoint and gets the same bytes, so retrying would spend the
            // remaining tries on identical refusals before failing the same way. Failing final
            // says it once.
            return AttemptOutcome::finalFailure(null, $exception);
        } catch (Throwable $exception) {
            // An exception the host names under `core.passes_through` is no failure of this
            // attempt, the end of the host's time budget for example. It leaves unchanged, and no
            // attempt, error or endpoint counter records it.
            if ((new Settings)->passesThrough($exception)) {
                throw $exception;
            }

            // Every other way the transport can fail is a retryable delivery failure — and
            // the net has to be this wide, because the type a failure arrives as depends on the
            // Laravel version beside this package. Up to 13.25 only Guzzle's ConnectException,
            // curl's five connect-phase errnos, becomes a ConnectionException; an expired,
            // self-signed or hostname-mismatched certificate (the everyday
            // CURLE_PEER_FAILED_VERIFICATION), a connection reset mid-response, or a partial
            // transfer surface as some other Guzzle RequestException. From 13.26 every transfer
            // failure without a response becomes a ConnectionException. Catching one type let
            // the others escape the state machine entirely: no lifecycle event, a delivery row stuck
            // pending for ever, a circuit breaker that never counts the failure, and a
            // queue that re-releases with no backoff at all. A returned outcome flows
            // through the events, the log, the backoff and the breaker like any other.
            //
            // On guzzle 8 the reset and the partial transfer arrive as the subclass the arm above
            // matches on, which is how they once stopped reaching this line.
            // `isResponseTransferError()` covers guzzle's whole connection- and network-error
            // tables plus errnos 18 and 61 once response headers have arrived, so both events are
            // `ResponseTransferException` — the class the framing contradiction also uses. The
            // normalizer answered every one of them NonRetryable, so a receiver that reset one
            // connection lost that webhook after a single attempt. It now claims that
            // classification only where the permanent event is positively identified, which is what
            // puts these two back on this line.
            return AttemptOutcome::retryable(null, $exception);
        }

        return match ($this->classifier->classify($response, $data->retryableProblemTypes(), $data->finalProblemTypes())) {
            Disposition::Succeeded => AttemptOutcome::succeeded($response),
            Disposition::Retryable => AttemptOutcome::retryable($response, null),
            Disposition::FinalFailure => AttemptOutcome::finalFailure($response, null),
        };
    }

    /**
     * The headers of this attempt: the delivery's own, its signature, and `Authorization` where it sends a bearer
     * token.
     *
     * @return array<string, string>
     */
    private function headersFor(WebhookDeliveryData $data): array
    {
        $token = $this->bearerTokenFor($data);
        $headers = $this->signedHeadersFor($data);

        return $token === null ? $headers : [...$headers, 'Authorization' => BearerToken::header($token)];
    }

    /**
     * @return array<string, string>
     */
    private function signedHeadersFor(WebhookDeliveryData $data): array
    {
        if ($data->doNotSign) {
            return $data->headers;
        }

        $secrets = $this->secretsFor($data);

        if (! $secrets instanceof SecretSet) {
            return $data->headers;
        }

        $scheme = $this->container->make($data->schemeClass);

        if (! $scheme instanceof SignatureScheme) {
            throw UnknownSignatureScheme::for($data->schemeClass);
        }

        $signature = $scheme->sign(WebhookMessage::for($data->rawBody, $data->messageId), $secrets);

        return array_merge($data->headers, $signature->toArray());
    }

    /**
     * The bearer token this attempt sends: the one the delivery's resolver names now, where it was dispatched with
     * one, otherwise the one it was queued with, unsealed, or null where it sends none.
     */
    private function bearerTokenFor(WebhookDeliveryData $data): ?string
    {
        $class = $data->bearerTokenResolver();

        if ($class !== null) {
            $resolver = $this->container->make($class);

            if (! $resolver instanceof ResolvesBearerTokens) {
                throw UnknownBearerTokenResolver::for($class);
            }

            return $resolver->tokenFor($data);
        }

        $sealed = $data->encryptedBearerToken();

        return $sealed === null ? null : Crypt::decryptString($sealed);
    }

    /**
     * The secrets this attempt signs with: those the delivery's resolver names now, where it was dispatched with one,
     * otherwise the ones it was queued with.
     */
    private function secretsFor(WebhookDeliveryData $data): ?SecretSet
    {
        $class = $data->secretsResolver();

        if ($class === null) {
            return $this->secrets->resolveFor($data);
        }

        $resolver = $this->container->make($class);

        if (! $resolver instanceof ResolvesDeliverySecrets) {
            throw UnknownSecretsResolver::for($class);
        }

        return $resolver->secretsFor($data);
    }
}
