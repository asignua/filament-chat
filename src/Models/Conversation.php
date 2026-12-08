<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Models;

use Asignua\FilamentChat\Concerns\HasPublicUlid;
use Asignua\FilamentChat\Enums\ConversationType;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\References\ReferenceType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A direct conversation (two people; `direct_key` keeps one per pair), a
 * titled group or a record conversation (one per record; `subject_key` keeps
 * it so). Written only through ConversationRepository.
 *
 * @property int $id
 * @property string $ulid
 * @property ConversationType $type
 * @property string|null $title
 * @property int|string|null $created_by_user_id
 * @property string|null $direct_key
 * @property string|null $tenant_type
 * @property string|null $tenant_id
 * @property string|null $panel_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $subject_key
 * @property CarbonInterface|null $last_message_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Model|null $creator
 * @property-read Message|null $latestMessage
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Message> $messages
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Participant> $participants
 */
class Conversation extends Model
{
    use HasPublicUlid;

    protected $guarded = ['*'];

    public function getTable(): string
    {
        return ChatConfig::table('conversations');
    }

    protected function casts(): array
    {
        return [
            'type' => ConversationType::class,
            'last_message_at' => 'datetime',
        ];
    }

    public function isDirect(): bool
    {
        return $this->type === ConversationType::Direct;
    }

    public function isGroup(): bool
    {
        return $this->type === ConversationType::Group;
    }

    public function isRecord(): bool
    {
        return $this->type === ConversationType::Record;
    }

    /**
     * Members come and go (a group or a record conversation), unlike a direct one.
     */
    public function isMultiParty(): bool
    {
        return $this->isGroup() || $this->isRecord();
    }

    /**
     * Stored group titles that should also match a search word — for a model whose titleFor() translates titles: the
     * search runs on the stored title, so return the stored values whose shown title contains `$word` (e.g. a
     * translation key, or the French original of «Moderation»). Asked once per word of a search; none by default.
     *
     * @return list<string>
     */
    public static function titlesMatching(string $word, Model $viewer): array
    {
        return [];
    }

    /**
     * How a viewer sees the conversation: a group by its title, a record one by
     * the record's title as that viewer may see it, a direct one by the other
     * person's name. Expects `participants.user` to be loaded.
     */
    public function titleFor(Model $viewer): string
    {
        if ($this->isGroup()) {
            return (string) $this->title;
        }

        if ($this->isRecord()) {
            return $this->subjectTitle($viewer);
        }

        $counterpart = $this->counterpartFor($viewer);

        return $counterpart !== null
            ? ChatUsers::name($counterpart)
            : __('filament-chat::chat.unknown_user');
    }

    /**
     * The record's title as the viewer may see it (null — the signed-in person; "No access" without view rights);
     * "Record deleted" when the record or its type is gone.
     */
    public function subjectTitle(?Model $viewer = null): string
    {
        $type = $this->subjectType();
        $id = $this->getAttributes()['subject_id'] ?? null;
        $label = $type !== null && $id !== null
            ? app(ChatManager::class)->state()->references->label($type->getKey(), (string) $id, $viewer)
            : null;

        return $label ?? __('filament-chat::chat.reference_deleted');
    }

    /**
     * The record type of a record conversation in the current panel's registry; null — another conversation, or the
     * type is not registered (any more).
     */
    public function subjectType(): ?ReferenceType
    {
        $morphClass = $this->getAttributes()['subject_type'] ?? null;

        return is_string($morphClass) && $morphClass !== ''
            ? app(ChatManager::class)->state()->references->forMorphClass($morphClass)
            : null;
    }

    /**
     * The record a record conversation is about.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo('subject');
    }

    /**
     * The other person of a direct conversation; null for any other.
     */
    public function counterpartFor(Model $viewer): ?Model
    {
        if (!$this->isDirect()) {
            return null;
        }

        return $this->participants
            ->first(fn (Participant $participant): bool => !Keys::same($participant->user_id, $viewer->getKey()))
            ?->user;
    }

    /**
     * The tenant this conversation belongs to (null without tenancy).
     *
     * @return MorphTo<Model, $this>
     */
    public function tenant(): MorphTo
    {
        return $this->morphTo('tenant');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(ChatConfig::userModel(), 'created_by_user_id');
    }

    /**
     * @return HasMany<Participant, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(ChatConfig::participantModel(), 'conversation_id');
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(ChatConfig::messageModel(), 'conversation_id');
    }

    /**
     * @return HasOne<Message, $this>
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(ChatConfig::messageModel(), 'conversation_id')->latestOfMany();
    }
}
