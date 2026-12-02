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

    public function test_without_the_migration_it_says_what_to_run(): void
    {
        Schema::table('chat_messages', fn ($table) => $table->dropColumn('system'));
        app(ChatManager::class)->systemColumn = null;

        $this->expectException(LogicException::class);
        app(ChatService::class)->sendSystem($this->group($this->user(), 'Team', $this->user()), 'chat.published');
    }
}
