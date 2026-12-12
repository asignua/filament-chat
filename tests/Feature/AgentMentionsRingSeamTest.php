<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Data\AgentAuthor;
use Asignua\FilamentChat\Data\MessageData;
use Asignua\FilamentChat\Events\MessageNotified;
use Asignua\FilamentChat\Livewire\ChatDock;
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
 * ChatManager::ringAgentMentions(false): a mention by an agent rings nobody; the mention itself stays on the message.
 */
class AgentMentionsRingSeamTest extends TestCase
{
    protected function tearDown(): void
    {
        app(ChatManager::class)->ringAgentMentions();
        app(ChatManager::class)->countAgentMessagesAsUnread();

        parent::tearDown();
    }

    private function agentSend(object $conversation, string $body): Message
    {
        return app(ChatService::class)->sendAsAgent($conversation, new AgentAuthor('triage', 'Triage agent'), new MessageData($body));
    }

    /** @var list<array{mentioned: list<int|string>, rung: list<int|string>}> */
    private array $heard = [];

    private function listen(): void
    {
        Event::listen(MessageNotified::class, function (MessageNotified $e): void {
            $this->heard[] = ['mentioned' => $e->mentioned, 'rung' => $e->rung];
        });
    }

    public function test_agent_mentions_ring_by_default(): void
    {
        $this->assertTrue(app(ChatManager::class)->agentMentionsRing());
    }

    public function test_a_closure_is_asked_each_time(): void
    {
        $on = false;
        app(ChatManager::class)->ringAgentMentions(function () use (&$on): bool {
            return $on;
        });

        $this->assertFalse(app(ChatManager::class)->agentMentionsRing());
        $on = true;
        $this->assertTrue(app(ChatManager::class)->agentMentionsRing());
    }

    public function test_off_with_agents_left_out_of_unread_a_mention_rings_nobody(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread(false);
        app(ChatManager::class)->ringAgentMentions(false);
        Notification::fake();
        $this->listen();
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);

        $message = $this->agentSend($group, '@Bob please look');

        Notification::assertNothingSent();
        $this->assertSame([], $this->heard);
        // Still a mention on the message (highlighted in the text), and still not unread.
        $this->assertSame([$bob->getKey()], $message->mentionIds());
        $this->assertSame(0, app(ConversationRepository::class)->unreadIn($group, $bob));
    }

    public function test_off_with_agents_counted_a_mention_rings_like_a_plain_message(): void
    {
        app(ChatManager::class)->ringAgentMentions(false);
        Notification::fake();
        $this->listen();
        [$ann, $bob, $cat] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob']), $this->user(['name' => 'Cat'])];
        $group = $this->group($ann, 'Team', $bob, $cat);
        app(ConversationRepository::class)->setMuted($group, $cat, true);

        $this->agentSend($group, '@Bob @Cat please look');

        // Bob gets the plain first-unread bell; muted Cat gets nothing, the mention does not break the mute.
        Notification::assertNotSentTo($bob, MentionNotification::class);
        Notification::assertSentTo($bob, NewMessageNotification::class);
        Notification::assertNothingSentTo($cat);
        $this->assertCount(1, $this->heard);
        $this->assertSame([], $this->heard[0]['mentioned']);
        $this->assertNotContains($cat->getKey(), $this->heard[0]['rung']);
        $this->assertContains($bob->getKey(), $this->heard[0]['rung']);
    }

    public function test_off_a_persons_mention_still_rings(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread(false);
        app(ChatManager::class)->ringAgentMentions(false);
        Notification::fake();
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);

        $this->send($group, $ann, '@Bob please look');

        Notification::assertSentTo($bob, MentionNotification::class);
    }

    public function test_off_the_dock_stays_silent_about_an_agent_mention(): void
    {
        app(ChatManager::class)->countAgentMessagesAsUnread(false);
        app(ChatManager::class)->ringAgentMentions(false);
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);
        $mention = $this->agentSend($group, '@Bob please look');
        $this->actingAs($bob);

        Livewire::test(ChatDock::class)
            ->call('onChatUpdated', ['conversation' => $group->ulid, 'message' => $mention->ulid, 'author' => null])
            ->assertDispatched(ChatDock::EVENT_INCOMING, conversation: $group->ulid, muted: true);
    }
}
