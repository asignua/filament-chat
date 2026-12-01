<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Events\ChatUpdated;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\ReadStatus;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/**
 * The read-receipts seam: an add-on hides some readers' read status from some people — the ticks, the hint and the
 * socket event of a read.
 */
class ReadReceiptsSeamTest extends TestCase
{
    /** @var list<array{int|string, int|string, string}> reader key, viewer key, conversation ulid — each question asked */
    private array $asked = [];

    protected function tearDown(): void
    {
        app(ChatManager::class)->hideReadReceiptsUsing(null);

        parent::tearDown();
    }

    private function hide(Model $hidden): void
    {
        app(ChatManager::class)->hideReadReceiptsUsing(function (Model $reader, Model $viewer, Conversation $conversation) use ($hidden): bool {
            $this->asked[] = [$reader->getKey(), $viewer->getKey(), $conversation->ulid];

            return $reader->is($hidden);
        });
    }

    public function test_a_hidden_reader_never_shows_read_in_a_direct_conversation(): void
    {
        $me = $this->user();
        $volunteer = $this->user();
        $conversation = $this->direct($me, $volunteer);
        $message = $this->send($conversation, $me, 'hi');
        app(ConversationRepository::class)->markRead($conversation, $volunteer, $message->id);
        $this->hide($volunteer);

        $status = ReadStatus::for($conversation->participants()->with('user')->get(), $me->id, $me, $conversation);

        $this->assertFalse($status->isRead($message->id));
        $this->assertSame(__('filament-chat::chat.status_sent'), $status->hint($message->id, false));
        $this->assertSame([[$volunteer->getKey(), $me->getKey(), $conversation->ulid]], $this->asked);
    }

    public function test_a_hidden_reader_is_left_out_of_a_group_s_status_and_names(): void
    {
        $me = $this->user();
        $olga = $this->user(['name' => 'Olga']);
        $volunteer = $this->user(['name' => 'Vika']);
        $group = $this->group($me, 'Team', $olga, $volunteer);
        $message = $this->send($group, $me, 'hi');
        $this->hide($volunteer);

        $status = ReadStatus::for($group->participants()->with('user')->get(), $me->id, $me, $group);
        $this->assertSame(['Olga'], $status->unreadBy($message->id));

        app(ConversationRepository::class)->markRead($group, $olga, $message->id);
        $this->assertTrue(ReadStatus::for($group->participants()->with('user')->get(), $me->id, $me, $group)->isRead($message->id));
    }

    public function test_without_a_viewer_or_a_hook_everyone_counts(): void
    {
        $me = $this->user();
        $volunteer = $this->user();
        $conversation = $this->direct($me, $volunteer);
        $message = $this->send($conversation, $me, 'hi');
        app(ConversationRepository::class)->markRead($conversation, $volunteer, $message->id);

        $this->assertTrue(ReadStatus::for($conversation->participants()->with('user')->get(), $me->id, $me, $conversation)->isRead($message->id));

        $this->hide($volunteer);
        $this->assertTrue(ReadStatus::for($conversation->participants()->with('user')->get(), $me->id)->isRead($message->id));
    }

    public function test_the_window_shows_a_single_tick_for_a_hidden_reader(): void
    {
        $me = $this->user();
        $volunteer = $this->user();
        $conversation = $this->direct($me, $volunteer);
        $message = $this->send($conversation, $me, 'hi');
        app(ConversationRepository::class)->markRead($conversation, $volunteer, $message->id);
        $this->hide($volunteer);

        Livewire::actingAs($me)->test(ChatWindow::class, ['conversation' => $conversation->ulid])
            ->assertViewHas('readStatus', fn (?ReadStatus $status): bool => $status !== null && !$status->isRead($message->id))
            ->assertDontSee('✓✓');
    }

    public function test_a_read_is_not_announced_to_an_author_it_is_hidden_from(): void
    {
        config(['filament-chat.realtime.enabled' => true]);
        $me = $this->user();
        $olga = $this->user();
        $volunteer = $this->user();
        $group = $this->group($me, 'Team', $olga, $volunteer);
        $this->send($group, $me, 'from me');
        $last = $this->send($group, $olga, 'from Olga');
        app(ChatManager::class)->hideReadReceiptsUsing(fn (Model $reader, Model $viewer): bool => $reader->is($volunteer) && $viewer->is($me));

        Event::fake([ChatUpdated::class]);
        $this->assertTrue(app(ChatService::class)->markRead($group, $volunteer, $last->id));

        Event::assertDispatched(ChatUpdated::class, fn (ChatUpdated $e): bool => $e->recipients === [ChatUsers::broadcastKey($volunteer), ChatUsers::broadcastKey($olga)]);
    }
}
