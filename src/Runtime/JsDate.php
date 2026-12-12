<?php

declare(strict_types=1);

namespace ScriptLite\Runtime;

use ScriptLite\Transpiler\Runtime\Ops;

/**
 * Runtime representation of a JavaScript Date object.
 *
 * Wraps a millisecond timestamp with JS-compatible Date instance methods.
 */
final class JsDate
{
    /** @var float Milliseconds since Unix epoch */
    private float $timestamp;

    public function __construct(float $timestamp)
    {
        $this->timestamp = self::timeClip($timestamp);
    }

    /**
     * UTC timestamp for the multi-argument Date constructor, shared by both PHP backends.
     * Normalize before TimeClip. PHP's mktime functions also reinterpret years 0 through 100.
     *
     * @param list<mixed> $args
     */
    public static function timestampFromParts(array $args): float
    {
        $parts = [0, 0, 1, 0, 0, 0, 0];
        foreach (array_slice($args, 0, 7) as $i => $arg) {
            $n = (float) Ops::toNumber($arg);
            if (!is_finite($n)) {
                return NAN;
            }
            $parts[$i] = $n < 0 ? ceil($n) : floor($n);
        }
        [$year, $month, $day, $hour, $minute, $second, $ms] = $parts;
        if ($year >= 0 && $year <= 99) {
            $year += 1900;
        }
        $year += floor($month / 12);
        $month = ((int) fmod($month, 12) + 12) % 12;

        $monthStart = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $days = self::daysBeforeYear($year) - self::daysBeforeYear(1970) + $monthStart[$month] + ($day - 1);
        if ($month >= 2 && fmod($year, 4) == 0 && (fmod($year, 100) != 0 || fmod($year, 400) == 0)) {
            $days++;
        }
        $time = $hour * 3600000 + $minute * 60000 + $second * 1000 + $ms;
        return $days * 86400000 + $time;
    }

    private static function daysBeforeYear(float $year): float
    {
        $y = $year - 1;
        return 365 * $y + floor($y / 4) - floor($y / 100) + floor($y / 400);
    }

    /** JS TimeClip: NaN, ±Infinity and anything beyond ±8.64e15 ms is an Invalid Date (NaN). */
    private static function timeClip(float $ms): float
    {
        return is_finite($ms) && abs($ms) <= 8.64e15 ? $ms : NAN;
    }

    private function isValid(): bool
    {
        return !is_nan($this->timestamp);
    }

    public function getTimestamp(): float
    {
        return $this->timestamp;
    }

    /**
     * Get a Date instance method by name.
     */
    public function get(mixed $key): mixed
    {
        return match ((string) $key) {
            'getTime' => new NativeFunction('getTime', fn() => $this->timestamp),
            'getFullYear' => new NativeFunction('getFullYear', fn() => $this->isValid() ? (int) gmdate('Y', $this->unixSeconds()) : NAN),
            'getMonth' => new NativeFunction('getMonth', fn() => $this->isValid() ? (int) gmdate('n', $this->unixSeconds()) - 1 : NAN),
            'getDate' => new NativeFunction('getDate', fn() => $this->isValid() ? (int) gmdate('j', $this->unixSeconds()) : NAN),
            'getDay' => new NativeFunction('getDay', fn() => $this->isValid() ? (int) gmdate('w', $this->unixSeconds()) : NAN),
            'getHours' => new NativeFunction('getHours', fn() => $this->isValid() ? (int) gmdate('G', $this->unixSeconds()) : NAN),
            'getMinutes' => new NativeFunction('getMinutes', fn() => $this->isValid() ? (int) gmdate('i', $this->unixSeconds()) : NAN),
            'getSeconds' => new NativeFunction('getSeconds', fn() => $this->isValid() ? (int) gmdate('s', $this->unixSeconds()) : NAN),
            'getMilliseconds' => new NativeFunction('getMilliseconds', fn() => $this->isValid() ? (int) fmod($this->timestamp, 1000) : NAN),
            'toISOString' => new NativeFunction('toISOString', function () {
                if (!$this->isValid()) {
                    Ops::rangeError('Invalid time value');
                }
                $ms = (int) fmod(abs($this->timestamp), 1000);
                return gmdate('Y-m-d\TH:i:s', $this->unixSeconds()) . sprintf('.%03dZ', $ms);
            }),
            'toString' => new NativeFunction('toString', fn() => $this->toDateString()),
            'toLocaleDateString' => new NativeFunction('toLocaleDateString', fn() => $this->isValid() ? gmdate('n/j/Y', $this->unixSeconds()) : 'Invalid Date'),
            'valueOf' => new NativeFunction('valueOf', fn() => $this->timestamp),
            'setTime' => new NativeFunction('setTime', function (mixed $ms) {
                $this->timestamp = self::timeClip((float) Ops::toNumber($ms));
                return $this->timestamp;
            }),
            default => JsUndefined::Value,
        };
    }

    public function toDateString(): string
    {
        if (!$this->isValid()) {
            return 'Invalid Date';
        }
        return gmdate('D M d Y H:i:s', $this->unixSeconds()) . ' GMT+0000 (UTC)';
    }

    private function unixSeconds(): int
    {
        return (int) ($this->timestamp / 1000);
    }
}
