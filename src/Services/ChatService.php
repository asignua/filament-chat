<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Services;

use Asignua\FilamentChat\Data\AgentAuthor;
use Asignua\FilamentChat\Data\GroupData;
use Asignua\FilamentChat\Data\MessageData;
use Asignua\FilamentChat\Enums\Reaction;
use Asignua\FilamentChat\Events\ChatUpdated;
use Asignua\FilamentChat\Events\MessageEdited;
use Asignua\FilamentChat\Events\MessageNotified;
use Asignua\FilamentChat\Events\MessageSent;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Notifications\MentionNotification;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Policies\ConversationPolicy;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Repositories\MessageRepository;
use Asignua\FilamentChat\Repositories\ReactionRepository;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\Mentions;
use Asignua\FilamentChat\Support\PanelScope;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Support\Tenancy;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The chat with its side effects: after a write — an event into the members'
 * sockets and a bell notification for whom it is the first unread message in
 * the conversation (after that only the counter grows, so the bell is not
 * flooded). Columns are written by the repositories.
 */
class ChatService
{
    /** How many people the mentionables resolver is asked for per "@" handle of a message. */
    private const int MENTION_LOOKUP = 20;

    public function __construct(
        private readonly ConversationRepository $conversations,
        private readonly MessageRepository $messages,
        private readonly ReactionRepository $reactions,
    ) {}

    /**
     * @param (Closure(Message): void)|null $inTransaction runs right after the message is stored, in the
     *                                                     same transaction — an extension stores its own
     *                                                     rows (attachments) there, and a throw rolls
     *                                                     the message back
     */
    public function send(Conversation $conversation, Model $author, MessageData $data, ?Closure $inTransaction = null): Message
    {
        $this->ensureInTenant($conversation);

        // Where an add-on decides about a record conversation, whoever may write into it joins it by writing (in the
        // message's transaction); elsewhere only an active member writes.
        $joins = RecordAccess::decides($conversation);
        $authorId = ChatUsers::key($author->getKey());

        if ($joins
            ? $authorId === null || !RecordAccess::allows($conversation, $author, RecordAccess::SEND)
            : !($this->conversations->participant($conversation, $author)?->isActive() ?? false)) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }

        // A conversation an add-on makes read-only for this member (ChatManager::mayPostUsing()).
        if (!app(ChatManager::class)->mayPost($author, $conversation)) {
            throw new InvalidArgumentException(__('filament-chat::chat.read_only_hint'));
        }

        $mentions = $this->mentionsIn($conversation, $author, $data->body);
        // Mentioned people who may view the record but are not in yet join with the message (and so hear of it).
        $newcomers = $joins ? $this->newcomers($conversation, $mentions) : [];

        // Only a message of this very conversation can be answered — the ulid comes from the client.
        $replyTo = ChatConfig::replies() && $data->replyTo !== null
            ? $this->messages->findInConversation($conversation, $data->replyTo)
            : null;

        $message = DB::transaction(function () use ($conversation, $author, $authorId, $joins, $newcomers, $data, $mentions, $replyTo, $inTransaction): Message {
            if ($joins) {
                // Sends into a record conversation take turns (the row is locked until the commit — touchLastMessage()
                // locks it anyway, only later): two first messages at once would otherwise each read the members
                // before the other's join committed, and the one who committed last would never be rung.
                $this->conversations->lockForWriting($conversation);
                $this->conversations->join($conversation, $authorId);
            }

            foreach ($newcomers as $id) {
                $this->conversations->join($conversation, $id);
            }

            $message = $this->messages->create($conversation, $author, $data, $mentions, $replyTo?->id);

            if ($inTransaction !== null) {
                $inTransaction($message);
            }

            $this->conversations->touchLastMessage($conversation, $message);
            $this->conversations->markRead($conversation, $author, $message->id);

            return $message;
        });

        $members = $this->conversations->activeMembers($conversation);

        $this->broadcast(
            $conversation,
            array_values(RecordAccess::filter($conversation, $members, RecordAccess::LIST)->map(fn (Model $member): string => ChatUsers::broadcastKey($member))->all()),
            $message,
            $author,
        );

        $this->ring($conversation, $message, $author, $members, $mentions, true, true, true);

        // After the commit — and after the host's own transaction, if the call sits in one.
        DB::afterCommit(static fn () => MessageSent::dispatch($message));

        return $message;
    }

    /**
     * A message no person wrote — a moderation notice, «The event was published» — shown to every reader in their own
     * language: `$key` is a translation key (`'app.chat.published'`), `$params` its parameters (plain values, rendered as
     * text). It counts as unread and rings the members like any first unread message (muted ones excepted); it has
     * no author, so it is never theirs to edit or delete, and nobody joins by it. The body stores the text in the
     * app's locale, for search and exports; `messages.system_locales` adds the texts in those locales (`system.texts`),
     * which an add-on's search reads too. Needs the `add_system_to_filament_chat_messages` migration (1.16).
     *
     * `$notify` may be a closure asked for each member about to be rung — fn (Model $member, Message $message): bool —
     * before the bell is decided: false — no bell for them (send your own e-mail, mark the conversation read…); true —
     * the bell follows its usual rule (the first unread message).
     *
     * `$inTransaction` runs right after the message is stored, in the same transaction, before anyone hears of it — an
     * add-on stores its own rows there (Chat Pro: files, a link), and a throw rolls the message back.
     *
     * @param array<string, scalar|null>         $params
     * @param bool|Closure(Model, Message): bool $notify
     * @param (Closure(Message): void)|null      $inTransaction
     *
     * @throws LogicException without the migration
     */
    public function sendSystem(Conversation $conversation, string $key, array $params = [], bool|Closure $notify = true, ?Closure $inTransaction = null): Message
    {
        if (!ChatConfig::systemMessagesAvailable()) {
            throw new LogicException('System messages need the add_system_to_filament_chat_messages migration (php artisan filament-chat:install).');
        }

        $this->ensureInTenant($conversation);

        $message = DB::transaction(function () use ($conversation, $key, $params, $inTransaction): Message {
            $model = ChatConfig::messageModel();
            $message = new $model;
            $message->conversation_id = $conversation->id;
            $message->user_id = null;
            $locale = (string) config('app.locale');
            $text = __($key, $params, $locale);
            $message->body = is_string($text) ? $text : $key;
            $texts = [];

            foreach (ChatConfig::systemLocales() as $other) {
                $translated = __($key, $params, $other);

                if ($other !== $locale && is_string($translated) && $translated !== $message->body) {
                    $texts[$other] = $translated;
                }
            }

            $message->system = ['key' => $key, 'params' => $params] + ($texts !== [] ? ['texts' => $texts] : []);
            $message->save();

            if ($inTransaction !== null) {
                $inTransaction($message);
            }

            $this->conversations->touchLastMessage($conversation, $message);

            return $message;
        });

        $members = $this->conversations->activeMembers($conversation);

        $this->broadcast(
            $conversation,
            array_values(RecordAccess::filter($conversation, $members, RecordAccess::LIST)->map(fn (Model $member): string => ChatUsers::broadcastKey($member))->all()),
            $message,
        );

        $this->ring($conversation, $message, null, $members, [], $notify, true);

        DB::afterCommit(static fn () => MessageSent::dispatch($message));

        return $message;
    }

    /**
     * A message from code under an agent identity — a bot, an assistant, an integration — with no user account behind it:
     * `user_id` is null and the message carries the agent's key, name and avatar (`agent`). It has the side effects of a
     * person's message: counts as unread for every active member, rings them like any first unread message (muted ones
     * excepted), rings the members it mentions by name (even muted ones), may answer a message of the conversation
     * (`$data->replyTo`) and is broadcast to all members. The code is trusted: only the tenant is checked — no membership,
     * posting rule or limit — and nobody joins or has anything marked read by it. Needs the
     * `add_agent_to_filament_chat_messages` migration. An add-on may leave agent messages out of what is unread
     * ({@see ChatManager::countAgentMessagesAsUnread()}): then only the members it mentions are rung; and stop its
     * mentions from ringing ({@see ChatManager::ringAgentMentions()}).
     *
     * `$inTransaction` runs right after the message is stored, in the same transaction, before anyone hears of it — an
     * add-on stores its own rows there (Chat Pro: files, a link), and a throw rolls the message back.
     *
     * @param (Closure(Message): void)|null $inTransaction
     *
     * @throws LogicException           without the migration
     * @throws InvalidArgumentException for another tenant's conversation or an empty message
     */
    public function sendAsAgent(Conversation $conversation, AgentAuthor $agent, MessageData $data, ?Closure $inTransaction = null): Message
    {
        if (!ChatConfig::agentMessagesAvailable()) {
            throw new LogicException('Agent messages need the add_agent_to_filament_chat_messages migration (php artisan filament-chat:install).');
        }

        $this->ensureInTenant($conversation);

        $mentions = [];

        if (ChatConfig::mentions() && str_contains($data->body, '@')) {
            $mentions = Mentions::find($data->body, $this->memberNames($conversation));
        }

        // Only a message of this very conversation can be answered.
        $replyTo = ChatConfig::replies() && $data->replyTo !== null
            ? $this->messages->findInConversation($conversation, $data->replyTo)
            : null;

        $message = DB::transaction(function () use ($conversation, $agent, $data, $mentions, $replyTo, $inTransaction): Message {
            $message = $this->messages->create($conversation, null, $data, $mentions, $replyTo?->id, $agent);

            if ($inTransaction !== null) {
                $inTransaction($message);
            }

            $this->conversations->touchLastMessage($conversation, $message);

            return $message;
        });

        $members = $this->conversations->activeMembers($conversation);

        $this->broadcast(
            $conversation,
            array_values(RecordAccess::filter($conversation, $members, RecordAccess::LIST)->map(fn (Model $member): string => ChatUsers::broadcastKey($member))->all()),
            $message,
        );

        // Left out of what is unread (an add-on's choice): only its mentions ring — unless they ring nobody either.
        $manager = app(ChatManager::class);
        $counts = $manager->agentMessagesCountAsUnread();
        $this->ring($conversation, $message, null, $members, $manager->agentMentionsRing() ? $mentions : [], true, $counts, $counts);

        DB::afterCommit(static fn () => MessageSent::dispatch($message));

        return $message;
    }

    /**
     * Whom a message rings, and the bells and the {@see MessageNotified} event that follow. The lists are worked out when
     * the bells are on or something listens to the event; the bells go only when they are on, and only to those who
     * `notify()`; the event is dispatched after the commit when somebody is rung. `$entire` is false for an edit:
     * only the new mentions ring, no first-unread message; `$withAlso` adds the add-on's extra people (a sent message only).
     *
     * @param Collection<int, Model>             $members
     * @param list<int|string>                   $mentions
     * @param bool|Closure(Model, Message): bool $notify
     */
    private function ring(Conversation $conversation, Message $message, ?Model $author, Collection $members, array $mentions, bool|Closure $notify, bool $entire, bool $withAlso = false): void
    {
        $bells = ChatConfig::databaseNotifications();

        if (!$bells && !Event::hasListeners(MessageNotified::class)) {
            return;
        }

        $also = $withAlso ? $this->alsoNotified($conversation, $message, $author, $members) : new Collection;
        // Kept apart from the members the message rings ($also never holds a member): each list gets its bells, and only
        // the keys are merged for the event.
        [$mentioned, $rung] = $this->ringList($conversation, $message, $author, $members, $mentions, $notify, $entire);

        if ($bells) {
            foreach ($also as $person) {
                if (method_exists($person, 'notify')) {
                    $person->notify(new NewMessageNotification($conversation, $message));
                }
            }

            foreach ($mentioned as $member) {
                if (method_exists($member, 'notify')) {
                    $member->notify(new MentionNotification($conversation, $message));
                }
            }

            foreach ($rung as $member) {
                if (method_exists($member, 'notify')) {
                    $member->notify(new NewMessageNotification($conversation, $message));
                }
            }
        }

        if ($mentioned->isNotEmpty() || $rung->isNotEmpty() || $also->isNotEmpty()) {
            $keys = fn (Collection $people): array => array_values($people->map(fn (Model $person): int|string => $person->getKey())->all());
            $event = new MessageNotified($message, $keys($mentioned), [...$keys($rung), ...$keys($also)]);

            DB::afterCommit(static fn () => Event::dispatch($event));
        }
    }

    /**
     * The members a message rings: a mention always (even in a muted conversation), otherwise — for a whole message —
     * the first unread one, and not for a muted conversation or when `$notify` says no.
     *
     * @param Collection<int, Model>             $members
     * @param list<int|string>                   $mentions
     * @param bool|Closure(Model, Message): bool $notify
     *
     * @return array{0: Collection<int, Model>, 1: Collection<int, Model>} mentioned, rung
     */
    private function ringList(Conversation $conversation, Message $message, ?Model $author, Collection $members, array $mentions, bool|Closure $notify, bool $entire): array
    {
        $mentioned = new Collection;
        $rung = new Collection;

        if ($notify === false) {
            return [$mentioned, $rung];
        }

        // Only those an add-on lets be notified about a record conversation (a mention included).
        $members = RecordAccess::filter($conversation, $members, RecordAccess::NOTIFY);
        // Someone detached from the tenant since is still a member of the conversation, but gets no text of it.
        $belonging = Tenancy::belonging($conversation, array_values($members->map(fn (Model $member): int|string => $member->getKey())->all()));
        $muted = $entire ? $this->conversations->mutedMemberIds($conversation) : [];

        foreach ($members as $member) {
            if (!Keys::in($member->getKey(), $belonging) || ($author !== null && Keys::same($member->getKey(), $author->getKey()))) {
                continue;
            }

            // A mention always rings, even in a muted conversation; otherwise only the first unread message does.
            if (Keys::in($member->getKey(), $mentions)) {
                $mentioned->push($member);
            } elseif ($entire && !Keys::in($member->getKey(), $muted)
                && ($notify === true || $notify($member, $message) === true)
                && $this->conversations->unreadIn($conversation, $member) === 1) {
                $rung->push($member);
            }
        }

        return [$mentioned, $rung];
    }

    /**
     * People beyond the members an add-on rings about a message in a record conversation
     * ({@see ChatManager::alsoNotifyUsing()}): never the author or a current member (they have their own rule), only
     * those {@see RecordAccess} lets be notified and of the conversation's tenant — rung about every message they are
     * returned for, without joining.
     *
     * @param Collection<int, Model> $members the active members
     *
     * @return Collection<int, Model>
     */
    private function alsoNotified(Conversation $conversation, Message $message, ?Model $author, Collection $members): Collection
    {
        $resolver = app(ChatManager::class)->alsoNotifyResolver();

        if ($resolver === null || !RecordAccess::decides($conversation)) {
            return new Collection;
        }

        $taken = $author !== null ? [ChatUsers::broadcastKey($author) => true] : [];

        foreach ($members as $member) {
            $taken[ChatUsers::broadcastKey($member)] = true;
        }

        $people = new Collection;

        foreach ($resolver($conversation, $message, $members) as $person) {
            if ($person instanceof Model && !isset($taken[$key = ChatUsers::broadcastKey($person)])) {
                $taken[$key] = true;
                $people->push($person);
            }
        }

        $people = RecordAccess::filter($conversation, $people, RecordAccess::NOTIFY);

        if ($people->isEmpty()) {
            return $people;
        }

        $belonging = Tenancy::belonging($conversation, array_values($people->map(fn (Model $person): int|string => $person->getKey())->all()));

        return $people->filter(fn (Model $person): bool => Keys::in($person->getKey(), $belonging))->values();
    }

    /**
     * The author edits the text (MessagePolicy::update decides whether they
     * still may). People newly mentioned by the edit are notified.
     */
    public function edit(Conversation $conversation, Message $message, Model $user, string $body): Message
    {
        if ($message->conversation_id !== $conversation->id || !Gate::forUser($user)->allows('update', $message)) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_cannot_edit'));
        }

        $this->ensureInTenant($conversation);

        $before = $message->mentionIds();
        $previousBody = (string) $message->body;
        $mentions = $this->mentionsIn($conversation, $user, $body);

        $added = array_values(array_filter($mentions, fn (int|string $id): bool => !Keys::in($id, $before)));
        $newcomers = RecordAccess::decides($conversation) ? $this->newcomers($conversation, $added) : [];

        DB::transaction(function () use ($conversation, $message, $body, $mentions, $newcomers): void {
            foreach ($newcomers as $id) {
                $this->conversations->join($conversation, $id);
            }

            $this->messages->update($message, $body, $mentions);
        });

        $this->broadcast($conversation, $this->conversations->activeMemberKeys($conversation));

        DB::afterCommit(static fn () => MessageEdited::dispatch($message, $user, $previousBody));

        if ($added !== []) {
            $this->ring($conversation, $message, $user, $this->conversations->audience($conversation, RecordAccess::NOTIFY), $added, true, false);
        }

        return $message;
    }

    /**
     * Whom an add-on's mentionables resolver ({@see ChatManager::mentionablesUsing()}) offers for the term in a record
     * conversation: never the author, and only those {@see RecordAccess} lets view it — nobody where no record-access
     * resolver decides, so a mention never opens a participants-only conversation to someone — and nobody who left it
     * (as in a group: one who left is not mentioned back in). At most `$limit`.
     *
     * @return Collection<int, Model>
     */
    public function mentionables(Conversation $conversation, Model $author, string $term, int $limit): Collection
    {
        $resolver = app(ChatManager::class)->mentionablesResolver();

        if ($resolver === null || $limit < 1 || !RecordAccess::decides($conversation)) {
            return new Collection;
        }

        $left = Keys::many($conversation->participants()->whereNotNull('left_at')->pluck('user_id')->all());
        $people = [];

        foreach ($resolver($conversation, $author, $term, $limit) as $person) {
            if (count($people) >= $limit) {
                break;
            }

            if (!Keys::same($person->getKey(), $author->getKey()) && !Keys::in($person->getKey(), $left)
                && !Keys::in($person->getKey(), array_map(fn (Model $p): int|string => $p->getKey(), $people))
                && RecordAccess::allows($conversation, $person, RecordAccess::VIEW)) {
                $people[] = $person;
            }
        }

        return new Collection($people);
    }

    /**
     * People (but the author) mentioned in the text by name: the active members and, in a record conversation an
     * add-on decides about, whom its mentionables resolver finds for each "@" handle among those who may view it.
     *
     * @return list<int|string>
     */
    private function mentionsIn(Conversation $conversation, Model $author, string $body): array
    {
        if (!ChatConfig::mentions() || !str_contains($body, '@')) {
            return [];
        }

        $people = $this->memberNames($conversation, $author);

        foreach (Mentions::handles($body) as $handle) {
            foreach ($this->mentionables($conversation, $author, $handle, self::MENTION_LOOKUP) as $person) {
                $people[$person->getKey()] ??= ChatUsers::name($person);
            }
        }

        return Mentions::find($body, $people);
    }

    /**
     * The active members by key => name, except `$except` (the author of the message).
     *
     * @return array<int|string, string>
     */
    private function memberNames(Conversation $conversation, ?Model $except = null): array
    {
        $people = [];

        foreach ($this->conversations->activeMembers($conversation) as $member) {
            if ($except === null || !Keys::same($member->getKey(), $except->getKey())) {
                $people[$member->getKey()] = ChatUsers::name($member);
            }
        }

        return $people;
    }

    /**
     * Of the mentioned people, those not in the conversation now (never joined or left).
     *
     * @param list<int|string> $mentions
     *
     * @return list<int|string>
     */
    private function newcomers(Conversation $conversation, array $mentions): array
    {
        if ($mentions === []) {
            return [];
        }

        $members = $this->conversations->activeMemberIds($conversation);

        return array_values(array_filter($mentions, fn (int|string $id): bool => !Keys::in($id, $members)));
    }

    /**
     * The person has read up to `$messageId`. Others are told only when the
     * pointer moved: the authors of the messages it passed get ✓✓, and reading
     * again sends nothing, so there is no "read → event → read" loop. A read
     * reaches those authors (and the reader's own tabs) rather than the whole
     * group — in a big group every member's window would otherwise re-render
     * for every other member's read, which is quadratic. With read receipts
     * off only the reader's own tabs are told (their unread counter).
     */
    public function markRead(Conversation $conversation, Model $user, int $messageId): bool
    {
        if (!Tenancy::owns($conversation) || !PanelScope::owns($conversation)) {
            return false;
        }

        $before = $this->conversations->participant($conversation, $user)?->last_read_message_id;

        if (!$this->conversations->markRead($conversation, $user, $messageId)) {
            return false;
        }

        $keys = [ChatUsers::broadcastKey($user)];

        if (ChatConfig::readReceipts()) {
            $authors = array_diff($this->messages->authorIdsBetween($conversation, $before, $messageId), [$user->getKey()]);

            if ($authors !== []) {
                $model = ChatConfig::userModel();

                $manager = app(ChatManager::class);

                // Authors an add-on no longer lets see the record conversation, or hides this reader's reads from,
                // hear nothing of it.
                foreach (RecordAccess::filter($conversation, $model::query()->whereKey($authors)->get()->values(), RecordAccess::LIST) as $author) {
                    if (!$manager->readReceiptHidden($user, $author, $conversation)) {
                        $keys[] = ChatUsers::broadcastKey($author);
                    }
                }
            }
        }

        $this->broadcast($conversation, $keys, reader: ChatUsers::broadcastKey($user));

        return true;
    }

    /**
     * @throws InvalidArgumentException when the Gate refuses `startDirect` with that person (ConversationPolicy::START_DIRECT)
     */
    public function startDirect(Model $me, Model $other): Conversation
    {
        if (!Gate::forUser($me)->allows(ConversationPolicy::START_DIRECT, [ChatConfig::conversationModel(), $other])) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_cannot_start'));
        }

        return $this->conversations->findOrCreateDirect($me, $other);
    }

    public function createGroup(GroupData $data, Model $creator): Conversation
    {
        if (!ChatConfig::groups()) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_groups_off'));
        }

        $conversation = $this->conversations->createGroup($data, $creator);

        $this->broadcast($conversation, $this->conversations->activeMemberKeys($conversation));

        return $conversation;
    }

    /**
     * Rename a group and replace its members. Does NOT check who asks — the
     * caller authorizes first: `Gate::allows('update', $conversation)` (the
     * creator, while still a member).
     */
    public function updateGroup(Conversation $conversation, GroupData $data): Conversation
    {
        if (!ChatConfig::groups()) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_groups_off'));
        }

        $this->ensureInTenant($conversation);

        // Whoever was removed must see the change too — notify members before and after.
        $before = $this->conversations->activeMemberKeys($conversation);

        $this->conversations->updateGroup($conversation, $data);

        $this->broadcast($conversation, [...$before, ...$this->conversations->activeMemberKeys($conversation)]);

        return $conversation;
    }

    /**
     * `$user` leaves the group. Acts on whoever is passed — authorize with
     * `ConversationPolicy::LEAVE` when the user comes from a request.
     */
    public function leave(Conversation $conversation, Model $user): void
    {
        $this->ensureInTenant($conversation);

        $this->conversations->leave($conversation, $user);

        $this->broadcast($conversation, [...$this->conversations->activeMemberKeys($conversation), ChatUsers::broadcastKey($user)]);
    }

    /**
     * Mute or unmute the conversation for this person (an active member). Their other tabs are told,
     * so the badge and the list follow.
     */
    public function setMuted(Conversation $conversation, Model $user, bool $muted): void
    {
        $this->ensureInTenant($conversation);

        if (!Gate::forUser($user)->allows(ConversationPolicy::MUTE, $conversation)) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }

        if ($this->conversations->setMuted($conversation, $user, $muted)) {
            $this->broadcast($conversation, [ChatUsers::broadcastKey($user)]);
        }
    }

    /**
     * A reaction (the same one removes it, another replaces it). Active
     * members only — where an add-on decides about a record conversation, whoever may write into it, joining it as
     * by writing; no bell — members get the event and re-render the feed.
     */
    public function react(Conversation $conversation, Message $message, Model $user, Reaction $reaction): ?Reaction
    {
        if (!ChatConfig::reactions()) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_reactions_off'));
        }

        $this->ensureInTenant($conversation);

        $joins = RecordAccess::decides($conversation);
        $userId = ChatUsers::key($user->getKey());

        if ($message->conversation_id !== $conversation->id
            || ($joins
                ? $userId === null || !RecordAccess::allows($conversation, $user, RecordAccess::SEND)
                : !($this->conversations->participant($conversation, $user)?->isActive() ?? false))) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }

        if (!app(ChatManager::class)->mayPost($user, $conversation)) {
            throw new InvalidArgumentException(__('filament-chat::chat.read_only_hint'));
        }

        $result = DB::transaction(function () use ($conversation, $message, $user, $userId, $joins, $reaction): ?Reaction {
            $result = $this->reactions->toggle($message, $user, $reaction);

            // Reacting joins; taking a reaction back does not (someone who left stays out).
            if ($joins && $result !== null) {
                $this->conversations->join($conversation, $userId);
            }

            return $result;
        });

        $this->broadcast($conversation, $this->conversations->activeMemberKeys($conversation));

        return $result;
    }

    /**
     * Something outside the chat changed what a conversation shows (an extension's data on a message, e.g. marks on a
     * picture): its active members re-render the feed. Nothing is stored and nobody is notified.
     */
    public function changed(Conversation $conversation): void
    {
        $this->broadcast($conversation, $this->conversations->activeMemberKeys($conversation));
    }

    /**
     * A conversation of another tenant (or any conversation while no tenant resolves in a tenancy panel) is not to be
     * touched — the policies say the same, this is for code that calls the service directly.
     */
    private function ensureInTenant(Conversation $conversation): void
    {
        if (!Tenancy::owns($conversation) || !PanelScope::owns($conversation)) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }
    }

    /**
     * The socket is not the source of truth: if it is down the message is
     * already stored and the badge catches up by polling — so a failure is
     * only reported.
     *
     * @param list<string> $keys
     */
    private function broadcast(Conversation $conversation, array $keys, ?Message $message = null, ?Model $author = null, ?string $reader = null): void
    {
        $recipients = array_values(array_unique($keys));

        if ($recipients === [] || !ChatConfig::realtime()) {
            return;
        }

        try {
            event(new ChatUpdated(
                $recipients,
                $conversation->ulid,
                $message?->ulid,
                $author !== null ? ChatUsers::broadcastKey($author) : null,
                $reader,
                Tenancy::channelKeyOf($conversation),
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
