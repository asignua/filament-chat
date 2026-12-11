<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Repositories;

use Asignua\FilamentChat\Data\GroupData;
use Asignua\FilamentChat\Enums\ConversationType;
use Asignua\FilamentChat\Events\GroupMembersChanged;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Models\Participant;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\PanelScope;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Support\Tenancy;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Conversations and their members: creation, group membership, the read
 * pointer and everything the conversation list and unread badges read.
 *
 * Unread = someone else's message with an id above the member's
 * `last_read_message_id`, for a member who has not left.
 */
class ConversationRepository
{
    /**
     * @return Builder<Conversation>
     */
    public function query(): Builder
    {
        $model = ChatConfig::conversationModel();

        // Only the current tenant's (and, scoped by panel, the current panel's) conversations — nothing changes without.
        return PanelScope::scope(Tenancy::scope($model::query()));
    }

    public function findByUlid(string $ulid): ?Conversation
    {
        return $this->query()->where('ulid', $ulid)->first();
    }

    /**
     * One direct conversation per pair. A parallel creation trips over the
     * unique `direct_key` — then the one that made it first is returned.
     */
    public function findOrCreateDirect(Model $a, Model $b): Conversation
    {
        $aId = ChatUsers::key($a->getKey());
        $bId = ChatUsers::key($b->getKey());

        if ($aId === null || $bId === null || Keys::same($aId, $bId)) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_self'));
        }

        $this->ensureCanCreate([$aId, $bId]);

        // One direct conversation per pair AND tenant: the same two people have a separate one in each. Scoped by
        // panel, per panel too — but one started before (no panel in its key) is still theirs everywhere.
        $tenant = Tenancy::active() ? Tenancy::channelKey(Tenancy::reference()).'/' : '';
        $panel = PanelScope::keySegment();
        $key = $tenant.($panel !== '' ? $panel.'/' : '').Keys::pair($aId, $bId);
        $keys = array_values(array_unique([$key, $tenant.Keys::pair($aId, $bId)]));
        $existing = $this->directQuery($keys)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($aId, $bId, $key): Conversation {
                $conversation = $this->newConversation();
                $conversation->type = ConversationType::Direct;
                $conversation->direct_key = $key;
                $conversation->created_by_user_id = $aId;
                $conversation->save();

                $this->join($conversation, $aId);
                $this->join($conversation, $bId);

                return $conversation;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->directQuery($keys)->firstOrFail();
        }
    }

    /**
     * The key that keeps one conversation per record: the SHA-256 (hex) of "{tenant}/{panel}/{morph class}:{key}" — the
     * tenant's channel segment and the panel only when the conversation is scoped by them, else empty. Hashed, the key
     * compares exactly under any collation (MySQL's are case- and accent-insensitive) and fits a short unique index.
     */
    public function subjectKey(Model $record): string
    {
        return $this->subjectKeys($record)[0];
    }

    /**
     * The conversation about this record (in the current tenant / panel); null — none yet, or no subject columns.
     * Scoped by panel, one started before the scope (no panel in its key) is still the record's, in every panel.
     */
    public function findBySubject(Model $record): ?Conversation
    {
        if (!ChatConfig::subjectsAvailable()) {
            return null;
        }

        return $this->subjectQuery($this->subjectKeys($record))->first();
    }

    /**
     * The record's key in the current tenant / panel, then — scoped by panel — the one it had before the scope.
     *
     * @return non-empty-list<string>
     */
    private function subjectKeys(Model $record): array
    {
        $key = Keys::forModel($record, $record->getKey());

        if ($key === null) {
            throw new InvalidArgumentException('A record conversation needs a stored record.');
        }

        $tenant = Tenancy::active() ? (string) Tenancy::channelKey(Tenancy::reference()) : '';
        $subject = $record->getMorphClass().':'.$key;

        return array_values(array_unique([
            hash('sha256', $tenant.'/'.PanelScope::keySegment().'/'.$subject),
            hash('sha256', $tenant.'//'.$subject),
        ]));
    }

    /**
     * The record conversation under any of these keys — the one of before the panel scope first.
     *
     * @param non-empty-list<string> $keys
     *
     * @return Builder<Conversation>
     */
    private function subjectQuery(array $keys): Builder
    {
        return count($keys) === 1 ? $this->query()->where('subject_key', $keys[0]) : $this->sharedFirst($this->query()->whereIn('subject_key', $keys));
    }

    /**
     * Of a conversation found under its panel's key and under the key of before the scope, the latter (no panel).
     *
     * @param Builder<Conversation> $query
     *
     * @return Builder<Conversation>
     */
    private function sharedFirst(Builder $query): Builder
    {
        return $query->orderByRaw('panel_id is null desc')->orderBy('id');
    }

    /**
     * An unsaved record conversation — what is shown before its first message.
     */
    public function draftForSubject(Model $record): Conversation
    {
        $conversation = $this->newConversation();
        $conversation->type = ConversationType::Record;
        $conversation->subject_type = $record->getMorphClass();
        $conversation->subject_id = (string) Keys::forModel($record, $record->getKey());
        $conversation->subject_key = $this->subjectKey($record);

        return $conversation;
    }

    /**
     * One conversation per record; the creator joins it. A parallel creation trips over the unique `subject_key` —
     * then the one that made it first is returned (and joined).
     */
    public function createForSubject(Model $record, Model $creator): Conversation
    {
        if (!ChatConfig::subjectsAvailable()) {
            throw new InvalidArgumentException('Record conversations need the add_subject_to_filament_chat_conversations migration.');
        }

        if (Tenancy::closed()) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }

        $creatorId = ChatUsers::key($creator->getKey());

        if ($creatorId === null) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }

        $existing = $this->findBySubject($record);

        if ($existing !== null) {
            $this->join($existing, $creatorId);

            return $existing;
        }

        try {
            return DB::transaction(function () use ($record, $creatorId): Conversation {
                $conversation = $this->draftForSubject($record);
                $conversation->created_by_user_id = $creatorId;
                $conversation->save();

                $this->join($conversation, $creatorId);

                return $conversation;
            });
        } catch (UniqueConstraintViolationException) {
            // A locking (current) read: inside an outer transaction a plain read under MySQL's REPEATABLE READ would
            // see the snapshot taken before the winner committed — and miss it.
            $conversation = $this->subjectQuery($this->subjectKeys($record))->lockForUpdate()->first() ?? throw new InvalidArgumentException('The record conversation could not be stored.');
            $this->join($conversation, $creatorId);

            return $conversation;
        }
    }

    /**
     * A group needs a title; the creator is always a member, and there must
     * be someone besides them.
     */
    public function createGroup(GroupData $data, Model $creator): Conversation
    {
        $creatorId = $creator->getKey();
        $members = $this->groupMembers($data, $creatorId);

        if (Tenancy::closed()) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }

        return DB::transaction(function () use ($data, $creatorId, $members): Conversation {
            $conversation = $this->newConversation();
            $conversation->type = ConversationType::Group;
            $conversation->title = $data->title;
            $conversation->created_by_user_id = $creatorId;
            $conversation->save();

            foreach ($members as $userId) {
                $this->join($conversation, $userId);
            }

            $this->membersChanged($conversation, [], $this->memberNames($conversation));

            return $conversation;
        });
    }

    /**
     * Title and members. Whoever is no longer on the list has "left" (the
     * history up to now stays visible to them); whoever appears or returns is
     * in again. The creator is never removed — they can only leave themselves.
     */
    public function updateGroup(Conversation $conversation, GroupData $data): Conversation
    {
        if (!$conversation->isGroup()) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_group'));
        }

        if (!Tenancy::owns($conversation) || !PanelScope::owns($conversation)) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }

        $members = $this->groupMembers($data, $conversation->created_by_user_id);

        return DB::transaction(function () use ($conversation, $data, $members): Conversation {
            $before = $this->memberNames($conversation);

            $conversation->title = $data->title;
            $conversation->save();

            foreach ($conversation->participants()->get() as $participant) {
                if (!Keys::in($participant->user_id, $members) && $participant->isActive()) {
                    $participant->left_at = now();
                    $participant->save();
                }
            }

            foreach ($members as $userId) {
                $this->join($conversation, $userId);
            }

            $this->membersChanged($conversation, $before, $this->memberNames($conversation));

            return $conversation;
        });
    }

    /**
     * Leave a group or a record conversation. A direct conversation cannot be left — just not opened.
     */
    public function leave(Conversation $conversation, Model $user): void
    {
        if (!$conversation->isMultiParty()) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_group'));
        }

        $participant = $this->participant($conversation, $user);

        if ($participant === null || !$participant->isActive()) {
            return;
        }

        DB::transaction(function () use ($conversation, $participant): void {
            $before = $conversation->isGroup() ? $this->memberNames($conversation) : [];

            $participant->left_at = now();
            $participant->save();

            // GroupMembersChanged is about groups: people join a record conversation by writing, unannounced.
            if ($conversation->isGroup()) {
                $this->membersChanged($conversation, $before, $this->memberNames($conversation));
            }
        });
    }

    /**
     * Mute or unmute the conversation for this person. Returns whether anything changed.
     */
    public function setMuted(Conversation $conversation, Model $user, bool $muted): bool
    {
        if (!ChatConfig::muteAvailable()) {
            return false;
        }

        return $conversation->participants()
            ->where('user_id', $user->getKey())
            ->when($muted, fn (Builder $query): Builder => $query->whereNull('muted_at'), fn (Builder $query): Builder => $query->whereNotNull('muted_at'))
            ->toBase()
            ->update(['muted_at' => $muted ? now() : null]) > 0;
    }

    public function isMuted(Conversation $conversation, Model $user): bool
    {
        return ChatConfig::mute() && $conversation->participants()
            ->where('user_id', $user->getKey())
            ->whereNotNull('muted_at')
            ->exists();
    }

    /**
     * Ids of the conversations the person muted (empty with the feature off).
     *
     * @return list<int>
     */
    public function mutedConversationIds(Model $user): array
    {
        if (!ChatConfig::mute()) {
            return [];
        }

        $model = ChatConfig::participantModel();

        return array_values(array_map(intval(...), $model::query()
            ->where('user_id', $user->getKey())
            ->whereNotNull('muted_at')
            ->pluck('conversation_id')
            ->all()));
    }

    /**
     * Keys of the members who muted the conversation.
     *
     * @return list<int|string>
     */
    public function mutedMemberIds(Conversation $conversation): array
    {
        if (!ChatConfig::mute()) {
            return [];
        }

        return Keys::many($conversation->participants()->whereNull('left_at')->whereNotNull('muted_at')->pluck('user_id')->all());
    }

    public function participant(Conversation $conversation, Model $user): ?Participant
    {
        return $conversation->participants()->where('user_id', $user->getKey())->first();
    }

    /**
     * Up to when the person reads the conversation: null — all of it; for one they left, up to leaving. Not where an
     * add-on decides about a record conversation ({@see RecordAccess::decides()}): reading it is for whoever may view
     * it, and one who left reads what someone who never wrote reads.
     */
    public function historyLimit(Conversation $conversation, Model $user): ?CarbonInterface
    {
        if (RecordAccess::decides($conversation)) {
            return null;
        }

        return $this->participant($conversation, $user)?->left_at;
    }

    /**
     * Who is in the conversation now — the recipients of a message.
     *
     * @return \Illuminate\Support\Collection<int, Model>
     */
    public function activeMembers(Conversation $conversation): \Illuminate\Support\Collection
    {
        $model = ChatConfig::userModel();

        return $model::query()
            ->whereIn((new $model)->getKeyName(), $conversation->participants()->whereNull('left_at')->select('user_id'))
            ->get()
            ->sortBy(fn (Model $user): string => mb_strtolower(ChatUsers::name($user)))
            ->values();
    }

    /**
     * The active members who may do that ({@see RecordAccess}): all of them unless an add-on decides about this
     * record conversation — who hears of a message by socket (LIST) or bell (NOTIFY).
     *
     * @return \Illuminate\Support\Collection<int, Model>
     */
    public function audience(Conversation $conversation, string $ability): \Illuminate\Support\Collection
    {
        return RecordAccess::filter($conversation, $this->activeMembers($conversation), $ability);
    }

    /**
     * Broadcast keys of the active members who may see the conversation listed — the socket recipients.
     *
     * @return list<string>
     */
    public function activeMemberKeys(Conversation $conversation): array
    {
        return array_values($this->audience($conversation, RecordAccess::LIST)
            ->map(fn (Model $user): string => ChatUsers::broadcastKey($user))
            ->all());
    }

    /**
     * @return list<int|string>
     */
    public function activeMemberIds(Conversation $conversation): array
    {
        return Keys::many($conversation->participants()->whereNull('left_at')->pluck('user_id')->all());
    }

    /**
     * A person's conversations (including groups they left — the history
     * stays; a left record conversation is read on the record's page),
     * freshest first. Search by group title or any member's name. Without
     * those an add-on's resolver keeps out of the list (RecordAccess::LIST).
     *
     * @return Collection<int, Conversation>
     */
    public function listFor(Model $user, string $search = ''): Collection
    {
        $words = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $columns = ChatUsers::searchColumns();
        // [] without a resolver (no query): the query stays that of 1.11.
        $denied = RecordAccess::deniedIds($user, RecordAccess::LIST);

        return $this->query()
            ->whereHas('participants', fn (Builder $query): Builder => $query->where('user_id', $user->getKey()))
            ->when($denied !== [], fn (Builder $query): Builder => $query->whereKeyNot($denied))
            // Record conversations only exist with the subject columns; without them the query stays that of 1.11.
            ->when(ChatConfig::subjectsAvailable(), fn (Builder $query): Builder => $query->where(fn (Builder $query): Builder => $query
                ->where('type', '!=', ConversationType::Record)
                ->orWhereHas('participants', fn (Builder $query): Builder => $query->where('user_id', $user->getKey())->whereNull('left_at'))))
            ->when($words !== [], function (Builder $query) use ($words, $user, $columns): void {
                $model = ChatConfig::conversationModel();

                foreach ($words as $word) {
                    $like = '%'.$word.'%';
                    $titles = $model::titlesMatching($word, $user);

                    $query->where(fn (Builder $any): Builder => $any
                        ->whereLike('title', $like)
                        ->when($titles !== [], fn (Builder $any): Builder => $any->orWhereIn('title', $titles))
                        ->when($columns !== [], fn (Builder $any): Builder => $any->orWhereHas('participants.user', fn (Builder $users): Builder => $users
                            ->whereKeyNot($user->getKey())
                            ->where(function (Builder $name) use ($columns, $like): void {
                                foreach ($columns as $column) {
                                    $name->orWhereLike($name->getModel()->qualifyColumn($column), $like);
                                }
                            }))));
                }
            })
            ->with(['participants.user', 'latestMessage.author'])
            ->orderByRaw('last_message_at is null')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Groups the person is in now — "where to write" from a record page.
     *
     * @return Collection<int, Conversation>
     */
    public function activeGroupsFor(Model $user): Collection
    {
        return $this->query()
            ->where('type', ConversationType::Group)
            ->whereHas('participants', fn (Builder $query): Builder => $query->where('user_id', $user->getKey())->whereNull('left_at'))
            ->orderBy('title')
            ->get();
    }

    /**
     * Unread per conversation: conversation id → count (no zeros).
     *
     * @return array<int, int>
     */
    public function unreadByConversation(Model $user): array
    {
        $counts = [];

        $rows = $this->unreadQuery($user)
            ->selectRaw('m.conversation_id, count(*) as aggregate')
            ->groupBy('m.conversation_id')
            ->get();

        foreach ($rows as $row) {
            $counts[(int) $row->conversation_id] = (int) $row->aggregate;
        }

        return $counts;
    }

    /**
     * Unread in total — the navigation and dock badges. Muted conversations do not count here
     * (their own count in the list stays).
     */
    public function unreadTotalFor(Model $user): int
    {
        return $this->unreadQuery($user)
            ->when(ChatConfig::mute(), fn (QueryBuilder $query): QueryBuilder => $query->whereNull('p.muted_at'))
            ->count();
    }

    /**
     * The conversation of the newest unread message the total counts ({@see self::unreadTotalFor()}); null — none.
     */
    public function newestUnreadConversationFor(Model $user): ?Conversation
    {
        $id = $this->unreadQuery($user)
            ->when(ChatConfig::mute(), fn (QueryBuilder $query): QueryBuilder => $query->whereNull('p.muted_at'))
            ->orderByDesc('m.id')
            ->value('m.conversation_id');

        return $id !== null ? $this->query()->whereKey($id)->first() : null;
    }

    /**
     * Unread in one conversation: asks the record-access resolver about this conversation only — no scan of the
     * person's other record conversations (it runs per recipient on every send).
     */
    public function unreadIn(Conversation $conversation, Model $user): int
    {
        if (!RecordAccess::allows($conversation, $user, RecordAccess::LIST)) {
            return 0;
        }

        return $this->unreadQuery($user, excludeDenied: false)->where('m.conversation_id', $conversation->id)->count();
    }

    /**
     * The read pointer only moves forward, and the read time with it. Returns whether it actually moved —
     * that decides whether members are told (ChatService::markRead).
     */
    public function markRead(Conversation $conversation, Model $user, int $messageId): bool
    {
        return $conversation->participants()
            ->where('user_id', $user->getKey())
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('last_read_message_id')
                ->orWhere('last_read_message_id', '<', $messageId))
            ->toBase()
            ->update(['last_read_message_id' => $messageId] + (ChatConfig::readTimeAvailable() ? ['last_read_at' => now()] : [])) > 0;
    }

    /**
     * Lock the conversation's row until the transaction commits: writers into it take turns. A no-op on SQLite.
     */
    public function lockForWriting(Conversation $conversation): void
    {
        $model = ChatConfig::conversationModel();
        $model::query()->withoutGlobalScopes()->whereKey($conversation->getKey())->lockForUpdate()->first([$conversation->getKeyName()]);
    }

    /**
     * The conversation rises in the list to its latest message.
     */
    public function touchLastMessage(Conversation $conversation, Message $message): void
    {
        $conversation->last_message_at = $message->created_at;
        $conversation->save();
    }

    /**
     * The direct conversation under any of these keys.
     *
     * @param non-empty-list<string> $keys
     *
     * @return Builder<Conversation>
     */
    private function directQuery(array $keys): Builder
    {
        // One key (no panel scope): the very query of 1.11.
        return count($keys) === 1 ? $this->query()->where('direct_key', $keys[0]) : $this->sharedFirst($this->query()->whereIn('direct_key', $keys));
    }

    /**
     * With tenancy a conversation is only created inside a tenant, between people who belong to it.
     *
     * @param list<int|string> $userIds
     */
    private function ensureCanCreate(array $userIds): void
    {
        if (Tenancy::closed()) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }

        if (Tenancy::active() && count(ChatUsers::chattableIds($userIds)) !== count(ChatUsers::keys($userIds))) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_not_member'));
        }
    }

    private function newConversation(): Conversation
    {
        $model = ChatConfig::conversationModel();

        $conversation = new $model;
        Tenancy::stamp($conversation);
        PanelScope::stamp($conversation);

        return $conversation;
    }

    /**
     * Other people's unread messages in conversations the person is in now (and, where an add-on decides, may see
     * listed — `$excludeDenied` false: the caller asked about its one conversation itself).
     */
    private function unreadQuery(Model $user, bool $excludeDenied = true): QueryBuilder
    {
        $model = new (ChatConfig::messageModel());
        // A message model with soft deletes (an extension's): a deleted message is nothing to read.
        $deletedAt = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;

        $query = DB::table(ChatConfig::table('messages').' as m')
            ->when($deletedAt !== null, fn (QueryBuilder $query): QueryBuilder => $query->whereNull('m.'.$deletedAt))
            ->join(ChatConfig::table('participants').' as p', function (JoinClause $join) use ($user): void {
                $join->on('p.conversation_id', '=', 'm.conversation_id')
                    ->where('p.user_id', '=', $user->getKey())
                    ->whereNull('p.left_at');
            })
            ->where(fn (QueryBuilder $query): QueryBuilder => $query->whereNull('m.user_id')->orWhere('m.user_id', '!=', $user->getKey()))
            ->where(fn (QueryBuilder $query): QueryBuilder => $query
                ->whereNull('p.last_read_message_id')
                ->orWhereColumn('m.id', '>', 'p.last_read_message_id'));

        if (app(ChatManager::class)->agentMessagesLeftOutOfUnread()) {
            $query->whereNull('m.agent');
        }

        $denied = $excludeDenied ? RecordAccess::deniedIds($user, RecordAccess::LIST) : [];

        if ($denied !== []) {
            $query->whereNotIn('m.conversation_id', $denied);
        }

        if (Tenancy::active() || Tenancy::closed() || PanelScope::active()) {
            $query->join(ChatConfig::table('conversations').' as c', 'c.id', '=', 'm.conversation_id');
            Tenancy::scopeTable($query, 'c');
            PanelScope::scopeTable($query, 'c');
        }

        return $query;
    }

    /**
     * Group members from the form: only people one can write to, the creator
     * always.
     *
     * @return list<int|string>
     */
    private function groupMembers(GroupData $data, int|string|null $creatorId): array
    {
        if ($data->title === '') {
            throw new InvalidArgumentException(__('filament-chat::chat.error_title'));
        }

        $members = ChatUsers::keys([$creatorId, ...ChatUsers::chattableIds($data->memberIds)]);

        if (count($members) < 2) {
            throw new InvalidArgumentException(__('filament-chat::chat.error_members'));
        }

        return $members;
    }

    /**
     * Add a member or bring back one who left.
     */
    public function join(Conversation $conversation, int|string $userId): void
    {
        $participant = $conversation->participants()->where('user_id', $userId)->first();

        if ($participant !== null) {
            $this->rejoin($conversation, $participant);

            return;
        }

        $model = ChatConfig::participantModel();
        $participant = new $model;
        $participant->conversation_id = $conversation->id;
        $participant->user_id = $userId;
        $participant->joined_at = now();
        // History before joining is not "unread": the pointer starts at the latest message.
        $participant->last_read_message_id = $conversation->messages()->max('id');

        try {
            // A savepoint: inside the caller's transaction a failed insert must not abort it (PostgreSQL).
            DB::transaction(fn (): bool => $participant->save());
        } catch (UniqueConstraintViolationException $e) {
            // A parallel request joined them first (two first messages at once): that row is theirs. A locking (current)
            // read — the send's transaction may hold a REPEATABLE READ snapshot from before that row was committed.
            $this->rejoin($conversation, $conversation->participants()->where('user_id', $userId)->lockForUpdate()->first() ?? throw $e);
        }
    }

    /**
     * Bring back a member who left; nothing for one who is in.
     */
    private function rejoin(Conversation $conversation, Participant $participant): void
    {
        if ($participant->isActive()) {
            return;
        }

        $participant->left_at = null;
        $participant->joined_at = now();
        // Coming back is joining again: what was written while away is history, not unread.
        $participant->last_read_message_id = $conversation->messages()->max('id');
        $participant->save();
    }

    /**
     * Active member names, alphabetical.
     *
     * @return list<string>
     */
    private function memberNames(Conversation $conversation): array
    {
        $names = array_values($this->activeMembers($conversation)->map(fn (Model $user): string => ChatUsers::name($user))->all());

        sort($names);

        return $names;
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     */
    private function membersChanged(Conversation $conversation, array $before, array $after): void
    {
        if ($before !== $after) {
            event(new GroupMembersChanged($conversation, $before, $after));
        }
    }
}
