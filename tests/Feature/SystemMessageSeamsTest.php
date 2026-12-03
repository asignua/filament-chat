<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Enums\ChatHook;
use Asignua\FilamentChat\Livewire\ChatDock;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Tests\TestCase;
use Closure;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;

/**
 * What an add-on may do with system messages: draw them itself, give them a one-line preview; and the stable key on the
 * row. A burst of messages in one conversation keeps one toast.
 */
class SystemMessageSeamsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Lang::addLines(['chat.annonces.nouveaute' => 'Version **:v** is out.'], 'en');
    }

    protected function tearDown(): void
    {
        app(ChatManager::class)->renderSystemMessageUsing(null);
        app(ChatManager::class)->systemPreviewUsing(null);

        parent::tearDown();
    }

    public function test_the_row_carries_the_key_and_the_chat_s_own_notice_by_default(): void
    {
        $me = $this->user();
        $c = $this->group($me, 'Announcements', $this->user());
        app(ChatService::class)->sendSystem($c, 'chat.annonces.nouveaute', ['v' => '2'], notify: false);

        Livewire::actingAs($me)->test(ChatWindow::class)->call('open', $c->ulid)
            ->assertSeeHtml('data-fchat-system data-fchat-system-key="chat.annonces.nouveaute"')
            ->assertSee('Version **2** is out.');
    }

    public function test_an_add_on_draws_the_notice_and_places_the_hooks_itself(): void
    {
        $me = $this->user();
        $c = $this->group($me, 'Announcements', $this->user());
        $m = app(ChatService::class)->sendSystem($c, 'chat.annonces.nouveaute', ['v' => '2'], notify: false);
        app(ChatManager::class)->state()->hooks->register(ChatHook::SYSTEM_MESSAGE_AFTER, fn (): string => '<i data-host-hook></i>');
        $seen = null;
        app(ChatManager::class)->renderSystemMessageUsing(function (Message $message, Conversation $conversation, Closure $after) use (&$seen): ?HtmlString {
            $seen = [$message->id, $conversation->id];

            return new HtmlString('<section data-card>'.$after()->toHtml().'</section>');
        });

        Livewire::actingAs($me)->test(ChatWindow::class)->call('open', $c->ulid)
            ->assertSeeHtml('data-fchat-system-key="chat.annonces.nouveaute"')
            ->assertSeeHtml('<section data-card><i data-host-hook></i></section>')
            ->assertDontSeeHtml('<span class="whitespace-pre-line">');
        $this->assertSame([$m->id, $c->id], $seen);

        // Null — the chat's own notice.
        app(ChatManager::class)->renderSystemMessageUsing(fn (): null => null);
        Livewire::actingAs($me)->test(ChatWindow::class)->call('open', $c->ulid)
            ->assertSeeHtml('<span class="whitespace-pre-line">Version **2** is out.</span>')
            ->assertSeeHtml('data-host-hook');
    }

    public function test_an_add_on_makes_the_one_line_preview(): void
    {
        $c = $this->group($this->user(), 'Announcements', $this->user());
        $m = app(ChatService::class)->sendSystem($c, 'chat.annonces.nouveaute', ['v' => '2'], notify: false);
        $this->assertSame('Version **2** is out.', $m->preview());

        app(ChatManager::class)->systemPreviewUsing(fn (Message $message, string $text): string => str_replace('**', '', $text));

        $this->assertSame('Version 2 is out.', $m->preview());
        $this->assertSame('Version 2...', $m->preview(9));
    }

    public function test_a_burst_in_one_conversation_keeps_one_toast_that_counts_the_unread(): void
    {
        $me = $this->user();
        $c = $this->group($this->user(), 'Announcements', $me);
        $other = $this->group($this->user(), 'Team', $me);
        $this->actingAs($me);
        $dock = Livewire::test(ChatDock::class);

        foreach ([1, 2, 3] as $v) {
            $m = app(ChatService::class)->sendSystem($c, 'chat.annonces.nouveaute', ['v' => (string) $v], notify: false);
            $dock->call('onChatUpdated', ['conversation' => $c->ulid, 'message' => $m->ulid]);
        }

        $m = app(ChatService::class)->sendSystem($other, 'chat.annonces.nouveaute', ['v' => '9'], notify: false);
        $dock->call('onChatUpdated', ['conversation' => $other->ulid, 'message' => $m->ulid]);

        $toasts = $this->toasts();
        $this->assertCount(2, $toasts, 'one per conversation');
        $this->assertSame('3 new messages', $toasts->get('fchat-toast-'.$c->ulid)?->getBody());
        $this->assertSame('Version **9** is out.', $toasts->get('fchat-toast-'.$other->ulid)?->getBody());

        // Past the burst window a new message has a toast of its own.
        $this->travel(ChatDock::BURST_SECONDS + 1)->seconds();
        $m = app(ChatService::class)->sendSystem($c, 'chat.annonces.nouveaute', ['v' => '4'], notify: false);
        $dock->call('onChatUpdated', ['conversation' => $c->ulid, 'message' => $m->ulid]);
        $this->assertSame('Version **4** is out.', $this->toasts()->get('fchat-toast-'.$c->ulid)?->getBody());
    }

    /**
     * @return Collection<string, Notification>
     */
    private function toasts(): Collection
    {
        app(NotificationMailbox::class)->flush();
        $component = new Notifications;
        $component->mount();
        $component->pullNotifications();

        return $component->notifications;
    }
}
