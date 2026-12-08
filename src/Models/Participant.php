<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Models;

use Asignua\FilamentChat\Concerns\HasPublicUlid;
use Asignua\FilamentChat\Support\ChatConfig;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member of a conversation: since when, whether they left, how far they read.
 *
 * @property int $id
 * @property string $ulid
 * @property int $conversation_id
 * @property int|string $user_id
 * @property int|null $last_read_message_id
 * @property CarbonInterface|null $last_read_at
 * @property CarbonInterface|null $joined_at
 * @property CarbonInterface|null $left_at
 * @property CarbonInterface|null $muted_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Conversation $conversation
 * @property-read Model|null $user
 */
class Participant extends Model
{
    use HasPublicUlid;

    protected $guarded = ['*'];

    public function getTable(): string
    {
        return ChatConfig::table('participants');
    }

    protected function casts(): array
    {
        return [
            'last_read_at' => 'datetime',
            'joined_at' => 'datetime',
            'left_at' => 'datetime',
            'muted_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->left_at === null;
    }

    /**
     * The person muted the conversation (1.11; false without the migration or with the feature off).
     */
    public function isMuted(): bool
    {
        return ChatConfig::mute() && $this->muted_at !== null;
    }

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConfig::conversationModel(), 'conversation_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(ChatConfig::userModel(), 'user_id');
    }
}
