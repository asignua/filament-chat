<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Livewire;

use Asignua\FilamentChat\Livewire\Concerns\RefusesClosedChat;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Repositories\MessageRepository;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\Presence;
use Asignua\FilamentChat\Support\Realtime;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Support\Tenancy;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * The chat button in the top bar: unread counter and a "Reply" toast when a
 * message lands in a conversation other than the one open in the slide-over.
 *
 * The slide-over itself is a separate Blade/Alpine block without Livewire
 * (hooks/dock-panel): this button re-renders on every message and poll, and
 * if the window lived inside it every render would re-initialise the window
 * — the composer would lose focus.
 */
class ChatDock extends Component
{
    use RefusesClosedChat;

    /** Browser event "open the slide-over on a conversation" (toast, record action). */
    public const string EVENT_OPEN_DOCK = 'filament-chat-open-dock';

    /** The slide-over was shown or hidden (sent by the slide-over). */
    public const string EVENT_PANEL_VISIBILITY = 'filament-chat-panel-visibility';

    /** Browser event: show / hide the slide-over (the top-bar button). */
    public const string EVENT_TOGGLE = 'filament-chat-toggle';

    /**
     * Browser event: a new message from someone else — `{conversation, message, open, muted}`; `open` — that conversation is
     * on the screen (the browser alone knows whether the tab is visible), `muted` — the person muted it, or an add-on does
     * not let them be notified about it (stay silent).
     * Without a socket: the counter grew (muted conversations do not count), `conversation` and `message` empty; `muted`
     * — the newest unread message is in a conversation the person is not notified about.
     */
    public const string EVENT_INCOMING = 'filament-chat-incoming';

    /** localStorage: the slide-over is pinned (split screen). */
    public const string STORAGE_PINNED = 'filament-chat.pinned';

    /** localStorage: the conversation last open in the slide-over. */
    public const string STORAGE_CONVERSATION = 'filament-chat.conversation';

    /** Class on <html> while pinned — the page makes room for the slide-over. */
    public const string PINNED_CLASS = 'fchat-pinned';

    /** Messages of one conversation closer together than this share one toast (a burst of system messages, say). */
    public const int BURST_SECONDS = 60;

    public bool $panelOpen = false;

    /**
     * No button and no toasts (on the Chat page itself, or with the dock
     * turned off) — only the counter for the tab badge.
     */
    #[Locked]
    public bool $quiet = false;

    public int $unread = 0;

    /** The counter has been shown once: a later growth is news (polling without a socket). */
    #[Locked]
    public bool $counted = false;

    /** ulid of the conversation open in the slide-over (decides about toasts). */
    public ?string $conversation = null;

    /**
     * When each conversation's toast was last shown (unix seconds): another message within {@see self::BURST_SECONDS}
     * replaces that toast with «19 new messages» instead of adding one more.
     *
     * @var array<string, int>
     */
    #[Locked]
    public array $toasted = [];

    /**
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        $user = ChatUsers::current();

        return $user !== null && ChatConfig::realtime() && !Tenancy::closed()
            ? [Realtime::listener($user) => 'onChatUpdated']
            : [];
    }

    #[On(ChatWindow::EVENT_OPENED)]
    #[Renderless]
    public function rememberConversation(?string $conversation): void
    {
        $this->conversation = $conversation;
    }

    #[On(self::EVENT_PANEL_VISIBILITY)]
    #[Renderless]
    public function setPanelOpen(bool $open): void
    {
        $this->panelOpen = $open;
    }

    /**
     * The window read something — the counter is recounted in render().
     */
    #[On(ChatWindow::EVENT_READ)]
    public function refreshUnread(): void {}

    /**
     * @param array<string, mixed> $payload
     */
    public function onChatUpdated(array $payload): void
    {
        $user = ChatUsers::current();
        $reader = $payload['reader'] ?? null;

        // Somebody else's read moves nobody's counter but theirs; the button needs no round trip for it.
        // The person's own reads come through EVENT_READ (this tab) or this very event (another tab).
        if (is_string($reader) && ($user === null || $reader !== ChatUsers::broadcastKey($user))) {
            $this->skipRender();

            return;
        }

        $ulid = $payload['conversation'] ?? null;
        $messageUlid = $payload['message'] ?? null;

        if ($user === null || !is_string($ulid) || !is_string($messageUlid) || ($payload['author'] ?? null) === ChatUsers::broadcastKey($user)) {
            return;
        }

        // On the screen: in the open slide-over, or in the Chat page's own window (the counter is quiet there).
        $onScreen = $this->conversation === $ulid && ($this->panelOpen || $this->quiet);
        // An agent message (no author) left out of what is unread is no news, unless it mentions the person.
        $agentsQuiet = !isset($payload['author']) && app(ChatManager::class)->agentMessagesLeftOutOfUnread();
        $conversation = ChatConfig::mute() || $agentsQuiet || app(ChatManager::class)->recordAccessResolver() !== null || (!$this->quiet && ChatConfig::toasts() && !$onScreen)
            ? app(ConversationRepository::class)->findByUlid($ulid)
            : null;
        $muted = $conversation !== null && (
            (RecordAccess::decides($conversation) && !RecordAccess::allows($conversation, $user, RecordAccess::NOTIFY))
            || app(ConversationRepository::class)->isMuted($conversation, $user)
            || ($agentsQuiet && $this->quietAgentMessage($conversation, $messageUlid, $user))
        );
        $this->dispatch(self::EVENT_INCOMING, conversation: $ulid, message: $messageUlid, open: $onScreen, muted: $muted);

        // A muted conversation gets no toast (a mention still reaches the bell), nor one the person is not notified about.
        if ($this->quiet || !ChatConfig::toasts() || $onScreen || $muted) {
            return;
        }

        if ($conversation === null || !Gate::allows('view', $conversation)) {
            return;
        }

        $message = app(MessageRepository::class)->findInConversation($conversation, $messageUlid);

        if ($message === null) {
            return;
        }

        // A burst — several messages of one conversation in a row — keeps one toast: the same id replaces it, and it
        // counts what is unread there.
        $now = now()->getTimestamp();
        $this->toasted = array_filter($this->toasted, fn (int $at): bool => $now - $at < self::BURST_SECONDS);
        $unread = isset($this->toasted[$ulid]) ? app(ConversationRepository::class)->unreadIn($conversation, $user) : 1;
        $this->toasted[$ulid] = $now;

        Notification::make('fchat-toast-'.$ulid)
            ->title(NewMessageNotification::title($conversation, $message, $user))
            ->body($unread > 1 ? e(trans_choice('filament-chat::chat.toast_burst', $unread, ['count' => $unread])) : NewMessageNotification::body($message))
            ->icon(Chat::icon())
            ->actions([
                Action::make('reply')
                    ->label(__('filament-chat::chat.reply'))
                    ->dispatch(self::EVENT_OPEN_DOCK, ['conversation' => $conversation->ulid])
                    ->close(),
            ])
            ->send();
    }

    public function render(): View
    {
        $user = ChatUsers::current();
        // The badge poll is the heartbeat of presence on every page of the panel.
        Presence::touch($user);
        $previous = $this->unread;
        $this->unread = $user !== null ? app(ConversationRepository::class)->unreadTotalFor($user) : 0;

        // Without a socket the poll is the only news: a grown counter is a new message (the socket announces its own).
        if ($user !== null && $this->counted && $this->unread > $previous && !ChatConfig::realtime()) {
            $this->dispatch(self::EVENT_INCOMING, conversation: null, message: null, open: false, muted: $this->notNotified($user));
        }

        $this->counted = true;

        return view('filament-chat::livewire.chat-dock', [
            'polling' => ChatConfig::badgePolling(),
        ]);
    }

    /**
     * An agent message that does not mention the person (or whose mentions ring nobody) — silent while agent messages
     * are left out of what is unread.
     */
    private function quietAgentMessage(Conversation $conversation, string $messageUlid, Model $user): bool
    {
        $message = app(MessageRepository::class)->findInConversation($conversation, $messageUlid);

        return $message !== null && $message->isAgent()
            && (!app(ChatManager::class)->agentMentionsRing() || !Keys::in($user->getKey(), $message->mentionIds()));
    }

    /**
     * The poll's news stays silent when the newest unread message the counter counts is in a conversation an add-on
     * does not let the person be notified about (the counter still counts what they may list). No query without a
     * resolver.
     */
    private function notNotified(Model $user): bool
    {
        if (app(ChatManager::class)->recordAccessResolver() === null) {
            return false;
        }

        $conversation = app(ConversationRepository::class)->newestUnreadConversationFor($user);

        return $conversation !== null
            && RecordAccess::decides($conversation)
            && !RecordAccess::allows($conversation, $user, RecordAccess::NOTIFY);
    }
}
