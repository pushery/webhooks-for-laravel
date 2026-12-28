<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Console;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter as FrameworkEncrypter;
use Illuminate\Support\Facades\Config;
use Pushery\Webhooks\Models\WebhookSubscription;
use Pushery\Webhooks\Platform\Tenancy\OutboundTenants;
use Pushery\Webhooks\Server\Data\WebhookDeliveryData;
use Pushery\Webhooks\Server\Models\WebhookOutboxEntry;
use Pushery\Webhooks\Support\ReadsSwitches;
use Pushery\Webhooks\Support\Settings;
use Pushery\Webhooks\Support\WebhookConnection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Encrypts every value this package keeps at rest under the application key again, under the
 * current key: the signing secrets of the endpoints and the deliveries waiting in the outbox.
 *
 * Laravel decrypts a value encrypted under a key listed in `app.previous_keys`, but it encrypts
 * under the current key only what it writes, and an endpoint's secret is written when it is
 * rotated and at no other time. Until every value has been written again, the previous key cannot
 * leave the list: without it, an endpoint that was not rotated in between can no longer sign, and
 * an outbox entry can no longer be sent.
 *
 * Each row is read again under a lock, in a transaction of its own on the package's connection,
 * so a secret rotated meanwhile is not overwritten with the old one. Only the encrypted columns
 * are written: the values decrypt to the same bytes as before, no model event fires and
 * `updated_at` keeps its moment. A value that decrypts with the current key alone is left as it
 * is, so a second run writes nothing and its count says whether anything is left under a previous
 * key. Only the framework's encrypter can be asked which key a value is under; with an encrypter
 * of the host's own, every value is written again on every run.
 *
 * `--dry-run` walks the same rows the same way and writes nothing: every value is decrypted, a
 * value no configured key opens fails the run as it would, and the counts are the ones the next
 * run would write. A host checks a rotation with it before the previous key leaves the list.
 *
 * Under a tenant scope (`webhooks.platform.tenant_scope`) both walks run once on the connection as
 * it is and once in the context of each tenant, so a row level security policy hides no value from
 * them. The rows a pass reached are left out of the passes after it, so a row counts once. Where a
 * tenant's context opens a transaction, the transaction of each row nests in it, and the rows of
 * the tenant stay locked until its pass ends. A tenant whose context cannot be entered, or whose
 * pass breaks off, is named as one whose values may still be under a previous key, and the run
 * ends with a non-zero exit code.
 *
 * @internal
 */
#[AsCommand(name: 'webhooks:reencrypt')]
final class ReencryptCommand extends Command
{
    use ReadsSwitches;

    protected $signature = 'webhooks:reencrypt
        {--dry-run : Read every value and count what a run would encrypt again, without writing anything}';

    protected $description = 'Encrypt the endpoint secrets and the outbox entries again under the current APP_KEY, so a previous key can be removed.';

    public function handle(Encrypter $encrypter): int
    {
        $failed = false;
        $write = $this->option('dry-run') !== true;
        $settings = new Settings;

        if (Config::boolean('webhooks.platform.enabled', true)) {
            // The `encrypted` cast encrypts with the encrypter a host set through
            // Model::encryptUsing(), and with the application's otherwise.
            $failed = $this->summarize(
                'Endpoint secrets',
                'endpoints',
                $this->reencryptSecrets(Model::$encrypter ?? $encrypter, $write, $settings),
                'without that key those secrets are lost, and the endpoints have to be registered again',
                $write,
            );
        } else {
            $this->info('The Platform layer is switched off (webhooks.platform.enabled), so there are no endpoint secrets to encrypt again.');
        }

        if (Config::boolean('webhooks.server.outbox.enabled', false)) {
            $failed = $this->summarize(
                'Outbox entries',
                'entries',
                $this->reencryptOutbox($encrypter, $write, $settings),
                'without that key those entries can never be sent',
                $write,
            ) || $failed;
        } else {
            $this->info('The transactional outbox is switched off (webhooks.server.outbox.enabled), so there are no outbox entries to encrypt again.');
        }

        $this->line('Deliveries already in the queue carry values sealed under the key they were queued with: keep the previous key in APP_PREVIOUS_KEYS until they have been sent.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{again: int, already: int, unreadable: list<string>, unreached: list<string>}
     */
    private function reencryptSecrets(Encrypter $encrypter, bool $write, Settings $settings): array
    {
        $reseal = function (WebhookSubscription $subscription) use ($encrypter): array {
            $changes = [];

            foreach (['secret', 'previous_secret'] as $column) {
                $sealed = $subscription->getRawOriginal($column);
                $again = is_string($sealed) ? $this->sealedAgain($sealed, $encrypter) : null;

                if ($again !== null) {
                    $changes[$column] = $again;
                }
            }

            return $changes;
        };

        return $this->inEveryContext($settings, WebhookSubscription::model(), $write, $reseal);
    }

    /**
     * An entry is sealed twice: the whole delivery, and inside it the signing secrets, the bearer
     * token, the proxy and the client certificate's passphrase. Each layer is asked on its own, because the relay
     * may have written the outer one again under the current key while the inner ones kept the
     * key the entry was recorded with.
     *
     * @return array{again: int, already: int, unreadable: list<string>, unreached: list<string>}
     */
    private function reencryptOutbox(Encrypter $encrypter, bool $write, Settings $settings): array
    {
        $reseal = function (WebhookOutboxEntry $entry) use ($encrypter): array {
            $sealed = $entry->getRawOriginal('delivery');
            $data = $entry->deliveryData();

            if (! is_string($sealed) || ! $data instanceof WebhookDeliveryData) {
                throw new DecryptException('The delivery of this outbox entry cannot be decrypted.');
            }

            $changed = ! $this->isUnderTheCurrentKey($sealed, $encrypter);

            $resealed = $data->resealed(function (string $value) use ($encrypter, &$changed): string {
                $again = $this->sealedAgain($value, $encrypter);

                if ($again === null) {
                    return $value;
                }

                $changed = true;

                return $again;
            });

            if ($changed) {
                return ['delivery' => $encrypter->encrypt($resealed)];
            }

            return [];
        };

        return $this->inEveryContext($settings, WebhookOutboxEntry::model(), $write, $reseal);
    }

    /**
     * Walks every row of $model's table the connection's current context shows and writes the
     * columns $reseal returns for it, each row read again under a lock in a transaction of its own.
     * A row whose key is in $seen was reached by an earlier pass and is left to it. Without $write
     * the walk is the same and the write is left out, so the count is the one a run would write.
     *
     * The global scopes of a host's subclass are left out: a row such a scope hides holds its
     * values under the previous key all the same, and they are lost with that key.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @param  array<string, int>  $seen  the rows an earlier pass reached, by key
     * @param  Closure(TModel): array<string, string>  $reseal  the encrypted columns to write, none when every value is under the current key
     * @return array{again: int, already: int, unreadable: list<string>, keys: list<string>}
     */
    private function eachRow(string $model, bool $write, array $seen, Closure $reseal): array
    {
        /** @var array{again: int, already: int, unreadable: list<string>, keys: list<string>} $tally */
        $tally = ['again' => 0, 'already' => 0, 'unreadable' => [], 'keys' => []];

        $model::query()
            ->withoutGlobalScopes()
            ->select(new $model()->getKeyName())
            ->eachById(function (Model $row) use ($model, $write, $seen, $reseal, &$tally): void {
                $key = $row->getKey();
                $id = is_scalar($key) ? (string) $key : 'unknown';

                if (isset($seen[$id])) {
                    return;
                }

                $tally['keys'][] = $id;

                try {
                    $written = WebhookConnection::db()->transaction(static function () use ($model, $key, $write, $reseal): ?bool {
                        $locked = $model::query()->withoutGlobalScopes()->whereKey($key)->lockForUpdate()->first();

                        // Deleted since the walk read its key: nothing left to encrypt.
                        if ($locked === null) {
                            return null;
                        }

                        $changes = $reseal($locked);

                        if ($changes === []) {
                            return false;
                        }

                        // Past the model on purpose: an update through it would stamp updated_at
                        // and fire the model's events for a row whose values did not change.
                        if ($write) {
                            $model::query()->withoutGlobalScopes()->whereKey($key)->toBase()->update($changes);
                        }

                        return true;
                    });
                } catch (DecryptException) {
                    // The key, never the value: what could not be decrypted is a secret.
                    $tally['unreadable'][] = $id;

                    return;
                }

                if ($written === true) {
                    $tally['again']++;
                } elseif ($written === false) {
                    $tally['already']++;
                }
            });

        return $tally;
    }

    /**
     * Walks $model's table on the connection as it is and once in the context of each tenant of
     * `webhooks.platform.tenant_scope`, and adds up what the passes came to. The rows a pass reached
     * are left out of the passes after it, so a row two contexts show counts once.
     *
     * A tenant whose context cannot be entered, or whose pass breaks off, hands back nothing and is
     * listed as unreached. The rows its pass reached stay open to the passes after it, because the
     * context may have rolled back what the pass wrote. An exception the host names under
     * `core.passes_through` ends the run.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @param  Closure(TModel): array<string, string>  $reseal  the encrypted columns to write, none when every value is under the current key
     * @return array{again: int, already: int, unreadable: list<string>, unreached: list<string>}
     */
    private function inEveryContext(Settings $settings, string $model, bool $write, Closure $reseal): array
    {
        /** @var array<string, int> $seen */
        $seen = [];
        /** @var list<string> $unreached */
        $unreached = [];

        $passes = OutboundTenants::each(
            function () use ($model, $write, $reseal, &$seen): array {
                $pass = $this->eachRow($model, $write, $seen, $reseal);
                $seen += array_flip($pass['keys']);

                return $pass;
            },
            static function (string $tenant, Throwable $failure) use ($settings, &$unreached): void {
                if ($settings->passesThrough($failure)) {
                    throw $failure;
                }

                $unreached[] = $tenant;

                report($failure);
            },
        );

        /** @var array{again: int, already: int, unreadable: list<string>, unreached: list<string>} $tally */
        $tally = ['again' => 0, 'already' => 0, 'unreadable' => [], 'unreached' => $unreached];

        foreach ($passes as $pass) {
            $tally['again'] += $pass['again'];
            $tally['already'] += $pass['already'];
            $tally['unreadable'] = [...$tally['unreadable'], ...$pass['unreadable']];
        }

        return $tally;
    }

    /**
     * $sealed encrypted again under the current key, or null when it already is.
     *
     * @throws DecryptException when no configured key decrypts it
     */
    private function sealedAgain(string $sealed, Encrypter $encrypter): ?string
    {
        if ($this->isUnderTheCurrentKey($sealed, $encrypter)) {
            return null;
        }

        // Without unserializing: the bytes inside are written back exactly as they were.
        return $encrypter->encrypt($encrypter->decrypt($sealed, false), false);
    }

    private function isUnderTheCurrentKey(string $sealed, Encrypter $encrypter): bool
    {
        if (! $encrypter instanceof FrameworkEncrypter) {
            return false;
        }

        try {
            (clone $encrypter)->previousKeys([])->decrypt($sealed, false);
        } catch (DecryptException) {
            return false;
        }

        return true;
    }

    /**
     * Writes what one kind of row came to, or would come to on a dry run.
     *
     * @param  array{again: int, already: int, unreadable: list<string>, unreached: list<string>}  $tally
     * @return bool whether a row could not be decrypted, or the rows of a tenant could not be reached
     */
    private function summarize(string $kind, string $rows, array $tally, string $consequence, bool $written): bool
    {
        $this->info(OutputFormatter::escape(sprintf(
            '%s: %d %s again under the current key, %d already under it.',
            $kind,
            $tally['again'],
            $written ? 'encrypted' : 'would be encrypted',
            $tally['already'],
        )));

        if ($tally['unreadable'] !== []) {
            $this->error(OutputFormatter::escape(sprintf(
                '%s: %d cannot be decrypted with APP_KEY or any key in APP_PREVIOUS_KEYS (%s %s). '
                .'Add the key they were encrypted under to APP_PREVIOUS_KEYS and run this again; %s.',
                $kind,
                count($tally['unreadable']),
                $rows,
                implode(', ', $tally['unreadable']),
                $consequence,
            )));
        }

        if ($tally['unreached'] !== []) {
            $this->error(OutputFormatter::escape(sprintf(
                '%s: %d tenant(s) could not be reached, and their %s may still hold values under a previous key: %s. '
                .'Run this again once their context can be entered, before the previous key leaves APP_PREVIOUS_KEYS.',
                $kind,
                count($tally['unreached']),
                $rows,
                implode(', ', $tally['unreached']),
            )));
        }

        return $tally['unreadable'] !== [] || $tally['unreached'] !== [];
    }
}
