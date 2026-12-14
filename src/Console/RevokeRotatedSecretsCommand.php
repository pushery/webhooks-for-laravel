<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Console;

use Illuminate\Console\Command;
use Pushery\Webhooks\Models\WebhookSubscription;
use Pushery\Webhooks\Platform\Tenancy\OutboundTenants;
use Pushery\Webhooks\Support\Settings;
use Pushery\Webhooks\WebhookManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Clears every rotated-away signing secret whose rotation window has closed.
 *
 * A delivery revokes its own endpoint's expired secret on the way out, so a busy
 * endpoint needs nothing from this command. A dormant one does: without the sweep, an
 * endpoint that stops receiving traffic the day it rotates would keep its old secret —
 * and that secret's signatures — valid indefinitely, which is precisely the state a
 * rotation exists to end. Scheduled hourly while the Platform layer is on.
 *
 * Under a tenant scope (`webhooks.platform.tenant_scope`) the sweep runs once on the connection as it is
 * and once in the context of each tenant, so a row level security policy hides no endpoint from it.
 *
 * @internal
 */
#[AsCommand(name: 'webhooks:revoke-rotated-secrets')]
final class RevokeRotatedSecretsCommand extends Command
{
    protected $signature = 'webhooks:revoke-rotated-secrets';

    protected $description = 'Clear every endpoint secret whose rotation window has closed, so it can no longer sign or verify.';

    public function handle(WebhookManager $manager): int
    {
        $settings = new Settings;
        /** @var list<string> $unreached */
        $unreached = [];

        $passes = OutboundTenants::each(
            fn (): array => $this->sweep($manager, $settings),
            // A tenant whose context cannot be entered, or whose pass breaks off, costs that tenant's endpoints this
            // run and no other tenant's. An exception the host names under `core.passes_through` ends the sweep.
            static function (string $tenant, Throwable $failure) use ($settings, &$unreached): void {
                if ($settings->passesThrough($failure)) {
                    throw $failure;
                }

                $unreached[] = $tenant;

                report($failure);
            },
        );

        $revoked = 0;
        /** @var list<string> $failed */
        $failed = [];

        foreach ($passes as $pass) {
            $revoked += $pass['revoked'];
            $failed = [...$failed, ...$pass['failed']];
        }

        $this->info(sprintf('Revoked %d rotated-away endpoint secret(s) whose window had closed.', $revoked));

        if ($failed !== []) {
            $this->error(OutputFormatter::escape(sprintf(
                '%d endpoint(s) could not be processed and still hold a rotated-away secret: %s. '
                .'Their previous_secret cannot be read -- check APP_KEY and APP_PREVIOUS_KEYS, or '
                .'clear the column for those rows.',
                count($failed),
                implode(', ', $failed),
            )));
        }

        if ($unreached !== []) {
            $this->error(OutputFormatter::escape(sprintf(
                'The endpoints of %d tenant(s) could not be swept and may still hold a rotated-away secret: %s.',
                count($unreached),
                implode(', ', $unreached),
            )));
        }

        // A non-zero exit is what makes either reachable at all: withoutOverlapping is a skip
        // and scheduler output is discarded by default, so a host's onFailure() hook is the
        // only channel that carries it.
        return $failed === [] && $unreached === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Clear the expired rotated-away secret of every endpoint the connection shows.
     *
     * @return array{revoked: int, failed: list<string>} how many secrets were cleared, and the ids of the endpoints
     *                                                   whose row could not be processed
     */
    private function sweep(WebhookManager $manager, Settings $settings): array
    {
        $revoked = 0;
        /** @var list<string> $failed */
        $failed = [];

        WebhookSubscription::model()::query()
            ->whereNotNull('previous_secret')
            // Per row, because one unreadable row used to end the whole sweep -- and end it
            // again every hour. `previous_secret` is an `encrypted` cast, so it is decrypted on
            // read, and revokeExpiredSecret() reads it on its first line. A row whose ciphertext
            // cannot be read (a partial import, a truncated value) throws there. eachById()
            // orders by id, so the next hourly run stops at the same row: the sweep is not slow,
            // it is stopped, permanently.
            //
            // What that leaves behind is the exact state rotation exists to end -- a rotated-away
            // signing secret still valid, on every endpoint ordered after the broken row. And it
            // is quiet: scheduler output goes nowhere by default, and a stalled sweep looks like
            // a sweep with nothing to do.
            ->eachById(function (WebhookSubscription $subscription) use ($manager, $settings, &$revoked, &$failed): void {
                try {
                    if ($manager->revokeExpiredSecret($subscription)) {
                        $revoked++;
                    }
                } catch (Throwable $failure) {
                    // An exception the host names under `core.passes_through` ends the sweep
                    // rather than this endpoint, so it leaves unchanged and counts nothing.
                    if ($settings->passesThrough($failure)) {
                        throw $failure;
                    }

                    // The id, not the value: whatever could not be decrypted is a secret, and a
                    // log line is the wrong place for one even when it is unreadable.
                    $key = $subscription->getKey();

                    // The cast is for the declared list type, not for the output: the only reader
                    // is the implode() in handle(), which renders an int identically. Dropping it
                    // changes no message.
                    $failed[] = is_scalar($key) ? (string) $key : 'unknown';

                    report($failure);
                }
            });

        return ['revoked' => $revoked, 'failed' => $failed];
    }
}
