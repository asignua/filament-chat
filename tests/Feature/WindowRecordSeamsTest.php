<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Notifications\MentionNotification;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\Mentions;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Workbench\App\Livewire\DraftChatWindow;
use Workbench\App\Models\User;

/**
 * The window's seams for record conversations: a draft shown before the first message stores it, and "@" asks an
 * add-on's resolver for people beyond the members — those who may view the record join when mentioned.
 */
class WindowRecordSeamsTest extends TestCase
{
    private User $me;

    private User $olga;

    private User $petro;

    /** @var list<int|string> keys the test resolver lets view the record but not write into it */
    private array $viewOnly = [];

    protected function setUp(): void
    {
        parent::setUp();

        DraftChatWindow::$failInTransaction = false;
        $this->viewOnly = [];
        $this->me = $this->user(['name' => 'Me Myself']);
        $this->olga = $this->user(['name' => 'Olga Green']);
        $this->petro = $this->user(['name' => 'Petro Hidden']);

        $manager = app(ChatManager::class);
        $manager->recordAccessUsing(fn (Conversation $c, Model $u, string $ability): bool => Keys::in($u->getKey(), [$this->me->getKey(), $this->olga->getKey()])
            && ($ability !== RecordAccess::SEND || !Keys::in($u->getKey(), $this->viewOnly)));
        $manager->mentionablesUsing(fn ($c, $author, string $term, int $limit) => User::query()->whereLike('name', $term.'%')->whereKeyNot($author->getKey())->get()->filter(fn (User $u): bool => RecordAccess::allows($c, $u, RecordAccess::VIEW))->take($limit));
    }

    public function test_a_mention_of_someone_who_may_view_joins_them_and_rings(): void
    {
        Notification::fake();
        $c = app(ConversationRepository::class)->createForSubject($this->note(), $this->me);
        $m = $this->send($c, $this->me, 'Hi @Olga Green and @Petro Hidden');
        $this->assertSame([$this->olga->getKey()], $m->mentionIds());
        $this->assertContains($this->olga->getKey(), app(ConversationRepository::class)->activeMemberIds($c));
        $this->assertNotContains($this->petro->getKey(), app(ConversationRepository::class)->activeMemberIds($c));
        Notification::assertSentTo($this->olga, MentionNotification::class);
        Notification::assertNothingSentTo($this->petro);
    }

    public function test_mention_search_is_remote_and_offers_only_what_the_resolver_returns(): void
    {
        $c = app(ConversationRepository::class)->createForSubject($this->note(), $this->me);
        $this->actingAs($this->me);
        $window = Livewire::test(ChatWindow::class)->call('open', $c->ulid);
        $this->assertSame([$this->olga->getKey()], array_column($window->instance()->searchMentions('O'), 'key'));
        $this->assertSame([], $window->instance()->searchMentions('Pe'));
        $window->assertSeeHtml('searchMentions');
    }

    public function test_a_draft_conversation_is_shown_and_stored_by_the_first_message(): void
    {
        $note = $this->note();
        $this->actingAs($this->me);
        $window = Livewire::test(DraftChatWindow::class)->assertSee('Quarterly report')->set('body', 'First')->call('send');
        $c = app(ConversationRepository::class)->findBySubject($note);
        $this->assertNotNull($c);
        $this->assertSame(['First'], $c->messages()->pluck('body')->all());
        $this->assertSame($c->ulid, $window->get('conversation'));
        $window->assertDispatched(ChatWindow::EVENT_OPENED, conversation: $c->ulid);
    }

    public function test_a_failed_first_message_leaves_no_record_conversation(): void
    {
        $note = $this->note();
        $this->actingAs($this->me);
        DraftChatWindow::$failInTransaction = true;
        $window = Livewire::test(DraftChatWindow::class)->set('body', 'First')->call('send');
        $this->assertNull(app(ConversationRepository::class)->findBySubject($note));
        $this->assertNull($window->get('conversation'));
        $this->assertSame('First', $window->get('body'));
    }

    public function test_a_mention_added_by_an_edit_joins_whoever_may_view(): void
    {
        Notification::fake();
        $c = app(ConversationRepository::class)->createForSubject($this->note(), $this->me);
        $m = $this->send($c, $this->me, 'typo');
        app(ChatService::class)->edit($c, $m, $this->me, 'Now @Olga Green and @Petro Hidden');
        $this->assertSame([$this->olga->getKey()], $m->fresh()?->mentionIds());
        $this->assertContains($this->olga->getKey(), app(ConversationRepository::class)->activeMemberIds($c));
        $this->assertNotContains($this->petro->getKey(), app(ConversationRepository::class)->activeMemberIds($c));
        Notification::assertSentTo($this->olga, MentionNotification::class);
        Notification::assertNothingSentTo($this->petro);
    }

    public function test_the_mention_mode_follows_the_open_conversation(): void
    {
        $group = $this->group($this->me, 'Team', $this->olga);
        $record = app(ConversationRepository::class)->createForSubject($this->note(), $this->me);
        $this->actingAs($this->me);
        Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)->assertSeeHtml('data-remote="0"')
            ->call('open', $record->ulid)->assertSeeHtml('data-remote="1"')
            ->call('open', $group->ulid)->assertSeeHtml('data-remote="0"');
    }

    public function test_mention_search_needs_the_right_to_write(): void
    {
        $c = app(ConversationRepository::class)->createForSubject($this->note(), $this->me);
        $this->viewOnly = [$this->olga->getKey()];
        $this->actingAs($this->olga);
        $window = Livewire::test(ChatWindow::class)->call('open', $c->ulid);
        $this->assertSame($c->ulid, $window->get('conversation'));
        $this->assertSame([], $window->instance()->searchMentions('M'));
        $this->actingAs($this->petro);
        $this->assertSame([], Livewire::test(ChatWindow::class)->set('conversation', $c->ulid)->instance()->searchMentions('M'));
    }

    public function test_free_keeps_only_viewers_even_when_the_resolver_returns_others(): void
    {
        Notification::fake();
        app(ChatManager::class)->mentionablesUsing(fn ($c, $author, string $term, int $limit) => User::query()->whereLike('name', $term.'%')->get());
        $c = app(ConversationRepository::class)->createForSubject($this->note(), $this->me);
        $this->actingAs($this->me);
        $window = Livewire::test(ChatWindow::class)->call('open', $c->ulid);
        $this->assertSame([], $window->instance()->searchMentions('Pe'));
        $this->assertSame([], $window->instance()->searchMentions('Me'), 'never oneself');
        $m = $this->send($c, $this->me, 'Hi @Petro Hidden');
        $this->assertSame([], $m->mentionIds());
        $this->assertNotContains($this->petro->getKey(), app(ConversationRepository::class)->activeMemberIds($c));
        Notification::assertNothingSentTo($this->petro);
    }

    public function test_someone_who_left_is_not_mentioned_back_in(): void
    {
        $c = app(ConversationRepository::class)->createForSubject($this->note(), $this->me);
        $this->send($c, $this->olga, 'joined');
        app(ChatService::class)->leave($c, $this->olga);
        Notification::fake();
        $m = $this->send($c, $this->me, 'Hi @Olga Green');
        $this->assertSame([], $m->mentionIds());
        $this->assertNotContains($this->olga->getKey(), app(ConversationRepository::class)->activeMemberIds($c));
        Notification::assertNothingSentTo($this->olga);
        $this->actingAs($this->me);
        $this->assertSame([], Livewire::test(ChatWindow::class)->call('open', $c->ulid)->instance()->searchMentions('O'));
    }

    public function test_without_a_resolver_mentions_come_from_the_members_and_search_is_local(): void
    {
        app(ChatManager::class)->mentionablesUsing(null);
        $c = app(ConversationRepository::class)->createForSubject($this->note(), $this->me);
        $m = $this->send($c, $this->me, 'Hi @Olga Green');
        $this->assertSame([], $m->mentionIds());
        $this->assertNotContains($this->olga->getKey(), app(ConversationRepository::class)->activeMemberIds($c));
        $this->actingAs($this->me);
        $window = Livewire::test(ChatWindow::class)->call('open', $c->ulid);
        $this->assertSame([], $window->instance()->searchMentions('O'));
        $window->assertSeeHtml('data-remote="0"');
    }

    public function test_handles_are_the_unique_words_after_each_at_sign(): void
    {
        $this->assertSame(['Olga', 'petro'], Mentions::handles('Hi @Olga Green, @petro and @olga again, mail me at a@b.c'));
        $this->assertSame(['a'], Mentions::handles('@a @b @c', 1));
        $this->assertSame([], Mentions::handles('no mentions'));
    }
}
