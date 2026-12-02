<?php

declare(strict_types=1);

namespace Asignua\FilamentChat;

use Asignua\FilamentChat\Enums\ChatHook;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatHooks;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\References\AllResources;
use Asignua\FilamentChat\Support\References\ReferenceType;
use Asignua\FilamentChat\Support\Tenancy;
use BackedEnum;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\Support\Facades\FilamentAsset;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use UnitEnum;

/**
 * Team chat for a Filament panel.
 *
 *     ->plugin(FilamentChatPlugin::make()
 *         ->users(fn (Builder $query) => $query->where('is_active', true))
 *         ->references([ReferenceType::resource(OrderResource::class)]))
 *
 * Every setter overrides the matching key of config/filament-chat.php for this
 * panel only (ChatManager keeps it per panel, config() is not touched); what is
 * not set here comes from the config. Closures live here only (config must stay
 * cacheable).
 */
class FilamentChatPlugin implements Plugin
{
    public const string ID = 'filament-chat';

    /** @var (Closure(Builder<Model>): mixed)|null */
    protected ?Closure $users = null;

    /** @var (Closure(Model): string)|null */
    protected ?Closure $userName = null;

    /** @var (Closure(Model): ?string)|null */
    protected ?Closure $avatarUrl = null;

    /** @var (Closure(Model, ?Model, ?Conversation=): bool)|null */
    protected ?Closure $hidePresence = null;

    /** @var (Closure(): bool)|null */
    protected ?Closure $closed = null;

    /** @var (Closure(): list<AllResources|ReferenceType>)|list<AllResources|ReferenceType> */
    protected array|Closure $references = [];

    /** @var (Closure(): mixed)|null */
    protected ?Closure $resolveTenant = null;

    /** @var (Closure(Builder<Model>, mixed): mixed)|null */
    protected ?Closure $tenantUsers = null;

    /** @var (Closure(Model, string): bool)|null */
    protected ?Closure $authorizeTenantChannel = null;

    protected string|BackedEnum|Closure|null $navigationIcon = null;

    /** Whether navigationIcon() was called — then null means no icon, not the default one. */
    protected bool $navigationIconSet = false;

    /** @var array<int|string, int|string>|Closure|string|null */
    protected string|array|Closure|null $navigationBadgeColor = null;

    protected string|UnitEnum|Closure|null $navigationGroup = null;

    /**
     * Config overrides collected by the setters: dotted key under `filament-chat.` → value.
     *
     * @var array<string, mixed>
     */
    protected array $config = [];

    protected ?ChatHooks $hooks = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static */
        return filament(static::ID);
    }

    public function getId(): string
    {
        return static::ID;
    }

    /**
     * Narrow down who can be written to and added to groups.
     *
     * @param Closure(Builder<Model>): mixed $query
     */
    public function users(Closure $query): static
    {
        $this->users = $query;

        return $this;
    }

    /**
     * How a person is called in the chat. Default: users.name_attribute, then
     * Filament's HasName, then `name`.
     *
     * @param Closure(Model): string $name
     */
    public function userName(Closure $name): static
    {
        $this->userName = $name;

        return $this;
    }

    /**
     * Record types a message can point at: explicit types and/or
     * ReferenceType::allResources()->except([...]).
     *
     * @param (Closure(): list<AllResources|ReferenceType>)|list<AllResources|ReferenceType> $references
     */
    public function references(array|Closure $references): static
    {
        $this->references = $references;

        return $this;
    }

    /**
     * Who may see a referenced record: 'policy', 'resource' or false.
     */
    public function authorizeReferences(string|false $mode): static
    {
        return $this->set('references.authorize', $mode);
    }

    public function groups(bool $condition = true): static
    {
        return $this->set('features.groups', $condition);
    }

    public function reactions(bool $condition = true): static
    {
        return $this->set('features.reactions', $condition);
    }

    public function mentions(bool $condition = true): static
    {
        return $this->set('features.mentions', $condition);
    }

    public function readReceipts(bool $condition = true): static
    {
        return $this->set('features.read_receipts', $condition);
    }

    public function avatars(bool $condition = true): static
    {
        return $this->set('features.avatars', $condition);
    }

    public function replies(bool $condition = true): static
    {
        return $this->set('features.replies', $condition);
    }

    /**
     * Each person can mute a conversation (on by default; needs the `add_muted_at…` migration).
     */
    public function mute(bool $condition = true): static
    {
        return $this->set('features.mute', $condition);
    }

    /**
     * "Online" dots and "last seen" (on by default; off — nothing is shown or recorded).
     */
    public function presence(bool $condition = true): static
    {
        return $this->set('presence.enabled', $condition);
    }

    /**
     * Seconds after the last heartbeat a person still counts as online.
     */
    public function presenceOnlineSeconds(int $seconds): static
    {
        return $this->set('presence.online_seconds', $seconds);
    }

    /**
     * At most one presence write per person per this many seconds (keep online_seconds above the real interval).
     */
    public function presenceHeartbeatSeconds(int $seconds): static
    {
        return $this->set('presence.heartbeat_seconds', $seconds);
    }

    /**
     * Privacy: hide a person's presence from a viewer. Gets the person shown, the viewer and, where known, the conversation they are shown in;
     * true — no dot and no "last seen" for them.
     *
     * @param Closure(Model, ?Model, ?Conversation=): bool $hide
     */
    public function hidePresenceUsing(Closure $hide): static
    {
        $this->hidePresence = $hide;

        return $this;
    }

    /**
     * Close the chat in this panel for the current request — e.g. while an admin acts in it on someone's behalf:
     * fn (): bool, asked on each request. While it says true the navigation item is gone, the page answers 403, the dock,
     * the top-bar button and the real-time listener are not rendered, the chat's Livewire components refuse their requests
     * and the person's broadcast channels are refused; add-ons refuse theirs (Chat Pro: file downloads, typing).
     * Outside any panel (broadcast auth, a download) the chat counts as closed when any chat panel's closure says so.
     *
     * @param (Closure(): bool)|null $closed
     */
    public function closedUsing(?Closure $closed): static
    {
        $this->closed = $closed;

        return $this;
    }

    /**
     * Multi-tenancy: conversations, people, unread counters, presence and the real-time channels are kept per tenant.
     * Automatic when the panel has `->tenant(...)`; `->tenantScoped(false)` opts out, `->tenantScoped()` turns it on
     * for a tenancy the panel does not know (with {@see self::resolveTenantUsing()}). Needs the
     * `add_tenant_to_filament_chat_conversations` migration.
     */
    public function tenantScoped(bool $condition = true): static
    {
        return $this->set('tenancy.enabled', $condition);
    }

    /**
     * The current tenant, for an app with its own tenancy (stancl/tenancy: `fn () => tenant()`). A model, or a plain
     * key. Default: `Filament::getTenant()`. Giving it turns scoping on.
     *
     * @param Closure(): mixed $tenant
     */
    public function resolveTenantUsing(Closure $tenant): static
    {
        $this->resolveTenant = $tenant;

        return $this;
    }

    /**
     * Who belongs to a tenant, as a users query: `fn ($query, $tenant) => $query->whereBelongsTo($tenant)`. Default:
     * the tenant's `members` relation (`tenancy.members_relation`), else Filament's `canAccessTenant()` per user.
     *
     * @param Closure(Builder<Model>, mixed): mixed $users
     */
    public function tenantUsers(Closure $users): static
    {
        $this->tenantUsers = $users;

        return $this;
    }

    /**
     * May the person listen on the real-time channel of a tenant (its segment: see `Tenancy::channelKey()`)? Default:
     * the panel's tenant model + `canAccessTenant()`; with your own tenancy give this to check the person
     * belongs to the tenant (without it the channel — which carries only the person's own events — is left open).
     *
     * @param Closure(Model, string): bool $authorize
     */
    public function authorizeTenantChannelUsing(Closure $authorize): static
    {
        $this->authorizeTenantChannel = $authorize;

        return $this;
    }

    /**
     * A person's avatar URL; null — initials. Default: Filament's avatar provider.
     *
     * @param Closure(Model): ?string $url
     */
    public function avatarUsing(Closure $url): static
    {
        $this->avatarUrl = $url;

        return $this;
    }

    /**
     * Authors may edit their messages; `$window` — minutes after sending (null — any time).
     */
    public function editing(bool $condition = true, ?int $window = null): static
    {
        return $this->set('features.editing.enabled', $condition)->set('features.editing.window', $window);
    }

    /**
     * Real-time delivery over a websocket (true) or polling (false).
     */
    public function realtime(bool $condition = true): static
    {
        return $this->set('realtime.enabled', $condition);
    }

    /**
     * The top-bar button with a slide-over.
     */
    public function dock(bool $condition = true): static
    {
        return $this->set('ui.dock', $condition);
    }

    /**
     * "Pin" the slide-over as a split screen on wide screens.
     */
    public function pinnable(bool $condition = true): static
    {
        return $this->set('ui.pinnable', $condition);
    }

    /**
     * Unread count in the browser tab title and favicon.
     */
    public function tabBadge(bool $condition = true): static
    {
        return $this->set('ui.tab_badge', $condition);
    }

    /**
     * Accent colour of group avatars and author names (a Filament colour name).
     */
    public function color(string $color): static
    {
        return $this->set('ui.color', $color);
    }

    public function slug(string $slug): static
    {
        return $this->set('ui.slug', $slug);
    }

    /**
     * Mount your own subclass of ChatWindow everywhere the window appears (the page and the
     * slide-over) — the way an extension overrides canSendWithoutBody(), modifyMessagesQuery() …
     *
     * @param string $component a ChatWindow subclass
     */
    public function windowComponent(string $component): static
    {
        if (!is_a($component, ChatWindow::class, true)) {
            throw new InvalidArgumentException($component.' must be '.ChatWindow::class.' or a subclass of it.');
        }

        return $this->set('ui.window_component', $component);
    }

    /**
     * Add markup to a named place of the chat window. The closure gets the ChatWindow component
     * (so `wire:click` in the markup reaches its methods) and a context array — `conversation`
     * and, for the message hooks, `message` and `mine`; it returns Htmlable, a View, an HTML
     * string (trusted — escape with e()) or null. Several closures per place run in order.
     *
     * @param Closure(ChatWindow, array<string, mixed>): (Htmlable|Renderable|string|null) $render
     */
    public function renderHook(ChatHook $hook, Closure $render): static
    {
        $this->getHooks()->register($hook, $render);

        return $this;
    }

    /**
     * The window hooks of this plugin — handed to its panel's chat on register().
     */
    public function getHooks(): ChatHooks
    {
        return $this->hooks ??= new ChatHooks;
    }

    /**
     * What the setters collected: dotted key under `filament-chat.` → value.
     *
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        return $this->config;
    }

    /**
     * The closures given to the setters, by the PanelChat property they fill.
     *
     * @internal read by ChatManager::register()
     *
     * @return array{modifyUsersQueryUsing: (Closure(Builder<Model>): mixed)|null, userNameUsing: (Closure(Model): string)|null, avatarUsing: (Closure(Model): ?string)|null, hidePresenceUsing: (Closure(Model, ?Model, ?Conversation=): bool)|null, resolveTenantUsing: (Closure(): mixed)|null, tenantUsersUsing: (Closure(Builder<Model>, mixed): mixed)|null, authorizeTenantChannelUsing: (Closure(Model, string): bool)|null, closedUsing: (Closure(): bool)|null}
     */
    public function getClosures(): array
    {
        return [
            'modifyUsersQueryUsing' => $this->users,
            'userNameUsing' => $this->userName,
            'avatarUsing' => $this->avatarUrl,
            'hidePresenceUsing' => $this->hidePresence,
            'resolveTenantUsing' => $this->resolveTenant,
            'tenantUsersUsing' => $this->tenantUsers,
            'authorizeTenantChannelUsing' => $this->authorizeTenantChannel,
            'closedUsing' => $this->closed,
        ];
    }

    /**
     * The record types given to references(), resolved.
     *
     * @internal read by ChatManager::register()
     *
     * @return list<AllResources|ReferenceType>
     */
    public function getReferences(): array
    {
        return value($this->references);
    }

    public function navigationIcon(string|BackedEnum|Closure|null $icon): static
    {
        $this->navigationIcon = $icon;
        $this->navigationIconSet = true;

        return $this;
    }

    /**
     * The colour of the unread badge in the navigation (`danger` by default): a Filament colour name or palette;
     * a closure is resolved per request.
     *
     * @param array<int|string, int|string>|Closure|string|null $color
     */
    public function navigationBadgeColor(string|array|Closure|null $color): static
    {
        $this->navigationBadgeColor = $color;

        return $this;
    }

    /**
     * @return array<int|string, int|string>|string
     */
    public function getNavigationBadgeColor(): string|array
    {
        $color = value($this->navigationBadgeColor);

        return is_string($color) && $color !== '' || is_array($color) && $color !== [] ? $color : 'danger';
    }

    /**
     * A closure is resolved per request — e.g. a translated group name.
     */
    public function navigationGroup(string|UnitEnum|Closure|null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function navigationSort(?int $sort): static
    {
        return $this->set('ui.navigation.sort', $sort);
    }

    public function getNavigationIcon(): string|BackedEnum|null
    {
        $icon = value($this->navigationIcon);

        return is_string($icon) && $icon !== '' || $icon instanceof BackedEnum ? $icon : ChatConfig::navigationIcon();
    }

    /**
     * False after navigationIcon(null) (or ''): the navigation item has no icon at all.
     */
    public function hasNavigationIcon(): bool
    {
        $icon = value($this->navigationIcon);

        return !$this->navigationIconSet || ($icon !== null && $icon !== '');
    }

    public function getNavigationGroup(): string|UnitEnum|null
    {
        $group = value($this->navigationGroup);

        return is_string($group) || $group instanceof UnitEnum ? $group : ChatConfig::navigationGroup();
    }

    public function register(Panel $panel): void
    {
        $manager = app(ChatManager::class);
        // The same panel again (a re-registration): only its settings are replaced — the page and the
        // render hooks are already on it.
        $again = $manager->for($panel->getId()) !== null;

        if ($manager->register($panel, $this) === null || $again) {
            return;
        }

        $panel->pages([Chat::class]);

        $panel
            // After the panel's theme, not before it as auto-loaded plugin assets are: a
            // custom theme compiles the same utilities (`.bg-white`), and with equal
            // specificity the later file wins — the theme would beat our `dark:` variants.
            // Ours sit under `.fchat-scope`, so being later cannot hurt the host's own pages.
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn (): string => '<link rel="stylesheet" href="'
                .e(FilamentAsset::getStyleHref(FilamentChatServiceProvider::STYLESHEET, FilamentChatServiceProvider::PACKAGE)).'" />')
            ->renderHook(PanelsRenderHook::HEAD_START, fn (): string => !self::off() && ChatConfig::dock() && ChatConfig::pinnable() ? view('filament-chat::hooks.pinned')->render() : '')
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => !self::off() && ChatConfig::tabBadge() ? view('filament-chat::hooks.tab-badge')->render() : '')
            ->renderHook(PanelsRenderHook::SCRIPTS_AFTER, fn (): string => self::off() ? '' : view('filament-chat::hooks.echo')->render())
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn (): string => self::off() ? '' : view('filament-chat::hooks.dock-button', ['dock' => ChatConfig::dock()])->render())
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => !self::off() && ChatConfig::dock() ? view('filament-chat::hooks.dock-panel', ['pinnable' => ChatConfig::pinnable()])->render() : '');
    }

    public function boot(Panel $panel): void {}

    /**
     * Nothing of the chat is rendered: no tenant resolves (fail-closed tenancy) or the panel's closedUsing() says so.
     */
    private static function off(): bool
    {
        return Tenancy::closed() || app(ChatManager::class)->closed();
    }

    protected function set(string $key, mixed $value): static
    {
        $this->config[$key] = $value;

        return $this;
    }
}
