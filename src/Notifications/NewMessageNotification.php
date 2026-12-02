<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Notifications;

use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Support\ChatManager;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;

/**
 * "Someone wrote to you" — the panel bell. Sent only for the first unread
 * message of a conversation (ChatService); the rest is counted by the badge.
 */
class NewMessageNotification extends Notification
{
    /** The bell's `data` key holding the message's ulid (also in MentionNotification's bells). */
    public const string DATA_MESSAGE = 'chat_message';

    /** The bell's `data` key holding the conversation's ulid. */
    public const string DATA_CONVERSATION = 'chat_conversation';

    public function __construct(
        public readonly Conversation $conversation,
        public readonly Message $message,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $recipient = $notifiable instanceof Model ? $notifiable : null;

        // Built as the recipient sees it: their panel's names and references (the locale is theirs already —
        // Laravel sends in the notifiable's HasLocalePreference::preferredLocale()).
        return app(ChatManager::class)->asRecipient($this->conversation, $recipient, fn (): array => $this->build($notifiable));
    }

    /**
     * @return array<string, mixed>
     */
    private function build(object $notifiable): array
    {
        return PanelNotification::make()
            ->title(self::title($this->conversation, $this->message, $notifiable instanceof Model ? $notifiable : null))
            ->body(self::body($this->message))
            ->icon(Chat::icon())
            ->actions([
                Action::make('open')
                    ->label(__('filament-chat::chat.open'))
                    ->url(Chat::urlFor($this->conversation, $notifiable instanceof Model ? $notifiable : null))
                    ->markAsRead(),
            ])
            ->getDatabaseMessage() + [
                // Which message and conversation the bell is about (1.18): an add-on removes it by these, not by its text.
                self::DATA_MESSAGE => $this->message->ulid,
                self::DATA_CONVERSATION => $this->conversation->ulid,
            ];
    }

    /**
     * Ready for Filament: it renders the title as HTML (sanitized, but links,
     * images and inline styles survive), so the user-supplied name and group
     * title are escaped — they must stay plain text, as in the feed. A record
     * conversation is titled as `$viewer` (the recipient; null — the
     * signed-in person) may see the record: the bell is built in the
     * sender's request, so it must not ask the sender.
     */
    public static function title(Conversation $conversation, Message $message, ?Model $viewer = null): string
    {
        $who = e($message->authorName());

        return $conversation->isMultiParty()
            ? __('filament-chat::chat.notification_group_title', ['who' => $who, 'title' => e(self::conversationTitle($conversation, $viewer))])
            : __('filament-chat::chat.notification_title', ['who' => $who]);
    }

    /**
     * The message preview, escaped for the same reason as the title: Filament
     * renders the body as HTML, a chat message is plain text.
     */
    public static function body(Message $message): string
    {
        return e($message->preview());
    }

    /**
     * A group or record conversation's title as the viewer sees it — Conversation::titleFor(), so a model that
     * translates its titles is followed; without a viewer, the stored title (a record's as the signed-in person sees it).
     */
    public static function conversationTitle(Conversation $conversation, ?Model $viewer): string
    {
        if ($viewer !== null) {
            return $conversation->titleFor($viewer);
        }

        return $conversation->isRecord() ? $conversation->subjectTitle() : (string) $conversation->title;
    }
}
