<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Data\AgentAuthor;
use Asignua\FilamentChat\Data\MessageData;
use Asignua\FilamentChat\Events\MessageNotified;
use Asignua\FilamentChat\Livewire\ChatDock;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Notifications\MentionNotification;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/**
 * ChatManager::countAgentMessagesAsUnread(false): agent messages leave the unread counters and ring no bell for a new
 * message; a mention by an agent still rings.
 */
class AgentMessagesUnreadSeamTest extends TestCase
{
    protected function tearDown(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread();

        parent::tearDown();
    }

    private function agentSend(object $conversation, string $body = 'Got it'): Message
    {
        return app(ChatService::class)->sendAsAgent($conversation, new AgentAuthor('triage', 'Triage agent'), new MessageData($body));
    }

    public function test_agent_messages_count_by_default(): void
    {
        $this->assertTrue(app(ChatManager::class)->agentMessagesCountAsUnread());
    }

    public function test_a_closure_is_asked_each_time(): void
    {
        $on = false;
        app(ChatManager::class)->countAgentMessagesAsUnread(function () use (&$on): bool {
            return $on;
        });

        $this->assertFalse(app(ChatManager::class)->agentMessagesCountAsUnread());
        $on = true;
        $this->assertTrue(app(ChatManager::class)->agentMessagesCountAsUnread());
    }

    public function test_off_agent_messages_are_left_out_of_the_counters(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread(false);
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);
        $direct = $this->direct($ann, $bob);
        $repo = app(ConversationRepository::class);

        $this->agentSend($group);
        $this->agentSend($direct);

        $this->assertSame(0, $repo->unreadIn($group, $bob));
        $this->assertSame(0, $repo->unreadTotalFor($bob));
        $this->assertSame([], $repo->unreadByConversation($bob));
        $this->assertNull($repo->newestUnreadConversationFor($bob));

        $this->send($group, $ann, 'From a person');

        $this->assertSame(1, $repo->unreadIn($group, $bob));
        $this->assertSame(1, $repo->unreadTotalFor($bob));
        $this->assertSame($group->id, $repo->newestUnreadConversationFor($bob)?->id);
    }

    public function test_off_an_agent_message_rings_no_bell_and_the_next_person_message_does(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread(false);
        Notification::fake();
        $heard = [];
        Event::listen(MessageNotified::class, function (MessageNotified $e) use (&$heard): void {
            $heard[] = $e->rung;
        });
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);

        $this->agentSend($group);

        Notification::assertNothingSent();
        $this->assertSame([], $heard);

        // The bot's line was not unread, so the person's message is the first unread one and rings.
        $this->send($group, $ann, 'From a person');

        Notification::assertSentTo($bob, NewMessageNotification::class);
        $this->assertSame([[$bob->getKey()]], $heard);
    }

    public function test_off_a_mention_by_an_agent_still_rings(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread(false);
        Notification::fake();
        $heard = [];
        Event::listen(MessageNotified::class, function (MessageNotified $e) use (&$heard): void {
            $heard[] = ['mentioned' => $e->mentioned, 'rung' => $e->rung];
        });
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);

        $this->agentSend($group, '@Bob please look');

        Notification::assertSentTo($bob, MentionNotification::class);
        Notification::assertNotSentTo($ann, NewMessageNotification::class);
        $this->assertSame([['mentioned' => [$bob->getKey()], 'rung' => []]], $heard);
    }

    public function test_off_the_also_notify_seam_is_not_asked_for_an_agent_message(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread(false);
        Notification::fake();
        [$ann, $bob, $boss] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob']), $this->user(['name' => 'Boss'])];
        $group = $this->group($ann, 'Team', $bob);
        app(ChatManager::class)->alsoNotifyUsing(fn (): array => [$boss]);

        try {
            $this->agentSend($group);
        } finally {
            app(ChatManager::class)->alsoNotifyUsing(null);
        }

        Notification::assertNothingSent();
    }

    public function test_off_the_dock_stays_silent_about_an_agent_message_but_not_a_mention(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread(false);
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);
        $plain = $this->agentSend($group);
        $mention = $this->agentSend($group, '@Bob please look');
        $this->actingAs($bob);

        Livewire::test(ChatDock::class)
            ->call('onChatUpdated', ['conversation' => $group->ulid, 'message' => $plain->ulid, 'author' => null])
            ->assertDispatched(ChatDock::EVENT_INCOMING, conversation: $group->ulid, muted: true);

        Livewire::test(ChatDock::class)
            ->call('onChatUpdated', ['conversation' => $group->ulid, 'message' => $mention->ulid, 'author' => null])
            ->assertDispatched(ChatDock::EVENT_INCOMING, conversation: $group->ulid, muted: false);
    }

    public function test_on_the_dock_announces_an_agent_message(): void
    {
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);
        $plain = $this->agentSend($group);
        $this->actingAs($bob);

        Livewire::test(ChatDock::class)
            ->call('onChatUpdated', ['conversation' => $group->ulid, 'message' => $plain->ulid, 'author' => null])
            ->assertDispatched(ChatDock::EVENT_INCOMING, conversation: $group->ulid, muted: false);
    }

    public function test_off_the_new_messages_line_skips_agent_messages(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread(false);
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $direct = $this->direct($ann, $bob);
        $this->agentSend($direct, 'Bot acknowledgement');
        $this->actingAs($bob);

        Livewire::test(ChatWindow::class)->set('documentHidden', false)
            ->call('open', $direct->ulid)
            ->assertSet('unreadMarker', null);

        $this->agentSend($direct, 'Another bot line');
        $fresh = $this->send($direct, $ann, 'Person text');

        Livewire::test(ChatWindow::class)->set('documentHidden', false)
            ->call('open', $direct->ulid)
            ->assertSet('unreadMarker', $fresh->id);
    }
}
