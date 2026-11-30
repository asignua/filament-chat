<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

/**
 * Record keys (people, referenced records) are integers, UUIDs or ULIDs. A database can hand
 * an integer key back as "42", and PHP turns the array key "42" into 42, so keys are
 * compared as strings and never cast to int.
 */
final class Keys
{
    /**
     * Two keys name the same record.
     */
    public static function same(int|string|null $a, int|string|null $b): bool
    {
        return $a !== null && $b !== null && (string) $a === (string) $b;
    }

    /**
     * A usable key from outside (a form, a URL, JSON): an int for a whole positive number, a
     * non-empty string (UUID / ULID) as is; null for anything else.
     */
    public static function normalize(mixed $id): int|string|null
    {
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }

        if (!is_string($id)) {
            return null;
        }

        $id = trim($id);

        if ($id === '') {
            return null;
        }

        if (ctype_digit($id)) {
            return (int) $id > 0 && strlen($id) < 19 ? (int) $id : $id;
        }

        return strlen($id) <= 64 ? $id : null;
    }

    /**
     * Keys from outside, normalized, without duplicates.
     *
     * @param iterable<mixed> $ids
     *
     * @return list<int|string>
     */
    public static function many(iterable $ids): array
    {
        $keys = [];

        foreach ($ids as $id) {
            $key = self::normalize($id);

            if ($key !== null) {
                $keys[(string) $key] = $key;
            }
        }

        return array_values($keys);
    }

    /**
     * $needle is one of $haystack.
     *
     * @param iterable<int|string|null> $haystack
     */
    public static function in(int|string|null $needle, iterable $haystack): bool
    {
        foreach ($haystack as $key) {
            if (self::same($needle, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The key of a direct conversation between two people: "{smaller}:{bigger}". Integer keys keep the
     * numeric order (so existing conversations are found again), string keys use the string order.
     */
    public static function pair(int|string $a, int|string $b): string
    {
        if (is_int($a) && is_int($b)) {
            return min($a, $b).':'.max($a, $b);
        }

        [$a, $b] = [(string) $a, (string) $b];

        if (ctype_digit($a) && ctype_digit($b)) {
            return self::pair((int) $a, (int) $b);
        }

        return strcmp($a, $b) <= 0 ? $a.':'.$b : $b.':'.$a;
    }
}
