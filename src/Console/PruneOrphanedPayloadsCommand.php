<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Pushery\Webhooks\Support\LocalizedNumber;
use Pushery\Webhooks\Support\PayloadReclaimer;
use Pushery\Webhooks\Support\ReadsSwitches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Deletes offloaded payload objects on the configured Storage disk(s) that no log row still
 * points at — the app-side alternative to a bucket lifecycle policy for reclaiming space when
 * `large_payload` offload is on.
 *
 * Retention (row pruning / partition drops) removes rows, never the disk objects, and offloaded
 * bodies are content-addressed, so an object cannot be deleted per-row without stranding another
 * row that shares it. For object storage a lifecycle policy that expires by last-modified age is
 * the cheaper, standard reclamation (no full-bucket list) — reach for this command instead when
 * you offload to a local disk, or when compliance requires app-controlled deletion. It is not
 * scheduled by default: run or schedule it yourself, off-peak (it assumes offload writes are
 * quiesced for the sweep).
 *
 * What it costs, stated rather than discovered. Two things scale with the installation and neither
 * can be chunked away, so an operator should know the size before starting, not after a run
 * dies:
 *
 *   - The database side is a full scan of both offload logs. `payload_disk` carries no index on
 *     either engine, and no bound on `created_at` means no partition pruning either. That is a
 *     deliberate trade: an index on that column would cost the delivery log's hot insert path
 *     permanently, for a sweep that is manual and rare. The rows are streamed in chunks, so the
 *     scan is slow rather than memory-hungry.
 *   - The resident set is every still-referenced object key for the disk, held at once. It has to
 *     be — an object is an orphan only when no row references it, so the answer needs the whole
 *     set. Roughly the key length times the number of offloaded rows.
 *
 * The disk listing is the third: it enumerates every object under the prefix. On object storage
 * that is a full-bucket list, which is the cost a lifecycle policy exists to avoid, and the
 * paragraph above is why this command is the second choice there.
 *
 * @internal
 */
#[AsCommand(name: 'webhooks:prune-orphaned-payloads')]
final class PruneOrphanedPayloadsCommand extends Command
{
    use ReadsSwitches;

    protected $signature = 'webhooks:prune-orphaned-payloads
        {--disk= : The Storage disk to sweep (defaults to the Server offload disk)}
        {--dry-run : Report what would be deleted without deleting anything}';

    protected $description = 'Delete offloaded payload objects no delivery-log or call-log row still references.';

    public function handle(PayloadReclaimer $reclaimer): int
    {
        $disks = $this->disks();

        if ($disks === []) {
            $this->warn('Offload is not enabled on any layer. Pass --disk to sweep a specific disk (e.g. left-over objects after disabling offload).');

            return self::SUCCESS;
        }

        // The cast changes no branch: `--dry-run` is declared with no value, so a flag option is
        // already true or null and both readings reach the same branch. It stays for the type
        // checker: `option()` is `mixed`, and without the cast the flag reaches every branch
        // below as an unnarrowed value.
        $dryRun = (bool) $this->option('dry-run');
        $totalOrphaned = 0;
        $totalDeleted = 0;
        $totalBytes = 0;

        foreach ($disks as $disk) {
            $result = $reclaimer->reclaim($disk, $dryRun);
            $totalOrphaned += $result['orphaned'];
            $totalDeleted += $result['deleted'];
            $totalBytes += $result['bytes'];

            $this->line(OutputFormatter::escape(sprintf(
                '  %s: %d scanned, %d orphaned%s%s.',
                $disk,
                $result['scanned'],
                $result['orphaned'],
                $dryRun ? '' : sprintf(', %d deleted', $result['deleted']),
                $result['foreign'] > 0 ? sprintf(', %d other file(s) under webhooks/ left alone', $result['foreign']) : '',
            )));
        }

        // Not Number::fileSize(): it reaches Illuminate\Support\Number::format(), which throws
        // without ext-intl — an extension this package does not require. The call sits after the
        // deletion loop, so on such a host a run, scheduled by the host or started by hand, would
        // delete and then die without reporting what it had deleted.
        $size = LocalizedNumber::fileSize($totalBytes);

        $this->info(OutputFormatter::escape($dryRun
            ? sprintf('Dry run: %d orphaned object(s) holding %s would be deleted.', $totalOrphaned, $size)
            : sprintf('Reclaimed %d orphaned object(s), freeing %s.', $totalDeleted, $size)));

        // An orphan the disk refused stays, and a scheduler hears of it only through the exit code.
        if (! $dryRun && $totalDeleted < $totalOrphaned) {
            $this->error(sprintf('%d orphaned object(s) stayed: the disk refused to delete them.', $totalOrphaned - $totalDeleted));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The disk(s) to sweep: an explicit --disk wins; otherwise the Server layer's offload disk
     * when Server offload is enabled. A Client source can offload to its own disk and a disk
     * can hold left-over objects after offload was turned off — pass --disk for those.
     *
     * @return array<int, string>
     */
    private function disks(): array
    {
        $override = $this->option('disk');

        if (is_string($override) && $override !== '') {
            return [$override];
        }

        $disks = [];

        if (Config::boolean('webhooks.server.large_payload.enabled', false)) {
            $disks[] = Config::string('webhooks.server.large_payload.disk', 's3');
        }

        // The client layer offloads too, and this only looked at the server. `PayloadReclaimer`
        // sweeps both tables — its own docblock says so, and this command's description says "no
        // delivery-log or call-log row still references" — but the disk list came from one layer.
        // So a host with inbound offload on and outbound off was told "Offload is not enabled on
        // any layer", the command returned success, and their orphaned call payloads accumulated on
        // the disk for ever with a scheduled job reporting nothing wrong.
        //
        // Per source rather than one switch: `client.configs` is a list and each entry carries
        // its own `large_payload` block, so two producers can offload to two different disks.
        // Reading only the first would be the same defect one level down.
        foreach (Config::array('webhooks.client.configs', []) as $entry) {
            $block = is_array($entry) ? ($entry['large_payload'] ?? null) : null;

            if (! is_array($block) || ($block['enabled'] ?? false) !== true) {
                continue;
            }

            $disk = $block['disk'] ?? 's3';

            if (is_string($disk) && $disk !== '') {
                $disks[] = $disk;
            }
        }

        // Deduplicated because both layers may point at one disk, and sweeping it twice would
        // double a scan the reclaimer already documents as unindexed.
        // array_unique keeps the keys it had, so deduplicating two entries onto one disk leaves
        // a hole -- and the only reader is a foreach, which does not care. The re-index is for
        // the declared list type; dropping it changes no sweep.
        return array_values(array_unique($disks));
    }
}
