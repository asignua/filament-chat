<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Data;

use InvalidArgumentException;

/**
 * Who an agent message is from: a stable key, a display name and an optional avatar — no user account. Validated when
 * built, so a hostile avatar or a broken key never reaches a window.
 */
final readonly class AgentAuthor
{
    public string $name;

    public ?string $avatar;

    /**
     * @param string      $key    lower-case letters, digits, `_`, `.`, `-`; up to 64, starts with a letter or a digit
     * @param string      $name   1–255 characters once trimmed
     * @param string|null $avatar an http(s) URL, or an app path starting with a single `/`; up to 2048 characters; empty means initials
     *
     * @throws InvalidArgumentException
     */
    public function __construct(public string $key, string $name, ?string $avatar = null)
    {
        if (preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\z/', $key) !== 1) {
            throw new InvalidArgumentException('An agent key is 1–64 characters: a-z, 0-9, "_", ".", "-", starting with a letter or a digit.');
        }

        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 255) {
            throw new InvalidArgumentException('An agent name is 1–255 characters.');
        }

        $avatar = $avatar !== null && trim($avatar) === '' ? null : $avatar;

        if ($avatar !== null && (
            strlen($avatar) > 2048
            || preg_match('#\A(?:https?://\S+|/(?![/\\\\])\S*)\z#i', $avatar) !== 1
        )) {
            throw new InvalidArgumentException('An agent avatar is an http(s) URL or an app path starting with a single "/", up to 2048 characters.');
        }

        $this->name = $name;
        $this->avatar = $avatar;
    }

    /**
     * @return array{key: string, name: string, avatar: string|null}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'name' => $this->name, 'avatar' => $this->avatar];
    }

    /**
     * The identity stored on a message; null for anything that is not a valid one. Never throws.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value) || !is_string($value['key'] ?? null) || !is_string($value['name'] ?? null)) {
            return null;
        }

        $avatar = $value['avatar'] ?? null;

        if ($avatar !== null && !is_string($avatar)) {
            return null;
        }

        try {
            return new self($value['key'], $value['name'], $avatar);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function initial(): string
    {
        return mb_strtoupper(mb_substr($this->name, 0, 1));
    }
}
