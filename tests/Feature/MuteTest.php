<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Livewire\ChatDock;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Notifications\MentionNotification;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Livewire\Livewire;

/**
 * A person mutes a conversation: no bell for new messages, no toast, not in the total unread count; the
 * conversation's own count stays, and a mention still rings.
 */
class MuteTest extends TestCase
{
    public function test_a_muted_conversation_does_not_ring_but_a_mention_does(): void
    {
        Notification::fake();
        [$me, $olga] = [$this->user(['name' => 'Me']), $this->user(['name' => 'Olga'])];
        $group = $this->group($me, 'Team', $olga);
        app(ChatService::class)->setMuted($group, $olga, true);

        $this->send($group, $me, 'hello');
        Notification::assertNotSentTo($olga, NewMessageNotification::class);

        $this->send($group, $me, 'look @Olga');
        Notification::assertSentTo($olga, MentionNotification::class);
    }

    public function test_the_total_leaves_muted_conversations_out(): void
    {
        [$me, $olga, $ivan] = [$this->user(), $this->user(), $this->user()];
        $muted = $this->direct($me, $olga);
        $loud = $this->direct($me, $ivan);
        $this->send($muted, $olga, 'one');
        $this->send($muted, $olga, 'two');
        $this->send($loud, $ivan, 'three');
        $repository = app(ConversationRepository::class);

        $this->assertSame(3, $repository->unreadTotalFor($me));

        app(ChatService::class)->setMuted($muted, $me, true);

        $this->assertSame(1, $repository->unreadTotalFor($me));
        $this->assertSame(2, $repository->unreadByConversation($me)[$muted->id] ?? 0);
        $this->assertSame([$muted->id], $repository->mutedConversationIds($me));

        app(ChatService::class)->setMuted($muted, $me, false);

        $this->assertSame(3, $repository->unreadTotalFor($me));
        $this->assertSame([], $repository->mutedConversationIds($me));
    }

    public function test_muting_is_per_person(): void
    {
        [$me, $olga] = [$this->user(), $this->user()];
        $conversation = $this->direct($me, $olga);
        app(ChatService::class)->setMuted($conversation, $me, true);

        $repository = app(ConversationRepository::class);
        $this->assertTrue($repository->isMuted($conversation, $me));
        $this->assertFalse($repository->isMuted($conversation, $olga));
    }

    public function test_no_toast_and_the_event_says_muted(): void
    {
        [$me, $colleague] = [$this->user(), $this->user()];
        $conversation = $this->direct($me, $colleague);
        app(ChatService::class)->setMuted($conversation, $me, true);
        $message = $this->send($conversation, $colleague, 'Hi');
        $this->actingAs($me);

        Livewire::test(ChatDock::class)
            ->call('onChatUpdated', ['conversation' => $conversation->ulid, 'message' => $message->ulid, 'author' => (string) $colleague->getKey()])
            ->assertDispatched(ChatDock::EVENT_INCOMING, conversation: $conversation->ulid, muted: true)
            ->assertNotNotified();
    }

    public function test_an_unmuted_conversation_still_toasts(): void
    {
        [$me, $colleague] = [$this->user(), $this->user()];
        $conversation = $this->direct($me, $colleague);
        $message = $this->send($conversation, $colleague, 'Hi');
        $this->actingAs($me);

        Livewire::test(ChatDock::class)
            ->call('onChatUpdated', ['conversation' => $conversation->ulid, 'message' => $message->ulid, 'author' => (string) $colleague->getKey()])
            ->assertDispatched(ChatDock::EVENT_INCOMING, muted: false)
            ->assertNotified();
    }

    public function test_the_header_button_toggles(): void
    {
        [$me, $olga] = [$this->user(), $this->user()];
        $conversation = $this->direct($me, $olga);
        $this->actingAs($me);
        $repository = app(ConversationRepository::class);

        $window = Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertActionVisible('toggleMute')
            ->callAction('toggleMute')
            ->assertSeeHtml('data-fchat-muted');

        $this->assertTrue($repository->isMuted($conversation, $me));

        $window->callAction('toggleMute')->assertDontSeeHtml('data-fchat-muted');

        $this->assertFalse($repository->isMuted($conversation, $me));
    }

    public function test_only_members_can_mute(): void
    {
        [$me, $olga, $stranger] = [$this->user(), $this->user(), $this->user()];
        $conversation = $this->direct($me, $olga);

        $this->expectException(InvalidArgumentException::class);
        app(ChatService::class)->setMuted($conversation, $stranger, true);
    }

    public function test_the_feature_can_be_turned_off(): void
    {
        config(['filament-chat.features.mute' => false]);
        [$me, $olga] = [$this->user(), $this->user()];
        $conversation = $this->direct($me, $olga);
        $this->actingAs($me);

        $this->assertFalse(ChatConfig::mute());
        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertDontSeeHtml('toggleMute');
    }
}
