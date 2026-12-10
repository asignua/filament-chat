<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Data\AgentAuthor;
use Asignua\FilamentChat\Data\MessageData;
use Asignua\FilamentChat\Events\ChatUpdated;
use Asignua\FilamentChat\Events\MessageNotified;
use Asignua\FilamentChat\Events\MessageSent;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Notifications\MentionNotification;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Tests\TestCase;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Workbench\App\Models\Team;

/**
 * ChatService::sendAsAgent(): a message from code under an agent identity, with the side effects of a person's one.
 */
class AgentMessagesTest extends TestCase
{
    private AgentAuthor $triage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->triage = new AgentAuthor('triage', 'Triage agent', 'https://cdn.example/t.png');
    }

    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    private function agentSend(object $conversation, string $body = 'Hello', ?string $replyTo = null, ?Closure $inTransaction = null): Message
    {
        return app(ChatService::class)->sendAsAgent($conversation, $this->triage, new MessageData($body, replyTo: $replyTo), $inTransaction);
    }

    public function test_an_agent_message_is_stored_with_its_snapshot_and_no_user(): void
    {
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);
        $participants = $group->participants()->count();

        $message = $this->agentSend($group, 'Ticket 12 is triaged');

        $this->assertNull($message->user_id);
        $this->assertSame($this->triage->toArray(), $message->agent);
        $this->assertTrue($message->isAgent());
        $this->assertFalse($message->isSystem());
        $this->assertSame('Ticket 12 is triaged', $message->body);
        $this->assertSame($participants, $group->participants()->count());
        $this->assertEquals($message->created_at, $group->fresh()->last_message_at);
    }

    public function test_it_is_unread_for_every_member_and_rings_the_first_unread(): void
    {
        Notification::fake();
        Event::fake([MessageSent::class]);
        $heard = [];
        Event::listen(MessageNotified::class, function (MessageNotified $e) use (&$heard): void {
            $heard[] = $e->rung;
        });
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);
        $repo = app(ConversationRepository::class);

        $this->agentSend($group);

        $this->assertSame(1, $repo->unreadIn($group, $ann));
        $this->assertSame(1, $repo->unreadIn($group, $bob));
        Notification::assertSentTo($ann, NewMessageNotification::class);
        Notification::assertSentTo($bob, NewMessageNotification::class);
        Event::assertDispatchedTimes(MessageSent::class, 1);
        $this->assertCount(1, $heard);
        $this->assertEqualsCanonicalizing([$ann->getKey(), $bob->getKey()], $heard[0]);
    }

    public function test_a_mention_from_an_agent_rings_a_muted_member(): void
    {
        Notification::fake();
        $heard = [];
        Event::listen(MessageNotified::class, function (MessageNotified $e) use (&$heard): void {
            $heard[] = ['mentioned' => $e->mentioned, 'rung' => $e->rung];
        });
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);
        app(ChatService::class)->setMuted($group, $bob, true);

        $message = $this->agentSend($group, '@Bob please look');

        $this->assertSame([$bob->getKey()], $message->mentions);
        Notification::assertSentTo($bob, MentionNotification::class);
        Notification::assertNotSentTo($bob, NewMessageNotification::class);
        $this->assertSame([['mentioned' => [$bob->getKey()], 'rung' => [$ann->getKey()]]], $heard);
    }

    public function test_an_agent_can_reply_to_a_message_of_the_conversation_only(): void
    {
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $group = $this->group($ann, 'Team', $bob);
        $other = $this->group($ann, 'Other', $bob);
        $mine = $this->send($group, $ann, 'Question');
        $foreign = $this->send($other, $ann, 'Elsewhere');

        $this->assertSame($mine->id, $this->agentSend($group, 'Answer', $mine->ulid)->reply_to_id);
        $this->assertNull($this->agentSend($group, 'Answer', $foreign->ulid)->reply_to_id);
    }

    public function test_it_works_in_a_direct_conversation(): void
    {
        [$ann, $bob] = [$this->user(), $this->user()];
        $chat = $this->direct($ann, $bob);

        $this->agentSend($chat);

        $repo = app(ConversationRepository::class);
        $this->assertSame(1, $repo->unreadIn($chat, $ann));
        $this->assertSame(1, $repo->unreadIn($chat, $bob));
    }

    public function test_it_is_broadcast_to_all_members(): void
    {
        Event::fake([ChatUpdated::class]);
        [$ann, $bob] = [$this->user(), $this->user()];
        $group = $this->group($ann, 'Team', $bob);

        $message = $this->agentSend($group);

        Event::assertDispatched(ChatUpdated::class, function (ChatUpdated $event) use ($message, $ann, $bob): bool {
            $expected = [ChatUsers::broadcastKey($ann), ChatUsers::broadcastKey($bob)];
            sort($expected);
            $got = $event->recipients;
            sort($got);

            return $event->message === $message->ulid && $got === $expected && $event->author === null;
        });
    }

    public function test_a_conversation_of_another_tenant_is_refused(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $globex = Team::create(['name' => 'Globex', 'slug' => 'globex']);
        Filament::getPanel('admin')->tenant(Team::class, slugAttribute: 'slug');
        [$ann, $bob] = [$this->user(), $this->user()];
        $acme->members()->attach([$ann->id, $bob->id]);
        Filament::setTenant($acme, isQuiet: true);
        $group = $this->group($ann, 'Acme secret', $bob);
        Filament::setTenant($globex, isQuiet: true);

        $this->expectException(InvalidArgumentException::class);

        $this->agentSend($group);
    }

    public function test_an_empty_body_is_refused(): void
    {
        $group = $this->group($this->user(), 'Team', $this->user());

        $this->expectException(InvalidArgumentException::class);

        $this->agentSend($group, '');
    }

    public function test_it_throws_without_the_migration(): void
    {
        $group = $this->group($this->user(), 'Team', $this->user());
        Schema::table('chat_messages', fn ($table) => $table->dropColumn('agent'));
        app(ChatManager::class)->agentColumn = null;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Agent messages need the add_agent_to_filament_chat_messages migration (php artisan filament-chat:install).');

        $this->agentSend($group);
    }

    public function test_in_transaction_throw_rolls_back(): void
    {
        Notification::fake();
        Event::fake([MessageSent::class, MessageNotified::class]);
        [$ann, $bob] = [$this->user(), $this->user()];
        $group = $this->group($ann, 'Team', $bob);

        try {
            $this->agentSend($group, 'Hello', inTransaction: function (): void {
                throw new RuntimeException('boom');
            });
            $this->fail('The closure should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, Message::query()->count());
        $this->assertNull($group->fresh()->last_message_at);
        Notification::assertNothingSent();
        Event::assertNotDispatched(MessageSent::class);
        Event::assertNotDispatched(MessageNotified::class);
        $repo = app(ConversationRepository::class);
        $this->assertSame(0, $repo->unreadIn($group, $ann));
        $this->assertSame(0, $repo->unreadIn($group, $bob));
    }
}
