<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Data\GroupData;
use Asignua\FilamentChat\Enums\ConversationType;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Policies\ConversationPolicy;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/**
 * The record conversation type: one conversation per record (the unique `subject_key`), read by its participants
 * while no add-on decides about access.
 */
class RecordConversationTypeTest extends TestCase
{
    public function test_one_conversation_per_record_even_in_a_race(): void
    {
        $me = $this->user();
        $note = $this->note();
        $repo = app(ConversationRepository::class);
        $first = $repo->createForSubject($note, $me);
        $this->assertSame(ConversationType::Record, $first->type);
        $this->assertSame($note->getMorphClass(), $first->subject_type);
        $this->assertSame((string) $note->getKey(), $first->subject_id);
        $this->assertSame(hash('sha256', '//'.$note->getMorphClass().':'.$note->getKey()), $first->subject_key, 'hashed: exact and of a fixed length in every database');
        $this->assertSame([$me->getKey()], $repo->activeMemberIds($first));
        $this->assertSame($first->id, $repo->createForSubject($note, $this->user())->id);
        $this->assertSame($first->id, $repo->findBySubject($note)?->id);

        // A race: another request stored it after our lookup missed — the unique key trips, the winner is returned.
        $other = $this->note('Other');
        $winner = $repo->createForSubject($other, $this->user());
        $late = new class extends ConversationRepository
        {
            public int $misses = 1;

            public function findBySubject(Model $record): ?Conversation
            {
                return $this->misses-- > 0 ? null : parent::findBySubject($record);
            }
        };
        $this->assertSame($winner->id, $late->createForSubject($other, $me)->id);
        $this->assertSame(1, ChatConfig::conversationModel()::query()->where('subject_key', $repo->subjectKey($other))->count());
        $this->assertContains($me->getKey(), $repo->activeMemberIds($winner));
    }

    public function test_without_an_access_resolver_a_record_conversation_is_read_by_its_participants(): void
    {
        $me = $this->user();
        $note = $this->note('Quarterly report', $me);
        $c = app(ConversationRepository::class)->createForSubject($note, $me);
        $this->assertTrue(Gate::forUser($me)->allows('view', $c));
        $this->assertFalse(Gate::forUser($this->user())->allows('view', $c));
        $this->assertTrue(Gate::forUser($me)->allows(ConversationPolicy::LEAVE, $c));
        $this->actingAs($me);
        $this->assertSame('Quarterly report', $c->load('participants.user')->titleFor($me));
        Livewire::test(ChatWindow::class)->call('open', $c->ulid)->assertSee('Quarterly report')->assertSee('Note');
        app(ChatService::class)->leave($c, $me);
        $this->assertSame([], app(ConversationRepository::class)->listFor($me)->modelKeys(), 'a left record conversation leaves the list (a left group stays)');
        $note->delete();
        $this->assertSame(__('filament-chat::chat.reference_deleted'), $c->fresh()->titleFor($me));
        $this->assertSame('Record', ConversationType::Record->getLabel());
    }

    public function test_leaving_a_record_conversation_says_how_to_come_back_not_who_adds_you(): void
    {
        $me = $this->user();
        $c = app(ConversationRepository::class)->createForSubject($this->note('Quarterly report', $me), $me);
        $group = app(ChatService::class)->createGroup(new GroupData('Team', [$this->user()->getKey()]), $me);
        $this->actingAs($me);

        $leave = fn (Conversation $conversation): Action => Livewire::test(ChatWindow::class)->call('open', $conversation->ulid)->instance()->getAction('leaveGroup');

        $this->assertSame(__('filament-chat::chat.leave_record'), $leave($c)->getLabel());
        $this->assertSame(__('filament-chat::chat.leave_record'), $leave($c)->getModalHeading());
        // No add-on decides who reads it: only its participants do, so leaving has no way back by writing.
        $this->assertSame(__('filament-chat::chat.leave_record_hint_no_rejoin'), $leave($c)->getModalDescription());
        $this->assertSame(__('filament-chat::chat.leave_group'), $leave($group)->getLabel());
        $this->assertSame(__('filament-chat::chat.leave_group_hint'), $leave($group)->getModalDescription());

        app(ChatManager::class)->recordAccessUsing(fn (): bool => true);   // an add-on decides: readers rejoin by writing
        $this->assertSame(__('filament-chat::chat.leave_record_hint'), $leave($c)->getModalDescription());
        $this->assertSame(__('filament-chat::chat.leave_group_hint'), $leave($group)->getModalDescription());
    }

    public function test_an_empty_record_conversation_leaves_the_empty_text_to_the_add_on(): void
    {
        $me = $this->user();
        $c = app(ConversationRepository::class)->createForSubject($this->note('Quarterly report', $me), $me);
        $group = app(ChatService::class)->createGroup(new GroupData('Team', [$this->user()->getKey()]), $me);
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)->call('open', $c->ulid)->assertSee('Quarterly report')->assertDontSee(__('filament-chat::chat.say_hi'));
        Livewire::test(ChatWindow::class)->call('open', $group->ulid)->assertSee(__('filament-chat::chat.say_hi'));
    }
}
