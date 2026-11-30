<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Actions\DiscussInChatAction;
use Asignua\FilamentChat\Data\MessageData;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\References\RecordUrlResolver;
use Asignua\FilamentChat\Support\References\ReferenceRegistry;
use Asignua\FilamentChat\Support\References\ReferenceType;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Livewire\Livewire;
use Workbench\App\Filament\Resources\Notes\NoteResource;
use Workbench\App\Filament\Resources\Notes\Pages\EditNote;
use Workbench\App\Filament\Resources\Tokens\TokenResource;
use Workbench\App\Filament\Resources\Users\UserResource;
use Workbench\App\Models\Note;
use Workbench\App\Models\Token;
use Workbench\App\Models\User;

class ReferencesTest extends TestCase
{
    public function test_resource_reference_takes_label_title_and_url_from_the_resource(): void
    {
        $this->actingAs($this->user());
        $note = Note::query()->create(['title' => 'Release plan']);

        $presented = app(ChatManager::class)->references->present('note', $note->id);

        $this->assertSame('Note', $presented['type'] ?? null);
        $this->assertSame('Release plan', $presented['label'] ?? null);
        $this->assertSame(NoteResource::getUrl('edit', ['record' => $note]), $presented['url'] ?? null);
        $this->assertSame('warning', $presented['color'] ?? null);
    }

    public function test_hidden_and_deleted_records_keep_only_their_type(): void
    {
        $me = $this->user();
        $this->actingAs($me);
        $foreign = Note::query()->create(['title' => 'Secret', 'owner_id' => $this->user()->id]);
        $gone = Note::query()->create(['title' => 'Gone']);
        $goneId = $gone->id;
        $gone->delete();

        $hidden = app(ChatManager::class)->references->present('note', $foreign->id);
        $deleted = app(ChatManager::class)->references->present('note', $goneId);

        $this->assertSame(__('filament-chat::chat.reference_hidden'), $hidden['label'] ?? null);
        $this->assertNull($hidden['url'] ?? null);
        $this->assertSame(__('filament-chat::chat.reference_deleted'), $deleted['label'] ?? null);
    }

    public function test_referenced_records_of_a_feed_are_loaded_in_one_query(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        foreach (range(1, 5) as $i) {
            $this->send($conversation, $me, 'see '.$i, Note::query()->create(['title' => 'Note '.$i]));
        }

        $this->send($conversation, $me, 'again', Note::query()->where('title', 'Note 1')->sole());

        $window = Livewire::test(ChatWindow::class)->call('open', $conversation->ulid);

        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries += (int) str_contains($query->sql, '"notes"');
        });

        $window->call('$refresh')->assertSee(['Note 1', 'Note 5']);

        $this->assertSame(1, $queries);
    }

    public function test_presenting_many_keeps_hidden_and_deleted_records_apart(): void
    {
        $this->actingAs($this->user());
        $mine = Note::query()->create(['title' => 'Mine']);
        $foreign = Note::query()->create(['title' => 'Secret', 'owner_id' => $this->user()->id]);

        $presented = app(ChatManager::class)->references->presentMany([
            10 => ['note', $mine->id],
            11 => ['note', $foreign->id],
            12 => ['note', 999999],
            13 => ['unknown', 1],
            14 => [null, null],
        ]);

        $this->assertSame('Mine', $presented[10]['label'] ?? null);
        $this->assertSame(__('filament-chat::chat.reference_hidden'), $presented[11]['label'] ?? null);
        $this->assertSame(__('filament-chat::chat.reference_deleted'), $presented[12]['label'] ?? null);
        $this->assertNull($presented[13]);
        $this->assertNull($presented[14]);
    }

    public function test_record_page_urls_resolve_to_records(): void
    {
        $this->actingAs($this->user());
        $note = Note::query()->create(['title' => 'Plan']);

        $this->assertSame(['type' => 'note', 'id' => $note->id], RecordUrlResolver::resolve(NoteResource::getUrl('edit', ['record' => $note])));
        $this->assertSame(['type' => 'note', 'id' => $note->id], RecordUrlResolver::resolve('/admin/notes/'.$note->id.'/edit'));
    }

    public function test_foreign_or_non_record_urls_resolve_to_nothing(): void
    {
        $this->actingAs($this->user());
        $note = Note::query()->create(['title' => 'Plan']);
        $secret = Note::query()->create(['title' => 'Secret', 'owner_id' => $this->user()->id]);

        $this->assertNull(RecordUrlResolver::resolve('https://elsewhere.test/admin/notes/'.$note->id.'/edit'));
        $this->assertNull(RecordUrlResolver::resolve('/admin/notes'));
        $this->assertNull(RecordUrlResolver::resolve('/admin/notes/999/edit'));
        $this->assertNull(RecordUrlResolver::resolve('/admin/notes/'.$secret->id.'/edit'));
        $this->assertNull(RecordUrlResolver::resolve('not a url at all'));
    }

    public function test_dropped_link_is_attached_and_sent(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $note = Note::query()->create(['title' => 'Budget']);
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->call('attachUrl', NoteResource::getUrl('edit', ['record' => $note]))
            ->assertSet('referenceType', 'note')
            ->assertSet('referenceId', $note->id)
            ->set('body', 'See this')
            ->call('send')
            ->assertSet('referenceType', null)
            ->assertSee('Budget');

        $message = Message::query()->sole();
        $this->assertSame('note', $message->reference_type);
        $this->assertSame($note->id, $message->reference_id);
    }

    public function test_unsupported_drop_warns_and_attaches_nothing(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->call('attachUrl', 'https://example.com/whatever')
            ->assertSet('referenceType', null)
            ->assertNotified(__('filament-chat::chat.drop_unsupported'));
    }

    public function test_slide_over_on_a_record_page_offers_to_attach_it(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $note = Note::query()->create(['title' => 'Roadmap']);
        $this->actingAs($me);

        Livewire::test(ChatWindow::class, ['compact' => true, 'pageUrl' => NoteResource::getUrl('edit', ['record' => $note])])
            ->call('open', $conversation->ulid)
            ->assertSee(__('filament-chat::chat.add_current'))
            ->call('attachPage')
            ->assertSet('referenceId', $note->id);
    }

    public function test_attach_record_picker_searches_visible_records(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $note = Note::query()->create(['title' => 'Quarterly report']);
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->callAction('attachRecord', ['reference_type' => 'note', 'reference_id' => $note->id])
            ->assertSet('referenceId', $note->id);

        $this->assertSame([$note->id], app(ChatManager::class)->references->get('note')?->searchRecords('quarter')->modelKeys());
    }

    public function test_discuss_in_chat_from_a_record_page(): void
    {
        $me = $this->user();
        $colleague = $this->user();
        $note = Note::query()->create(['title' => 'Offer']);
        $this->actingAs($me);

        Livewire::test(EditNote::class, ['record' => $note->getRouteKey()])
            ->assertActionVisible(DiscussInChatAction::class)
            ->callAction(DiscussInChatAction::class, ['to' => 'user:'.$colleague->id, 'body' => 'Thoughts?'])
            ->assertHasNoActionErrors();

        $message = Message::query()->sole();
        $this->assertSame('Thoughts?', $message->body);
        $this->assertSame($note->id, $message->reference_id);
    }

    public function test_discuss_in_chat_refuses_a_foreign_group(): void
    {
        $me = $this->user();
        $foreign = $this->group($this->user(), 'Theirs', $this->user());
        $note = Note::query()->create(['title' => 'Offer']);
        $this->actingAs($me);

        Livewire::test(EditNote::class, ['record' => $note->getRouteKey()])
            ->callAction(DiscussInChatAction::class, ['to' => 'group:'.$foreign->ulid, 'body' => 'Hi'])
            ->assertHasActionErrors(['to']);

        $this->assertSame(0, Message::query()->count());
    }

    public function test_reference_authorization_modes(): void
    {
        $this->actingAs($this->user());
        $note = Note::query()->create(['title' => 'Plan']);
        $secret = Note::query()->create(['title' => 'Secret', 'owner_id' => 999]);
        $free = ReferenceType::make('person', User::class);
        $colleague = $this->user();
        $viaResource = app(ChatManager::class)->references->get('note');
        $this->assertNotNull($viaResource);

        // 'policy' (default): the policy decides, and a model without one is hidden.
        $this->assertTrue($viaResource->canView($note));
        $this->assertFalse($viaResource->canView($secret));
        $this->assertFalse($free->canView($colleague));

        // 'resource': Filament's rule — the resource asks the policy, a model without one is visible.
        config(['filament-chat.references.authorize' => 'resource']);
        $this->assertFalse($viaResource->canView($secret));
        $this->assertTrue($free->canView($colleague));

        // false: no check.
        config(['filament-chat.references.authorize' => false]);
        $this->assertTrue($viaResource->canView($secret));

        // A type's own rule wins over the config.
        $this->assertFalse(ReferenceType::make('none', Note::class)->visibleUsing(fn (): bool => false)->canView($note));
    }

    public function test_a_page_of_an_unregistered_resource_names_its_type(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        $url = UserResource::getUrl('edit', ['record' => $me]);

        $this->assertNull(RecordUrlResolver::resolve($url));
        $this->assertSame('Users', RecordUrlResolver::unsupportedResourceLabel($url));
        $this->assertNull(RecordUrlResolver::unsupportedResourceLabel('/admin/notes/1/edit'));

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->call('attachUrl', $url)
            ->assertNotified(__('filament-chat::chat.drop_not_allowed', ['type' => 'Users']));
    }

    public function test_all_resources_mode_from_the_config(): void
    {
        // The workbench User has no policy: 'resource' (Filament's rule) lets it be seen.
        config(['filament-chat.references.all_resources' => true, 'filament-chat.references.authorize' => 'resource']);
        $me = $this->user(['name' => 'Olga']);
        $this->actingAs($me);
        $registry = new ReferenceRegistry;
        $registry->register(ReferenceType::resource(NoteResource::class)->color('warning'));

        // The explicit Note type stays as it is; users come from the panel, keyed by slug.
        $this->assertSame(['note', 'users', 'tokens'], array_keys($registry->all()));
        $this->assertSame('warning', $registry->get('note')?->getColor());
        $this->assertSame(['type' => 'users', 'id' => $me->id], $this->resolveWith($registry, UserResource::getUrl('edit', ['record' => $me])));

        config(['filament-chat.references.except' => [UserResource::class, TokenResource::class]]);
        $fresh = new ReferenceRegistry;
        $fresh->register(ReferenceType::allResources()->except([NoteResource::class]));

        $this->assertSame([], $fresh->all());
    }

    public function test_records_with_uuid_keys_can_be_referenced(): void
    {
        config(['filament-chat.references.all_resources' => true, 'filament-chat.references.authorize' => 'resource']);
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);
        $token = Token::query()->create(['name' => 'Deploy key']);

        // "All resources" now takes the UUID-keyed TokenResource too, and so does an explicit registration.
        $this->assertContains('tokens', array_keys(app(ChatManager::class)->references->all()));
        $registry = new ReferenceRegistry;
        $registry->register(ReferenceType::resource(TokenResource::class, 'deploy-token'));
        $this->assertContains('deploy-token', array_keys($registry->all()));

        $message = app(ChatService::class)->send($conversation, $me, MessageData::fromArray([
            'body' => 'see this',
            'reference_type' => 'tokens',
            'reference_id' => $token->getKey(),
        ]));

        $this->assertSame('tokens', $message->fresh()?->reference_type);
        $this->assertSame($token->getKey(), $message->fresh()?->reference_id);
        $this->assertSame('Deploy key', app(ChatManager::class)->references->present('tokens', $token->getKey())['label'] ?? null);
    }

    public function test_an_integer_keyed_type_ignores_a_string_id(): void
    {
        $me = $this->user();
        $this->actingAs($me);

        // A UUID from the client never reaches the integer key of notes.
        $data = MessageData::fromArray(['body' => 'x', 'reference_type' => 'note', 'reference_id' => 'not-a-number']);

        $this->assertNull($data->referenceType);
        $this->assertNull($data->referenceId);
    }

    public function test_before_the_string_column_migration_uuid_records_are_left_out(): void
    {
        config(['filament-chat.references.all_resources' => true, 'filament-chat.references.authorize' => 'resource']);
        // A host on the old schema: reference_id is still an integer.
        Schema::table(ChatConfig::table('messages'), function (Blueprint $table): void {
            $table->unsignedBigInteger('reference_id')->nullable()->change();
        });
        app(ChatManager::class)->stringReferences = null;
        $this->actingAs($this->user());

        $this->assertFalse(ChatConfig::stringReferencesAvailable());
        $this->assertNotContains('tokens', array_keys(app(ChatManager::class)->references->all()));
        $this->assertContains('note', array_keys(app(ChatManager::class)->references->all()));

        // The upgrade migration turns the column into a string; then they are offered.
        $migration = include __DIR__.'/../../database/migrations/change_reference_id_to_string_on_filament_chat_messages.php.stub';
        $migration->up();
        app(ChatManager::class)->stringReferences = null;

        $this->assertTrue(ChatConfig::stringReferencesAvailable());
    }

    /**
     * @return array{type: string, id: int|string}|null
     */
    private function resolveWith(ReferenceRegistry $registry, string $url): ?array
    {
        $manager = app(ChatManager::class);
        $this->app->instance(ChatManager::class, new ChatManager($registry));
        app(ChatManager::class)->panelId = $manager->panelId;

        return RecordUrlResolver::resolve($url);
    }

    public function test_drag_and_drop_is_offered_only_when_something_can_be_attached(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertSeeHtml('wire:key="fchat-drop-overlay"');

        config(['filament-chat.references.enabled' => false]);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertDontSeeHtml('wire:key="fchat-drop-overlay"')
            ->assertDontSeeHtml('x-on:drop.prevent');
    }

    public function test_a_resource_without_a_title_attribute_falls_back_to_the_records_name(): void
    {
        $this->actingAs($this->user());
        $olga = $this->user(['name' => 'Olga Green']);

        $this->assertSame('Olga Green', ReferenceType::resource(UserResource::class)->getTitle($olga));
        $this->assertSame('Plan', ReferenceType::resource(NoteResource::class)->getTitle(Note::query()->create(['title' => 'Plan'])));
    }

    public function test_a_record_alone_is_a_message(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $note = Note::query()->create(['title' => 'Budget']);
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->call('attach', 'note', $note->id)
            ->call('send')
            ->assertDispatched(ChatWindow::EVENT_SENT)
            ->assertSee('Budget');

        $message = Message::query()->sole();
        $this->assertSame('', $message->body);
        $this->assertSame('📎 Note', $message->preview());

        // Without a record an empty message is still refused, also on edit.
        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->call('send')
            ->assertNotified(__('filament-chat::chat.error_empty'));

        $text = $this->send($conversation, $me, 'text');
        $this->expectException(InvalidArgumentException::class);
        app(ChatService::class)->edit($conversation, $text, $me, '  ');
    }

    public function test_discuss_in_chat_without_text(): void
    {
        $me = $this->user();
        $colleague = $this->user();
        $note = Note::query()->create(['title' => 'Offer']);
        $this->actingAs($me);

        Livewire::test(EditNote::class, ['record' => $note->getRouteKey()])
            ->callAction(DiscussInChatAction::class, ['to' => 'user:'.$colleague->id]);

        $this->assertSame($note->id, Message::query()->sole()->reference_id);
    }

    public function test_a_type_without_a_resource_resolves_dropped_links_by_model(): void
    {
        $this->actingAs($this->user());
        $note = Note::query()->create(['title' => 'Plan']);
        $registry = new ReferenceRegistry;
        $registry->register(ReferenceType::make('memo', Note::class)->title(fn (Note $n): string => $n->title));

        $this->assertSame(['type' => 'memo', 'id' => $note->id], $this->resolveWith($registry, NoteResource::getUrl('edit', ['record' => $note])));
    }
}
