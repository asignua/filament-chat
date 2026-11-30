<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Workbench\Database\Factories\UserFactory;

/**
 * The suite runs with integer keys, and with UUID keys when FILAMENT_CHAT_TEST_USER_KEY=uuid
 * (HasUuids is always used; uniqueIds() switches it on only then).
 *
 * @property int|string $id
 * @property string $name
 * @property string $email
 * @property bool $is_active
 */
class User extends Authenticatable implements FilamentUser, HasTenants
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasUuids;
    use Notifiable;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    public static function usesUuidKeys(): bool
    {
        return getenv('FILAMENT_CHAT_TEST_USER_KEY') === 'uuid';
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return self::usesUuidKeys() ? [$this->getKeyName()] : [];
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'password' => 'hashed'];
    }

    /**
     * Volunteers ("Vol…") are kept out of the admin panel (the multi-panel tests).
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_active && ($panel->getId() !== 'admin' || !str_starts_with((string) $this->name, 'Vol'));
    }

    /**
     * @return BelongsToMany<Team, $this>
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class);
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->teams;
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->teams()->whereKey($tenant->getKey())->exists();
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }
}
