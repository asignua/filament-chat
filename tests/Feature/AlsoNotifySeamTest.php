<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Events\MessageEdited;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Workbench\App\Models\User;

/**
 * The also-notify seam (an add-on rings people beyond the members of a record conversation) and the edit event.
 */
class AlsoNotifySeamTest extends TestCase
{
    /** @var list<string> "{ability}:{user key}" the test resolver allows */
    private array $allowed = [];

    private User $org;

    private Conversation $c;

    protected function setUp(): void
    {
        parent::setUp();

        app(ChatManager::class)->recordAccessUsing(fn (Conversation $c, Model $u, string $a): bool => in_array($a.':'.$u->getKey(), $this->allowed, true));
        $this->org = $this->user(['name' => 'Org']);
        $this->allowAll($this->org);
        $this->c = app(ConversationRepository::class)->createForSubject($this->note(), $this->org);
    }

    protected function tearDown(): void
    {
        app(ChatManager::class)->alsoNotifyUsing(null);

        parent::tearDown();
    }

    public function test_moderators_returned_by_the_add_on_are_rung_about_every_message_without_joining(): void
    {
        $moderator = $this->user();
        $this->allowAll($moderator);
        $asked = [];
        app(ChatManager::class)->alsoNotifyUsing(function (Conversation $c, Message $m, Collection $members) use (&$asked, $moderator): array {
            $asked[] = [$c->id, $m->body, $members->map(fn (Model $u): int|string => $u->getKey())->all()];

            return [$moderator, $moderator, $this->org];
        });
        Notification::fake();

        $this->send($this->c, $this->org, 'first');
        $this->send($this->c, $this->org, 'second');

        Notification::assertSentToTimes($moderator, NewMessageNotification::class, 2);
        Notification::assertNotSentTo($this->org, NewMessageNotification::class);
        $this->assertNotContains($moderator->getKey(), app(ConversationRepository::class)->activeMemberIds($this->c));
        $this->assertSame([[$this->c->id, 'first', [$this->org->getKey()]], [$this->c->id, 'second', [$this->org->getKey()]]], $asked);
    }

    public function test_only_people_the_record_access_lets_be_notified_are_rung_and_members_keep_their_own_rule(): void
    {
        $outsider = $this->user();
        $member = $this->user();
        $this->allowAll($member);
        $this->send($this->c, $member, 'joined');
        app(ChatManager::class)->alsoNotifyUsing(fn (): array => [$outsider, $member]);
        Notification::fake();

        $this->send($this->c, $this->org, 'one');
        $this->send($this->c, $this->org, 'two');

        Notification::assertNotSentTo($outsider, NewMessageNotification::class);
        Notification::assertSentToTimes($member, NewMessageNotification::class, 1);   // the first unread only, as a member
    }

    public function test_groups_never_ask_the_add_on(): void
    {
        $asked = false;
        app(ChatManager::class)->alsoNotifyUsing(function () use (&$asked): array {
            $asked = true;

            return [];
        });
        $other = $this->user();

        $this->send($this->group($this->org, 'Team', $other), $this->org, 'hi');

        $this->assertFalse($asked);
    }

    public function test_an_edit_fires_an_event_with_the_editor_and_the_previous_text(): void
    {
        $message = $this->send($this->c, $this->org, 'typo');
        Event::fake([MessageEdited::class]);

        app(ChatService::class)->edit($this->c, $message, $this->org, 'fixed');

        Event::assertDispatched(MessageEdited::class, fn (MessageEdited $e): bool => $e->message->is($message)
            && $e->editor->is($this->org) && $e->previousBody === 'typo' && $e->message->body === 'fixed');
    }

    private function allowAll(Model $user): void
    {
        foreach ([RecordAccess::VIEW, RecordAccess::SEND, RecordAccess::LIST, RecordAccess::NOTIFY] as $ability) {
            $this->allowed[] = $ability.':'.$user->getKey();
        }
    }
}
