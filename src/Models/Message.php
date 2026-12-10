<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Models;

use Asignua\FilamentChat\Concerns\HasPublicUlid;
use Asignua\FilamentChat\Data\AgentAuthor;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Keys;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A chat message; may point at a record of the panel (`reference_type` is a
 * key registered with the plugin, `reference_id` the record key). Messages are
 * never deleted; the author may edit the text (`edited_at`). `mentions` holds
 * the keys of members mentioned with "@Name".
 *
 * @property int $id
 * @property string $ulid
 * @property int $conversation_id
 * @property int|string|null $user_id
 * @property string $body
 * @property string|null $reference_type
 * @property int|string|null $reference_id
 * @property int|null $reply_to_id
 * @property list<int|string>|null $mentions
 * @property array<string, mixed>|null $system a system message: `key` (translation key) and `params`
 * @property array<string, mixed>|null $agent an agent message's author as it was when sent: `key`, `name`, `avatar`
 * @property CarbonInterface|null $edited_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Model|null $author
 * @property-read Conversation $conversation
 * @property-read Message|null $replyTo
 * @property-read \Illuminate\Database\Eloquent\Collection<int, MessageReaction> $reactions
 */
class Message extends Model
{
    use HasPublicUlid;

    protected $guarded = ['*'];

    public function getTable(): string
    {
        return ChatConfig::table('messages');
    }

    protected function casts(): array
    {
        return [
            'mentions' => 'array',
            'system' => 'array',
            'agent' => 'array',
            'edited_at' => 'datetime',
        ];
    }

    /**
     * The referenced record's key: an int for the canonical form of an integer (the column is a
     * string since 1.11, so "42" comes back as 42 as before, and "0" as 0), any other string
     * ("000123", a UUID / ULID) as is. Looking the record up goes through ReferenceType::key(),
     * which keeps "42" a string for a string-keyed model.
     *
     * @return Attribute<int|string|null, int|string|null>
     */
    protected function referenceId(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): int|string|null => Keys::normalize($value),
        );
    }

    /**
     * @return list<int|string>
     */
    public function mentionIds(): array
    {
        return Keys::many($this->mentions ?? []);
    }

    /**
     * One line for lists, toasts and the bell: the text, or — for a message that is just a
     * reference — "📎 Tour". Only the type: the recipient may not be allowed to see the record.
     */
    public function preview(int $limit = 140): string
    {
        if ($this->isSystem()) {
            return Str::limit(app(ChatManager::class)->systemPreview($this, $this->systemText()), $limit);
        }

        if (trim($this->body) !== '') {
            return Str::limit($this->body, $limit);
        }

        $type = app(ChatManager::class)->state()->references->get($this->reference_type);

        return '📎 '.($type?->getLabel() ?? __('filament-chat::chat.attachment'));
    }

    /**
     * A message no person wrote ({@see \Asignua\FilamentChat\Services\ChatService::sendSystem()}): no author, a
     * translation key and its parameters. Read from the loaded attributes, so it is false before the 1.16 migration.
     */
    public function isSystem(): bool
    {
        $system = array_key_exists('system', $this->getAttributes()) ? $this->system : null;

        return $this->user_id === null && is_array($system) && is_string($system['key'] ?? null);
    }

    /**
     * A message from an agent ({@see AgentAuthor}) — code, not a person: no user, not a system message, the identity on
     * the row. Read from the loaded attributes, so it is false before the 1.23 migration.
     */
    public function isAgent(): bool
    {
        return $this->storedAgentOfAgentMessage() !== null;
    }

    /**
     * The agent behind an agent message as shown now (the host's profile resolver may have refreshed the name and
     * avatar); null for any other message.
     */
    public function agent(): ?AgentAuthor
    {
        $stored = $this->storedAgentOfAgentMessage();

        return $stored !== null ? app(ChatManager::class)->agentProfile($stored) : null;
    }

    /**
     * Who wrote it, as a key that cannot clash between kinds: `u:<user id>`, `a:<agent key>`, `s` (system); null — an
     * author that is gone.
     */
    public function authorKey(): ?string
    {
        if ($this->isSystem()) {
            return 's';
        }

        $agent = $this->storedAgentOfAgentMessage();

        if ($agent !== null) {
            return 'a:'.$agent->key;
        }

        return $this->user_id !== null ? 'u:'.$this->user_id : null;
    }

    private function storedAgentOfAgentMessage(): ?AgentAuthor
    {
        return $this->user_id === null && !$this->isSystem() ? $this->storedAgent() : null;
    }

    private function storedAgent(): ?AgentAuthor
    {
        return array_key_exists('agent', $this->getAttributes()) ? AgentAuthor::fromArray($this->agent) : null;
    }

    /**
     * A system message's text in the current locale — each reader's, when the window or a bell is built for them.
     * Another message: its body.
     */
    public function systemText(): string
    {
        if (!$this->isSystem()) {
            return $this->body;
        }

        $system = (array) $this->system;
        $params = is_array($system['params'] ?? null) ? $system['params'] : [];
        $text = __((string) $system['key'], $params);

        return is_string($text) ? $text : $this->body;
    }

    /**
     * Who the message is from, for a feed, a toast or a bell: the author as the panel names them, «System» for a system
     * message, «Unknown user» when the account is gone.
     */
    public function authorName(): string
    {
        if ($this->isSystem()) {
            return __('filament-chat::chat.system_author');
        }

        $agent = $this->agent();

        if ($agent !== null) {
            return $agent->name;
        }

        return $this->author !== null ? ChatUsers::name($this->author) : __('filament-chat::chat.unknown_user');
    }

    public function isEdited(): bool
    {
        return $this->edited_at !== null;
    }

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConfig::conversationModel(), 'conversation_id');
    }

    /**
     * The message this one answers (same conversation; ChatService checks it).
     *
     * @return BelongsTo<Message, $this>
     */
    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(ChatConfig::messageModel(), 'reply_to_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(ChatConfig::userModel(), 'user_id');
    }

    /**
     * @return HasMany<MessageReaction, $this>
     */
    public function reactions(): HasMany
    {
        return $this->hasMany(ChatConfig::reactionModel(), 'chat_message_id');
    }
}
