<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Models\MessageReaction;
use Asignua\FilamentChat\Models\Participant;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

/**
 * Typed access to config/filament-chat.php. The plugin's fluent setters override
 * the same keys for their panel (kept in ChatManager, see self::get()), so this is
 * the one place every setting is read from.
 */
final class ChatConfig
{
    /** Broadcasters that deliver to the browser (the rest — log, null — do not). */
    public const array SOCKET_BROADCASTERS = ['reverb', 'pusher', 'ably'];

    public const string ECHO_PLUGIN = 'plugin';

    public const string ECHO_FILAMENT = 'filament';

    public const string ECHO_HOST = 'host';

    /**
     * A setting of the chat panel of the moment: what its plugin set, else `config("filament-chat.$key")`.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return app(ChatManager::class)->state()->setting($key, $default);
    }

    /**
     * @return class-string<Conversation>
     */
    public static function conversationModel(): string
    {
        /** @var class-string<Conversation> */
        return config('filament-chat.models.conversation', Conversation::class);
    }

    /**
     * @return class-string<Participant>
     */
    public static function participantModel(): string
    {
        /** @var class-string<Participant> */
        return config('filament-chat.models.participant', Participant::class);
    }

    /**
     * @return class-string<Message>
     */
    public static function messageModel(): string
    {
        /** @var class-string<Message> */
        return config('filament-chat.models.message', Message::class);
    }

    /**
     * @return class-string<MessageReaction>
     */
    public static function reactionModel(): string
    {
        /** @var class-string<MessageReaction> */
        return config('filament-chat.models.reaction', MessageReaction::class);
    }

    /**
     * The Livewire component mounted as the chat window — ChatWindow or its subclass.
     *
     * @return class-string<ChatWindow>
     */
    public static function windowComponent(): string
    {
        $class = self::get('ui.window_component') ?: ChatWindow::class;

        if (!is_string($class) || !is_a($class, ChatWindow::class, true)) {
            throw new InvalidArgumentException('filament-chat.ui.window_component must be '.ChatWindow::class.' or a subclass of it.');
        }

        return $class;
    }

    public static function table(string $key): string
    {
        return (string) config('filament-chat.tables.'.$key);
    }

    // --- Users -----------------------------------------------------------------

    /**
     * @return class-string<Model>
     */
    public static function userModel(): string
    {
        /** @var class-string<Model> */
        return config('filament-chat.users.model') ?? config('auth.providers.users.model');
    }

    public static function userNameAttribute(): ?string
    {
        return self::nonEmptyString(config('filament-chat.users.name_attribute'));
    }

    /**
     * @return list<string>
     */
    public static function userSearchColumns(): array
    {
        return self::stringList(config('filament-chat.users.search_columns', ['name']));
    }

    public static function userBroadcastKey(): ?string
    {
        return self::nonEmptyString(config('filament-chat.users.broadcast_key'));
    }

    // --- Features --------------------------------------------------------------

    public static function groups(): bool
    {
        return (bool) self::get('features.groups', true);
    }

    public static function reactions(): bool
    {
        return (bool) self::get('features.reactions', true);
    }

    public static function mentions(): bool
    {
        return (bool) self::get('features.mentions', true);
    }

    public static function avatars(): bool
    {
        return (bool) self::get('features.avatars', true);
    }

    /**
     * Replies are on in the config and the reply migration has been run.
     */
    public static function mute(): bool
    {
        return (bool) self::get('features.mute', true) && self::muteAvailable();
    }

    public static function replies(): bool
    {
        return (bool) self::get('features.replies', true) && self::repliesAvailable();
    }

    /**
     * Whether the messages table has the `reply_to_id` column. A host that
     * updated from 1.1 without running the new migration keeps a working
     * chat — only replies stay off. Checked once per application instance.
     */
    public static function repliesAvailable(): bool
    {
        $manager = app(ChatManager::class);

        if ($manager->replyColumn === null) {
            $model = self::messageModel();
            $manager->replyColumn = (new $model)->getConnection()->getSchemaBuilder()
                ->hasColumn(self::table('messages'), 'reply_to_id');
        }

        return $manager->replyColumn;
    }

    /**
     * Whether the messages table has the `system` column (1.16) — system messages need it. Checked once per
     * application instance.
     */
    public static function systemMessagesAvailable(): bool
    {
        $manager = app(ChatManager::class);

        if ($manager->systemColumn === null) {
            $model = self::messageModel();
            $manager->systemColumn = (new $model)->getConnection()->getSchemaBuilder()
                ->hasColumn(self::table('messages'), 'system');
        }

        return $manager->systemColumn;
    }

    /**
     * Whether the messages table has the `agent` column (1.23) — agent messages need it. Checked once per
     * application instance.
     */
    public static function agentMessagesAvailable(): bool
    {
        $manager = app(ChatManager::class);

        if ($manager->agentColumn === null) {
            $model = self::messageModel();
            $manager->agentColumn = (new $model)->getConnection()->getSchemaBuilder()
                ->hasColumn(self::table('messages'), 'agent');
        }

        return $manager->agentColumn;
    }

    /**
     * Whether the participants table has the `last_read_at` column (1.5). Without it the read pointer moves as
     * before, only the time is not kept. Checked once per application instance.
     */
    public static function readTimeAvailable(): bool
    {
        $manager = app(ChatManager::class);

        if ($manager->readTimeColumn === null) {
            $model = self::messageModel();
            $manager->readTimeColumn = (new $model)->getConnection()->getSchemaBuilder()
                ->hasColumn(self::table('participants'), 'last_read_at');
        }

        return $manager->readTimeColumn;
    }

    /**
     * Whether `reference_id` is a string column (1.11), so records with UUID / ULID keys can be referenced.
     * Installs from 1.11 on have it; older ones after the `change_reference_id_to_string…` migration.
     * Without it such records are simply not offered. Checked once per application instance.
     */
    public static function stringReferencesAvailable(): bool
    {
        $manager = app(ChatManager::class);

        if ($manager->stringReferences === null) {
            try {
                $model = self::messageModel();
                $type = (new $model)->getConnection()->getSchemaBuilder()->getColumnType(self::table('messages'), 'reference_id');
                $manager->stringReferences = in_array(strtolower($type), ['string', 'varchar', 'char', 'text', 'nvarchar', 'character varying'], true);
            } catch (Throwable) {
                $manager->stringReferences = false;
            }
        }

        return $manager->stringReferences;
    }

    /**
     * Whether the participants table has the `muted_at` column (1.11). Without it nobody can mute a
     * conversation and everything works as before. Checked once per application instance.
     */
    public static function muteAvailable(): bool
    {
        $manager = app(ChatManager::class);

        if ($manager->muteColumn === null) {
            $model = self::participantModel();
            $manager->muteColumn = (new $model)->getConnection()->getSchemaBuilder()
                ->hasColumn(self::table('participants'), 'muted_at');
        }

        return $manager->muteColumn;
    }

    /**
     * Whether the conversations table has the `panel_id` column (1.12). Only conversations scoped by panel need it;
     * without it nothing is narrowed by panel. Checked once per application instance.
     */
    public static function panelsAvailable(): bool
    {
        $manager = app(ChatManager::class);

        if ($manager->panelColumn === null) {
            $model = self::conversationModel();
            $manager->panelColumn = (new $model)->getConnection()->getSchemaBuilder()
                ->hasColumn(self::table('conversations'), 'panel_id');
        }

        return $manager->panelColumn;
    }

    /**
     * Whether the conversations table has the subject columns (1.12). Only record conversations need them; without
     * them none can be created. Checked once per application instance.
     */
    public static function subjectsAvailable(): bool
    {
        $manager = app(ChatManager::class);

        if ($manager->subjectColumns === null) {
            $model = self::conversationModel();
            $manager->subjectColumns = (new $model)->getConnection()->getSchemaBuilder()
                ->hasColumns(self::table('conversations'), ['subject_type', 'subject_id', 'subject_key']);
        }

        return $manager->subjectColumns;
    }

    // --- Presence ---------------------------------------------------------------

    public static function presence(): bool
    {
        return (bool) self::get('presence.enabled', true);
    }

    /**
     * The presences migration has been run — checked once per application instance.
     */
    public static function presenceAvailable(): bool
    {
        $manager = app(ChatManager::class);

        if ($manager->presenceTable === null) {
            // The dock asks on every panel page. A table that exists keeps existing, so "yes" is remembered
            // across requests (clear the cache if you ever drop the table); "no" is rechecked each request,
            // so running the migration takes effect at once.
            $key = 'filament-chat:presence-table:'.self::presenceTable();

            try {
                $manager->presenceTable = Cache::get($key) === true;

                if (!$manager->presenceTable) {
                    $model = self::participantModel();
                    $manager->presenceTable = (new $model)->getConnection()->getSchemaBuilder()->hasTable(self::presenceTable());

                    if ($manager->presenceTable) {
                        Cache::forever($key, true);
                    }
                }
            } catch (Throwable) {
                $manager->presenceTable = false;
            }
        }

        return $manager->presenceTable;
    }

    public static function presenceTable(): string
    {
        return (string) config('filament-chat.tables.presences', 'chat_presences');
    }

    /**
     * Seconds after the last sign of life a person still counts as online.
     */
    public static function presenceOnlineSeconds(): int
    {
        return max(1, (int) self::get('presence.online_seconds', 90));
    }

    /**
     * At most one write per person per this many seconds.
     */
    public static function presenceHeartbeat(): int
    {
        return max(1, (int) self::get('presence.heartbeat_seconds', 30));
    }

    public static function readReceipts(): bool
    {
        return (bool) self::get('features.read_receipts', true);
    }

    public static function editingEnabled(): bool
    {
        return (bool) self::get('features.editing.enabled', true);
    }

    /**
     * Minutes after sending a message can still be edited; null — any time.
     */
    public static function editingWindow(): ?int
    {
        $window = self::get('features.editing.window');

        return is_numeric($window) ? max(0, (int) $window) : null;
    }

    // --- Messages --------------------------------------------------------------

    public static function pageSize(): int
    {
        return max(1, (int) config('filament-chat.messages.page_size', 30));
    }

    public static function maxLength(): int
    {
        return max(1, (int) config('filament-chat.messages.max_length', 5000));
    }

    /**
     * The locales a system message's text is stored in besides the app's, for search (`messages.system_locales`).
     *
     * @return list<string>
     */
    public static function systemLocales(): array
    {
        $locales = config('filament-chat.messages.system_locales', []);

        return is_array($locales) ? array_values(array_unique(array_filter($locales, fn (mixed $locale): bool => is_string($locale) && $locale !== ''))) : [];
    }

    // --- References ------------------------------------------------------------

    public static function referencesEnabled(): bool
    {
        return (bool) config('filament-chat.references.enabled', true);
    }

    /**
     * How references are authorised: 'policy', 'resource' or null (no check).
     */
    public static function referenceAuthorization(): ?string
    {
        $mode = self::get('references.authorize', 'policy');

        return in_array($mode, ['policy', 'resource'], true) ? $mode : null;
    }

    public static function allResources(): bool
    {
        return (bool) config('filament-chat.references.all_resources', false);
    }

    /**
     * @return list<class-string<resource>>
     */
    public static function exceptResources(): array
    {
        /** @var list<class-string<resource>> */
        return self::stringList(config('filament-chat.references.except', []));
    }

    // --- Real-time -------------------------------------------------------------

    public static function realtime(): bool
    {
        $enabled = self::get('realtime.enabled');

        if (is_bool($enabled)) {
            return $enabled;
        }

        // env() gives strings: "true" / "false" / "".
        if (is_string($enabled) && $enabled !== '') {
            return filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
        }

        return in_array(self::broadcaster(), self::SOCKET_BROADCASTERS, true);
    }

    /**
     * The broadcasting connection events go through; null — the default one.
     */
    public static function broadcastConnection(): ?string
    {
        return self::nonEmptyString(config('filament-chat.realtime.connection'));
    }

    /**
     * The driver behind that connection (reverb, pusher, ably, log, null…).
     */
    public static function broadcaster(): ?string
    {
        $connection = self::broadcastConnection() ?? config('broadcasting.default');

        if (!is_string($connection)) {
            return null;
        }

        return self::nonEmptyString(config('broadcasting.connections.'.$connection.'.driver'))
            ?? $connection;
    }

    public static function echoSource(): string
    {
        $source = config('filament-chat.realtime.echo', self::ECHO_PLUGIN);

        return in_array($source, [self::ECHO_PLUGIN, self::ECHO_FILAMENT, self::ECHO_HOST], true)
            ? $source
            : self::ECHO_PLUGIN;
    }

    public static function registerAuthRoute(): bool
    {
        return (bool) config('filament-chat.realtime.register_auth_route', true);
    }

    /**
     * Echo options for the browser when the plugin brings Echo itself: the
     * connection's key, and where the browser connects (`realtime.client`,
     * then the connection's own host settings; empty — the page's own host).
     *
     * @return array{broadcaster: string, key: string, cluster: string|null, host: string|null, port: int|null, scheme: string|null}
     */
    public static function echoOptions(): array
    {
        $connection = self::broadcastConnection() ?? (string) config('broadcasting.default');
        $settings = config('broadcasting.connections.'.$connection);
        $settings = is_array($settings) ? $settings : [];
        $options = is_array($settings['options'] ?? null) ? $settings['options'] : [];
        $client = self::clientAddress();
        $driver = self::broadcaster() ?? 'reverb';

        return [
            'broadcaster' => $driver === 'reverb' ? 'reverb' : 'pusher',
            'key' => (string) ($settings['key'] ?? ''),
            'cluster' => self::nonEmptyString($options['cluster'] ?? null),
            'host' => $client['host'],
            'port' => $client['port'],
            'scheme' => $client['scheme'],
        ];
    }

    /**
     * Where the BROWSER reaches the websocket server. Per field, the first that is set wins:
     * the plugin's own `realtime.client.*` (env FILAMENT_CHAT_WS_*; the config falls back to Laravel's
     * `VITE_REVERB_HOST/PORT/SCHEME`), then Filament's own Echo config (`filament.broadcasting.echo`:
     * wsHost, wsPort/wssPort, forceTLS), else null (the page's own host, protocol and default port).
     *
     * @return array{host: string|null, port: int|null, scheme: string|null}
     */
    public static function clientAddress(): array
    {
        $client = config('filament-chat.realtime.client');
        $client = is_array($client) ? $client : [];
        $echo = config('filament.broadcasting.echo');
        $echo = is_array($echo) ? $echo : [];

        $host = self::nonEmptyString($client['host'] ?? null) ?? self::nonEmptyString($echo['wsHost'] ?? null);

        $scheme = self::nonEmptyString($client['scheme'] ?? null);

        if ($scheme === null && isset($echo['forceTLS'])) {
            $scheme = filter_var($echo['forceTLS'], FILTER_VALIDATE_BOOLEAN) ? 'https' : 'http';
        }

        $port = $client['port'] ?? null;

        if (!is_numeric($port)) {
            $own = $scheme === 'https' ? [$echo['wssPort'] ?? null, $echo['wsPort'] ?? null] : [$echo['wsPort'] ?? null, $echo['wssPort'] ?? null];
            $port = null;

            foreach ($own as $candidate) {
                if (is_numeric($candidate)) {
                    $port = $candidate;

                    break;
                }
            }
        }

        return ['host' => $host, 'port' => is_numeric($port) ? (int) $port : null, 'scheme' => $scheme];
    }

    // --- Polling & notifications ------------------------------------------------

    public static function polling(): int
    {
        return max(1, (int) config('filament-chat.polling.conversation', 15));
    }

    public static function badgePolling(): int
    {
        return max(1, (int) config('filament-chat.polling.badge', 60));
    }

    public static function databaseNotifications(): bool
    {
        return (bool) config('filament-chat.notifications.database', true);
    }

    public static function toasts(): bool
    {
        return (bool) config('filament-chat.notifications.toasts', true);
    }

    // --- Interface -------------------------------------------------------------

    public static function dock(): bool
    {
        return (bool) self::get('ui.dock', true);
    }

    public static function pinnable(): bool
    {
        return (bool) self::get('ui.pinnable', true);
    }

    public static function tabBadge(): bool
    {
        return (bool) self::get('ui.tab_badge', true);
    }

    public static function color(): string
    {
        return self::nonEmptyString(self::get('ui.color')) ?? 'primary';
    }

    /**
     * The chat page's slug on that panel; null — the panel of the moment.
     */
    public static function slug(?string $panelId = null): string
    {
        $manager = app(ChatManager::class);
        $state = ($panelId !== null ? $manager->for($panelId) : null) ?? $manager->state();

        return self::nonEmptyString($state->setting('ui.slug')) ?? 'chat';
    }

    /**
     * The panels links built outside a panel (bell, mail, digest) prefer, in order (`panels.home`); the rest follow
     * in registration order.
     *
     * @return list<string>
     */
    public static function homePanels(): array
    {
        return self::stringList(config('filament-chat.panels.home'));
    }

    public static function navigationGroup(): ?string
    {
        return self::nonEmptyString(config('filament-chat.ui.navigation.group'));
    }

    public static function navigationSort(): ?int
    {
        $sort = self::get('ui.navigation.sort', 90);

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function navigationIcon(): ?string
    {
        return self::nonEmptyString(config('filament-chat.ui.navigation.icon'));
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
