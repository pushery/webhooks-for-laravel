<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Console;

use Illuminate\Console\Command;
use Pushery\Webhooks\Models\WebhookSubscription;
use Pushery\Webhooks\Platform\Health\EndpointHealth;
use Pushery\Webhooks\Platform\Tenancy\OutboundTenants;
use Pushery\Webhooks\Support\Settings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Recomputes and caches the health score of every active endpoint from its recent
 * delivery history. Run it on a schedule for a continuously fresh status board, or
 * on demand. Unlike the delivery-driven listener it needs no configuration flag —
 * invoking it always refreshes.
 *
 * Under a tenant scope (`webhooks.platform.tenant_scope`) it scores the endpoints once on the connection as
 * it is and once in the context of each tenant, where a row level security policy shows that tenant's
 * endpoints and the deliveries their score is computed from.
 *
 * @internal
 */
#[AsCommand(name: 'webhooks:refresh-endpoint-health')]
final class RefreshEndpointHealthCommand extends Command
{
    protected $signature = 'webhooks:refresh-endpoint-health';

    protected $description = 'Recompute and cache the health score of every active webhook endpoint.';

    public function handle(EndpointHealth $health): int
    {
        $settings = new Settings;
        /** @var list<string> $unreached */
        $unreached = [];

        $passes = OutboundTenants::each(
            fn (): array => $this->score($health, $settings),
            // As in RevokeRotatedSecretsCommand: a tenant whose pass fails costs its own endpoints this run, and
            // an exception the host names under `core.passes_through` ends the sweep.
            static function (string $tenant, Throwable $failure) use ($settings, &$unreached): void {
                if ($settings->passesThrough($failure)) {
                    throw $failure;
                }

                $unreached[] = $tenant;

                report($failure);
            },
        );

        $count = 0;
        /** @var list<string> $failed */
        $failed = [];

        foreach ($passes as $pass) {
            $count += $pass['refreshed'];
            $failed = [...$failed, ...$pass['failed']];
        }

        $this->info(sprintf('Refreshed the health score of %d active endpoint(s).', $count));

        if ($failed !== []) {
            $this->error(OutputFormatter::escape(sprintf(
                '%d endpoint(s) could not be scored and keep whatever their last delivery left: %s.',
                count($failed),
                implode(', ', $failed),
            )));
        }

        if ($unreached !== []) {
            $this->error(OutputFormatter::escape(sprintf(
                'The endpoints of %d tenant(s) could not be scored and keep whatever their last delivery left: %s.',
                count($unreached),
                implode(', ', $unreached),
            )));
        }

        return $failed === [] && $unreached === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Recompute and cache the health score of every active endpoint the connection shows.
     *
     * @return array{refreshed: int, failed: list<string>} how many endpoints were scored, and the ids of the ones
     *                                                     that could not be
     */
    private function score(EndpointHealth $health, Settings $settings): array
    {
        $count = 0;
        /** @var list<string> $failed */
        $failed = [];

        // Per row, for the reason spelled out in RevokeRotatedSecretsCommand: an unguarded sweep
        // over the rows ends at its first bad row, and the endpoints ordered after it keep the
        // score the last delivery left them with -- which is precisely what this command exists
        // to stop. A thousand rows at a time by key: the database driver buffers the whole result
        // of a cursor, PostgreSQL's outside memory_limit, and the endpoints grow with every host.
        foreach (WebhookSubscription::model()::query()->active()->lazyById(1000) as $subscription) {
            try {
                $health->refresh($subscription);
                $count++;
            } catch (Throwable $failure) {
                // An exception the host names under `core.passes_through` ends the sweep rather
                // than this endpoint, so it leaves unchanged and scores nothing as failed.
                if ($settings->passesThrough($failure)) {
                    throw $failure;
                }

                $key = $subscription->getKey();

                // As in RevokeRotatedSecretsCommand: the cast is for the declared list type,
                // not for the output. The only reader is the implode() in handle(), which renders
                // an int identically.
                $failed[] = is_scalar($key) ? (string) $key : 'unknown';

                report($failure);
            }
        }

        return ['refreshed' => $count, 'failed' => $failed];
    }
}
