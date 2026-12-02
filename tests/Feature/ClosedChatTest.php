<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Events\ChatUpdated;
use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Livewire\ChatDock;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Broadcast;
use Livewire\Livewire;

/**
 * A panel's closedUsing(): while it says so the chat is not there — no navigation item, the page refuses, the dock and
 * the button are not rendered, the components and the broadcast channel refuse.
 */
class ClosedChatTest extends TestCase
{
    private bool $closed = true;

    protected function setUp(): void
    {
        parent::setUp();

        FilamentChatPlugin::make()->closedUsing(fn (): bool => $this->closed)->register(Filament::getPanel('admin'));
    }

    public function test_the_page_and_its_navigation_item_are_gone_while_closed(): void
    {
        $me = $this->user();
        Filament::setCurrentPanel('admin');

        $this->assertFalse(Chat::canAccess());
        $this->actingAs($me)->get('/admin/chat')->assertForbidden();
        $this->actingAs($me)->get('/admin/notes')->assertOk()
            ->assertDontSee('filament-chat-toggle', false)
            ->assertDontSee('filament-chat-panel-window', false)
            ->assertDontSee('/admin/chat"', false);

        $this->closed = false;
        $this->assertTrue(Chat::canAccess());
        $this->actingAs($me)->get('/admin/chat')->assertOk();
        $this->actingAs($me)->get('/admin/notes')->assertOk()->assertSee('filament-chat-toggle', false);
    }

    public function test_the_components_refuse_while_closed(): void
    {
        $this->actingAs($this->user());
        Filament::setCurrentPanel('admin');

        Livewire::test(ChatWindow::class)->assertForbidden();
        Livewire::test(ChatDock::class)->assertForbidden();

        $this->closed = false;
        Livewire::test(ChatWindow::class)->assertOk();
    }

    public function test_the_broadcast_channel_refuses_outside_any_panel_while_a_panel_is_closed(): void
    {
        $channel = Broadcast::driver()->getChannels()->get(ChatUpdated::CHANNEL.'{key}');
        $me = $this->user();
        Filament::setCurrentPanel(null);

        $this->assertTrue(app(ChatManager::class)->closed());
        $this->assertFalse($channel($me, ChatUsers::broadcastKey($me)));

        $this->closed = false;
        $this->assertTrue($channel($me, ChatUsers::broadcastKey($me)));
    }
}
