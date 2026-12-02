<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Support\References\ReferenceRegistry;
use Closure;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The chat of one panel: what the plugin registered on it — its fluent settings, closures, record types and
 * window hooks. Kept in ChatManager (one per chat panel), so two panels never share them; a detached one
 * (`$panelId` null) stands for code that runs before or without any chat panel and reads the global config.
 */
final class PanelChat
{
    /**
     * The plugin's setters: dotted key under `filament-chat.` → value; what is not here comes from the config.
     *
     * @var array<string, mixed>
     */
    public array $settings = [];

    /** @var (Closure(Builder<Model>): mixed)|null */
    public ?Closure $modifyUsersQueryUsing = null;

    /** @var (Closure(Model): string)|null */
    public ?Closure $userNameUsing = null;

    /** @var (Closure(Model): ?string)|null */
    public ?Closure $avatarUsing = null;

    /** @var (Closure(Model, ?Model, ?Conversation=): bool)|null */
    public ?Closure $hidePresenceUsing = null;

    /** @var (Closure(): mixed)|null the current tenant, for apps with their own tenancy (stancl…) */
    public ?Closure $resolveTenantUsing = null;

    /** @var (Closure(Builder<Model>, mixed): mixed)|null narrows the people query to the tenant's members */
    public ?Closure $tenantUsersUsing = null;

    /** @var (Closure(Model, string): bool)|null may the person listen on this tenant's channel */
    public ?Closure $authorizeTenantChannelUsing = null;

    /** @var (Closure(): bool)|null true — the chat is closed in this panel for this request */
    public ?Closure $closedUsing = null;

    public function __construct(
        public ?string $panelId,
        public ?FilamentChatPlugin $plugin = null,
        public ReferenceRegistry $references = new ReferenceRegistry,
        public readonly ChatHooks $hooks = new ChatHooks,
    ) {}

    /**
     * The panel this chat is on; null — detached, or the panel is not (or no longer) registered.
     */
    public function panel(): ?Panel
    {
        return $this->panelId !== null ? Filament::getPanel($this->panelId, isStrict: false) : null;
    }

    /**
     * A setting of this panel's plugin, else `config("filament-chat.$key")`.
     */
    public function setting(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->settings) ? $this->settings[$key] : config('filament-chat.'.$key, $default);
    }

    /**
     * What this panel's conversations are separated by: null — no tenancy; the panel's tenant model class;
     * 'custom' — the plugin's own resolver (`->resolveTenantUsing()`).
     */
    public function tenancySignature(): ?string
    {
        $enabled = $this->setting('tenancy.enabled');

        if ($enabled !== null && !(bool) $enabled) {
            return null;
        }

        if ($this->resolveTenantUsing !== null) {
            return 'custom';
        }

        $panel = $this->panel();

        return $panel?->hasTenancy() ? $panel->getTenantModel() : null;
    }
}
