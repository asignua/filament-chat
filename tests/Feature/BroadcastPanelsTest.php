<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Events\ChatUpdated;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Tests\Concerns\WithVolunteerPanel;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Broadcast;

class BroadcastPanelsTest extends TestCase
{
    use WithVolunteerPanel;

    public function test_guards_are_the_union_of_the_chat_panels(): void
    {
        $this->assertSame(['web'], app(ChatManager::class)->guards());
        Filament::getPanel('volunteer')->authGuard('volunteer');
        $this->assertSame(['web', 'volunteer'], app(ChatManager::class)->guards());
    }

    public function test_the_user_channel_accepts_someone_who_may_chat_in_any_panel(): void
    {
        $channel = Broadcast::driver()->getChannels()->get(ChatUpdated::CHANNEL.'{key}');
        $staff = $this->user(['name' => 'Bob']);
        $volunteerOnly = $this->user(['name' => 'Vol Zed', 'is_active' => false]);
        $nobody = $this->user(['name' => 'Zed', 'is_active' => false]);
        $this->assertTrue($channel($staff, ChatUsers::broadcastKey($staff)));
        $this->assertTrue($channel($volunteerOnly, ChatUsers::broadcastKey($volunteerOnly)));
        $this->assertFalse($channel($nobody, ChatUsers::broadcastKey($nobody)));
        $this->assertFalse($channel($staff, ChatUsers::broadcastKey($volunteerOnly)), 'only their own channel');
    }
}
