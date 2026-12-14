<?php

declare(strict_types=1);

namespace App\Services\Statements;

use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * The window a store statement covers, in Lagos trading days.
 *
 * Built from calendar dates, never from instants: "November" is 1 Nov 00:00 to
 * 30 Nov 23:59:59 in Lagos, which BusinessDate turns into the UTC instants the
 * database stores (31 Oct 23:00 to 30 Nov 22:59:59). A month is computed with
 * endOfMonth() on its own first day, so there is no month overflow.
 */
final class StatementPeriod
{
    private function __construct(
        public readonly string $type,
        public readonly string $fromDate,
        public readonly string $toDate,
        public readonly CarbonInterface $from,
        public readonly CarbonInterface $to,
    ) {}

    /** A calendar month, "YYYY-MM". */
    public static function month(string $month): self
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new InvalidArgumentException("Not a month: {$month}. Use YYYY-MM.");
        }

        $first = CarbonImmutable::parse("{$month}-01", BusinessDate::timezone());

        return self::make('month', $first->toDateString(), $first->endOfMonth()->toDateString());
    }

    /** Any range of whole Lagos days, inclusive. Reversed dates are put in order. */
    public static function custom(string $fromDate, string $toDate): self
    {
        $from = CarbonImmutable::parse($fromDate)->toDateString();
        $to = CarbonImmutable::parse($toDate)->toDateString();

        return $from > $to ? self::make('custom', $to, $from) : self::make('custom', $from, $to);
    }

    private static function make(string $type, string $fromDate, string $toDate): self
    {
        [$from, $to] = BusinessDate::rangeFor($fromDate, $toDate);

        return new self($type, $fromDate, $toDate, $from, $to);
    }

    /** "November 2026", or "1 Nov 2026 – 15 Nov 2026" for a custom range. */
    public function label(): string
    {
        $tz = BusinessDate::timezone();
        $from = CarbonImmutable::parse($this->fromDate, $tz);
        $to = CarbonImmutable::parse($this->toDate, $tz);

        return $this->type === 'month'
            ? $from->format('F Y')
            : $from->format('j M Y').' – '.$to->format('j M Y');
    }

    /**
     * Every trading day in the window, oldest first, as Y-m-d.
     *
     * @return list<string>
     */
    public function days(): array
    {
        $days = [];
        $day = CarbonImmutable::parse($this->fromDate, BusinessDate::timezone());
        $last = $this->toDate;

        while ($day->toDateString() <= $last) {
            $days[] = $day->toDateString();
            $day = $day->addDay();
        }

        return $days;
    }

    /**
     * The UTC instants one trading day covers.
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    public static function dayBounds(string $date): array
    {
        return BusinessDate::boundsFor($date);
    }

    /** Has the window ended (Lagos clock)? A statement for a running month is provisional. */
    public function isComplete(): bool
    {
        return $this->toDate < BusinessDate::today();
    }
}
