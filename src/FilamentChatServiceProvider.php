<?php

declare(strict_types=1);

namespace Asignua\FilamentChat;

use Asignua\FilamentChat\Commands\InstallCommand;
use Asignua\FilamentChat\Events\ChatUpdated;
use Asignua\FilamentChat\Livewire\ChatDock;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Policies\ConversationPolicy;
use Asignua\FilamentChat\Policies\MessagePolicy;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Repositories\MessageRepository;
use Asignua\FilamentChat\Repositories\ReactionRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\AgentProfiles;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Presence;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Support\Tenancy;
use Filament\PanelRegistry;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class FilamentChatServiceProvider extends PackageServiceProvider
{
    public static string $name = 'filament-chat';

    public const string PACKAGE = 'asignua/filament-chat';

    /** Migration stubs, in the order they run (the installer publishes the missing ones). */
    public const array MIGRATIONS = ['create_filament_chat_tables', 'add_reply_to_filament_chat_messages', 'add_last_read_at_to_filament_chat_participants', 'create_filament_chat_presences_table', 'add_tenant_to_filament_chat_conversations', 'change_reference_id_to_string_on_filament_chat_messages', 'add_muted_at_to_filament_chat_participants', 'add_panel_to_filament_chat_conversations', 'add_subject_to_filament_chat_conversations', 'add_system_to_filament_chat_messages', 'add_agent_to_filament_chat_messages'];

    public const string STYLESHEET = 'filament-chat';

    public function configurePackage(Package $package): void
    {
        $package
            ->name(static::$name)
            ->hasConfigFile()
            ->hasViews()
            ->hasTranslations()
            ->hasMigrations(self::MIGRATIONS)
            ->hasCommand(InstallCommand::class);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(ChatManager::class);
        $this->app->singleton(ConversationRepository::class);
        $this->app->singleton(MessageRepository::class);
        $this->app->singleton(ReactionRepository::class);
        $this->app->singleton(ChatService::class);
        // The records RecordAccess looked up, for one request (fresh per Octane request and queued job).
        $this->app->scoped(RecordAccess::class);
        // The agent profiles the resolver answered, for one request: a renamed agent reaches a long-lived worker.
        $this->app->scoped(AgentProfiles::class);
    }

    public function packageBooted(): void
    {
        // Published by `filament:assets`, but linked by the plugin itself after the panel's
        // theme (FilamentChatPlugin::register) — see the note there.
        FilamentAsset::register([
            Css::make(self::STYLESHEET, __DIR__.'/../resources/dist/filament-chat.css')->loadedOnRequest(),
        ], self::PACKAGE);

        Livewire::component('filament-chat.chat-window', ChatWindow::class);
        Livewire::component('filament-chat.chat-dock', ChatDock::class);

        Gate::policy(ChatConfig::conversationModel(), ConversationPolicy::class);
        Gate::policy(ChatConfig::messageModel(), MessagePolicy::class);

        // RecordAccess remembers per request which record conversations a person may not list or read: a join or a
        // leave is asked anew.
        Event::listen('eloquent.saved: '.ChatConfig::participantModel(), function (): void {
            if ($this->app->resolved(RecordAccess::class)) {
                app(RecordAccess::class)->forgetDenied();
            }
        });

        // Not here: Filament builds panels lazily (its own provider resolves the PanelRegistry, and it
        // boots after this one — alphabetically), so `->realtime()` on the plugin is applied only
        // later. Read now, the config would still say what .env says.
        $this->app->booted(function (): void {
            app(PanelRegistry::class);

            if (($warning = Presence::misconfiguration()) !== null) {
                Log::warning($warning);
            }

            if (Tenancy::enabled() && !Tenancy::columnsAvailable()) {
                Log::warning('filament-chat: tenancy is on but the conversations table has no tenant columns: run the add_tenant_to_filament_chat_conversations migration (vendor:publish --tag=filament-chat-migrations, migrate). Until then conversations are NOT separated by tenant.');
            }

            $manager = app(ChatManager::class);

            if ($manager->panelScoped() && !ChatConfig::panelsAvailable()) {
                Log::warning('filament-chat: conversations are scoped by panel but the conversations table has no panel_id column: run the add_panel_to_filament_chat_conversations migration (vendor:publish --tag=filament-chat-migrations, migrate). Until then conversations are NOT separated by panel.');
            }

            // Realtime on in any chat panel is realtime on: the channels are one set for all of them.
            if (!$manager->inAnyPanel(fn (): bool => ChatConfig::realtime())) {
                return;
            }

            // The panels' guards, not the default one: a panel on `->authGuard('admin')` has nobody on `web`.
            $guards = $manager->guards();
            $options = $guards !== [] ? ['guards' => $guards] : [];

            // A person listens only to their own channel, and only while they may chat at all
            // (an archived or deactivated account loses it with the next auth request) — in any chat panel.
            Broadcast::channel(
                ChatUpdated::CHANNEL.'{key}',
                fn (Model $user, string $key): bool => ChatUsers::broadcastKey($user) === $key && !$manager->closed() && $manager->mayChat($user),
                $options,
            );

            // The same person's channel inside a tenant: a person in two tenants hears only the one they are in.
            Broadcast::channel(
                Tenancy::CHANNEL.'{tenant}.user.{key}',
                fn (Model $user, string $tenant, string $key): bool => ChatUsers::broadcastKey($user) === $key
                    && !$manager->closed()
                    && $manager->mayChat($user)
                    && $manager->inAnyPanel(fn (): bool => Tenancy::mayListen($user, $tenant)),
                $options,
            );

            // Private channels need /broadcasting/auth; many panels never set broadcasting up.
            if (ChatConfig::registerAuthRoute() && !Route::has('broadcasting.auth')) {
                Broadcast::routes(['middleware' => ['web', $guards !== [] ? 'auth:'.implode(',', $guards) : 'auth']]);
            }
        });
    }
}
