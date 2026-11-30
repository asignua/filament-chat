<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

use Closure;
use Filament\Facades\Filament;
use Filament\Models\Contracts\HasName;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Everything the chat needs to know about the host's users: display name,
 * who can be written to, search columns and the private channel key.
 */
final class ChatUsers
{
    /** How many people a recipient select lists before anything is typed. */
    public const PRELOAD = 20;

    /**
     * The signed-in person (the panel guard when a panel is serving).
     */
    public static function current(): ?Model
    {
        $user = Filament::getCurrentPanel() !== null ? Filament::auth()->user() : auth()->user();

        return $user instanceof Model ? $user : null;
    }

    /**
     * Runs the callback with `$user` signed in on the guard Filament's authorization reads (`Filament::auth()`: the
     * current panel's, else the default panel's — so a resource rule answers for `$user` in a console, queue or
     * broadcast request too; the default guard when there is no panel), then puts the previous person — or the
     * guest — back, also when the callback throws. Nothing touches the session. When `$user` is already that
     * guard's user the callback just runs; a real swap fires `Authenticated` on a session guard (on the swap and on
     * the restore).
     *
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T
     */
    public static function actingAs(Model $user, Closure $callback): mixed
    {
        if (!$user instanceof Authenticatable) {
            throw new InvalidArgumentException('ChatUsers::actingAs() needs an authenticatable user model.');
        }

        $guard = Filament::getPanels() !== [] ? Filament::auth() : auth()->guard();
        $previous = $guard->user();

        if ($previous instanceof Model && $previous::class === $user::class && Keys::same($previous->getKey(), $user->getKey())) {
            return $callback();
        }

        $guard->setUser($user);

        try {
            return $callback();
        } finally {
            if ($previous !== null) {
                $guard->setUser($previous);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
    }

    public static function name(Model $user): string
    {
        $resolver = app(ChatManager::class)->state()->userNameUsing;

        if ($resolver !== null) {
            return (string) $resolver($user);
        }

        $attribute = ChatConfig::userNameAttribute();

        if ($attribute !== null) {
            $name = $user->getAttribute($attribute);

            return is_scalar($name) && (string) $name !== '' ? (string) $name : '#'.$user->getKey();
        }

        if ($user instanceof HasName) {
            // Filament reduces an `Htmlable` name (allowed since 5.10) to plain text.
            return Filament::getUserName($user);
        }

        $name = $user->getAttribute('name');

        return is_string($name) && $name !== '' ? $name : '#'.$user->getKey();
    }

    /**
     * Avatar URL: the plugin's ->avatarUsing(), else Filament's provider
     * (HasAvatar::getFilamentAvatarUrl(), then the panel's default — initials).
     */
    public static function avatar(Model $user): ?string
    {
        $resolver = app(ChatManager::class)->state()->avatarUsing;

        if ($resolver !== null) {
            $url = $resolver($user);

            return is_string($url) && $url !== '' ? $url : null;
        }

        return Filament::getUserAvatarUrl($user);
    }

    /**
     * People one can write to (and add to a group) — all users unless the
     * plugin narrows it with `->users()`.
     *
     * @return Builder<Model>
     */
    public static function query(): Builder
    {
        $model = ChatConfig::userModel();
        $query = $model::query();
        $modifier = app(ChatManager::class)->state()->modifyUsersQueryUsing;

        if ($modifier !== null) {
            $modifier($query);
        }

        // With tenancy: the current tenant's people only (search, selects, group members, presence).
        Tenancy::limitUsers($query);

        return $query;
    }

    /**
     * Options for a select: key → name, alphabetical.
     *
     * @return array<int|string, string>
     */
    public static function choices(?Model $except = null): array
    {
        $options = [];

        foreach (self::query()->when($except !== null, fn (Builder $query): Builder => $query->whereKeyNot($except?->getKey()))->get() as $user) {
            $options[$user->getKey()] = self::name($user);
        }

        natcasesort($options);

        return $options;
    }

    /**
     * Search for a select: key → name of at most `$limit` people whose search columns match every
     * word, alphabetical. Without search columns the names are filtered here instead.
     *
     * @return array<int|string, string>
     */
    public static function search(string $term, ?Model $except = null, int $limit = 50): array
    {
        $words = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $columns = self::searchColumns();

        if ($columns === [] && $words !== []) {
            return array_slice(array_filter(
                self::choices($except),
                fn (string $name): bool => collect($words)->every(fn (string $word): bool => mb_stripos($name, $word) !== false),
            ), 0, $limit, preserve_keys: true);
        }

        $query = self::query()->when($except !== null, fn (Builder $query): Builder => $query->whereKeyNot($except?->getKey()));

        // Nothing typed yet: the first `$limit` people alphabetically, not whatever the table returns first.
        if ($words === []) {
            foreach ($columns as $column) {
                $query->orderBy($query->getModel()->qualifyColumn($column));
            }
        }

        foreach ($words as $word) {
            $like = '%'.$word.'%';

            $query->where(function (Builder $any) use ($columns, $like): void {
                foreach ($columns as $column) {
                    $any->orWhereLike($any->getModel()->qualifyColumn($column), $like);
                }
            });
        }

        $options = [];

        foreach ($query->limit($limit)->get() as $user) {
            $options[$user->getKey()] = self::name($user);
        }

        natcasesort($options);

        return $options;
    }

    /**
     * The options a recipient select opens with: the first {@see self::PRELOAD} people.
     *
     * @return array<int|string, string>
     */
    public static function preload(?Model $except = null): array
    {
        return self::search('', $except, self::PRELOAD);
    }

    /**
     * Hint under a recipient select when more people exist than it opens with.
     */
    public static function preloadHint(?Model $except = null): ?string
    {
        $total = self::query()->when($except !== null, fn (Builder $query): Builder => $query->whereKeyNot($except?->getKey()))->count();

        if ($total <= self::PRELOAD) {
            return null;
        }

        return __('filament-chat::chat.people_preload_hint', ['count' => self::PRELOAD, 'total' => $total]);
    }

    /**
     * Names of the given people (the labels of a select's current value).
     *
     * @param list<int|string> $ids
     *
     * @return array<int|string, string>
     */
    public static function labels(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $options = [];

        foreach (self::query()->whereKey($ids)->get() as $user) {
            $options[$user->getKey()] = self::name($user);
        }

        return $options;
    }

    /**
     * The subset of the given keys that belongs to people one can write to.
     *
     * @param list<int|string> $ids
     *
     * @return list<int|string>
     */
    public static function chattableIds(array $ids): array
    {
        $ids = self::keys($ids);

        if ($ids === []) {
            return [];
        }

        return self::keys(self::query()->whereKey($ids)->pluck((new (ChatConfig::userModel()))->getKeyName())->all());
    }

    public static function findChattable(mixed $id): ?Model
    {
        $id = self::key($id);

        return $id !== null ? self::query()->whereKey($id)->first() : null;
    }

    public static function find(mixed $id): ?Model
    {
        $model = ChatConfig::userModel();
        $id = self::key($id);

        return $id !== null ? $model::query()->find($id) : null;
    }

    /**
     * A person's key from outside (a form, an event), or null when it cannot be one: with integer
     * keys only whole numbers count, so a stray string never reaches an integer column; string keys
     * stay strings ("42" and "000123" as they are).
     */
    public static function key(mixed $id): int|string|null
    {
        return Keys::forModel(ChatConfig::userModel(), $id);
    }

    /**
     * @param iterable<mixed> $ids
     *
     * @return list<int|string>
     */
    public static function keys(iterable $ids): array
    {
        $keyType = (new (ChatConfig::userModel()))->getKeyType();
        $keys = [];

        foreach ($ids as $id) {
            $key = Keys::forType($keyType, $id);

            if ($key !== null) {
                $keys[(string) $key] = $key;
            }
        }

        return array_values($keys);
    }

    /**
     * The key that names a person's private channel.
     */
    public static function broadcastKey(Model $user): string
    {
        $attribute = ChatConfig::userBroadcastKey();

        return (string) ($attribute !== null ? $user->getAttribute($attribute) : $user->getKey());
    }

    /**
     * @return list<string>
     */
    public static function searchColumns(): array
    {
        return ChatConfig::userSearchColumns();
    }
}
