<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

use Asignua\FilamentChat\Data\AgentAuthor;
use Asignua\FilamentChat\Enums\ChatHook;
use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Support\References\ReferenceRegistry;
use Closure;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use LogicException;

/**
 * The chat panels: one PanelChat per panel the plugin is registered on, with what its plugin handed over.
 * They are also needed outside a panel request (broadcast auth, notifications built in a service), so they
 * live in a container singleton rather than on the plugin instance. Read the panel of the moment with
 * {@see self::state()}.
 *
 * The properties below are deprecated since 1.12 (removal no earlier than 2.0): they read and write the
 * {@see self::state()} of the current panel — use `state()->…` or `for($panelId)->…`.
 *
 * @property ?FilamentChatPlugin $plugin deprecated: state()->plugin
 * @property ?string $panelId deprecated: state()->panelId
 * @property ReferenceRegistry $references deprecated: state()->references
 * @property-read ChatHooks $hooks deprecated: state()->hooks
 * @property (Closure(Builder<Model>): mixed)|null $modifyUsersQueryUsing deprecated: state()->modifyUsersQueryUsing
 * @property (Closure(Model): string)|null $userNameUsing deprecated: state()->userNameUsing
 * @property (Closure(Model): ?string)|null $avatarUsing deprecated: state()->avatarUsing
 * @property (Closure(Model, ?Model, ?Conversation=): bool)|null $hidePresenceUsing deprecated: state()->hidePresenceUsing
 * @property (Closure(): mixed)|null $resolveTenantUsing deprecated: state()->resolveTenantUsing
 * @property (Closure(Builder<Model>, mixed): mixed)|null $tenantUsersUsing deprecated: state()->tenantUsersUsing
 * @property (Closure(Model, string): bool)|null $authorizeTenantChannelUsing deprecated: state()->authorizeTenantChannelUsing
 */
final class ChatManager
{
    /** The former properties, now on PanelChat ($hooks is read-only, as it was). */
    private const array WRITABLE = [
        'plugin', 'panelId', 'references', 'modifyUsersQueryUsing', 'userNameUsing', 'avatarUsing',
        'hidePresenceUsing', 'resolveTenantUsing', 'tenantUsersUsing', 'authorizeTenantChannelUsing',
    ];

    private const array PROXIED = [...self::WRITABLE, 'hooks'];

    /**
     * Whether the messages table has `reply_to_id` — checked once per
     * application instance (see ChatConfig::repliesAvailable()); null — not yet.
     */
    public ?bool $replyColumn = null;

    /** Whether the messages table has `system` (1.16); null — not yet checked. */
    public ?bool $systemColumn = null;

    /** Whether the messages table has `agent` (1.23); null — not yet checked. */
    public ?bool $agentColumn = null;

    /** Whether the participants table has `last_read_at` (see ChatConfig::readTimeAvailable()); null — not yet. */
    public ?bool $readTimeColumn = null;

    /** Whether `reference_id` is a string column (see ChatConfig::stringReferencesAvailable()); null — not yet. */
    public ?bool $stringReferences = null;

    /** Whether the participants table has `muted_at` (see ChatConfig::muteAvailable()); null — not yet. */
    public ?bool $muteColumn = null;

    /** Whether the presences table exists (see ChatConfig::presenceAvailable()); null — not yet. */
    public ?bool $presenceTable = null;

    /** Whether the conversations table has the tenant columns (see Tenancy::columnsAvailable()); null — not yet. */
    public ?bool $tenantColumns = null;

    /** Whether the conversations table has `panel_id` (see ChatConfig::panelsAvailable()); null — not yet. */
    public ?bool $panelColumn = null;

    /** Whether the conversations table has the subject columns (see ChatConfig::subjectsAvailable()); null — not yet. */
    public ?bool $subjectColumns = null;

    /** Whether an add-on (Chat Pro) scoped conversations by panel (see PanelScope); per application, like the one below. */
    private bool $panelScope = false;

    /** Whether an add-on (Chat Pro) lifted the one-panel rule; per application, not static, so tests stay isolated. */
    private bool $multiplePanels = false;

    /** @var (Closure(Conversation, Model, string): bool)|null who may do what in a record conversation (see RecordAccess) */
    private ?Closure $recordAccess = null;

    /** @var (Closure(Conversation, Model, string, int): iterable<Model>)|null whom "@" offers in a record conversation */
    private ?Closure $mentionables = null;

    /** @var (Closure(Model, Model, Conversation): bool)|null */
    private ?Closure $hideReadReceipts = null;

    /** @var (Closure(Model, Conversation): bool)|null */
    private ?Closure $mayPost = null;

    /** @var (Closure(Conversation, Message, Collection<int, Model>): iterable<mixed>)|null whatever the host's closure returns */
    private ?Closure $alsoNotify = null;

    /** @var (Closure(Message, Conversation, Closure(): HtmlString): (Htmlable|Renderable|string|null))|null */
    private ?Closure $renderSystemMessage = null;

    /** @var (Closure(Message, string): string)|null */
    private ?Closure $systemPreview = null;

    /** @var (Closure(string, AgentAuthor): ?AgentAuthor)|null */
    private ?Closure $agentProfile = null;

    /** @var bool|(Closure(): bool) */
    private bool|Closure $agentMessagesUnread = true;

    /** @var bool|(Closure(): bool) */
    private bool|Closure $agentMentionsRing = true;

    /** @var array<string, PanelChat> panel id → its chat, in registration order */
    private array $panels = [];

    /** The state of code that runs before or without any chat panel (console): the global config, no closures. */
    private readonly PanelChat $detached;

    /**
     * @param ReferenceRegistry|null $references the record types of the detached state
     */
    public function __construct(?ReferenceRegistry $references = null)
    {
        $this->detached = new PanelChat(null, references: $references ?? new ReferenceRegistry);
    }

    /**
     * Take over what the plugin registered on the panel. The same panel again (a host or a test re-registering
     * it) replaces its settings, closures and record types only: its window hooks are kept, and the new plugin
     * instance's renderHook() calls are not adopted. A panel's first registration takes over the hooks registered
     * before any chat panel existed (an extension's service provider). Null — the panel is not taken (the
     * one-panel rule).
     */
    public function register(Panel $panel, FilamentChatPlugin $plugin): ?PanelChat
    {
        $id = $panel->getId();

        if (!$this->multiplePanels && $this->panels !== [] && !isset($this->panels[$id])) {
            Log::warning('filament-chat: the chat is already on panel "'.array_key_first($this->panels).'"; registering it on "'.$id.'" is ignored (one panel without Chat Pro).');

            return null;
        }

        if (!isset($this->panels[$id])) {
            $this->panels[$id] = new PanelChat($id, $plugin, hooks: $plugin->getHooks());
            $this->panels[$id]->hooks->merge($this->detached->hooks);
        }

        $state = $this->panels[$id];

        $state->plugin = $plugin;
        $state->settings = $plugin->getSettings();

        foreach ($plugin->getClosures() as $property => $closure) {
            $state->{$property} = $closure;
        }

        $state->references = new ReferenceRegistry($id);

        foreach ($plugin->getReferences() as $type) {
            $state->references->register($type);
        }

        return $state;
    }

    /**
     * An add-on (Chat Pro) lifts the one-panel rule; call it before the panels are built.
     */
    public function allowMultiplePanels(bool $condition = true): void
    {
        $this->multiplePanels = $condition;
    }

    /**
     * An add-on (Chat Pro's `panel` scope) keeps each panel's conversations to that panel ({@see PanelScope}). Needs
     * the `add_panel_to_filament_chat_conversations` migration; without it nothing is narrowed.
     */
    public function scopeConversationsByPanel(bool $condition = true): void
    {
        $this->panelScope = $condition;
    }

    public function panelScoped(): bool
    {
        return $this->panelScope;
    }

    /**
     * An add-on (Chat Pro) decides who may view, write, list and be notified about a record conversation — the
     * closure gets the conversation, the person and a {@see RecordAccess} ability. It is asked for any person (a
     * recipient too), so it must not assume the current panel or the signed-in user. Null — participants only, as in
     * a group. Installation-wide, like the one-panel rule.
     *
     * @param (Closure(Conversation, Model, string): bool)|null $resolver
     */
    public function recordAccessUsing(?Closure $resolver): void
    {
        $this->recordAccess = $resolver;

        if (app()->resolved(RecordAccess::class)) {
            app(RecordAccess::class)->forgetDenied();
        }
    }

    /**
     * @return (Closure(Conversation, Model, string): bool)|null
     */
    public function recordAccessResolver(): ?Closure
    {
        return $this->recordAccess;
    }

    /**
     * An add-on (Chat Pro) offers people beyond the members to "@" in a record conversation — the closure gets the
     * conversation, the author, the typed term and at most how many to return, and returns those who may view the
     * record (the chat still keeps only those {@see RecordAccess} lets view it). A mentioned one of them joins the
     * conversation. Null — the members only, as in a group. Installation-wide, like the record-access resolver.
     *
     * @param (Closure(Conversation $conversation, Model $author, string $term, int $limit): iterable<Model>)|null $resolver
     */
    public function mentionablesUsing(?Closure $resolver): void
    {
        $this->mentionables = $resolver;
    }

    /**
     * @return (Closure(Conversation, Model, string, int): iterable<Model>)|null
     */
    public function mentionablesResolver(): ?Closure
    {
        return $this->mentionables;
    }

    /**
     * An add-on (Chat Pro) hides some readers' read status from some people — the closure gets the reader, the person
     * looking (an author of the messages read) and the conversation; true keeps that reader out of what the person sees:
     * the ✓✓ and its hint ({@see ReadStatus}) and the socket event of the read. A hidden reader is not counted: in a
     * group the others decide "read by all", in a direct conversation the message stays "sent". Asked per reader on
     * every render and per author on every read, so keep it cheap. Null — everyone's read status shows. Installation-wide.
     *
     * @param (Closure(Model $reader, Model $viewer, Conversation $conversation): bool)|null $hide
     */
    public function hideReadReceiptsUsing(?Closure $hide): void
    {
        $this->hideReadReceipts = $hide;
    }

    /**
     * An add-on (Chat Pro) rings people beyond the members about a message in a record conversation — the closure gets
     * the conversation, the message and its active members, and returns whom else to notify (moderators while nobody
     * of theirs is in yet, say). The chat keeps only those {@see RecordAccess} lets be notified and of the
     * conversation's tenant, never the author or a member; they get the bell for every message they are returned for,
     * and do not join. Asked after the message is stored, once per message. Null — the members only. Installation-wide.
     *
     * @param (Closure(Conversation $conversation, Message $message, Collection<int, Model> $members): iterable<Model>)|null $resolver
     */
    public function alsoNotifyUsing(?Closure $resolver): void
    {
        $this->alsoNotify = $resolver;
    }

    /**
     * @return (Closure(Conversation, Message, Collection<int, Model>): iterable<mixed>)|null
     */
    public function alsoNotifyResolver(): ?Closure
    {
        return $this->alsoNotify;
    }

    /**
     * An add-on (Chat Pro) makes a conversation read-only for some of its members — the closure gets the member and the
     * conversation; false: they read it and are notified, but get no composer, cannot react or edit, and
     * {@see ChatService::send()} refuses them. They may still leave and mute it. System messages are not asked. Not asked
     * for a record conversation an add-on decides about ({@see RecordAccess} has its own rule). Null — every active member
     * writes. Installation-wide.
     *
     * @param (Closure(Model $user, Conversation $conversation): bool)|null $rule
     */
    public function mayPostUsing(?Closure $rule): void
    {
        $this->mayPost = $rule;
    }

    /**
     * An add-on (Chat Pro) draws system messages itself — the closure gets the message, the open conversation and
     * `$after`, which returns what {@see ChatHook::SYSTEM_MESSAGE_AFTER} hooks print for it; what it returns goes inside
     * the feed row (`[data-fchat-system][data-fchat-system-key]`) in place of the notice. Null from the closure — the
     * chat's own notice. Not asked for a deleted one («Message deleted» stays). Installation-wide.
     *
     * @param (Closure(Message $message, Conversation $conversation, Closure(): HtmlString $after): (Htmlable|Renderable|string|null))|null $render
     */
    public function renderSystemMessageUsing(?Closure $render): void
    {
        $this->renderSystemMessage = $render;
    }

    /**
     * The add-on's markup for a system message ({@see renderSystemMessageUsing()}); null — the chat's own notice.
     *
     * @param Closure(): HtmlString $after
     */
    public function renderSystemMessage(Message $message, Conversation $conversation, Closure $after): ?HtmlString
    {
        $result = $this->renderSystemMessage !== null ? ($this->renderSystemMessage)($message, $conversation, $after) : null;

        return match (true) {
            $result === null => null,
            $result instanceof Htmlable => new HtmlString($result->toHtml()),
            $result instanceof Renderable => new HtmlString($result->render()),
            default => new HtmlString((string) $result),
        };
    }

    /**
     * An add-on (Chat Pro) turns a system message's text into the one line of the list, the toast and the bell — the
     * closure gets the message and its text in the current locale (Markdown made plain, say). Null — the text as is.
     * Installation-wide.
     *
     * @param (Closure(Message $message, string $text): string)|null $preview
     */
    public function systemPreviewUsing(?Closure $preview): void
    {
        $this->systemPreview = $preview;
    }

    /**
     * An add-on (Chat Pro) lets the host keep an agent's current name and avatar: the closure gets the key and the
     * identity stored on the message and returns a fresh one, or null to keep the stored one. The key cannot change.
     * Setting it clears what was already asked.
     *
     * @param (Closure(string, AgentAuthor): ?AgentAuthor)|null $resolver
     */
    public function agentProfileUsing(?Closure $resolver): void
    {
        $this->agentProfile = $resolver;
        app(AgentProfiles::class)->flush();
    }

    /**
     * An add-on (Chat Pro) leaves agent messages ({@see \Asignua\FilamentChat\Services\ChatService::sendAsAgent()})
     * out of what is unread: false — they are not counted in any unread counter or badge, start no «new messages» line,
     * ring no bell, toast or other news for a new message (nor the extra people of {@see alsoNotifyUsing()}). A mention
     * by an agent still rings the person mentioned. A closure is asked each time (an add-on's config may change).
     * Installation-wide; on by default.
     *
     * @param bool|(Closure(): bool) $condition
     */
    public function countAgentMessagesAsUnread(bool|Closure $condition = true): void
    {
        $this->agentMessagesUnread = $condition;
    }

    public function agentMessagesCountAsUnread(): bool
    {
        return $this->agentMessagesUnread instanceof Closure ? (bool) ($this->agentMessagesUnread)() : $this->agentMessagesUnread;
    }

    /**
     * An add-on (Chat Pro) stops mentions by agents from ringing: false — an agent's "@Name" rings nobody as a mention
     * (no mention bell, toast, sound or {@see \Asignua\FilamentChat\Events\MessageNotified} `mentioned`, and it no
     * longer breaks a mute). The mention stays on the message and is highlighted. With agent messages counted as unread
     * the person is rung as about any message (the first unread one, not in a muted conversation); left out of what is
     * unread ({@see countAgentMessagesAsUnread()}), agents ring nobody at all. A closure is asked each time.
     * Installation-wide; on by default.
     *
     * @param bool|(Closure(): bool) $condition
     */
    public function ringAgentMentions(bool|Closure $condition = true): void
    {
        $this->agentMentionsRing = $condition;
    }

    public function agentMentionsRing(): bool
    {
        return $this->agentMentionsRing instanceof Closure ? (bool) ($this->agentMentionsRing)() : $this->agentMentionsRing;
    }

    /**
     * Whether agent messages must be left out of unread queries now: the add-on said so and the `agent` column exists.
     */
    public function agentMessagesLeftOutOfUnread(): bool
    {
        return !$this->agentMessagesCountAsUnread() && ChatConfig::agentMessagesAvailable();
    }

    /**
     * An agent message's author as shown now ({@see agentProfileUsing()}): the resolver's answer with the snapshot's
     * key, or the snapshot. Asked once per key per request or queued job ({@see AgentProfiles}).
     */
    public function agentProfile(AgentAuthor $snapshot): AgentAuthor
    {
        $profiles = app(AgentProfiles::class);

        if (!$profiles->has($snapshot->key)) {
            $answer = $this->agentProfile !== null ? ($this->agentProfile)($snapshot->key, $snapshot) : null;

            if ($answer !== null && $answer->key !== $snapshot->key) {
                $answer = new AgentAuthor($snapshot->key, $answer->name, $answer->avatar);
            }

            $profiles->put($snapshot->key, $answer);
        }

        return $profiles->get($snapshot->key) ?? $snapshot;
    }

    /**
     * A system message's text for one line ({@see systemPreviewUsing()}).
     */
    public function systemPreview(Message $message, string $text): string
    {
        return $this->systemPreview !== null ? ($this->systemPreview)($message, $text) : $text;
    }

    /**
     * Whether the member may write in the conversation by the add-on's rule ({@see mayPostUsing()}); membership is the
     * caller's to check.
     */
    public function mayPost(Model $user, Conversation $conversation): bool
    {
        return $this->mayPost === null || RecordAccess::decides($conversation) || ($this->mayPost)($user, $conversation) === true;
    }

    /**
     * Whether the reader's read status is hidden from the viewer in the conversation ({@see hideReadReceiptsUsing()}).
     */
    public function readReceiptHidden(Model $reader, Model $viewer, Conversation $conversation): bool
    {
        return $this->hideReadReceipts !== null && (bool) ($this->hideReadReceipts)($reader, $viewer, $conversation);
    }

    public function multiplePanelsAllowed(): bool
    {
        return $this->multiplePanels;
    }

    /**
     * @return array<string, PanelChat>
     */
    public function panels(): array
    {
        return $this->panels;
    }

    public function for(string $panelId): ?PanelChat
    {
        return $this->panels[$panelId] ?? null;
    }

    /**
     * The chat of Filament's current panel when it is a chat panel, else of the first registered one; null —
     * none is registered. Asked anew each time: a request (or a test) may switch panels.
     */
    public function current(): ?PanelChat
    {
        $id = Filament::getCurrentPanel()?->getId();

        if ($id !== null && isset($this->panels[$id])) {
            return $this->panels[$id];
        }

        $first = array_key_first($this->panels);

        return $first !== null ? $this->panels[$first] : null;
    }

    /**
     * The chat of the moment — {@see self::current()}, or the detached state when no panel is registered.
     */
    public function state(): PanelChat
    {
        return $this->current() ?? $this->detached;
    }

    /**
     * The chat's panel; without one — Filament's current (or default) panel.
     */
    public function panel(): ?Panel
    {
        return $this->current()?->panel() ?? Filament::getCurrentOrDefaultPanel();
    }

    /**
     * Run code as that panel (a queued notification, the console, broadcast auth — no panel is current there):
     * Filament's current panel is that one meanwhile, the previous one comes back afterwards.
     *
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T
     */
    public function withPanel(string $panelId, Closure $callback): mixed
    {
        $previous = Filament::getCurrentPanel();
        Filament::setCurrentPanel($panelId);

        try {
            return $callback();
        } finally {
            Filament::setCurrentPanel($previous);
        }
    }

    /**
     * Run code as the recipient sees the conversation: in the chat panel it belongs to for them
     * ({@see self::forConversation()}) — their panel's userName(), icon and references, not the sender's. A bell is built
     * in the sender's request; with one chat panel (or none) the code just runs.
     *
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T
     */
    public function asRecipient(Conversation $conversation, ?Model $recipient, Closure $callback): mixed
    {
        if ($recipient === null || count($this->panels) <= 1) {
            return $callback();
        }

        $panelId = $this->forConversation($conversation, $recipient)?->panelId;

        return $panelId !== null ? $this->withPanel($panelId, $callback) : $callback();
    }

    /**
     * Whether the check holds as any chat panel (run with it current); without a chat panel — as it stands.
     *
     * @param Closure(): bool $check
     */
    public function inAnyPanel(Closure $check): bool
    {
        if ($this->panels === []) {
            return $check();
        }

        foreach (array_keys($this->panels) as $id) {
            if ($this->withPanel($id, $check)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the chat is closed for this request ({@see FilamentChatPlugin::closedUsing()}):
     * in that panel; null — the current panel, or, outside any panel (broadcast auth, a download), any chat panel.
     */
    public function closed(?string $panelId = null): bool
    {
        $panelId ??= Filament::getCurrentPanel()?->getId();

        if ($panelId !== null && isset($this->panels[$panelId])) {
            $closed = $this->panels[$panelId]->closedUsing;

            return $closed !== null && $closed() === true;
        }

        foreach ($this->panels as $chat) {
            if ($chat->closedUsing !== null && ($chat->closedUsing)() === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the person is among the people of that chat panel (its `->users()` query, any tenant); null — of any
     * chat panel (without one: the global config).
     */
    public function mayChat(Model $user, ?string $panelId = null): bool
    {
        $inQuery = fn (): bool => Tenancy::unscoped(fn (): bool => ChatUsers::query()->whereKey($user->getKey())->exists());

        if ($panelId !== null) {
            return isset($this->panels[$panelId]) && $this->withPanel($panelId, $inQuery);
        }

        if ($this->panels === []) {
            return $inQuery();
        }

        foreach (array_keys($this->panels) as $id) {
            if ($this->withPanel($id, $inQuery)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The unique auth guards of the chat panels, in registration order.
     *
     * @return list<string>
     */
    public function guards(): array
    {
        $guards = [];

        foreach ($this->panels as $chat) {
            $guard = $chat->panel()?->getAuthGuard();

            if ($guard !== null) {
                $guards[] = $guard;
            }
        }

        return array_values(array_unique($guards));
    }

    /**
     * The chat panels in the order links prefer them: `panels.home` first (registered ids only), then the rest in
     * registration order.
     *
     * @return list<PanelChat>
     */
    public function homePanels(): array
    {
        $home = [];

        foreach (ChatConfig::homePanels() as $id) {
            if (isset($this->panels[$id])) {
                $home[$id] = $this->panels[$id];
            }
        }

        return array_values($home + $this->panels);
    }

    /**
     * The panel a conversation opens in for that person: Filament's current panel when it is a chat panel they (no
     * recipient: the signed-in person) may chat in and access; else the first home panel the recipient may chat in
     * and access; without a recipient or when none fits — the first home panel. Scoped by panel, a conversation that
     * belongs to a chat panel opens there. Null — no chat panel is registered.
     */
    public function forConversation(Conversation $conversation, ?Model $recipient = null): ?PanelChat
    {
        // One chat panel: nothing to choose, so nothing to ask (no query, no canAccessPanel()) — a single-panel host sees no change.
        if (count($this->panels) <= 1) {
            return $this->homePanels()[0] ?? null;
        }

        // Read from the loaded attributes: without the migration (strict mode) there is no such attribute.
        $own = $this->panelScope ? ($conversation->getAttributes()['panel_id'] ?? null) : null;

        if ($own !== null && isset($this->panels[(string) $own])) {
            return $this->panels[(string) $own];
        }

        $current = $this->panels[Filament::getCurrentPanel()?->getId() ?? ''] ?? null;
        $person = $recipient ?? ($current !== null ? ChatUsers::current() : null);

        if ($current !== null && $person !== null && $this->fits($current, $person)) {
            return $current;
        }

        $panels = $this->homePanels();

        if ($recipient === null) {
            return $panels[0] ?? null;
        }

        foreach ($panels as $chat) {
            if ($this->fits($chat, $recipient)) {
                return $chat;
            }
        }

        return $panels[0] ?? null;
    }

    /**
     * Whether the person may chat in that panel and (a FilamentUser) access it.
     */
    private function fits(PanelChat $chat, Model $person): bool
    {
        $panel = $chat->panel();

        return $panel !== null && $chat->panelId !== null && $this->mayChat($person, $chat->panelId)
            && (!$person instanceof FilamentUser || $person->canAccessPanel($panel));
    }

    /**
     * @deprecated since 1.12 — the former properties (see the class doc): use state()->…
     */
    public function __get(string $name): mixed
    {
        if (!in_array($name, self::PROXIED, true)) {
            throw new LogicException('Undefined property '.self::class.'::$'.$name);
        }

        return $this->state()->{$name};
    }

    /**
     * @deprecated since 1.12 — the former properties (see the class doc): use state()->…
     */
    public function __set(string $name, mixed $value): void
    {
        if (!in_array($name, self::WRITABLE, true)) {
            throw new LogicException(($name === 'hooks' ? 'Cannot modify readonly property ' : 'Undefined property ').self::class.'::$'.$name);
        }

        $this->state()->{$name} = $value;
    }

    public function __isset(string $name): bool
    {
        return in_array($name, self::PROXIED, true) && isset($this->state()->{$name});
    }
}
