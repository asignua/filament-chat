<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\Log;

class OnePanelRuleTest extends TestCase
{
    public function test_a_second_panel_is_ignored_with_one_warning_without_an_add_on(): void
    {
        Log::spy();
        $panel = Panel::make()->id('second')->path('second')->plugin(FilamentChatPlugin::make()->color('fuchsia'));

        $this->assertSame(['admin'], array_keys(app(ChatManager::class)->panels()));
        $this->assertNotContains(Chat::class, $panel->getPages());
        $this->assertSame('primary', ChatConfig::color());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $m): bool => str_contains($m, '"second"') && str_contains($m, 'Chat Pro'));
    }

    public function test_registering_the_same_panel_again_replaces_its_settings(): void
    {
        FilamentChatPlugin::make()->color('fuchsia')->register(Filament::getPanel('admin'));

        $this->assertSame(['admin'], array_keys(app(ChatManager::class)->panels()));
        $this->assertSame('fuchsia', ChatConfig::color());
    }

    public function test_an_add_on_can_allow_more_panels(): void
    {
        app(ChatManager::class)->allowMultiplePanels();
        Panel::make()->id('second')->path('second')->plugin(FilamentChatPlugin::make()->color('fuchsia'));

        $this->assertSame(['admin', 'second'], array_keys(app(ChatManager::class)->panels()));
        $this->assertSame('fuchsia', app(ChatManager::class)->for('second')?->setting('ui.color'));
    }
}
