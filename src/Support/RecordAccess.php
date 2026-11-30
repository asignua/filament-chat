<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Support;

use Asignua\FilamentChat\Enums\ConversationType;
use Asignua\FilamentChat\Models\Conversation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * Who may do what in a record conversation, when an add-on decides it ({@see ChatManager::recordAccessUsing()}).
 * Without a resolver (or for any other conversation) nothing here has a say: participants only, as in a group.
 *
 * The answers are never cached — access to a record changes, and every path asks anew. Only the records themselves
 * are remembered for the request: the container keeps one instance per request (a scoped binding, fresh on every
 * Octane request and queued job), so the badge poll does not look a record up per conversation.
 */
final class RecordAccess
{
    /** Open the conversation and read it. */
    public const string VIEW = 'view';

    /** Write into it (the author joins on writing). */
    public const string SEND = 'send';

    /** Its entry in the list, its unread counters and socket events. */
    public const string LIST = 'list';

    /** The bell, the toast and its sound (`muted: true` in the dock), the digest. */
    public const string NOTIFY = 'notify';

    /** @var array<string, Model|null> "{morph class}|{key}" → the record (null — gone), for this request */
    private array $subjects = [];

    /**
     * The resolver decides about this conversation: a record conversation and a resolver is registered. No query.
     */
    public static function decides(Conversation $conversation): bool
    {
        return $conversation->isRecord() && app(ChatManager::class)->recordAccessResolver() !== null;
    }

    /**
     * Whether the person may do that in the conversation. True whenever the resolver does not decide — the caller's
     * own rule (membership) applies then.
     */
    public static function allows(Conversation $conversation, Model $user, string $ability): bool
    {
        $resolver = app(ChatManager::class)->recordAccessResolver();

        if ($resolver === null || !$conversation->isRecord()) {
            return true;
        }

        app(self::class)->loadSubjects([$conversation]);

        return (bool) $resolver($conversation, $user, $ability);
    }

    /**
     * Of these people, those who may do that in the conversation — all of them when the resolver does not decide.
     *
     * @param Collection<int, Model> $users
     *
     * @return Collection<int, Model>
     */
    public static function filter(Conversation $conversation, Collection $users, string $ability): Collection
    {
        if (!self::decides($conversation)) {
            return $users;
        }

        return $users->filter(fn (Model $user): bool => self::allows($conversation, $user, $ability))->values();
    }

    /**
     * Ids of the record conversations the person has a participant row in that the resolver denies them. One query
     * for the conversations and one per record type; [] (no query) without a resolver or the subject columns.
     *
     * @return list<int>
     */
    public static function deniedIds(Model $user, string $ability): array
    {
        $resolver = app(ChatManager::class)->recordAccessResolver();

        if ($resolver === null || !ChatConfig::subjectsAvailable()) {
            return [];
        }

        $model = ChatConfig::conversationModel();
        $participants = ChatConfig::participantModel();

        $conversations = $model::query()
            ->where('type', ConversationType::Record)
            ->whereIn('id', $participants::query()->where('user_id', $user->getKey())->select('conversation_id'))
            ->get()
            ->all();

        app(self::class)->loadSubjects($conversations);

        $denied = [];

        foreach ($conversations as $conversation) {
            if (!$resolver($conversation, $user, $ability)) {
                $denied[] = (int) $conversation->getKey();
            }
        }

        return $denied;
    }

    /**
     * Put each conversation's record on its `subject` relation: the ones not yet remembered are loaded with one query
     * per record type.
     *
     * @param array<int, Conversation> $conversations
     */
    private function loadSubjects(array $conversations): void
    {
        $missing = [];

        foreach ($conversations as $conversation) {
            $key = self::subjectKeyOf($conversation);

            if ($key !== null && !$conversation->relationLoaded('subject') && !array_key_exists($key, $this->subjects)) {
                [$type, $id] = explode('|', $key, 2);
                $missing[$type][] = $id;
            }
        }

        foreach ($missing as $type => $ids) {
            $class = Relation::getMorphedModel($type) ?? $type;
            $ids = array_values(array_unique($ids));

            foreach ($ids as $id) {
                $this->subjects[$type.'|'.$id] = null;
            }

            if (!is_a($class, Model::class, true)) {
                continue;
            }

            $instance = new $class;

            foreach ($class::query()->whereIn($instance->getQualifiedKeyName(), $ids)->get() as $record) {
                $this->subjects[$type.'|'.$record->getKey()] = $record;
            }
        }

        foreach ($conversations as $conversation) {
            $key = self::subjectKeyOf($conversation);

            if ($key !== null && !$conversation->relationLoaded('subject')) {
                $conversation->setRelation('subject', $this->subjects[$key] ?? null);
            }
        }
    }

    /**
     * "{morph class}|{key}" of the conversation's record; null — it has none. Reads the loaded attributes only.
     */
    private static function subjectKeyOf(Conversation $conversation): ?string
    {
        $attributes = $conversation->getAttributes();
        $type = $attributes['subject_type'] ?? null;
        $id = $attributes['subject_id'] ?? null;

        return is_string($type) && $type !== '' && $id !== null && (string) $id !== '' ? $type.'|'.$id : null;
    }
}
