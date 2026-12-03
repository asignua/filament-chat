<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Livewire;

use Asignua\FilamentChat\Data\GroupData;
use Asignua\FilamentChat\Data\MessageData;
use Asignua\FilamentChat\Enums\ChatHook;
use Asignua\FilamentChat\Enums\Reaction;
use Asignua\FilamentChat\Livewire\Concerns\RefusesClosedChat;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Policies\ConversationPolicy;
use Asignua\FilamentChat\Policies\MessagePolicy;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Repositories\MessageRepository;
use Asignua\FilamentChat\Repositories\ReactionRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\Presence;
use Asignua\FilamentChat\Support\PresenceStatus;
use Asignua\FilamentChat\Support\ReadStatus;
use Asignua\FilamentChat\Support\Realtime;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Support\References\RecordUrlResolver;
use Asignua\FilamentChat\Support\Tenancy;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use LogicException;

/**
 * The chat window: conversation list, the open conversation's feed and the
 * composer. Shared by the Chat page (two columns, conversation in `?c=`) and
 * the top-bar slide-over (`compact`: list OR conversation, address untouched).
 *
 * News arrives as `filament-chat.updated` on the person's private channel
 * (Echo); the component only re-reads — policies decide what is visible.
 */
class ChatWindow extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use RefusesClosedChat;

    /** Livewire event "open this conversation" (slide-over, toast, record action). */
    public const string EVENT_OPEN = 'filament-chat-open';

    /** Livewire event "a conversation was opened" — the slide-over remembers which. */
    public const string EVENT_OPENED = 'filament-chat-opened';

    /** Livewire event: the slide-over was shown or hidden. */
    public const string EVENT_VISIBILITY = 'filament-chat-visibility';

    /** Browser event: the (lazy) window in the slide-over is mounted. */
    public const string EVENT_READY = 'filament-chat-window-ready';

    /** Livewire event: something was read — the dock recounts its badge. */
    public const string EVENT_READ = 'filament-chat-read';

    /** Browser event: scroll the feed to the bottom. */
    public const string EVENT_SCROLL = 'filament-chat-scroll';

    /** Browser event: message sent — the composer takes focus back. */
    public const string EVENT_SENT = 'filament-chat-sent';

    /** Browser event: a message was put into the composer for editing. */
    public const string EVENT_EDIT = 'filament-chat-edit';

    /** Livewire event: attach a record to the message being written. */
    public const string EVENT_ATTACH = 'filament-chat-attach';

    /** Browser event: scroll to a message and flash it (a click on a quote). */
    public const string EVENT_HIGHLIGHT = 'filament-chat-highlight';

    /** Browser event: the person typed in the composer (an extension's typing indicator listens). */
    public const string EVENT_TYPING = 'filament-chat-typing';

    /** Browser event: something was pasted into the composer; `detail.event` is the ClipboardEvent. */
    public const string EVENT_PASTE = 'filament-chat-paste';

    #[Locked]
    public bool $compact = false;

    /**
     * id of the first message that was unread when the conversation opened —
     * the «New messages» line stands before it. Set on open, cleared by sending.
     */
    #[Locked]
    public ?int $unreadMarker = null;

    /** The line was computed while the window was hidden: the first scroll to it is still owed. */
    #[Locked]
    public bool $scrollToUnread = false;

    /** The line is shown only if the first unread message fits into this many pages. */
    private const int UNREAD_MAX_PAGES = 5;

    /** ulid of the open conversation. Changes on the server only (open(), back(), the address — {@see navigateTo()}). */
    #[Locked]
    public ?string $conversation = null;

    /**
     * The Chat page's address (`?c=`): written by the server before every response ({@see addressValue()}); the
     * browser writes it on Back / Forward, which navigates there ({@see navigateTo()}). Never trusted: a value is
     * opened only as any other way in would open it.
     */
    public ?string $address = null;

    public string $search = '';

    public string $body = '';

    /** Changes only through attach() / attachUrl() / clearReference(): those check that the person may see the record. */
    #[Locked]
    public ?string $referenceType = null;

    #[Locked]
    public int|string|null $referenceId = null;

    /** ulid of the own message being edited in the composer. */
    public ?string $editing = null;

    /** ulid of the message being answered. */
    public ?string $replyingTo = null;

    /** How many latest messages the feed shows; grows on the server only (older pages, jumps). */
    #[Locked]
    public int $limit = 0;

    /**
     * The record whose page the slide-over is open on — for "Attach current".
     * Resolved once from the page address on mount (the window is lazy, so
     * its own mount request is /livewire/update, not the page).
     */
    #[Locked]
    public ?string $pageReferenceType = null;

    #[Locked]
    public int|string|null $pageReferenceId = null;

    /** A hidden window (closed slide-over) does not mark anything as read. */
    public bool $hidden = false;

    /** Keys of the people whose dots are on screen, and a fingerprint of those dots (see heartbeat()). */
    /** @var list<int|string> */
    #[Locked]
    public array $presenceKeys = [];

    #[Locked]
    public string $presenceSignature = '';

    /**
     * The same for a browser tab in the background: nobody is looking at the window.
     * null = the browser never reported (a published window view without the visibility hook): counts as
     * "looking", the pre-hook behaviour. The window's x-init reports a tab opened in the background
     * (it never fires visibilitychange), visibilitychange reports the rest.
     */
    public ?bool $documentHidden = null;

    public function mount(?string $conversation = null, bool $compact = false, ?string $pageUrl = null): void
    {
        $this->compact = $compact;
        $this->limit = ChatConfig::pageSize();

        $page = $compact && $pageUrl !== null ? RecordUrlResolver::resolve($pageUrl) : null;
        $this->pageReferenceType = $page['type'] ?? null;
        $this->pageReferenceId = $page['id'] ?? null;

        if ($compact) {
            $this->dispatch(self::EVENT_READY);
        }

        if ($conversation !== null) {
            $this->openConversation($conversation, true);
        }
    }

    /**
     * On the page the conversation lives in the address; in the slide-over it
     * does not — someone else's page address stays untouched.
     *
     * @return array<string, array<string, string>>
     */
    protected function queryString(): array
    {
        return $this->compact ? [] : ['address' => ['as' => Chat::QUERY_CONVERSATION]];
    }

    public function dehydrate(): void
    {
        $this->address = $this->compact ? null : $this->addressValue();
    }

    /**
     * Browser Back / Forward on the Chat page.
     */
    public function updatedAddress(?string $value): void
    {
        $this->navigateTo($value === '' ? null : $value);
    }

    /**
     * Extension seam: what the page address shows for the window's state. Default: the open conversation's ulid.
     */
    protected function addressValue(): ?string
    {
        return $this->conversation;
    }

    /**
     * Extension seam: the address changed in the browser (Back / Forward) — null: back to the list, else open it. A
     * conversation that does not exist or may not be seen changes nothing.
     */
    protected function navigateTo(?string $value): void
    {
        if ($value === null) {
            $this->back();

            return;
        }

        $record = app(ConversationRepository::class)->findByUlid($value);

        if ($record !== null && Gate::allows('view', $record)) {
            $this->open($record->ulid);
        }
    }

    /**
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        $listeners = [self::EVENT_OPEN => 'open'];
        $user = ChatUsers::current();

        if ($user !== null && ChatConfig::realtime() && !Tenancy::closed()) {
            $listeners[Realtime::listener($user)] = 'onChatUpdated';
        }

        return $listeners;
    }

    public function open(string $conversation): void
    {
        $this->openConversation($conversation, false);
    }

    /**
     * @param bool $first the mount: whatever $conversation holds, it is opened anew.
     */
    private function openConversation(string $conversation, bool $first, bool $scroll = true): void
    {
        $fresh = false;
        $previous = $first ? null : $this->conversation;
        $record = app(ConversationRepository::class)->findByUlid($conversation);

        if ($record === null || !Gate::allows('view', $record)) {
            $this->conversation = null;

            if ($previous !== null) {
                $this->conversationChanged($previous, null);
            }

            return;
        }

        if ($first || $this->conversation !== $record->ulid) {
            $this->conversationChanged($previous, $record->ulid);
        }

        if ($first || $this->conversation !== $record->ulid) {
            $this->limit = ChatConfig::pageSize();
            $this->clearReference();
            $this->cancelEdit();
            $this->cancelReply();
            $this->clearDraft();
            $this->unreadMarker = $this->unreadMarkerFor($record);
            $fresh = $this->unreadMarker !== null;
            $this->scrollToUnread = $fresh && !$this->isViewed();
        }

        $this->conversation = $record->ulid;
        $this->markRead($record);

        // Only a line computed in this very call is scrolled to; a hidden window owes the scroll until it shows.
        // Not when a search hit opened the conversation: the jump to the message scrolls, and two scrolls would fight.
        if ($scroll) {
            $this->dispatch(self::EVENT_SCROLL, unread: $fresh && $this->isViewed());
        }
        $this->dispatch(self::EVENT_OPENED, conversation: $record->ulid);
    }

    /**
     * Before the conversation is marked read: where the unread part starts.
     * Loads enough history for the line to be visible (up to UNREAD_MAX_PAGES).
     */
    private function unreadMarkerFor(Conversation $conversation): ?int
    {
        $user = ChatUsers::current();
        $participant = $user !== null ? app(ConversationRepository::class)->participant($conversation, $user) : null;

        if ($user === null || $participant === null) {
            return null;
        }

        $messages = app(MessageRepository::class);
        $until = app(ConversationRepository::class)->historyLimit($conversation, $user);
        $first = $messages->firstUnread($conversation, $user, $participant->last_read_message_id, $until, $this->messageScope());

        if ($first === null) {
            return null;
        }

        $page = ChatConfig::pageSize();
        // +1: one already-read message above the line, for context.
        $needed = $messages->countFrom($conversation, $first->id, $until, $this->messageScope()) + 1;

        if ($needed > self::UNREAD_MAX_PAGES * $page) {
            return null;
        }

        $this->limit = max($this->limit, (int) ceil($needed / $page) * $page);

        return $first->id;
    }

    #[On(self::EVENT_VISIBILITY)]
    public function setVisible(bool $visible): void
    {
        $this->hidden = !$visible;
        $current = $this->current();

        if ($visible && $this->documentHidden !== true && $current !== null) {
            $this->markRead($current);
            $this->dispatch(self::EVENT_SCROLL, unread: $this->scrollToUnread);
            $this->scrollToUnread = false;
        }
    }

    /**
     * The browser tab went to the background or came back (visibilitychange). Same as the
     * slide-over: nothing is marked read while nobody can see the window.
     */
    public function setDocumentHidden(bool $hidden): void
    {
        $this->documentHidden = $hidden;
        $current = $this->current();

        if (!$hidden && !$this->hidden && $current !== null) {
            $this->markRead($current);
            $this->dispatch(self::EVENT_SCROLL, unread: $this->scrollToUnread);
            $this->scrollToUnread = false;
        }
    }

    /**
     * Is the window in front of the person: the slide-over is open and the tab is in the foreground.
     */
    private function isViewed(): bool
    {
        return !$this->hidden && $this->documentHidden !== true;
    }

    /**
     * Back to the list (slide-over, narrow page).
     */
    public function back(): void
    {
        $previous = $this->conversation;
        $this->conversation = null;
        $this->clearDraft();

        if ($previous !== null) {
            $this->conversationChanged($previous, null);
        }

        $this->dispatch(self::EVENT_OPENED, conversation: null);
    }

    /**
     * A new message, a read or a reaction. Only a new message scrolls down —
     * otherwise someone's "read" would jerk a feed the person is scrolling.
     *
     * @param array<string, mixed> $payload
     */
    public function onChatUpdated(array $payload): void
    {
        $current = $this->current();

        if ($current === null || ($payload['conversation'] ?? null) !== $current->ulid) {
            return;
        }

        $this->markRead($current);

        if (is_string($payload['message'] ?? null)) {
            $this->dispatch(self::EVENT_SCROLL);
        }
    }

    /**
     * Polling as the fallback without a socket — only with a conversation open.
     */
    public function poll(): void
    {
        $current = $this->current();

        if ($current !== null) {
            $this->markRead($current);
        }
    }

    /**
     * The timer of the window while it is not polled otherwise (real-time, no conversation open):
     * rendering stamps the person's presence and refreshes everybody's dots.
     */
    public function heartbeat(): void
    {
        $user = ChatUsers::current();

        if ($this->hidden || $this->documentHidden === true || $user === null || $this->presenceKeys === [] || !Presence::enabled()) {
            $this->skipRender();

            return;
        }

        $model = ChatConfig::userModel();
        $statuses = Presence::statuses($model::query()->whereKey($this->presenceKeys)->get(), $user, $this->current());

        // The window is re-rendered (list, feed, morph) only when a dot or a "last seen" text would differ.
        if (Presence::signature($statuses) === $this->presenceSignature) {
            $this->skipRender();
        }
    }

    /**
     * Who is online among the people on screen: the other side of every direct conversation in the list
     * and the active members of the open one — unless the viewer has left it (a group one has left is history,
     * not a live view of its members). Remembers whom it looked at, for heartbeat().
     *
     * @param iterable<Conversation> $conversations
     *
     * @return array{0: array<int|string, PresenceStatus>, 1: int} statuses by user key; how many members of the open group are online
     */
    private function presenceData(iterable $conversations, ?Model $user, ?Conversation $current): array
    {
        if ($user === null || !Presence::enabled()) {
            $this->presenceKeys = [];
            $this->presenceSignature = '';

            return [[], 0];
        }

        $people = [];

        foreach ($conversations as $item) {
            $counterpart = $item->counterpartFor($user);

            if ($counterpart !== null) {
                $people[] = $counterpart;
            }
        }

        $members = [];
        // Whoever left sees nobody's dot — but one who left a record conversation an add-on decides about reads it as anyone.
        $left = $current !== null && !RecordAccess::decides($current) && $current->participants->firstWhere('user_id', $user->getKey())?->left_at !== null;

        if ($current !== null && !$left) {
            foreach ($current->participants as $participant) {
                if ($participant->isActive() && $participant->user !== null) {
                    $members[$participant->user_id] = $participant->user;
                    $people[] = $participant->user;
                }
            }
        }

        $statuses = Presence::statuses($people, $user, $current);
        $this->presenceKeys = array_values(array_unique(array_map(fn (Model $person) => $person->getKey(), $people)));
        $this->presenceSignature = Presence::signature($statuses);

        $online = $current !== null && $current->isMultiParty()
            ? count(array_filter(array_keys($members), fn ($key): bool => isset($statuses[$key]) && $statuses[$key]->online))
            : 0;

        return [$statuses, $online];
    }

    public function send(): void
    {
        $conversation = $this->current();
        $user = ChatUsers::current();

        if ($conversation === null || $user === null || !Gate::allows(ConversationPolicy::SEND, $conversation)) {
            return;
        }

        if ($this->editing !== null) {
            $this->saveEdit($conversation, $user);

            return;
        }

        if ($this->referenceType !== null && !$this->mayReference()) {
            // The record was deleted or closed to the person after it was attached.
            Notification::make()->title(__('filament-chat::chat.reference_hidden'))->warning()->send();
            $this->clearReference();

            return;
        }

        try {
            $data = MessageData::fromArray([
                'body' => $this->body,
                'reference_type' => $this->referenceType,
                'reference_id' => $this->referenceId,
                'reply_to' => $this->replyingTo,
                'allow_empty' => $this->canSendWithoutBody(),
            ]);
            $store = fn (Conversation $into): Message => app(ChatService::class)->send($into, $user, $data, fn (Message $message) => $this->beforeMessageCommit($message));

            // A draft is stored by its first message, in the message's transaction: a failed send leaves no empty
            // conversation behind. Several first senders at once can deadlock (MySQL) — that is retried.
            if ($conversation->exists) {
                $message = $store($conversation);
            } else {
                [$conversation, $message] = DB::transaction(function () use ($conversation, $user, $store): array {
                    $stored = $this->persistDraft($conversation, $user);

                    return [$stored, $store($stored)];
                }, attempts: 3);
                $this->conversation = $conversation->ulid;
                // The draft became this conversation: extensions and the dock (which window shows what) follow.
                $this->conversationChanged(null, $conversation->ulid);
                $this->dispatch(self::EVENT_OPENED, conversation: $conversation->ulid);
            }
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $this->afterMessageSent($message);
        $this->body = '';
        $this->clearReference();
        $this->cancelReply();
        $this->unreadMarker = null;
        $this->dispatch(self::EVENT_SCROLL);
        $this->dispatch(self::EVENT_SENT);
    }

    /**
     * Is the attached record still there, and may the person see it?
     */
    private function mayReference(): bool
    {
        $type = app(ChatManager::class)->state()->references->get($this->referenceType);
        $record = $type !== null && $this->referenceId !== null ? $type->find($this->referenceId) : null;

        return $type !== null && $record !== null && $type->canView($record);
    }

    /**
     * A reaction to a message of the open conversation. The ulid comes from
     * the client, so the message is looked up in this conversation only.
     */
    public function react(string $message, string $reaction): void
    {
        $conversation = $this->current();
        $user = ChatUsers::current();
        $choice = ChatConfig::reactions() ? Reaction::tryFrom($reaction) : null;

        if ($conversation === null || $user === null || $choice === null || !Gate::allows(ConversationPolicy::SEND, $conversation)) {
            return;
        }

        $record = app(MessageRepository::class)->findInConversation($conversation, $message, $this->messageScope());

        if ($record === null || $this->isMessageTombstone($record)) {
            return;
        }

        try {
            app(ChatService::class)->react($conversation, $record, $user, $choice);
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /**
     * Put an own message into the composer for editing.
     */
    public function startEdit(string $message): void
    {
        $conversation = $this->current();
        $record = $conversation !== null ? app(MessageRepository::class)->findInConversation($conversation, $message, $this->messageScope()) : null;

        if ($record === null || $this->isMessageTombstone($record) || !Gate::allows('update', $record)) {
            return;
        }

        $this->editing = $record->ulid;
        $this->body = $record->body;
        $this->clearReference();
        $this->cancelReply();
        $this->dispatch(self::EVENT_EDIT, body: $record->body);
    }

    public function startReply(string $message): void
    {
        $conversation = $this->current();

        if ($conversation === null || !ChatConfig::replies() || !Gate::allows(ConversationPolicy::SEND, $conversation)) {
            return;
        }

        $record = app(MessageRepository::class)->findInConversation($conversation, $message, $this->messageScope());

        if ($record === null || $this->isMessageTombstone($record)) {
            return;
        }

        $this->cancelEdit();
        $this->replyingTo = $record->ulid;
        $this->dispatch(self::EVENT_SENT); // the composer takes focus
    }

    public function cancelReply(): void
    {
        $this->replyingTo = null;
    }

    /**
     * A click on a quote whose original is not in the feed yet: load up to it.
     * Only what the person may see — whoever left a group, up to leaving ({@see ConversationRepository::historyLimit()}).
     */
    public function showMessage(string $message): void
    {
        $conversation = $this->current();
        $user = ChatUsers::current();
        $record = $conversation !== null ? app(MessageRepository::class)->findInConversation($conversation, $message, $this->messageScope()) : null;

        if ($conversation === null || $user === null || $record === null) {
            return;
        }

        $leftAt = app(ConversationRepository::class)->historyLimit($conversation, $user);

        if ($leftAt !== null && $record->created_at?->greaterThan($leftAt)) {
            return;
        }

        $count = app(MessageRepository::class)->countFrom($conversation, $record->id, $leftAt, $this->messageScope());
        $page = ChatConfig::pageSize();
        $this->limit = max($this->limit, (int) ceil($count / $page) * $page);
        $this->dispatch(self::EVENT_HIGHLIGHT, message: $record->ulid);
    }

    /**
     * Jump to a message of ANY of the person's conversations (a search result): opens its
     * conversation first when it is not the open one, then loads up to the message and flashes it.
     * The ulid comes from the client — the conversation must be one the person may see, and
     * showMessage() keeps what a group's leaver may not.
     */
    public function openMessage(string $messageUlid): void
    {
        $record = app(MessageRepository::class)->findByUlid($messageUlid, $this->messageScope());
        $conversation = $record?->conversation;

        if ($record === null || $conversation === null || !Gate::allows('view', $conversation)) {
            return;
        }

        if ($this->conversation !== $conversation->ulid) {
            $this->openConversation($conversation->ulid, false, scroll: false);
        }

        $this->showMessage($record->ulid);
    }

    /**
     * ↑ in an empty composer: edit one's latest message.
     */
    public function editLast(): void
    {
        $conversation = $this->current();
        $user = ChatUsers::current();

        if ($conversation === null || $user === null) {
            return;
        }

        $leftAt = app(ConversationRepository::class)->historyLimit($conversation, $user);
        $last = app(MessageRepository::class)->lastBy($conversation, $user, $leftAt, $this->messageScope());

        if ($last !== null) {
            $this->startEdit($last->ulid);
        }
    }

    /**
     * The unsent text belongs to the conversation it was typed in: it must not
     * reappear in another one, where one Enter would send it to the wrong person.
     */
    private function clearDraft(): void
    {
        if ($this->body === '') {
            return;
        }

        $this->body = '';
        $this->dispatch(self::EVENT_EDIT, body: ''); // the textarea is cleared on the client too
    }

    public function cancelEdit(): void
    {
        if ($this->editing !== null) {
            $this->editing = null;
            $this->body = '';
        }
    }

    public function loadOlder(): void
    {
        $this->limit += ChatConfig::pageSize();
    }

    public function clearReference(): void
    {
        $this->referenceType = null;
        $this->referenceId = null;
    }

    #[On(self::EVENT_ATTACH)]
    public function attach(string $type, int|string $id): void
    {
        // A browser event can carry any type and id: only a record the person may see is taken,
        // and a refusal looks the same as an unknown type (no way to probe which ids exist).
        $reference = app(ChatManager::class)->state()->references->get($type);
        $id = $reference?->key($id);
        $record = $reference !== null && $id !== null ? $reference->find($id) : null;

        if ($reference !== null && $record !== null && $reference->canView($record)) {
            $this->referenceType = $type;
            $this->referenceId = $id;
        }
    }

    /**
     * A record page link dropped into the chat.
     */
    public function attachUrl(string $url): void
    {
        $reference = RecordUrlResolver::resolve($url);

        if ($reference === null) {
            $type = RecordUrlResolver::unsupportedResourceLabel($url);

            Notification::make()
                ->title($type !== null
                    ? __('filament-chat::chat.drop_not_allowed', ['type' => $type])
                    : __('filament-chat::chat.drop_unsupported'))
                ->warning()
                ->send();

            return;
        }

        $this->attach($reference['type'], $reference['id']);
    }

    /**
     * "Attach current": the record of the page the slide-over is open on.
     */
    public function attachPage(): void
    {
        if ($this->pageReferenceType !== null && $this->pageReferenceId !== null) {
            $this->attach($this->pageReferenceType, $this->pageReferenceId);
        }
    }

    public function newDirectAction(): Action
    {
        return Action::make('newDirect')
            ->visible(function (): bool {
                $me = ChatUsers::current();

                return $me !== null && Gate::forUser($me)->allows(ConversationPolicy::START_DIRECT, [ChatConfig::conversationModel()]);
            })
            ->label(__('filament-chat::chat.new_direct'))
            ->icon('heroicon-o-user-plus')
            ->color('gray')
            ->size('sm')
            ->modalWidth('md')
            ->schema([
                Select::make('user_id')
                    ->label(__('filament-chat::chat.with'))
                    // Opens with the first few people; the rest are searched on the server with a limit —
                    // the whole users table must not travel with every render.
                    ->options(fn (): array => ChatUsers::preload(ChatUsers::current()))
                    ->getSearchResultsUsing(fn (string $search): array => ChatUsers::search($search, ChatUsers::current()))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => ChatUsers::labels([$value])[$value] ?? null)
                    ->helperText(fn (): ?string => ChatUsers::preloadHint(ChatUsers::current()))
                    ->searchable()
                    ->native(false)
                    ->required(),
            ])
            ->modalSubmitActionLabel(__('filament-chat::chat.start'))
            ->action(function (array $data): void {
                $me = ChatUsers::current();
                $other = ChatUsers::findChattable($data['user_id'] ?? null);

                if ($me === null || $other === null) {
                    return;
                }

                try {
                    $conversation = app(ChatService::class)->startDirect($me, $other);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $this->open($conversation->ulid);
            });
    }

    public function newGroupAction(): Action
    {
        return Action::make('newGroup')
            ->visible(fn (): bool => ChatConfig::groups())
            ->label(__('filament-chat::chat.new_group'))
            ->icon('heroicon-o-user-group')
            ->color('gray')
            ->size('sm')
            ->modalWidth('lg')
            ->schema($this->groupFields())
            ->modalSubmitActionLabel(__('filament-chat::chat.create_group'))
            ->action(function (array $data): void {
                $me = ChatUsers::current();

                if ($me === null) {
                    return;
                }

                try {
                    $conversation = app(ChatService::class)->createGroup(GroupData::fromArray($data), $me);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $this->open($conversation->ulid);
            });
    }

    public function manageGroupAction(): Action
    {
        return Action::make('manageGroup')
            ->label(__('filament-chat::chat.manage_group'))
            ->icon('heroicon-o-cog-6-tooth')
            ->iconButton()
            ->color('gray')
            ->modalHeading(__('filament-chat::chat.manage_group'))
            ->modalWidth('lg')
            ->visible(fn (): bool => ChatConfig::groups() && ($c = $this->current()) !== null && Gate::allows('update', $c))
            ->fillForm(fn (): array => ($c = $this->current()) === null ? [] : [
                'title' => $c->title,
                // The creator is not in the options — a bare key would show; the repository keeps them anyway.
                'member_ids' => array_values(array_diff(
                    app(ConversationRepository::class)->activeMemberIds($c),
                    [ChatUsers::current()?->getKey()],
                )),
            ])
            ->schema($this->groupFields())
            ->modalSubmitActionLabel(__('filament-chat::chat.save_group'))
            ->action(function (array $data): void {
                $conversation = $this->current();

                if ($conversation === null || !Gate::allows('update', $conversation)) {
                    return;
                }

                try {
                    app(ChatService::class)->updateGroup($conversation, GroupData::fromArray($data));
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                }
            });
    }

    public function leaveGroupAction(): Action
    {
        // A record conversation is left like a group but come back to by writing, not by being added.
        $record = fn (): bool => $this->current()?->isRecord() ?? false;

        return Action::make('leaveGroup')
            ->label(fn (): string => __($record() ? 'filament-chat::chat.leave_record' : 'filament-chat::chat.leave_group'))
            ->icon('heroicon-o-arrow-right-start-on-rectangle')
            ->iconButton()
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (): string => __($record() ? 'filament-chat::chat.leave_record' : 'filament-chat::chat.leave_group'))
            // Rejoined by writing only where an add-on lets readers in; otherwise only its participants read it.
            ->modalDescription(fn (): string => __(match (true) {
                !$record() => 'filament-chat::chat.leave_group_hint',
                ($c = $this->current()) !== null && RecordAccess::decides($c) => 'filament-chat::chat.leave_record_hint',
                default => 'filament-chat::chat.leave_record_hint_no_rejoin',
            }))
            ->visible(fn (): bool => ($c = $this->current()) !== null && Gate::allows(ConversationPolicy::LEAVE, $c))
            ->action(function (): void {
                $conversation = $this->current();
                $me = ChatUsers::current();

                if ($conversation === null || $me === null || !Gate::allows(ConversationPolicy::LEAVE, $conversation)) {
                    return;
                }

                app(ChatService::class)->leave($conversation, $me);
            });
    }

    /**
     * Mute / unmute the open conversation for oneself: no bell, no toast, not in the total
     * unread count (a mention still rings).
     */
    public function toggleMuteAction(): Action
    {
        $muted = fn (): bool => ($c = $this->current()) !== null && ($me = ChatUsers::current()) !== null
            && app(ConversationRepository::class)->isMuted($c, $me);

        return Action::make('toggleMute')
            ->label(fn (): string => __($muted() ? 'filament-chat::chat.unmute' : 'filament-chat::chat.mute'))
            ->icon(fn (): string => $muted() ? 'heroicon-o-bell-slash' : 'heroicon-o-bell')
            ->iconButton()
            ->color('gray')
            ->visible(fn (): bool => ($c = $this->current()) !== null && Gate::allows(ConversationPolicy::MUTE, $c))
            ->action(function () use ($muted): void {
                $conversation = $this->current();
                $me = ChatUsers::current();

                if ($conversation === null || $me === null || !Gate::allows(ConversationPolicy::MUTE, $conversation)) {
                    return;
                }

                app(ChatService::class)->setMuted($conversation, $me, !$muted());
                // The badge in the dock follows (muted conversations are not in the total).
                $this->dispatch(self::EVENT_READ);
            });
    }

    public function attachRecordAction(): Action
    {
        $references = app(ChatManager::class)->state()->references;

        return Action::make('attachRecord')
            ->label(__('filament-chat::chat.attach_record'))
            ->icon('heroicon-o-link')
            ->iconButton()
            ->color('gray')
            ->modalHeading(__('filament-chat::chat.attach_record'))
            ->modalWidth('lg')
            ->schema([
                Select::make('reference_type')
                    ->label(__('filament-chat::chat.reference_type'))
                    ->options(fn (): array => $references->options())
                    ->default(fn (): ?string => array_key_first($references->all()))
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('reference_id', null))
                    ->required(),
                Select::make('reference_id')
                    ->label(__('filament-chat::chat.reference_record'))
                    ->searchable()
                    ->native(false)
                    ->getSearchResultsUsing(fn (string $search, Get $get): array => self::searchRecords($get('reference_type'), $search))
                    ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => self::recordLabel($get('reference_type'), $value))
                    ->required(),
            ])
            ->modalSubmitActionLabel(__('filament-chat::chat.attach'))
            ->action(function (array $data): void {
                $id = Keys::normalize($data['reference_id'] ?? null);

                if (is_string($data['reference_type'] ?? null) && $id !== null) {
                    $this->attach($data['reference_type'], $id);
                }
            });
    }

    public function render(): View
    {
        $user = ChatUsers::current();
        $conversations = $user !== null ? $this->conversationList($user) : new Collection;
        $current = $this->current();
        $messages = $this->loadMessages($current);
        $references = app(ChatManager::class)->state()->references;
        $canSend = $current !== null && Gate::allows(ConversationPolicy::SEND, $current);
        $replying = $current !== null && $this->replyingTo !== null && ChatConfig::replies()
            ? app(MessageRepository::class)->findInConversation($current, $this->replyingTo, $this->messageScope())
            : null;

        if ($replying !== null && $this->isMessageTombstone($replying)) {
            $replying = null;
        }

        // Groups I left: preview only what I could see — the last message before leaving.
        $previews = [];

        $myId = $user?->getKey();

        foreach ($myId !== null ? $conversations : [] as $item) {
            $leftAt = $item->participants->firstWhere('user_id', $myId)?->left_at;

            if ($leftAt !== null) {
                $previews[$item->id] = app(MessageRepository::class)->lastUntil($item, $leftAt);
            }
        }

        $tombstones = $this->tombstones($messages, $conversations, $previews);

        // Rendering is the heartbeat (throttled in the cache); then the dots of whoever is on screen.
        Presence::touch($user);
        [$presence, $onlineCount] = $this->presenceData($conversations, $user, $current);
        $names = [];

        foreach ($current->participants ?? [] as $participant) {
            if ($participant->user !== null) {
                $names[$participant->user_id] = ChatUsers::name($participant->user);
            }
        }

        $avatars = [];

        if (ChatConfig::avatars()) {
            foreach ($current->participants ?? [] as $participant) {
                if ($participant->user !== null) {
                    $avatars[$participant->user_id] = ChatUsers::avatar($participant->user);
                }
            }
        }

        $mentionsRemote = ChatConfig::mentions() && $current !== null && $this->mentionsRemote($current);

        // One query per reference type for the whole feed, not one per message.
        $messageReferences = $references->presentMany(
            $messages->mapWithKeys(fn (Message $message): array => [$message->id => [$message->reference_type, $message->reference_id]])->all(),
        );

        return view('filament-chat::livewire.chat-window', [
            'me' => $user,
            // Renders the extensions' markup for a named place: {{ $hook(ChatHook::COMPOSER_TOOLS) }}.
            'hook' => fn (ChatHook $place, array $context = []): HtmlString => app(ChatManager::class)->state()->hooks->render($place, $this, ['conversation' => $current, ...$context]),
            // An add-on's own markup for a system message (ChatManager::renderSystemMessageUsing()), or null.
            'systemMessage' => fn (Message $message): ?HtmlString => $current === null ? null : app(ChatManager::class)->renderSystemMessage(
                $message,
                $current,
                fn (): HtmlString => app(ChatManager::class)->state()->hooks->render(ChatHook::SYSTEM_MESSAGE_AFTER, $this, ['conversation' => $current, 'message' => $message]),
            ),
            'tombstones' => $tombstones,
            'messageReferences' => $messageReferences,
            'conversations' => $conversations,
            'previews' => $previews,
            'unread' => $user !== null ? app(ConversationRepository::class)->unreadByConversation($user) : [],
            'current' => $current,
            'messages' => $messages,
            'hasOlder' => $current !== null && $messages->isNotEmpty()
                && app(MessageRepository::class)->hasOlderThan($current, $messages->first()->id, $this->messageScope()),
            // Read pointers come from the participants already loaded, once per render.
            'readStatus' => ChatConfig::readReceipts() && $current !== null && $user !== null
                ? ReadStatus::for($current->participants, $user->getKey(), $user, $current)
                : null,
            'reactions' => app(ReactionRepository::class)->forMessages(
                array_values($messages->map(fn (Message $message): int => $message->id)->all()),
            ),
            'canSend' => $canSend,
            'replying' => $replying,
            'repliesOn' => ChatConfig::replies(),
            // Stored quotes render whenever the column exists, even with replies off in config.
            'quotesOn' => ChatConfig::repliesAvailable(),
            // Own messages that may still be edited — the policy rule without a query per message.
            'editable' => $canSend && $user !== null
                ? array_values($messages->reject(fn (Message $message): bool => isset($tombstones[$message->id]))->filter(fn (Message $message): bool => MessagePolicy::editableBy($message, $user))->map(fn (Message $message): int => $message->id)->all())
                : [],
            // key → name of everyone in the conversation: mentions in messages are highlighted by it.
            'names' => $names,
            // Whom "@" offers in the composer — or, when they are looked up as one types, nobody up front.
            'mentionable' => ChatConfig::mentions() && $current !== null && $user !== null && !$mentionsRemote
                ? $this->mentionCandidates($current, $user, '')
                : [],
            'mentionsRemote' => $mentionsRemote,
            'avatars' => $avatars,
            'presence' => $presence,
            'onlineCount' => $onlineCount,
            'presenceOn' => Presence::enabled(),
            'badgePolling' => ChatConfig::badgePolling(),
            'avatarsOn' => ChatConfig::avatars(),
            // Explicit flags: an action rendered already in mount() is shown disabled
            // by Filament rather than hidden, so the group buttons render only on these.
            'canManage' => ChatConfig::groups() && $current !== null && Gate::allows('update', $current),
            'canLeave' => $current !== null && $current->exists && Gate::allows(ConversationPolicy::LEAVE, $current),
            'canMute' => $current !== null && $current->exists && Gate::allows(ConversationPolicy::MUTE, $current),
            'muted' => $user !== null ? array_fill_keys(app(ConversationRepository::class)->mutedConversationIds($user), true) : [],
            'canAttach' => !$references->isEmpty(),
            // Without a composer: "you left this group" only for whoever did leave it; anyone else reads it read-only.
            'leftIt' => $current !== null && $user !== null && !RecordAccess::decides($current)
                && $current->participants->firstWhere('user_id', $user->getKey())?->left_at !== null,
            'members' => $current !== null && $current->exists && $current->isMultiParty()
                ? app(ConversationRepository::class)->activeMembers($current)
                : collect(),
            'pendingReference' => $references->present($this->referenceType, $this->referenceId),
            'pageReference' => $this->referenceType === null
                ? $references->present($this->pageReferenceType, $this->pageReferenceId)
                : null,
            'realtime' => ChatConfig::realtime(),
            'polling' => ChatConfig::polling(),
            'color' => ChatConfig::color(),
            'groups' => ChatConfig::groups(),
            'mentionsOn' => ChatConfig::mentions(),
            'reactionsOn' => ChatConfig::reactions(),
        ]);
    }

    private function saveEdit(Conversation $conversation, Model $user): void
    {
        $message = app(MessageRepository::class)->findInConversation($conversation, (string) $this->editing, $this->messageScope());

        // A message deleted since the edit began (a tombstone) can no longer be saved.
        if ($message === null || $this->isMessageTombstone($message)) {
            $this->cancelEdit();

            return;
        }

        try {
            app(ChatService::class)->edit($conversation, $message, $user, $this->body);
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $this->editing = null;
        $this->body = '';
        $this->dispatch(self::EVENT_SENT);
    }

    /**
     * Extension seam: may a message be sent with no text and no record reference? An extension
     * that carries content some other way (attachments it keeps in its own state) says yes
     * while that content is there. Asked on every send; default: no.
     */
    /**
     * The conversations the list shows — the person's own, filtered by the search box. A subclass may show
     * others (an inbox of conversations waiting for a reply); each needs `participants.user` and `latestMessage.author`
     * loaded, as ConversationRepository::listFor() does.
     *
     * @return Collection<int, Conversation>
     */
    protected function conversationList(Model $user): Collection
    {
        return app(ConversationRepository::class)->listFor($user, $this->search);
    }

    protected function canSendWithoutBody(): bool
    {
        return false;
    }

    /**
     * Extension seam: runs inside the send transaction, right after the message row is stored —
     * the place to write the extension's own rows (attachments). Throwing rolls the message back;
     * an InvalidArgumentException is shown to the person as a notification.
     */
    protected function beforeMessageCommit(Message $message): void {}

    /**
     * Extension seam: a message was sent from this window (after the commit). Reset the
     * extension's own composer state here.
     */
    protected function afterMessageSent(Message $message): void {}

    /**
     * Extension seam: the open conversation changed — another one was opened (the list, a toast, a
     * search hit) or the person went back to the list (`$to` null). Drop state that belongs to the
     * conversation you were in (pending uploads, a draft). Ulids; `$from` is null on the first open.
     */
    protected function conversationChanged(?string $from, ?string $to): void {}

    /**
     * Extension seam: the conversation shown while none is open — typically a record's, not stored yet
     * ({@see ConversationRepository::draftForSubject()}). Shown only if the person may view it; its first message
     * stores it through {@see persistDraft()}. Default: none.
     */
    protected function draftConversation(): ?Conversation
    {
        return null;
    }

    /**
     * Extension seam: store the draft (its first message is being sent) and return the stored conversation —
     * {@see ConversationRepository::createForSubject()}, which returns the one a parallel first message stored.
     * Runs inside the message's transaction. Required when {@see draftConversation()} returns a draft.
     */
    protected function persistDraft(Conversation $draft, Model $author): Conversation
    {
        throw new LogicException(static::class.' shows a draft conversation but does not override persistDraft().');
    }

    /**
     * Extension seam: are the people "@" offers looked up as one types ({@see searchMentions()}) rather than sent
     * with the page? Default: in a record conversation an add-on decides about ({@see RecordAccess}) once it
     * registered a mentionables resolver.
     */
    protected function mentionsRemote(Conversation $conversation): bool
    {
        return $conversation->isRecord() && RecordAccess::decides($conversation) && app(ChatManager::class)->mentionablesResolver() !== null;
    }

    /**
     * Extension seam: whom "@" offers for the term. Looked up remotely — the mentionables resolver's people who may
     * view the record (at most 20); otherwise the active members but me, all of them (the list scrolls).
     *
     * @return list<array{key: int|string, name: string, avatar: string|null}>
     */
    protected function mentionCandidates(Conversation $conversation, Model $me, string $term): array
    {
        if ($this->mentionsRemote($conversation)) {
            return array_values(app(ChatService::class)->mentionables($conversation, $me, $term, 20)
                ->map(fn (Model $person): array => [
                    'key' => $person->getKey(),
                    'name' => ChatUsers::name($person),
                    'avatar' => ChatConfig::avatars() ? ChatUsers::avatar($person) : null,
                ])
                ->all());
        }

        $people = [];

        foreach ($conversation->participants as $participant) {
            $person = $participant->user;

            if ($person !== null && $participant->isActive() && !Keys::same($participant->user_id, $me->getKey())) {
                $people[] = [
                    'key' => $participant->user_id,
                    'name' => ChatUsers::name($person),
                    'avatar' => ChatConfig::avatars() ? ChatUsers::avatar($person) : null,
                ];
            }
        }

        return array_values(collect($people)->sortBy('name')->all());
    }

    /**
     * The composer's "@" asks as one types, when the people are looked up remotely ({@see mentionsRemote()}) —
     * only someone who may write into the conversation.
     *
     * @return list<array{key: int|string, name: string, avatar: string|null}>
     */
    #[Renderless]
    public function searchMentions(string $term): array
    {
        $conversation = $this->current();
        $me = ChatUsers::current();

        if (!ChatConfig::mentions() || $conversation === null || $me === null || !$this->mentionsRemote($conversation)
            || !Gate::allows(ConversationPolicy::SEND, $conversation)) {
            return [];
        }

        return $this->mentionCandidates($conversation, $me, mb_substr($term, 0, 40));
    }

    /**
     * Extension seam: shape every query that loads the feed's messages — eager-load relations,
     * or include what a global scope hides (`withTrashed()` for soft deletes). Applied to the
     * page, the counts behind "load older" and the unread line, jumps and the read pointer alike,
     * so they agree. Must return the query it was given (or one built from it).
     *
     * @param Builder<Message> $query
     *
     * @return Builder<Message>
     */
    protected function modifyMessagesQuery(Builder $query): Builder
    {
        return $query;
    }

    /**
     * Extension seam: is the message shown as «Message deleted»? Then the feed hides its text,
     * record, reactions, quote text and menu, and the list preview, a quote of it and the
     * composer's reply strip stay silent about the text. Default: never (the free chat has no deletes).
     */
    protected function isMessageTombstone(Message $message): bool
    {
        return false;
    }

    /**
     * @return Closure(Builder<Message>): Builder<Message>
     */
    private function messageScope(): Closure
    {
        return fn (Builder $query): Builder => $this->modifyMessagesQuery($query);
    }

    /**
     * Ids of the messages shown as tombstones — the feed, the originals it quotes and the list
     * previews — as `[id => true]`.
     *
     * @param Collection<int, Message>    $messages
     * @param iterable<int, Conversation> $conversations
     * @param array<int, ?Message>        $previews
     *
     * @return array<int, true>
     */
    private function tombstones(Collection $messages, iterable $conversations, array $previews): array
    {
        $candidates = [];

        foreach ($messages as $message) {
            $candidates[] = $message;
            $candidates[] = $message->relationLoaded('replyTo') ? $message->replyTo : null;
        }

        foreach ($conversations as $item) {
            $candidates[] = $item->relationLoaded('latestMessage') ? $item->latestMessage : null;
        }

        $found = [];

        foreach ([...$candidates, ...$previews] as $message) {
            if ($message !== null && $this->isMessageTombstone($message)) {
                $found[$message->id] = true;
            }
        }

        return $found;
    }

    /**
     * The open conversation — only if the person may see it (the ulid comes from the client). With none open, the
     * draft ({@see draftConversation()}) if there is one the person may see.
     */
    protected function current(): ?Conversation
    {
        if ($this->conversation === null) {
            $draft = $this->draftConversation();

            if ($draft === null || !Gate::allows('view', $draft)) {
                return null;
            }

            return $draft->exists ? $draft->loadMissing('participants.user') : $draft->setRelation('participants', new Collection);
        }

        $conversation = app(ConversationRepository::class)->findByUlid($this->conversation);

        if ($conversation === null || !Gate::allows('view', $conversation)) {
            return null;
        }

        return $conversation->loadMissing('participants.user');
    }

    /**
     * @return Collection<int, Message>
     */
    private function loadMessages(?Conversation $conversation): Collection
    {
        $user = ChatUsers::current();

        if ($conversation === null || !$conversation->exists || $user === null) {
            return new Collection;
        }

        // Whoever left a group sees the history up to leaving only.
        $leftAt = app(ConversationRepository::class)->historyLimit($conversation, $user);

        return app(MessageRepository::class)->latest($conversation, $this->limit, $leftAt, $this->messageScope());
    }

    private function markRead(Conversation $conversation): void
    {
        if (!$this->isViewed() || !$conversation->exists) {
            return;
        }

        $user = ChatUsers::current();

        if ($user === null) {
            return;
        }

        // Only the newest visible id is needed — not the whole page with its relations.
        $leftAt = app(ConversationRepository::class)->historyLimit($conversation, $user);
        $lastId = app(MessageRepository::class)->latestId($conversation, $leftAt, $this->messageScope());

        if ($lastId !== null && app(ChatService::class)->markRead($conversation, $user, $lastId)) {
            $this->dispatch(self::EVENT_READ)->to(ChatDock::class);
        }
    }

    /**
     * @return list<\Filament\Schemas\Components\Component>
     */
    private function groupFields(): array
    {
        return [
            TextInput::make('title')
                ->label(__('filament-chat::chat.group_title'))
                ->required()
                ->maxLength(120),
            Select::make('member_ids')
                ->label(__('filament-chat::chat.members'))
                ->options(fn (): array => ChatUsers::preload(ChatUsers::current()))
                ->getSearchResultsUsing(fn (string $search): array => ChatUsers::search($search, ChatUsers::current()))
                ->getOptionLabelsUsing(fn (array $values): array => ChatUsers::labels(array_values($values)))
                ->helperText(fn (): ?string => ChatUsers::preloadHint(ChatUsers::current()))
                ->multiple()
                ->searchable()
                ->native(false)
                ->required(),
        ];
    }

    /**
     * Records of the chosen type for a reference — only those the person may open.
     *
     * @return array<int|string, string>
     */
    private static function searchRecords(mixed $type, string $search): array
    {
        $reference = app(ChatManager::class)->state()->references->get(is_string($type) ? $type : null);

        if ($reference === null || trim($search) === '') {
            return [];
        }

        $options = [];

        foreach ($reference->searchRecords($search) as $record) {
            /** @var Model $record */
            if ($reference->canView($record)) {
                $options[$record->getKey()] = $reference->getTitle($record);
            }
        }

        return $options;
    }

    private static function recordLabel(mixed $type, mixed $id): ?string
    {
        $id = Keys::normalize($id);

        if (!is_string($type) || $id === null) {
            return null;
        }

        return app(ChatManager::class)->state()->references->present($type, $id)['label'] ?? null;
    }
}
