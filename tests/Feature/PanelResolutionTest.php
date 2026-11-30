<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Notifications\MentionNotification;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Tests\Concerns\WithVolunteerPanel;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use RuntimeException;

class PanelResolutionTest extends TestCase
{
    use WithVolunteerPanel;

    public function test_links_go_to_the_first_home_panel_the_recipient_may_chat_in(): void
    {
        $staff = $this->user(['name' => 'Bob']);
        $vol = $this->user(['name' => 'Vol Ann']);
        $c = $this->direct($staff, $vol);
        $this->assertStringStartsWith('http://localhost/admin/chat?c='.$c->ulid, Chat::urlFor($c, $staff));
        $this->assertStringStartsWith('http://localhost/volunteer/talk?c='.$c->ulid, Chat::urlFor($c, $vol));
        $this->assertStringStartsWith('http://localhost/admin/chat?c=', Chat::urlFor($c));
        config(['filament-chat.panels.home' => ['volunteer', 'admin']]);
        $this->assertStringStartsWith('http://localhost/volunteer/talk?c=', Chat::urlFor($c));
        $this->assertStringStartsWith('http://localhost/admin/chat?c=', Chat::urlFor($c, $staff), 'Bob is not in the volunteer ->users()');
    }

    public function test_links_prefer_the_current_chat_panel_when_the_person_may_chat_there(): void
    {
        $both = $this->user(['name' => 'Bob']);
        $other = $this->user(['name' => 'Carol']);
        app(ChatManager::class)->for('volunteer')->modifyUsersQueryUsing = null;
        $c = $this->direct($both, $other);
        Filament::setCurrentPanel('volunteer');
        $this->assertStringStartsWith('http://localhost/volunteer/talk?c='.$c->ulid, Chat::urlFor($c, $both));
        $this->assertStringStartsWith('http://localhost/admin/chat?c=', Chat::urlFor($c), 'nobody signed in: the home order');
        $this->actingAs($both);
        $this->assertStringStartsWith('http://localhost/volunteer/talk?c=', Chat::urlFor($c), 'the signed-in person');
        Filament::setCurrentPanel('admin');
        $this->assertStringStartsWith('http://localhost/admin/chat?c=', Chat::urlFor($c, $both));
        Filament::setCurrentPanel(null);
        config(['filament-chat.panels.home' => ['volunteer']]);
        $this->assertStringStartsWith('http://localhost/volunteer/talk?c=', Chat::urlFor($c, $both), 'no current panel: the home order');
    }

    public function test_a_bell_built_without_a_current_panel_links_into_the_recipients_panel(): void
    {
        $staff = $this->user(['name' => 'Bob']);
        $vol = $this->user(['name' => 'Vol Ann']);
        $c = $this->direct($staff, $vol);
        $m = $this->send($c, $staff, 'Hi');
        Filament::setCurrentPanel(null);
        $this->assertStringStartsWith('http://localhost/volunteer/talk?c='.$c->ulid, (new NewMessageNotification($c, $m))->toDatabase($vol)['actions'][0]['url']);
        $this->assertStringStartsWith('http://localhost/volunteer/talk?c='.$c->ulid, (new MentionNotification($c, $m))->toDatabase($vol)['actions'][0]['url']);
    }

    public function test_with_panel_runs_as_that_panel_and_restores_it(): void
    {
        $this->assertSame('talk', app(ChatManager::class)->withPanel('volunteer', fn (): string => ChatConfig::slug()));
        $this->assertSame('admin', Filament::getCurrentPanel()?->getId());

        try {
            app(ChatManager::class)->withPanel('volunteer', fn () => throw new RuntimeException('x'));
        } catch (RuntimeException) {
        }
        $this->assertSame('admin', Filament::getCurrentPanel()?->getId());
    }

    public function test_may_chat_asks_the_users_query_of_the_panel(): void
    {
        $staff = $this->user(['name' => 'Bob']);
        $this->assertFalse(app(ChatManager::class)->mayChat($staff, 'volunteer'));
        $this->assertTrue(app(ChatManager::class)->mayChat($staff, 'admin'));
        $this->assertTrue(app(ChatManager::class)->mayChat($staff));
        $this->assertFalse(app(ChatManager::class)->mayChat($this->user(['name' => 'Zed', 'is_active' => false])));
    }
}
