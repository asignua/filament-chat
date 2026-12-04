<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Events\MessageNotified;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Workbench\App\Models\Team;

/**
 * The MessageNotified seam: whom a message rings (mentions, first unread, an add-on's extra people), with the bells on or off.
 */
class MessageNotifiedSeamTest extends TestCase
{
    /** @var list<array{mentioned: list<int|string>, rung: list<int|string>}> */
    private array $heard = [];

    /** @var list<string> ability:key pairs the record-access closure allows */
    private array $allowed = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->listen();
    }

    protected function tearDown(): void
    {
        app(ChatManager::class)->alsoNotifyUsing(null);
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    private function listen(): void
    {
        Event::listen(MessageNotified::class, function (MessageNotified $e): void {
            $this->heard[] = ['mentioned' => $e->mentioned, 'rung' => $e->rung];
        });
    }

    public function test_the_first_unread_message_rings_the_members_but_not_the_author(): void
    {
        [$alice, $bob] = [$this->user(['name' => 'Alice']), $this->user(['name' => 'Bob'])];
        $chat = $this->direct($alice, $bob);

        $this->send($chat, $alice, 'hi');

        $this->assertSame([['mentioned' => [], 'rung' => [$bob->getKey()]]], $this->heard);

        $this->send($chat, $alice, 'again');

        $this->assertCount(1, $this->heard);
    }

    public function test_a_mention_rings_even_in_a_muted_conversation(): void
    {
        [$alice, $bob] = [$this->user(['name' => 'Alice']), $this->user(['name' => 'Bob'])];
        $group = $this->group($alice, 'Team', $bob);
        app(ChatService::class)->setMuted($group, $bob, true);

        $this->send($group, $alice, 'hey @Bob');

        $this->assertSame([['mentioned' => [$bob->getKey()], 'rung' => []]], $this->heard);
    }

    public function test_it_fires_with_database_notifications_off(): void
    {
        config(['filament-chat.notifications.database' => false]);
        Notification::fake();
        [$alice, $bob] = [$this->user(), $this->user()];

        $this->send($this->direct($alice, $bob), $alice, 'hi');

        $this->assertSame([['mentioned' => [], 'rung' => [$bob->getKey()]]], $this->heard);
        Notification::assertNothingSent();
    }

    public function test_no_lists_are_computed_without_listeners_and_bells_off(): void
    {
        config(['filament-chat.notifications.database' => false]);
        $spy = new class extends ConversationRepository
        {
            public int $unreadAsked = 0;

            public function unreadIn(Conversation $conversation, Model $user): int
            {
                $this->unreadAsked++;

                return parent::unreadIn($conversation, $user);
            }
        };
        app()->instance(ConversationRepository::class, $spy);
        app()->forgetInstance(ChatService::class);
        Event::forget(MessageNotified::class);
        [$alice, $bob] = [$this->user(), $this->user()];

        $this->send($this->direct($alice, $bob), $alice, 'hi');

        $this->assertSame(0, $spy->unreadAsked);
    }

    public function test_the_notify_closure_picks_the_rung_people_of_a_system_message(): void
    {
        [$alice, $bob, $carol] = [$this->user(), $this->user(), $this->user()];
        $group = $this->group($alice, 'Team', $bob, $carol);
        $this->heard = [];

        app(ChatService::class)->sendSystem($group, 'chat.system.test', notify: fn (Model $m): bool => $m->is($bob));

        $this->assertSame([['mentioned' => [], 'rung' => [$bob->getKey()]]], $this->heard);
    }

    public function test_the_notify_closure_runs_once_per_member(): void
    {
        Notification::fake();
        [$alice, $bob, $carol, $dave] = [$this->user(), $this->user(), $this->user(), $this->user()];
        $group = $this->group($alice, 'Team', $bob, $carol, $dave);
        app(ChatService::class)->setMuted($group, $dave, true);
        $asked = 0;

        app(ChatService::class)->sendSystem($group, 'chat.system.test', notify: function () use (&$asked): bool {
            $asked++;

            return true;
        });

        $this->assertSame(3, $asked);   // Alice, Bob, Carol: not muted Dave
    }

    public function test_record_access_and_tenant_veto_the_ring(): void
    {
        app(ChatManager::class)->recordAccessUsing(fn (Conversation $c, Model $u, string $a): bool => in_array($a.':'.$u->getKey(), $this->allowed, true));
        [$org, $vetoed, $fine] = [$this->user(), $this->user(), $this->user()];

        foreach ([$org, $vetoed, $fine] as $person) {
            foreach ([RecordAccess::VIEW, RecordAccess::SEND, RecordAccess::LIST, RecordAccess::NOTIFY] as $ability) {
                $this->allowed[] = $ability.':'.$person->getKey();
            }
        }

        $chat = app(ConversationRepository::class)->createForSubject($this->note(), $org);
        $this->send($chat, $vetoed, 'joined');
        $this->send($chat, $fine, 'joined too');
        $this->allowed = array_values(array_filter($this->allowed, fn (string $a): bool => $a !== RecordAccess::NOTIFY.':'.$vetoed->getKey()));
        $this->heard = [];

        $this->send($chat, $org, 'news');

        $this->assertSame([['mentioned' => [], 'rung' => [$fine->getKey()]]], $this->heard);
    }

    public function test_a_member_detached_from_the_tenant_is_not_rung(): void
    {
        Cache::flush();
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        [$alice, $bob, $carol] = [$this->user(), $this->user(), $this->user()];
        $acme->members()->attach([$alice->id, $bob->id, $carol->id]);
        Filament::getPanel('admin')->tenant(Team::class, slugAttribute: 'slug');
        Filament::setTenant($acme, isQuiet: true);
        $group = $this->group($alice, 'Team', $bob, $carol);
        $acme->members()->detach($bob->id);
        $this->heard = [];

        $this->send($group, $alice, 'hi');

        $this->assertSame([['mentioned' => [], 'rung' => [$carol->getKey()]]], $this->heard);
    }

    public function test_new_mentions_of_an_edit_ring(): void
    {
        [$alice, $bob, $carol] = [$this->user(['name' => 'Alice']), $this->user(['name' => 'Bob']), $this->user(['name' => 'Carol'])];
        $group = $this->group($alice, 'Team', $bob, $carol);
        $message = $this->send($group, $alice, 'hello');
        $this->heard = [];

        app(ChatService::class)->edit($group, $message, $alice, 'hello @Carol');

        $this->assertSame([['mentioned' => [$carol->getKey()], 'rung' => []]], $this->heard);
    }

    public function test_also_notify_people_are_rung(): void
    {
        app(ChatManager::class)->recordAccessUsing(fn (Conversation $c, Model $u, string $a): bool => in_array($a.':'.$u->getKey(), $this->allowed, true));
        [$org, $moderator] = [$this->user(), $this->user()];

        foreach ([$org, $moderator] as $person) {
            foreach ([RecordAccess::VIEW, RecordAccess::SEND, RecordAccess::LIST, RecordAccess::NOTIFY] as $ability) {
                $this->allowed[] = $ability.':'.$person->getKey();
            }
        }

        $chat = app(ConversationRepository::class)->createForSubject($this->note(), $org);
        app(ChatManager::class)->alsoNotifyUsing(fn (Conversation $c, Message $m): array => [$moderator]);

        $this->send($chat, $org, 'hello');

        $this->assertSame([['mentioned' => [], 'rung' => [$moderator->getKey()]]], $this->heard);
    }

    public function test_system_messages_do_not_ring_the_also_notify_people(): void
    {
        Notification::fake();
        [$org, $moderator] = [$this->user(), $this->user()];

        foreach ([$org, $moderator] as $person) {
            foreach ([RecordAccess::VIEW, RecordAccess::SEND, RecordAccess::LIST, RecordAccess::NOTIFY] as $ability) {
                $this->allowed[] = $ability.':'.$person->getKey();
            }
        }

        app(ChatManager::class)->recordAccessUsing(fn (Conversation $c, Model $u, string $a): bool => in_array($a.':'.$u->getKey(), $this->allowed, true));
        $chat = app(ConversationRepository::class)->createForSubject($this->note(), $org);
        app(ChatManager::class)->alsoNotifyUsing(fn (): array => [$moderator]);

        app(ChatService::class)->sendSystem($chat, 'chat.system.test', notify: true);
        app(ChatService::class)->sendSystem($chat, 'chat.system.test', notify: false);

        Notification::assertNotSentTo($moderator, NewMessageNotification::class);
        // The member (the first unread of the notify: true one) is rung; the moderator never.
        $this->assertSame([['mentioned' => [], 'rung' => [$org->getKey()]]], $this->heard);
    }
}
