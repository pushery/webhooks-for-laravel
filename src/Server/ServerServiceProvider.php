<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Server;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Override;
use Pushery\Webhooks\Console\RelayOutboxCommand;
use Pushery\Webhooks\Server\Delivery\DeliveryContext;
use Pushery\Webhooks\Server\Delivery\DeliveryGate;
use Pushery\Webhooks\Server\Delivery\HoldsDeliveries;
use Pushery\Webhooks\Server\Delivery\OpenDeliveryContext;
use Pushery\Webhooks\Server\Delivery\OpenDeliveryGate;
use Pushery\Webhooks\Server\Delivery\ResponseClassifier;
use Pushery\Webhooks\Server\Events\WebhookAttemptsExhausted;
use Pushery\Webhooks\Server\Events\WebhookAttemptSucceeded;
use Pushery\Webhooks\Server\Listeners\PersistServerDelivery;
use Pushery\Webhooks\Server\Models\WebhookOutboxEntry;
use Pushery\Webhooks\Server\Models\WebhookServerDelivery;
use Pushery\Webhooks\Server\Signing\EncryptedSecretResolver;
use Pushery\Webhooks\Server\Signing\SecretResolver;
use Pushery\Webhooks\Server\Telemetry\NullSpanEmitter;
use Pushery\Webhooks\Server\Telemetry\RecordDeliverySpan;
use Pushery\Webhooks\Server\Telemetry\SpanEmitter;
use Pushery\Webhooks\Support\MergesPackageConfig;
use Pushery\Webhooks\Support\Settings;

/**
 * Registers the Server delivery layer: the resolver that unseals a delivery's secrets at
 * send time and the response classifier configured from `webhooks.server`. The {@see Delivery\DeliveryPipeline}
 * and {@see Jobs\CallWebhookJob} auto-resolve from these plus the Core bindings, so
 * a queued delivery runs with the configured retry/no-retry-4xx policy.
 */
final class ServerServiceProvider extends ServiceProvider
{
    use MergesPackageConfig;

    /**
     * Whether the Server layer's migrations are registered automatically when persistence,
     * ordered delivery or the outbox is enabled. Disable with self::ignoreMigrations() to keep
     * the tables in migrations of the host app instead.
     */
    public static bool $runsMigrations = true;

    public static function ignoreMigrations(): void
    {
        self::$runsMigrations = false;
    }

    #[Override]
    public function register(): void
    {
        // This layer did not merge, while the trait's docblock named it among the ones that do.
        // Nothing broke, because every webhooks.server.* read carries an inline default that
        // matches the shipped file — and a discovered install registers Core alongside this one
        // anyway, so the merge arrived from there. What it cost was the claim: a host that mounts
        // the Server layer alone, under dont-discover, had no shipped configuration at all, and
        // the first server key read without an inline default would have come back null with
        // nothing turning red.
        $this->mergePackageConfig();

        $this->app->singleton(SecretResolver::class, EncryptedSecretResolver::class);

        // The engine's own gate lets every queued delivery through: a consumer driving
        // PendingWebhook directly owns the decision to enqueue, and the Server layer keeps
        // no registry of endpoints to re-check it against. The Platform layer rebinds
        // this to the gate that re-reads the subscription (SubscriptionDeliveryGate).
        $this->app->singleton(DeliveryGate::class, OpenDeliveryGate::class);

        // The hold is a binding of its own, which the job asks apart from the gate, so an application that wraps the
        // gate keeps it. The open gate holds nothing; the Platform layer rebinds it as it rebinds the gate.
        $this->app->singleton(HoldsDeliveries::class, OpenDeliveryGate::class);

        // The context the outbox relay reads and writes the rows of a delivery in. The open one is the connection as it
        // is; the Platform layer rebinds it to the one that finds the tenant whose context shows the endpoint.
        $this->app->singleton(DeliveryContext::class, OpenDeliveryContext::class);

        $this->app->singleton(ResponseClassifier::class, fn (): ResponseClassifier => new ResponseClassifier(
            retryOn4xx: ! Config::boolean('webhooks.server.no_retry_on_4xx', true),
            retryable4xx: new Settings()->retryable4xx(),
        ));

        // The tracing seam defaults to a no-op emitter, so nothing is emitted and no
        // OpenTelemetry SDK is pulled in. A host binds its own SpanEmitter to forward
        // spans to its tracer.
        $this->app->singleton(SpanEmitter::class, NullSpanEmitter::class);
    }

    /**
     * The Server delivery engine boots when its own switch is on or when the Platform
     * layer is on: Platform fan-out dispatches every delivery through this engine, so
     * enabling the Platform layer forces the Server on even when webhooks.server.enabled
     * is false. When both switches are off the whole layer no-ops — no delivery
     * listeners, standalone persistence, migrations, schedule or telemetry wiring —
     * exactly as the Client layer no-ops while disabled. Exposed so the conditional
     * itself is directly testable.
     */
    public function shouldBoot(): bool
    {
        if (Config::boolean('webhooks.server.enabled', true)) {
            return true;
        }

        return Config::boolean('webhooks.platform.enabled', true);
    }

    public function boot(): void
    {
        if (! $this->shouldBoot()) {
            return;
        }

        // The OpenTelemetry seam is off by default. Only when it is enabled is the
        // span-recording listener wired onto the terminal delivery events; while off,
        // no listener is registered and the bound emitter is never called.
        if (Config::boolean('webhooks.otel.enabled', false)) {
            Event::listen(WebhookAttemptSucceeded::class, [RecordDeliverySpan::class, 'onSucceeded']);
            Event::listen(WebhookAttemptsExhausted::class, [RecordDeliverySpan::class, 'onFinalFailure']);
        }

        // The layer's tables come from one migration directory: the standalone delivery log and
        // the streams of ordered delivery. It is registered when either of the two is on, so an
        // app that uses neither gains no table.
        if (self::$runsMigrations && ($this->persistsDeliveries() || $this->ordersDeliveries())) {
            $this->loadMigrationsFrom(__DIR__.'/../../database/migrations/server');
        }

        // Standalone delivery persistence is off by default: the Platform layer owns
        // the delivery log when it runs, so this only comes on for a send-without-
        // Platform consumer. When on, the subscriber upserts every delivery event
        // into webhook_server_deliveries and pruning is scheduled. While off, none of
        // it loads and today's behavior is unchanged.
        if ($this->persistsDeliveries()) {
            Event::subscribe(PersistServerDelivery::class);

            // schedule-gate-ok: a host that runs this layer's migrations itself still needs the record pruned.
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                if (! Config::boolean('webhooks.schedule.enabled', true)) {
                    return;
                }

                // Both guards, for the reasons the rest of the package's schedule carries them.
                // onOneServer(): the scheduler fires on every application server, so without it
                // N nodes delete from the same table at once -- not redundancy, just N times the
                // delete load on a table deliveries are still being written to.
                //
                // withoutOverlapping(360): a second start within six hours, a manual prune beside
                // the scheduled one, is skipped while the first still runs. The lock lives six
                // hours, so it never reaches the next day's run, and one left behind by a hard
                // kill has expired before that run starts: it costs no scheduled prune at all.
                // withoutOverlapping is a skip(), and a skipped start is not a failure.
                $schedule->command('model:prune', ['--model' => [WebhookServerDelivery::class]])
                    ->daily()
                    ->withoutOverlapping(360)
                    ->onOneServer();
            });
        }

        // The sweep's command is there whether or not the outbox is on, so a host that runs it by
        // hand, or from its own tenant loop, is told the outbox is off instead of meeting a command
        // that does not exist.
        if ($this->app->runningInConsole()) {
            $this->commands([RelayOutboxCommand::class]);
        }

        if ($this->keepsAnOutbox()) {
            $this->bootOutbox();
        }
    }

    /**
     * Whether the transactional outbox may run: its entries and the counters of its streams live in
     * two tables of this layer, migrated only while this is on. Exposed so the conditional itself is
     * directly testable.
     */
    public function keepsAnOutbox(): bool
    {
        return Config::boolean('webhooks.server.outbox.enabled', false);
    }

    /**
     * The outbox's two tables and the schedule of its sweep and its pruning. The tables come from a
     * directory of their own, so an app that uses the delivery log or ordered delivery and no outbox
     * gains neither.
     */
    private function bootOutbox(): void
    {
        if (self::$runsMigrations) {
            $this->loadMigrationsFrom(__DIR__.'/../../database/migrations/outbox');
        }

        // schedule-gate-ok: a host that runs this layer's migrations itself still needs its outbox swept and pruned.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            if (! Config::boolean('webhooks.schedule.enabled', true)) {
                return;
            }

            // Every minute, so an entry whose own job never ran waits a minute at most. A turn stops
            // starting attempts after fifty seconds, and the attempt it started last runs its HTTP
            // budget at most, so a five-minute lock is past any real turn, and one left behind by a
            // hard kill costs a few skipped sweeps rather than a stalled outbox.
            $schedule->command('webhooks:outbox')
                ->everyMinute()
                ->withoutOverlapping(5)
                ->onOneServer();

            // Daily, guarded for the same reasons as the delivery log's prune above.
            $schedule->command('model:prune', ['--model' => [WebhookOutboxEntry::class]])
                ->daily()
                ->withoutOverlapping(360)
                ->onOneServer();
        });
    }

    /**
     * The single gate the standalone persistence layer hangs off, exposed so the
     * conditional itself is directly testable.
     */
    public function persistsDeliveries(): bool
    {
        return Config::boolean('webhooks.server.persistence.enabled', false);
    }

    /**
     * Whether ordered delivery may run: its streams live in a table of this layer, which is
     * migrated only while this is on. Exposed so the conditional itself is directly testable.
     */
    public function ordersDeliveries(): bool
    {
        return Config::boolean('webhooks.server.ordering.enabled', false);
    }
}
