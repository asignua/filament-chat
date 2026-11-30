<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Tests\Concerns\WithVolunteerPanel;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;

/**
 * Conversations scoped by panel (the seam Chat Pro's `panel` scope turns on): stamped with the panel they are started
 * in, listed and authorised only there; those without a panel stay visible in every panel.
 */
class PanelScopeTest extends TestCase
{
    use WithVolunteerPanel;

    protected function setUp(): void
    {
        parent::setUp();

        app(ChatManager::class)->scopeConversationsByPanel();
    }

    public function test_conversations_are_stamped_listed_and_authorised_per_panel(): void
    {
        [$a, $b] = [$this->user(['name' => 'Vol A']), $this->user(['name' => 'Vol B'])];
        $inAdmin = $this->direct($a, $b);
        Filament::setCurrentPanel('volunteer');
        $inVol = $this->direct($a, $b);
        $this->assertNotSame($inAdmin->id, $inVol->id);
        $this->assertSame('volunteer', $inVol->panel_id);
        $this->assertSame('volunteer/'.Keys::pair($a->getKey(), $b->getKey()), $inVol->direct_key);
        $this->assertSame([$inVol->id], app(ConversationRepository::class)->listFor($a)->modelKeys());
        $this->assertFalse(Gate::forUser($a)->allows('view', $inAdmin));
        $this->send($inVol, $a, 'hi');
        Filament::setCurrentPanel('admin');
        $this->assertSame(0, app(ConversationRepository::class)->unreadTotalFor($b));
        $this->assertStringStartsWith('http://localhost/volunteer/talk?c=', Chat::urlFor($inVol, $b));
    }

    public function test_conversations_without_a_panel_stay_visible_everywhere_and_are_reused(): void
    {
        [$a, $b] = [$this->user(['name' => 'Vol A']), $this->user(['name' => 'Vol B'])];
        app(ChatManager::class)->scopeConversationsByPanel(false);
        $old = $this->direct($a, $b);
        $this->assertNull($old->panel_id);
        $this->assertSame(Keys::pair($a->getKey(), $b->getKey()), $old->direct_key, 'the key of 1.11');
        app(ChatManager::class)->scopeConversationsByPanel();
        Filament::setCurrentPanel('volunteer');
        $this->assertSame($old->id, $this->direct($a, $b)->id);
        $this->assertSame([$old->id], app(ConversationRepository::class)->listFor($a)->modelKeys());
    }

    public function test_reading_and_editing_act_only_on_the_current_panels_conversations(): void
    {
        [$a, $b] = [$this->user(['name' => 'Vol A']), $this->user(['name' => 'Vol B'])];
        $inAdmin = $this->direct($a, $b);
        $message = $this->send($inAdmin, $a, 'hi');
        Filament::setCurrentPanel('volunteer');
        $this->assertFalse(app(ChatService::class)->markRead($inAdmin, $b, $message->id));
        $this->assertFalse(Gate::forUser($a)->allows('update', $message->fresh()));
        Filament::setCurrentPanel('admin');
        $this->assertTrue(app(ChatService::class)->markRead($inAdmin, $b, $message->id));
        $this->assertTrue(Gate::forUser($a)->allows('update', $message->fresh()));
    }
}
