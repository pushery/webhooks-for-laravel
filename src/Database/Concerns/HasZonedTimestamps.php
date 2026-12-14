<?php

declare(strict_types=1);

namespace Pushery\Webhooks\Database\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Pushery\Webhooks\Support\Timestamp;

/**
 * Writes and reads this model's timestamps as instants, not as wall-clock strings.
 *
 * Eloquent's default date format ("Y-m-d H:i:s") is naive, so the value it binds is
 * resolved against a database setting (PostgreSQL's session time zone), unrelated to
 * app.timezone. The moment an application runs on a non-UTC timezone the two disagree
 * and every row is stored at the wrong instant; worse, during the DST fall-back hour
 * two instants an hour apart format to the identical naive string and collapse onto one
 * created_at, corrupting the log's chronology and every window that reads it.
 *
 * PostgreSQL columns are timestamptz, so binding the offset with the value removes the
 * ambiguity in both directions. MySQL's DATETIME(6) cannot store an offset, so the value
 * is instead always written and read as UTC and only shifted to app.timezone for display —
 * which makes the instant exact regardless of the MySQL session zone, by construction.
 *
 * @internal
 */
trait HasZonedTimestamps
{
    /**
     * The date format Eloquent binds this model's timestamps with: an explicit offset, so an
     * equality lookup against a stored created_at still matches. On MySQL the read and write
     * are handled by asDateTime/fromDateTime below (which store and parse UTC-naive directly),
     * so this format is used there only for JSON serialization, where the offset is harmless.
     */
    public function getDateFormat(): string
    {
        return Timestamp::ELOQUENT_FORMAT;
    }

    /**
     * Format a value for storage. On MySQL the instant is converted to UTC first, so a
     * naive DATETIME(6) column always holds UTC whatever timezone the value arrived in;
     * on PostgreSQL the offset-bearing format already carries the instant, so the parent
     * behavior is exact.
     *
     * It resolves a string through the parent, not through asDateTime() below, and the two
     * are not interchangeable even though both turn a string into an instant. This is the
     * write path, so a string here came from the caller; asDateTime() is the read path, where
     * a string came from the column. A naive string is a wall clock, and only a timezone makes
     * it an instant — the column's rule is "these bytes are UTC", the caller's is "this is my
     * application's local time". Applying the column's rule to a caller's value stored the
     * wrong instant: under Europe/Berlin, `'2026-07-12 14:30:00'` landed as 14:30Z instead of
     * 12:30Z, two hours from where PostgreSQL put the identical line of host code, with nothing
     * red to notice. The parent also reads a numeric string as the unix timestamp it is, which
     * the column's parser cannot — that case did not diverge unnoticed, it threw out of a setter.
     */
    public function fromDateTime($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        if ($this->onMySql()) {
            return Timestamp::mysql(parent::asDateTime($value));
        }

        return parent::fromDateTime($value);
    }

    /**
     * Return a stored timestamp in the application's timezone. On PostgreSQL the stored
     * value carries its offset, so the instant is exact whatever the session zone is. On
     * MySQL the stored value is UTC-naive, so it is parsed as UTC before being shifted —
     * never resolved against the PHP default zone, which is what the parent would do.
     *
     * The `is_string()` test is what keeps this to the read path in practice: hydration hands
     * over the column's raw string, while application code assigning a timestamp almost always
     * passes a date object, which falls through to the parent. See fromDateTime() above for why
     * the write path must not share this branch at all.
     *
     * Typed CarbonInterface, not Illuminate\Support\Carbon: an application may pin the date
     * class to CarbonImmutable (Date::use(CarbonImmutable::class)), and Eloquent then hands
     * back a CarbonImmutable — narrowing the return to the mutable class made every timestamp
     * read throw a TypeError there. CarbonInterface is the honest contract.
     *
     * @param  mixed  $value  what Eloquent hands a date cast: a string, a number, a DateTimeInterface or a Carbon
     */
    protected function asDateTime(mixed $value): CarbonInterface
    {
        $appZone = Config::string('app.timezone', 'UTC');

        if ($this->onMySql() && is_string($value)) {
            return Date::parse($value, 'UTC')->setTimezone($appZone);
        }

        return parent::asDateTime($value)->setTimezone($appZone);
    }

    private function onMySql(): bool
    {
        return $this->getConnection()->getDriverName() === 'mysql';
    }
}
