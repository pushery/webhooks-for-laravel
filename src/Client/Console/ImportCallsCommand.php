<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Client\Console;

use DateTimeZone;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use Pushery\Webhooks\Client\InboundMessage;
use Pushery\Webhooks\Client\Models\WebhookCall;
use Pushery\Webhooks\Client\WebhookCallStatus;
use Pushery\Webhooks\Client\WebhookConfig;
use Pushery\Webhooks\Core\Http\HeaderRedactor;
use Pushery\Webhooks\Core\Payload\PayloadSanitizer;
use Pushery\Webhooks\Database\Dialect\Dialect;
use Pushery\Webhooks\Database\Dialect\Sql\ImportInsert;
use Pushery\Webhooks\Support\DeterministicUuid;
use Pushery\Webhooks\Support\ReadsSwitches;
use Pushery\Webhooks\Support\TableLookup;
use Pushery\Webhooks\Support\Timestamp;
use Pushery\Webhooks\Support\WebhookConnection;
use stdClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Copies an inbound-webhook backlog from a table you used before this package into its own
 * `webhook_calls` log, once, so a project adopting the Client layer keeps its history instead of
 * starting empty. Live receipts already flow the moment the route is switched over; this is only
 * for the old rows.
 *
 * The source shape is declared rather than assumed. Seven `--from-*` options name the columns to
 * read, and their defaults describe the shape these tables almost always have — an `id`, a `name`
 * that says which producer it came from, a `payload`, its `headers`, an `exception` recorded when
 * handling failed, and the `created_at` and `updated_at` Eloquent's timestamps() write. A table
 * that spells them differently needs no code, only the options.
 *
 * It is safe to run twice. Each imported row's primary key is derived deterministically from
 * (source, source row id), so a second run re-derives the same ids and the idempotent insert skips
 * everything already present — no duplicated history, no matter how often it runs. Run --dry-run
 * first to see the counts without writing.
 *
 * Importing two different tables without distinguishing them is the one way to lose rows. The key
 * is (source, row id), so two tables whose sources agree and whose ids overlap collapse onto each
 * other and the second import reports the collisions as "already present" — rows that are
 * not there afterwards. Give each import its own `--source`, which is what that option is for.
 *
 * Two honesty caveats, both forced by what such a table stores:
 *
 *  - it keeps only the parsed payload, never the raw received bytes, so an imported row cannot
 *    carry the producer's original body_sha256. This reconstructs it from the re-encoded payload —
 *    self-consistent (hash('sha256', $call->body()) === $call->body_sha256) but a reconstruction,
 *    not the wire bytes. Treat imported rows as historical records, not re-verifiable ones.
 *  - imported rows are written in a terminal status (failed when the source row recorded an error,
 *    otherwise processed), never 'received', and no processing job is dispatched. They are history;
 *    re-running a handler over months-old calls would fire real side effects again. The error TEXT
 *    is read to decide that status and is not carried across.
 *
 * @internal
 */
#[AsCommand(name: 'webhooks:import-calls')]
final class ImportCallsCommand extends Command
{
    use ReadsSwitches;

    /**
     * The fixed namespace the deterministic import ids are derived under. It must never change:
     * a new value would re-derive every id and a re-run would duplicate an already-imported backlog.
     */
    private const string IMPORT_NAMESPACE = 'b6f8e7d4-3c2a-4b1e-9f8d-0a1c2b3d4e5f';

    /**
     * The literal the derived key is built from, alongside the namespace above and for the same
     * reason: it is part of the hash, not a label on it.
     *
     * This value changed in 3.0, and that is a breaking change rather than a rename. Every id this
     * command derives is a function of it, so a backlog imported by an earlier version re-derives
     * to different ids now: the idempotent insert no longer recognizes those rows, and a re-run
     * would import the whole backlog a second time. It cannot be detected from here — the old rows
     * are indistinguishable from rows this package received itself.
     *
     * The upgrade guide says it in one line, and `--dry-run` shows it before any write: over a
     * backlog you already imported, it must report everything as already present. If it reports
     * rows to import, you are looking at exactly this, and the answer is not to run it.
     */
    private const string IMPORT_KEY = 'legacy-call-import';

    /**
     * The client config of each source seen so far, null for a source the host declares none for.
     *
     * @var array<string, WebhookConfig|null>
     */
    private array $sourceConfigs = [];

    protected $signature = 'webhooks:import-calls
        {--source= : The value written to the `source` column. Defaults to each source row\'s own producer-name column; pass this to force one source for every imported row, and to keep two imports apart.}
        {--from-table=webhook_calls : The table to read from.}
        {--from-connection= : The database connection that table lives on. Defaults to the application default.}
        {--from-id=id : The source column holding each row\'s primary key. Read as-is; it is what the derived, idempotent target id is built from.}
        {--from-source=name : The source column naming the producer a row came from. Rows where it is empty import as `default`.}
        {--from-payload=payload : The source column holding the decoded JSON body.}
        {--from-headers=headers : The source column holding the request headers as JSON. Missing or empty imports as no headers.}
        {--from-error=exception : The source column that records a handling failure. Its PRESENCE marks the imported row failed; its text is not carried.}
        {--from-created-at=created_at : The source column holding when each row was received. A source without it imports every row dated at the import, and the command says so.}
        {--from-updated-at=updated_at : The source column holding when each row last changed.}
        {--from-timezone= : The time zone a source timestamp without an offset was written in. Defaults to app.timezone, the zone Eloquent\'s timestamps() write in; pass UTC for a table that stores UTC.}
        {--chunk=1000 : How many source rows to read per batch (bounds memory on a large backlog).}
        {--dry-run : Report what would be imported without writing anything.}';

    protected $description = 'Backfill this package\'s webhook_calls log from an inbound-webhook table you used before it (idempotent).';

    public function handle(): int
    {
        // Every run reads the configs afresh: Artisan may hand the same instance a second run.
        $this->sourceConfigs = [];

        $override = $this->stringOption('source');
        $fromTable = $this->stringOption('from-table') ?? 'webhook_calls';
        $fromConnection = $this->stringOption('from-connection');
        $chunk = max(1, (int) $this->option('chunk'));
        $columns = new LegacyCallColumns(
            id: $this->stringOption('from-id') ?? 'id',
            source: $this->stringOption('from-source') ?? 'name',
            payload: $this->stringOption('from-payload') ?? 'payload',
            headers: $this->stringOption('from-headers') ?? 'headers',
            error: $this->stringOption('from-error') ?? 'exception',
            createdAt: $this->stringOption('from-created-at') ?? 'created_at',
            updatedAt: $this->stringOption('from-updated-at') ?? 'updated_at',
        );
        // The cast changes no value: a boolean console option is already a bool. It stays because
        // option() is declared as mixed, and the variable below is used as a condition in three
        // places — the cast is where "mixed" stops.
        $dryRun = (bool) $this->option('dry-run');

        // The zone a source timestamp without an offset is read in. Eloquent's timestamps() write
        // the application's wall-clock time with no offset, so that is the default; a value that
        // carries its own offset keeps it whatever this says.
        $zone = $this->stringOption('from-timezone') ?? $this->applicationTimezone();

        try {
            new DateTimeZone($zone);
        } catch (Exception) {
            $this->error(OutputFormatter::escape(sprintf('"%s" is not a time zone; pass an identifier such as UTC or Europe/Berlin.', $zone)));

            return self::FAILURE;
        }

        if (! TableLookup::exists($fromTable, $fromConnection)) {
            $this->error(OutputFormatter::escape(sprintf('Source table "%s" was not found on connection "%s".', $fromTable, $fromConnection ?? 'default')));

            return self::FAILURE;
        }

        // The default source table has the name of the table this command writes to, so on an
        // installation with one connection the import would read its own calls and copy each one
        // into itself under a new id, and a dry run would announce them as calls to import.
        if ($this->readsTheTableItWrites($fromConnection, $fromTable)) {
            $this->error(OutputFormatter::escape(sprintf(
                'The source table "%s" on connection "%s" is the table this command writes the imported calls to, '
                .'so the import would copy every call into itself. Name the table you are importing from with '
                .'--from-table, and its connection with --from-connection if it lives on another one.',
                $fromTable,
                $fromConnection ?? 'default',
            )));

            return self::FAILURE;
        }

        $dialect = WebhookConnection::dialect();
        $sql = ImportInsert::calls($dialect);

        $imported = 0;
        $skipped = 0;
        $errored = 0;
        /** @var list<string> $errors */
        $errors = [];
        // The timestamp columns the first source row does not carry, read once: null until a row
        // has been seen, so an empty source warns about nothing.
        /** @var list<string>|null $untimed */
        $untimed = null;

        // Ordered and chunked by the declared id column, not by a literal 'id'. chunkById walks
        // the table by that column, so leaving it hardcoded would order by a column a source table
        // need not have -- and the whole point of the map is that it need not.
        DB::connection($fromConnection)->table($fromTable)->orderBy($columns->id)->chunkById(
            $chunk,
            function (Collection $rows) use ($override, $columns, $dialect, $zone, $sql, $dryRun, &$imported, &$skipped, &$errored, &$errors, &$untimed): void {
                /** @var array<string, list<mixed>> $pending id => bindings */
                $pending = [];

                $first = $rows->first();

                if ($untimed === null && $first instanceof stdClass) {
                    $untimed = array_values(array_filter(
                        [$columns->createdAt, $columns->updatedAt],
                        static fn (string $column): bool => ! property_exists($first, $column),
                    ));
                }

                foreach ($rows as $row) {
                    try {
                        $source = $this->resolveSource($row, $columns, $override);
                        $id = DeterministicUuid::v5(self::IMPORT_NAMESPACE, sprintf('%s:%s:%s', self::IMPORT_KEY, $source, $this->sourceRowId($row, $columns)));
                        $pending[$id] = $this->bindings($row, $columns, $source, $id, $dialect, $zone);
                    } catch (JsonException $e) {
                        $errored++;

                        if (count($errors) < 10) {
                            $errors[] = sprintf('row %s: %s', $this->sourceRowId($row, $columns), $e->getMessage());
                        }
                    }
                }

                if ($dryRun) {
                    [$imp, $skp] = $this->countAgainstTarget(array_keys($pending));
                    $imported += $imp;
                    $skipped += $skp;

                    return;
                }

                foreach ($pending as $bindings) {
                    $this->write($sql, $bindings, $dialect) ? $imported++ : $skipped++;
                }
            },
            $columns->id,
        );

        if ($untimed !== null && $untimed !== []) {
            $this->warn(OutputFormatter::escape(sprintf(
                'The source rows carry no %s column, so the imported rows take the time of the import instead. Name the column with --from-created-at or --from-updated-at.',
                implode(' or ', array_map(static fn (string $column): string => '['.$column.']', $untimed)),
            )));
        }

        $this->report($dryRun, $imported, $skipped, $errored, $errors);

        return self::SUCCESS;
    }

    /**
     * The source value for a row: the --source override when given, otherwise the row's own
     * producer-name column, falling back to 'default' when it is absent or empty.
     */
    private function resolveSource(stdClass $row, LegacyCallColumns $columns, ?string $override): string
    {
        if ($override !== null) {
            return $override;
        }

        $name = $columns->of($row, $columns->source);

        return is_string($name) && $name !== '' ? $name : 'default';
    }

    /**
     * The source row's own id, as a string, because it is hashed rather than compared. A row whose
     * id column is absent or non-scalar yields '' — which still derives a stable key, so such rows
     * collapse onto one instead of throwing halfway through somebody's backlog.
     */
    private function sourceRowId(stdClass $row, LegacyCallColumns $columns): string
    {
        $id = $columns->of($row, $columns->id);

        if (is_scalar($id)) {
            return (string) $id;
        }

        return '';
    }

    /**
     * The 13 positional bindings for one imported row, in the ImportInsert column order. The body
     * is the source payload re-encoded with the same flags the live receiver uses, so the stored
     * raw_body, its SHA-256 and the queryable payload view are all one self-consistent instant.
     *
     * @return list<mixed>
     *
     * @throws JsonException when the source payload or headers are not valid JSON
     */
    private function bindings(stdClass $row, LegacyCallColumns $columns, string $source, string $id, Dialect $dialect, string $zone): array
    {
        // The payload column is typically json and nullable: a null or empty payload is a bodyless
        // call, imported as an empty object rather than an error. Genuinely invalid JSON (only
        // reachable from a text-typed source column) throws and the caller records the row as
        // unreadable.
        $payload = $columns->of($row, $columns->payload);
        $json = is_string($payload) && $payload !== '' ? $payload : '{}';
        // 512 is PHP's own default, written out only so the JSON_THROW_ON_ERROR beside it can be
        // passed at all.
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $scrubbed = PayloadSanitizer::scrub(is_array($decoded) ? $decoded : []);
        // Decoded to an array, `{}` and `[]` are one value, so the empty case is written as the object
        // a bodyless call is rather than as the list json_encode() makes of an empty array.
        $body = $scrubbed === [] ? '{}' : json_encode($scrubbed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // The error column is read for its presence, not its content: it says whether handling
        // failed back then. The text itself is not carried -- this log has no column for it, and
        // inventing one would mean copying an unbounded, unredactable stack trace out of somebody
        // else's table into this one.
        $error = $columns->of($row, $columns->error);
        $status = is_string($error) && $error !== '' ? WebhookCallStatus::Failed : WebhookCallStatus::Processed;

        return [
            $id,
            $source,
            null, // webhook_id — such a table captures no producer id; dedupe rests on the derived key
            InboundMessage::fromRawBody($body)->type,
            $body,
            WebhookCall::encodeRawBody($body),
            null, // payload_disk — imports are never offloaded
            null, // payload_path
            hash('sha256', $body),
            $this->headersJson($row, $columns, $source),
            $status->value,
            $this->timestamp($columns->of($row, $columns->createdAt), $dialect, $zone),
            $this->timestamp($columns->of($row, $columns->updatedAt), $dialect, $zone),
        ];
    }

    /**
     * The redacted-and-scrubbed headers JSON, or null when the source row stored none.
     *
     * A source the host declares as a client config gets exactly what the live receive path would
     * have stored for it: only the headers its `store_headers` keeps (none, by default), masked with
     * its `redact` list on top of the credential-bearing ones. A source with no config is masked with
     * those alone (Authorization, Cookie), which is all the live path could know about it. Either way
     * a backfilled row never carries a header the real path would have dropped or hidden.
     *
     * @throws JsonException when the stored headers are not valid JSON
     */
    private function headersJson(stdClass $row, LegacyCallColumns $columns, string $source): ?string
    {
        $headers = $columns->of($row, $columns->headers);

        if (! is_string($headers) || $headers === '') {
            return null;
        }

        // The depth argument is written out for the reason given at the first call site above: 512
        // is PHP's own default, spelled out only so the JSON_THROW_ON_ERROR beside it can be passed
        // at all.
        $decoded = json_decode($headers, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            return null;
        }

        $config = $this->sourceConfig($source);

        if (! $config instanceof WebhookConfig) {
            return json_encode(PayloadSanitizer::scrub(HeaderRedactor::mask($decoded)), JSON_THROW_ON_ERROR);
        }

        $store = $config->storeHeaders();

        if ($store === []) {
            return null;
        }

        if (is_array($store)) {
            $only = array_map(strtolower(...), $store);
            $decoded = array_filter(
                $decoded,
                static fn (int|string $name): bool => in_array(strtolower((string) $name), $only, true),
                ARRAY_FILTER_USE_KEY,
            );
        }

        return json_encode(PayloadSanitizer::scrub(HeaderRedactor::mask($decoded, $config->redact())), JSON_THROW_ON_ERROR);
    }

    /**
     * The client config the live receiver would use for this source, or null when the host
     * declares none under that name. Resolved once per source for the run; a declared config that
     * does not load stops the import, because the live path could not receive for it either.
     */
    private function sourceConfig(string $source): ?WebhookConfig
    {
        if (! array_key_exists($source, $this->sourceConfigs)) {
            $declared = array_any(
                array_filter(Config::array('webhooks.client.configs', []), is_array(...)),
                static fn (array $entry): bool => ($entry['name'] ?? null) === $source,
            );

            $this->sourceConfigs[$source] = $declared ? WebhookConfig::forName($source) : null;
        }

        return $this->sourceConfigs[$source];
    }

    /**
     * A source timestamp rendered for the target engine, preserving the original instant. A value
     * with an offset keeps it; one without is read in the zone it was written in, which is
     * app.timezone for a table Eloquent's timestamps() wrote, or whatever --from-timezone names. A
     * missing one falls back to now().
     *
     * @param  mixed  $value  the timestamp column of the legacy row, which a driver hands over as a string, a number or a date object
     */
    private function timestamp(mixed $value, Dialect $dialect, string $zone): string
    {
        // The `!== ''` clause changes no answer: Carbon reads Date::parse('') as now, which is
        // exactly what the fallback beside it produces, so no input separates the two. The
        // `is_string()` check does not share that property — without it an integer reaches
        // Date::parse() and is turned into some instant.
        //
        // Kept rather than deleted: it states at the point of reading that an empty value has no
        // timestamp in it, instead of leaning on a convenience of the date library.
        $moment = is_string($value) && $value !== '' ? Date::parse($value, $zone) : Date::now();

        return Timestamp::forDialect($dialect, $moment);
    }

    /**
     * Run one idempotent upsert; true when the row was inserted, false when it already existed.
     * PostgreSQL signals a duplicate with a null RETURNING; MySQL with a zero affected-row count.
     *
     * @param  list<mixed>  $bindings
     */
    private function write(string $sql, array $bindings, Dialect $dialect): bool
    {
        if ($dialect === Dialect::MySql) {
            return WebhookConnection::db()->affectingStatement($sql, $bindings) > 0;
        }

        return WebhookConnection::db()->selectOne($sql, $bindings) !== null;
    }

    /**
     * For --dry-run: how many of these ids are new versus already present in the target, without
     * writing. Split in one query so a huge backlog does not become one lookup per row.
     *
     * @param  list<string>  $ids
     * @return array{0: int, 1: int} [wouldImport, wouldSkip]
     */
    private function countAgainstTarget(array $ids): array
    {
        if ($ids === []) {
            return [0, 0];
        }

        // The table the write below targets, read the way the write reaches it — not through a model,
        // whose global scopes a host may have extended. A row the count cannot see would be reported
        // as "would import" and then skipped by the idempotent insert.
        $present = WebhookConnection::db()->table('webhook_calls')->whereIn('id', $ids)->count();

        return [count($ids) - $present, $present];
    }

    /**
     * @param  list<string>  $errors
     */
    private function report(bool $dryRun, int $imported, int $skipped, int $errored, array $errors): void
    {
        $this->info(OutputFormatter::escape($dryRun
            ? sprintf('Dry run: would import %d, would skip %d already present, %d could not be read.', $imported, $skipped, $errored)
            : sprintf('Imported %d call(s), skipped %d already present, %d could not be read.', $imported, $skipped, $errored)));

        foreach ($errors as $error) {
            $this->warn(OutputFormatter::escape('Skipped '.$error));
        }
    }

    /**
     * A string option, or null when it was not given (or given empty) — so an empty --source or
     * --from-connection reads as "use the default", not as the empty string.
     */
    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    /**
     * Whether the source is the table the import writes to: the table the insert names, on a
     * connection that reaches the same database as the package's own.
     */
    private function readsTheTableItWrites(?string $fromConnection, string $fromTable): bool
    {
        if ($fromTable !== ImportInsert::TABLE) {
            return false;
        }

        $source = Schema::connection($fromConnection)->getConnection();
        $target = Schema::connection(WebhookConnection::name())->getConnection();

        return $source->getName() === $target->getName()
            || $this->databaseOf($source) === $this->databaseOf($target);
    }

    /**
     * What tells two connections apart as databases: the engine, the server and the database name.
     *
     * @return list<mixed>
     */
    private function databaseOf(Connection $connection): array
    {
        return [
            $connection->getDriverName(),
            $connection->getConfig('host'),
            $connection->getConfig('port'),
            $connection->getDatabaseName(),
        ];
    }

    /**
     * The zone this application writes its timestamps in, which is the zone a table written by
     * Eloquent's timestamps() holds its naive values in.
     */
    private function applicationTimezone(): string
    {
        $zone = Config::get('app.timezone');

        return is_string($zone) && $zone !== '' ? $zone : 'UTC';
    }
}
