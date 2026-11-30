<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Record keys (people, referenced records) are integers, UUIDs, ULIDs or any string. A database
 * can hand an integer key back as "42", and PHP turns the array key "42" into 42, so keys are
 * compared as strings, and a string becomes an int only when it is the canonical form of one
 * ("42", not "042") — or, with forModel(), only when the model has an integer key.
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
     * A stored or outside key, without knowing the model: an int for the canonical form of an
     * integer within PHP_INT_MAX ("42", "0"), any other non-empty string ("000123", a UUID / ULID,
     * a number too big for an int) as is; null for anything else. To look a record up, use the
     * model-aware forModel() — "42" of a string-keyed model must stay "42".
     */
    public static function normalize(mixed $id): int|string|null
    {
        if (is_int($id)) {
            return $id >= 0 ? $id : null;
        }

        if (!is_string($id)) {
            return null;
        }

        $id = trim($id);

        if ($id === '' || strlen($id) > 64) {
            return null;
        }

        // Only a canonical non-negative integer becomes an int; "-5", "000123" and UUIDs stay strings.
        return self::integer($id, false) ?? $id;
    }

    /**
     * A key that fits the model: for an integer key an int (an int, or the canonical form of a
     * non-negative integer within PHP_INT_MAX), for a string key the key as a string (never cast,
     * so "000123" and "42" stay what they are); null when it cannot be one.
     *
     * @param class-string<Model>|Model $model
     */
    public static function forModel(Model|string $model, mixed $id): int|string|null
    {
        $model = is_string($model) ? new $model : $model;

        return self::forType($model->getKeyType(), $id);
    }

    /**
     * Like forModel(), for a key type ("int", "integer", "string").
     */
    public static function forType(string $keyType, mixed $id): int|string|null
    {
        if (is_string($id)) {
            $id = trim($id);
        }

        if (in_array($keyType, ['int', 'integer'], true)) {
            $id = self::integer($id, false);

            return $id !== null && $id >= 0 ? $id : null;
        }

        if (is_int($id)) {
            return (string) $id;
        }

        return is_string($id) && $id !== '' && strlen($id) <= 64 ? $id : null;
    }

    /**
     * An int, or the canonical form of an integer that fits one; null otherwise.
     */
    private static function integer(mixed $id, bool $negative): ?int
    {
        if (is_int($id)) {
            return $id;
        }

        if (!is_string($id) || preg_match($negative ? '/^(0|-?[1-9]\d*)$/' : '/^(0|[1-9]\d*)$/', $id) !== 1) {
            return null;
        }

        $int = filter_var($id, FILTER_VALIDATE_INT);

        return $int === false ? null : $int;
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
     * The key of a direct conversation between two people: "{smaller}:{bigger}". Integer keys (and
     * canonical integer strings) keep the numeric order (so existing conversations are found again),
     * other keys use the string order — "000123" is not 123.
     */
    public static function pair(int|string $a, int|string $b): string
    {
        $intA = self::integer(is_string($a) ? trim($a) : $a, false);
        $intB = self::integer(is_string($b) ? trim($b) : $b, false);

        if ($intA !== null && $intB !== null) {
            return min($intA, $intB).':'.max($intA, $intB);
        }

        [$a, $b] = [(string) $a, (string) $b];

        return strcmp($a, $b) <= 0 ? $a.':'.$b : $b.':'.$a;
    }
}
