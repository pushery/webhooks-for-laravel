<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use Pushery\Webhooks\Client\Tenancy\TenantScopes;
use Pushery\Webhooks\Platform\Tenancy\OutboundTenants;

/**
 * Deletes offloaded payload objects on a Storage disk that no log row still points at.
 *
 * Offloaded bodies are content-addressed (the object key is the body's SHA-256), so one
 * object is shared by every row that carried the same bytes — a fanned-out delivery to many
 * endpoints, a producer that re-sent an identical payload. An object is therefore an orphan
 * only when no row in any offload log still references it; deleting it while a single row
 * points at it would strand that row's body. The two tables that hold offload pointers are
 * webhook_deliveries (the delivery log) and webhook_calls (the inbound call log); the
 * standalone server-delivery log does not offload, so it is not consulted.
 *
 * Only a key in the exact shape the package writes is a candidate. The prefix is a plain
 * word a host can use on the same disk, so a file of any other shape under it is somebody
 * else's: it is counted as foreign and never deleted.
 *
 * The full set of still-referenced object keys for the disk is read once, then the disk is
 * walked and every key not in that set is deleted. It assumes offload writes are quiesced for
 * the run (schedule it off-peak): a body offloaded after the reference set was read but before
 * the delete would otherwise be stranded — the same eventual-consistency caveat a disk
 * lifecycle policy carries.
 *
 * @internal
 */
final class PayloadReclaimer
{
    /** Every offloaded object key is `webhooks/{ab}/{sha256}` (see PayloadStore::pathFor). */
    private const string PREFIX = 'webhooks';

    /** That key exactly: the directory is the first two hex digits of the hash that follows it. */
    private const string OBJECT_KEY = '#\Awebhooks/([0-9a-f]{2})/\1[0-9a-f]{62}\z#';

    /**
     * Rows per round trip while building the reference set.
     *
     * Big enough that a large log is not a million queries, small enough that one chunk is a
     * rounding error next to the set it feeds. The set itself is unavoidable; the transient copy
     * pluck()->all() made beside it was not.
     */
    private const int CHUNK = 1000;

    /**
     * Sweep one disk. Returns the tally; when $dryRun is true nothing is deleted but the
     * orphans (and the bytes they hold) are still counted, so an operator can preview the run.
     *
     * @return array{scanned: int, orphaned: int, deleted: int, bytes: int, foreign: int}
     */
    public function reclaim(string $disk, bool $dryRun): array
    {
        $filesystem = Storage::disk($disk);
        $referenced = $this->referencedPaths($disk);

        $foreign = 0;
        $scanned = 0;
        $orphaned = 0;
        $deleted = 0;
        $bytes = 0;

        foreach ($this->objects($filesystem) as [$path, $size]) {
            if (preg_match(self::OBJECT_KEY, $path) !== 1) {
                $foreign++;

                continue;
            }

            $scanned++;

            if (isset($referenced[$path])) {
                continue;
            }

            $orphaned++;
            $bytes += $size ?? $filesystem->size($path);

            // A disk that does not throw answers a refused delete with false, and the object stays: it counts as
            // deleted only once it is gone.
            if (! $dryRun && ($filesystem->delete($path) || ! $filesystem->exists($path))) {
                $deleted++;
            }
        }

        return ['scanned' => $scanned, 'orphaned' => $orphaned, 'deleted' => $deleted, 'bytes' => $bytes, 'foreign' => $foreign];
    }

    /**
     * Every file under the prefix, as its path and the size the listing reported, in the order the
     * disk lists them.
     *
     * Walked as the driver yields it. allFiles() materializes the whole listing as attribute
     * objects, sorts it by path and copies the paths into two more arrays, so its peak is several
     * times the reference set, on exactly the installation this sweep exists for. Nothing here
     * needs an order, because the set lookup is order-free. And the listing already carries each
     * file's size, which size() would fetch again for every orphan, on S3 as a request of its own.
     *
     * A disk that is not backed by Flysystem has no driver to stream from, and is read through
     * allFiles(), with no size from the listing.
     *
     * @return iterable<int, array{string, int|null}>
     */
    private function objects(Filesystem $filesystem): iterable
    {
        if (! $filesystem instanceof FilesystemAdapter) {
            foreach ($filesystem->allFiles(self::PREFIX) as $path) {
                yield [$path, null];
            }

            return;
        }

        foreach ($filesystem->getDriver()->listContents(self::PREFIX, true) as $item) {
            if ($item instanceof FileAttributes) {
                yield [$item->path(), $item->fileSize()];
            }
        }
    }

    /**
     * Every object key still referenced on $disk, as a set keyed by key. Only rows on this
     * disk count — a row on another disk points at a different physical object with the same
     * content hash. A table that is not present (its layer never migrated) is skipped rather
     * than errored, so the sweep works whether one or both layers persist. Under a tenant scope, the
     * platform's for the deliveries and a client config's for the calls, each tenant's rows are read
     * again in that tenant's context, and a tenant whose context cannot be entered ends the sweep
     * before anything is deleted.
     *
     * @return array<string, true>
     */
    private function referencedPaths(string $disk): array
    {
        $referenced = [];

        // Two shapes in the readers this method calls and the loop above cannot change the outcome:
        //
        // the value stored in `$referenced[$path]` — the read is isset(), and isset() is true for
        // any stored value but null, which is not stored here;
        //
        // the `is_string()` checks on the paths — a row that offloaded nothing yields null, and
        // `$referenced[null]` lands under the key '' rather than matching any real path.
        //
        // They stay, and the second one earns its keep beyond the type: from PHP 8.5 a null array
        // offset is deprecated (8.4 says nothing), so unwrapping it trades a silent no-op for a
        // deprecation the day a row carries no path.
        // Streamed rather than pluck()->all(), and the reason is the second copy. The set below has
        // to hold every referenced key — that is what it is for, and no amount of chunking changes
        // it. What pluck()->all() added on top was a full second array of the same paths, alive at
        // the same time, for the duration of the copy. On a log with millions of offloaded rows
        // that doubled the peak for no gain. lazyById() holds one chunk at a time instead.
        //
        // It cannot make the scan cheap: `payload_disk` carries no index on either engine, and
        // adding one would cost the delivery log's hot insert path for a sweep that is manual,
        // unscheduled and meant to run off-peak. That trade is named in the command's docblock
        // instead of being made here without a word.
        // The tables, not the models: this is the one reader in the package that must not go through
        // `webhooks.models`. What is built here is the set of paths something still
        // references, and every object outside it is deleted. A host's subclass may carry a global
        // scope — a tenant, a soft delete — and read through it, the rows the scope hides would drop
        // out of the set and their payloads would be deleted while those rows still point at them.
        // The package class is no better: the host configured its own because it wants its class,
        // and naming ours here is the bypass the model guard exists for. The rows are the answer,
        // whichever class a host reads them with.
        if (TableLookup::exists('webhook_deliveries', WebhookConnection::name())) {
            // A tenant scope keeps the deliveries where a row level security policy can hide them from a connection
            // without a tenant context, and an object only those rows reference would be deleted under them. So they
            // are read once on the connection as it is and once in the context of each tenant, and a tenant whose
            // context cannot be entered ends the sweep here, before the disk is walked: a path no one could read is not
            // an orphan.
            OutboundTenants::each(function () use ($disk, &$referenced): void {
                $this->collectDeliveryPaths($disk, $referenced);
            });
        }

        if (TableLookup::exists('webhook_calls', WebhookConnection::name())) {
            $this->collectCallPaths($disk, $referenced);

            // A config with a tenant scope keeps its calls where a row level security policy can hide them from a
            // connection without a tenant context, and an object only those rows reference would be deleted under
            // them. So each tenant's rows are read again in that tenant's context.
            foreach (TenantScopes::all() as $scope) {
                foreach ($scope->tenants() as $tenant) {
                    $scope->run((string) $tenant, function () use ($disk, &$referenced): void {
                        $this->collectCallPaths($disk, $referenced);
                    });
                }
            }
        }

        return $referenced;
    }

    /**
     * Add every path the delivery log references on $disk to the set, as far as the connection's current context
     * shows the log's rows.
     *
     * @param  array<string, true>  $referenced
     */
    private function collectDeliveryPaths(string $disk, array &$referenced): void
    {
        WebhookConnection::db()->table('webhook_deliveries')
            ->where('payload_disk', $disk)
            ->select(['id', 'payload_path'])
            ->lazyById(self::CHUNK)
            ->each(function (object $row) use (&$referenced): void {
                if (is_string($row->payload_path)) {
                    $referenced[$row->payload_path] = true;
                }
            });
    }

    /**
     * Add every path the call log references on $disk to the set, as far as the connection's current context shows
     * the log's rows.
     *
     * @param  array<string, true>  $referenced
     */
    private function collectCallPaths(string $disk, array &$referenced): void
    {
        WebhookConnection::db()->table('webhook_calls')
            ->where('payload_disk', $disk)
            ->select(['id', 'payload_path'])
            ->lazyById(self::CHUNK)
            ->each(function (object $row) use (&$referenced): void {
                if (is_string($row->payload_path)) {
                    $referenced[$row->payload_path] = true;
                }
            });
    }
}
