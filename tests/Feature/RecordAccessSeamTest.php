<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Enums\Reaction;
use Asignua\FilamentChat\Events\ChatUpdated;
use Asignua\FilamentChat\Livewire\ChatDock;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Policies\ConversationPolicy;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\RecordAccess;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Workbench\App\Models\Token;
use Workbench\App\Models\User;

/**
 * The record-access seam (an add-on decides who may view, write, list and be notified about a record conversation):
 * the policy, the list, the unread counters, the bell, the sockets and the dock all ask it.
 */
class RecordAccessSeamTest extends TestCase
{
    /** @var list<string> "{ability}:{user key}" the test resolver allows */
    private array $allowed = [];

    private User $me;

    private Conversation $c;

    protected function setUp(): void
    {
        parent::setUp();

        $this->allowed = [];
        app(ChatManager::class)->recordAccessUsing(fn (Conversation $c, Model $u, string $a): bool => in_array($a.':'.$u->getKey(), $this->allowed, true));
        $this->c = app(ConversationRepository::class)->createForSubject($this->note(), $this->me = $this->user());
    }

    public function test_the_policy_delegates_view_and_send_for_record_conversations_only(): void
    {
        $reader = $this->user();
        $this->allowed = ['view:'.$reader->getKey()];
        $this->assertTrue(Gate::forUser($reader)->allows('view', $this->c));
        $this->assertFalse(Gate::forUser($reader)->allows('send', $this->c));
        $this->assertTrue(Gate::forUser($this->me)->allows('send', $this->direct($this->me, $reader)));
    }

    public function test_writing_joins_the_author(): void
    {
        $reader = $this->user();
        $this->allowAll($reader);
        $this->send($this->c, $reader, 'Hi');
        $this->assertContains($reader->getKey(), app(ConversationRepository::class)->activeMemberIds($this->c));
    }

    public function test_a_participant_the_resolver_hides_gets_no_list_entry_counter_bell_or_socket_event(): void
    {
        $reader = $this->user();
        $this->allowAll($this->me);
        $this->allowAll($reader);
        $this->send($this->c, $reader, 'joined');
        $this->allowed = array_values(array_diff($this->allowed, ['list:'.$reader->getKey(), 'notify:'.$reader->getKey()]));
        Event::fake([ChatUpdated::class]);
        Notification::fake();
        $this->send($this->c, $this->me, 'news');
        $repo = app(ConversationRepository::class);
        $this->assertSame([], $repo->listFor($reader)->modelKeys());
        $this->assertSame(0, $repo->unreadTotalFor($reader));
        $this->assertSame([], $repo->unreadByConversation($reader));
        Notification::assertNothingSentTo($reader);
        $events = Event::dispatched(ChatUpdated::class);
        $this->assertNotEmpty($events);
        $this->assertTrue($events->every(fn (array $args): bool => !in_array(ChatUsers::broadcastKey($reader), $args[0]->recipients, true)), 'no event reaches the hidden participant');
    }

    public function test_the_dock_marks_a_conversation_without_notify_as_muted(): void
    {
        $reader = $this->user();
        $this->allowAll($this->me);
        $this->allowAll($reader);
        $this->send($this->c, $reader, 'joined');
        $m = $this->send($this->c, $this->me, 'news');
        $this->allowed = array_values(array_diff($this->allowed, ['notify:'.$reader->getKey()]));
        $this->actingAs($reader);
        Livewire::test(ChatDock::class)
            ->call('onChatUpdated', (new ChatUpdated([ChatUsers::broadcastKey($reader)], $this->c->ulid, $m->ulid, ChatUsers::broadcastKey($this->me)))->broadcastWith())
            ->assertDispatched(ChatDock::EVENT_INCOMING, fn (string $name, array $params): bool => $params['muted'] === true);
    }

    public function test_without_a_socket_the_dock_s_news_stays_silent_for_a_conversation_without_notify(): void
    {
        config(['filament-chat.realtime.enabled' => false]);
        $reader = $this->user();
        $this->allowAll($this->me);
        $this->allowAll($reader);
        $this->send($this->c, $reader, 'joined');
        $this->allowed = array_values(array_diff($this->allowed, ['notify:'.$reader->getKey()]));
        $this->actingAs($reader);
        $dock = Livewire::test(ChatDock::class);

        $this->send($this->c, $this->me, 'news');
        $dock->call('refreshUnread')
            ->assertSet('unread', 1)
            ->assertDispatched(ChatDock::EVENT_INCOMING, fn (string $name, array $params): bool => $params['conversation'] === null && $params['muted'] === true);

        $this->send($this->direct($reader, $this->me), $this->me, 'hello');
        $dock->call('refreshUnread')
            ->assertSet('unread', 2)
            ->assertDispatched(ChatDock::EVENT_INCOMING, fn (string $name, array $params): bool => $params['muted'] === false);
    }

    public function test_without_a_resolver_the_dock_s_poll_runs_no_extra_query(): void
    {
        config(['filament-chat.realtime.enabled' => false]);
        app(ChatManager::class)->recordAccessUsing(null);
        $other = $this->user();
        $this->actingAs($this->me);
        $dock = Livewire::test(ChatDock::class);
        $this->send($this->direct($this->me, $other), $other, 'hi');

        DB::enableQueryLog();
        $dock->call('refreshUnread')->assertDispatched(ChatDock::EVENT_INCOMING, fn (string $name, array $params): bool => $params['muted'] === false);
        $this->assertSame([], array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q): bool => str_contains($q, 'order by "m"."id" desc')), 'no newest-message query');
        DB::disableQueryLog();
    }

    public function test_a_participant_denied_notify_gets_no_bell_and_no_mention_bell_on_send_or_edit(): void
    {
        $reader = $this->user(['name' => 'Olga']);
        $this->allowAll($this->me);
        $this->allowAll($reader);
        $this->send($this->c, $reader, 'joined');
        $this->allowed = array_values(array_diff($this->allowed, ['notify:'.$reader->getKey()]));
        Notification::fake();
        $this->send($this->c, $this->me, 'plain news');
        $mention = $this->send($this->c, $this->me, 'Hi @Olga');
        $edited = $this->send($this->c, $this->me, 'typo');
        app(ChatService::class)->edit($this->c, $edited, $this->me, 'Now @Olga');
        Notification::assertNothingSentTo($reader);
        $this->assertSame(['Hi @Olga', 'Now @Olga'], [$mention->body, $edited->fresh()?->body]);
        $this->assertSame([], app(ConversationRepository::class)->audience($this->c, RecordAccess::NOTIFY)->filter(fn (Model $u): bool => $u->is($reader))->all());
    }

    public function test_reads_are_not_announced_to_authors_denied_list(): void
    {
        $reader = $this->user();
        $this->allowAll($this->me);
        $this->allowAll($reader);
        $m = $this->send($this->c, $reader, 'joined');
        $this->allowed = array_values(array_diff($this->allowed, ['list:'.$reader->getKey()]));
        Event::fake([ChatUpdated::class]);
        $this->assertTrue(app(ChatService::class)->markRead($this->c, $this->me, $m->id + 1000));
        Event::assertDispatched(ChatUpdated::class, fn (ChatUpdated $e): bool => $e->recipients === [ChatUsers::broadcastKey($this->me)]);
    }

    public function test_denied_ids_load_each_record_type_once_and_ask_the_resolver_with_the_subject_loaded(): void
    {
        $this->allowAll($this->me);
        $repo = app(ConversationRepository::class);
        $hidden = $repo->createForSubject($this->note('Hidden'), $this->me);
        $repo->createForSubject($this->note('Third'), $this->me);
        $asked = [];
        app(ChatManager::class)->recordAccessUsing(function (Conversation $c, Model $u, string $a) use ($hidden, &$asked): bool {
            $asked[] = $c->relationLoaded('subject');

            return $c->id !== $hidden->id;
        });
        DB::enableQueryLog();
        $this->assertSame([$hidden->id], RecordAccess::deniedIds($this->me, RecordAccess::LIST));
        $this->assertCount(2, DB::getQueryLog(), 'one query for the conversations, one for the notes');
        $this->assertSame([true, true, true], $asked);
        DB::flushQueryLog();
        $this->assertSame([$hidden->id], RecordAccess::deniedIds($this->me, RecordAccess::VIEW));
        $this->assertCount(1, DB::getQueryLog(), 'the notes are remembered for the request');
        $this->assertNotContains($hidden->id, $repo->listFor($this->me)->modelKeys());
        $this->assertContains($this->c->id, $repo->listFor($this->me)->modelKeys());
    }

    public function test_a_host_without_a_resolver_runs_the_queries_it_ran_before(): void
    {
        app(ChatManager::class)->recordAccessUsing(null);
        $other = $this->user();
        $direct = $this->direct($this->me, $other);
        $this->send($direct, $other, 'hi');
        $this->send($this->c, $this->me, 'note');
        $repo = app(ConversationRepository::class);
        $this->assertSame([], RecordAccess::deniedIds($this->me, RecordAccess::LIST));
        $this->assertFalse(RecordAccess::decides($this->c));
        $this->assertTrue(Gate::forUser($this->me)->allows('view', $this->c));
        $this->assertFalse(Gate::forUser($other)->allows('view', $this->c), 'participants only, like a group');

        DB::enableQueryLog();
        $this->assertSame(1, $repo->unreadTotalFor($this->me));
        $this->assertSame([$direct->id => 1], $repo->unreadByConversation($this->me));
        $this->assertCount(2, DB::getQueryLog(), 'one query each for the badge and the counters');
        DB::flushQueryLog();
        $repo->listFor($this->me);
        $this->assertCount(5, DB::getQueryLog(), 'the list query and its eager loads (participants, users, latest message, authors)');
        $this->assertStringNotContainsString('subject', implode(' ', array_column(DB::getQueryLog(), 'query')));
    }

    public function test_sending_asks_about_this_conversation_only_however_many_record_conversations_recipients_have(): void
    {
        $reader = $this->user();
        $repo = app(ConversationRepository::class);

        foreach (range(1, 5) as $i) {
            $repo->createForSubject($this->note('Other '.$i), $reader);
        }

        $this->allowAll($this->me);
        $this->allowAll($reader);
        $this->send($this->c, $reader, 'joined');
        $asked = [];
        app(ChatManager::class)->recordAccessUsing(function (Conversation $c, Model $u, string $a) use (&$asked): bool {
            $asked[] = $c->id;

            return in_array($a.':'.$u->getKey(), $this->allowed, true);
        });
        Notification::fake();
        DB::enableQueryLog();
        $this->send($this->c, $this->me, 'news');
        $this->assertSame([$this->c->id], array_values(array_unique($asked)), 'no scan of the recipients\' other record conversations');
        $this->assertLessThanOrEqual(8, count($asked));
        $this->assertCount(0, array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q): bool => str_contains($q, '"type" = ?')), 'no deniedIds() query');
    }

    public function test_a_read_only_participant_may_still_mute_and_leave_but_not_write(): void
    {
        $reader = $this->user();
        $this->allowAll($reader);
        $this->send($this->c, $reader, 'joined');
        $this->allowed = ['view:'.$reader->getKey(), 'list:'.$reader->getKey()];
        $this->assertFalse(Gate::forUser($reader)->allows(ConversationPolicy::SEND, $this->c));
        $this->assertSame(ChatConfig::mute(), Gate::forUser($reader)->allows(ConversationPolicy::MUTE, $this->c));
        $this->assertTrue(Gate::forUser($reader)->allows(ConversationPolicy::LEAVE, $this->c));

        $outsider = $this->user();
        $this->allowed[] = 'view:'.$outsider->getKey();
        $this->allowed[] = 'send:'.$outsider->getKey();
        $this->assertFalse(Gate::forUser($outsider)->allows(ConversationPolicy::LEAVE, $this->c), 'not a member: nothing to leave');
        $this->assertFalse(Gate::forUser($outsider)->allows(ConversationPolicy::MUTE, $this->c));

        $this->allowed = [];
        $this->assertFalse(Gate::forUser($reader)->allows(ConversationPolicy::LEAVE, $this->c), 'no view: no say');
    }

    public function test_two_first_messages_at_once_join_the_author_once(): void
    {
        $reader = $this->user();
        $this->allowAll($reader);
        $model = ChatConfig::participantModel();
        $raced = false;
        $table = ChatConfig::table('participants');
        // A parallel request stores the author's participant row right after our lookup missed it.
        DB::listen(function (QueryExecuted $query) use (&$raced, $reader, $table): void {
            if ($raced || !str_starts_with($query->sql, 'select * from "'.$table.'"') || !in_array($reader->getKey(), $query->bindings, true)) {
                return;
            }

            $raced = true;
            DB::table($table)->insert([
                'ulid' => (string) Str::ulid(),
                'conversation_id' => $this->c->id,
                'user_id' => $reader->getKey(),
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $message = $this->send($this->c, $reader, 'Hi');
        $this->assertTrue($raced);
        $this->assertTrue($message->exists);
        $this->assertSame(1, $model::query()->where('conversation_id', $this->c->id)->where('user_id', $reader->getKey())->count());
        $this->assertContains($reader->getKey(), app(ConversationRepository::class)->activeMemberIds($this->c));
    }

    public function test_record_keys_match_in_their_keys_form_only_never_in_another_case(): void
    {
        $repo = app(ConversationRepository::class);
        $padded = $repo->createForSubject(Token::query()->create(['name' => 'Padded']), $this->me);
        DB::table(ChatConfig::table('conversations'))->where('id', $padded->id)->update(['subject_id' => ' '.$padded->subject_id.' ']);
        // The database hands a record back whose key is in another case than the one stored: not the same record.
        $upper = UpperCaseToken::query()->create(['name' => 'Upper']);
        $cased = $repo->createForSubject($upper, $this->me);
        DB::table(ChatConfig::table('conversations'))->where('id', $cased->id)->update(['subject_id' => strtolower((string) $upper->getKey())]);
        $this->assertNotSame(strtolower((string) $upper->getKey()), $upper->getKey(), 'the model reports the key upper-cased');
        $seen = [];
        app(ChatManager::class)->recordAccessUsing(function (Conversation $c, Model $u, string $a) use (&$seen): bool {
            $seen[$c->id] = $c->getRelation('subject')?->getAttribute('name');

            return true;
        });
        RecordAccess::deniedIds($this->me, RecordAccess::LIST);
        $this->assertSame('Padded', $seen[$padded->id] ?? null, 'a key in another form (spaces) is the same record');
        $this->assertArrayHasKey($cased->id, $seen);
        $this->assertNull($seen[$cased->id], 'a key in another case is a record gone');
    }

    public function test_a_participant_who_left_reads_on_where_the_resolver_lets_them_view(): void
    {
        $leaver = $this->user();
        $this->allowAll($this->me);
        $this->allowAll($leaver);
        $this->send($this->c, $leaver, 'before leaving');
        app(ChatService::class)->leave($this->c, $leaver);
        $this->travel(1)->minutes();
        $later = $this->send($this->c, $this->me, 'after leaving');
        $repo = app(ConversationRepository::class);
        $this->assertNull($repo->historyLimit($this->c, $leaver), 'whoever may view reads it all, like someone who never wrote');

        $this->actingAs($leaver);
        Livewire::test(ChatWindow::class)
            ->call('open', $this->c->ulid)
            ->assertSee('after leaving')
            ->call('showMessage', $later->ulid)
            ->assertDispatched(ChatWindow::EVENT_HIGHLIGHT);
        $this->assertSame($later->id, $repo->participant($this->c, $leaver)?->last_read_message_id, 'read up to the newest message');

        // Without a resolver a record conversation is a group: whoever left keeps the history up to leaving.
        app(ChatManager::class)->recordAccessUsing(null);
        $this->assertNotNull($repo->historyLimit($this->c, $leaver));
    }

    public function test_a_reader_who_never_wrote_reacts_and_so_joins(): void
    {
        $reader = $this->user();
        $this->allowAll($this->me);
        $this->allowAll($reader);
        $m = $this->send($this->c, $this->me, 'react to me');

        $this->assertSame(Reaction::cases()[0], app(ChatService::class)->react($this->c, $m, $reader, Reaction::cases()[0]));
        $this->assertContains($reader->getKey(), app(ConversationRepository::class)->activeMemberIds($this->c));

        $viewer = $this->user();
        $this->allowed = ['view:'.$viewer->getKey()];
        $this->expectException(\InvalidArgumentException::class);
        app(ChatService::class)->react($this->c, $m, $viewer, Reaction::cases()[0]);
    }

    public function test_denied_ids_are_remembered_for_the_request_and_skip_the_rows_of_those_who_left(): void
    {
        $this->allowAll($this->me);
        $repo = app(ConversationRepository::class);
        $left = $repo->createForSubject($this->note('Left'), $this->me);
        app(ChatService::class)->leave($left, $this->me);
        $asked = [];
        app(ChatManager::class)->recordAccessUsing(function (Conversation $c, Model $u, string $a) use (&$asked): bool {
            $asked[] = $c->id;

            return false;
        });
        $this->assertSame([$this->c->id], RecordAccess::deniedIds($this->me, RecordAccess::LIST), 'a left record conversation is never listed anyway');
        $this->assertSame([$this->c->id], $asked);
        $this->assertEqualsCanonicalizing([$this->c->id, $left->id], RecordAccess::deniedIds($this->me, RecordAccess::VIEW));
        $asked = [];
        DB::enableQueryLog();
        RecordAccess::deniedIds($this->me, RecordAccess::LIST);
        $this->assertSame([], DB::getQueryLog(), 'remembered for the request');
        $this->assertSame([], $asked);

        // A join or a leave is read anew.
        app(ChatService::class)->leave($this->c, $this->me);
        $this->assertSame([], RecordAccess::deniedIds($this->me, RecordAccess::LIST));
    }

    public function test_taking_a_reaction_back_does_not_bring_back_someone_who_left(): void
    {
        $reader = $this->user();
        $this->allowAll($this->me);
        $this->allowAll($reader);
        $m = $this->send($this->c, $this->me, 'react to me');
        app(ChatService::class)->react($this->c, $m, $reader, Reaction::cases()[0]);
        app(ChatService::class)->leave($this->c, $reader);

        $this->assertNull(app(ChatService::class)->react($this->c, $m, $reader, Reaction::cases()[0]));
        $this->assertNotContains($reader->getKey(), app(ConversationRepository::class)->activeMemberIds($this->c));

        $this->assertSame(Reaction::cases()[0], app(ChatService::class)->react($this->c, $m, $reader, Reaction::cases()[0]));
        $this->assertContains($reader->getKey(), app(ConversationRepository::class)->activeMemberIds($this->c), 'reacting again joins');
    }

    public function test_sends_into_a_record_conversation_lock_its_row_before_joining(): void
    {
        $reader = $this->user();
        $this->allowAll($reader);
        $conversations = ChatConfig::table('conversations');
        $participants = ChatConfig::table('participants');
        $log = [];
        DB::listen(function (QueryExecuted $query) use (&$log, $conversations, $participants): void {
            if (preg_match('/^(select|insert into|update) .*?"('.$conversations.'|'.$participants.')"/', $query->sql, $m) === 1) {
                $log[] = $m[1].' '.$m[2];
            }
        });

        $this->send($this->c, $reader, 'first');

        $lock = array_search('select '.$conversations, $log, true);
        $join = array_search('insert into '.$participants, $log, true);
        $this->assertIsInt($lock);
        $this->assertIsInt($join);
        $this->assertLessThan($join, $lock, implode(', ', $log));
    }

    public function test_denied_ids_are_remembered_per_current_panel(): void
    {
        $this->allowAll($this->me);
        app(ChatManager::class)->recordAccessUsing(fn (Conversation $c, Model $u, string $a): bool => Filament::getCurrentPanel() === null);

        Filament::setCurrentPanel('admin');
        $this->assertSame([$this->c->id], RecordAccess::deniedIds($this->me, RecordAccess::VIEW));
        Filament::setCurrentPanel(null);
        $this->assertSame([], RecordAccess::deniedIds($this->me, RecordAccess::VIEW));
    }

    private function allowAll(Model $user): void
    {
        foreach ([RecordAccess::VIEW, RecordAccess::SEND, RecordAccess::LIST, RecordAccess::NOTIFY] as $ability) {
            $this->allowed[] = $ability.':'.$user->getKey();
        }
    }
}

/**
 * A UUID model whose key comes back upper-cased — as a case-insensitive database may hand back a key stored lower-case.
 */
class UpperCaseToken extends Token
{
    protected $table = 'tokens';

    public function getKey(): mixed
    {
        $key = parent::getKey();

        return is_string($key) ? strtoupper($key) : $key;
    }
}
