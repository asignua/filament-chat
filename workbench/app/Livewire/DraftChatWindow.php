<?php

declare(strict_types=1);

namespace Workbench\App\Livewire;

use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Workbench\App\Models\Note;

/**
 * A ChatWindow the way an add-on's record page uses it: the first note's conversation is shown as a draft until the
 * first message stores it.
 */
class DraftChatWindow extends ChatWindow
{
    /** The message's transaction fails after the draft was stored (switched from the tests). */
    public static bool $failInTransaction = false;

    protected function draftConversation(): ?Conversation
    {
        $note = Note::query()->first();

        return $note !== null ? app(ConversationRepository::class)->draftForSubject($note) : null;
    }

    protected function persistDraft(Conversation $draft, Model $author): Conversation
    {
        return app(ConversationRepository::class)->createForSubject(Note::query()->firstOrFail(), $author);
    }

    protected function beforeMessageCommit(Message $message): void
    {
        if (self::$failInTransaction) {
            throw new InvalidArgumentException('Upload failed');
        }
    }
}
