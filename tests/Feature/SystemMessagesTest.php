<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Events\MessageSent;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Policies\MessagePolicy;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use LogicException;

/**
 * Messages no person wrote: a translation key and its parameters, shown in each reader's language.
 */
class SystemMessagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Lang::addLines(['chat.published' => 'The event :title was published.'], 'en');
        Lang::addLines(['chat.published' => 'L’événement :title a été publié.'], 'fr');
    }

    public function test_a_system_message_is_shown_in_each_reader_s_language_and_counts_as_unread(): void
    {
        $me = $this->user(['name' => 'Ann']);
        $other = $this->user(['name' => 'Bob']);
        $c = $this->group($me, 'Team', $other);
        Notification::fake();
        Event::fake([MessageSent::class]);

        $m = app(ChatService::class)->sendSystem($c, 'chat.published', ['title' => 'Pride <b>'], notify: true);

        $this->assertTrue($m->isSystem());
        $this->assertNull($m->user_id);
        $this->assertSame('The event Pride <b> was published.', $m->body, 'stored in the app locale for search and exports');
        app()->setLocale('fr');
        $this->assertSame('L’événement Pride <b> a été publié.', $m->fresh()?->systemText());
        $this->assertSame('Système', $m->fresh()?->authorName());
        app()->setLocale('en');

        $repo = app(ConversationRepository::class);
        $this->assertSame(1, $repo->unreadIn($c, $me));
        $this->assertSame(1, $repo->unreadIn($c, $other));
        Notification::assertSentTo([$me, $other], NewMessageNotification::class);
        Event::assertDispatched(MessageSent::class);
        $this->assertFalse(MessagePolicy::editableBy($m, $me), 'nobody\'s to edit');
        $this->assertNotNull($c->fresh()?->last_message_at);
        $this->assertSame([$me->getKey(), $other->getKey()], $repo->activeMemberIds($c), 'nobody joins by it');
    }

    public function test_the_window_shows_it_as_a_notice_escaped_and_in_the_reader_s_language(): void
    {
        $me = $this->user(['name' => 'Ann']);
        $c = $this->group($me, 'Team', $this->user(['name' => 'Bob']));
        $this->send($c, $me, 'hello');
        app(ChatService::class)->sendSystem($c, 'chat.published', ['title' => '<script>x</script>'], notify: false);
        app()->setLocale('fr');

        Livewire::actingAs($me)->test(ChatWindow::class)->call('open', $c->ulid)
            ->assertSeeHtml('data-fchat-system')
            ->assertSee('L’événement')
            ->assertDontSeeHtml('<script>x</script>');
    }

    public function test_a_bell_names_it_as_the_system_in_the_recipient_s_language(): void
    {
        $me = $this->user(['name' => 'Ann']);
        $c = $this->group($me, 'Team', $this->user(['name' => 'Bob']));
        $m = app(ChatService::class)->sendSystem($c, 'chat.published', ['title' => 'Pride'], notify: false);

        $bell = app()->call(fn () => (new NewMessageNotification($c, $m))->toDatabase($me));

        $this->assertStringStartsWith('System', $bell['title']);
        $this->assertSame('The event Pride was published.', $bell['body']);
    }

    public function test_a_closure_decides_each_member_s_bell_before_it_goes(): void
    {
        $me = $this->user(['name' => 'Ann']);
        $mailOnly = $this->user(['name' => 'Bob']);
        $c = $this->group($me, 'Team', $mailOnly);
        Notification::fake();
        $asked = [];

        $m = app(ChatService::class)->sendSystem($c, 'chat.published', ['title' => 'Pride'], notify: function ($member, $message) use (&$asked, $mailOnly): bool {
            $asked[] = [$member->getKey(), $message->isSystem()];

            return !$member->is($mailOnly);
        });

        $this->assertEqualsCanonicalizing([[$me->getKey(), true], [$mailOnly->getKey(), true]], $asked);
        Notification::assertSentTo($me, NewMessageNotification::class, fn (NewMessageNotification $n): bool => $n->message->is($m));
        Notification::assertNotSentTo($mailOnly, NewMessageNotification::class);
    }

    public function test_the_texts_in_the_configured_locales_are_stored_with_it_for_search(): void
    {
        config(['filament-chat.messages.system_locales' => ['fr', 'en', 'de']]);
        $c = $this->group($this->user(), 'Team', $this->user());

        $m = app(ChatService::class)->sendSystem($c, 'chat.published', ['title' => 'Pride'], notify: false);

        $this->assertSame('The event Pride was published.', $m->body);
        $this->assertSame(['fr' => 'L’événement Pride a été publié.'], $m->fresh()?->system['texts'] ?? null, 'the app\'s locale is the body; an untranslated one adds nothing');
    }

    public function test_a_bell_carries_the_message_and_the_conversation(): void
    {
        $me = $this->user(['name' => 'Ann']);
        $c = $this->group($me, 'Team', $this->user(['name' => 'Bob']));
        $m = $this->send($c, $me, 'hello');

        $bell = (new NewMessageNotification($c, $m))->toDatabase($me);

        $this->assertSame($m->ulid, $bell[NewMessageNotification::DATA_MESSAGE]);
        $this->assertSame($c->ulid, $bell[NewMessageNotification::DATA_CONVERSATION]);
    }

    public function test_without_the_migration_it_says_what_to_run(): void
    {
        Schema::table('chat_messages', fn ($table) => $table->dropColumn('system'));
        app(ChatManager::class)->systemColumn = null;

        $this->expectException(LogicException::class);
        app(ChatService::class)->sendSystem($this->group($this->user(), 'Team', $this->user()), 'chat.published');
    }
}
