<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Enums\ChatHook;
use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Tests\Concerns\WithVolunteerPanel;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use Filament\Http\Middleware\SetUpPanel;
use Filament\Panel;
use Livewire\Livewire;
use ReflectionProperty;

class PanelSettingsTest extends TestCase
{
    use WithVolunteerPanel;

    public function test_each_panel_keeps_its_own_settings_people_and_references(): void
    {
        $vol = $this->user(['name' => 'Vol Ann', 'is_active' => false]);
        $staff = $this->user(['name' => 'Bob']);
        Filament::setCurrentPanel('volunteer');
        $this->assertSame('fuchsia', ChatConfig::color());
        $this->assertSame('talk', ChatConfig::slug());
        $this->assertSame([$vol->getKey()], ChatUsers::query()->pluck('id')->all());
        Filament::setCurrentPanel('admin');
        $this->assertSame('primary', ChatConfig::color());
        $this->assertSame('chat', ChatConfig::slug());
        $this->assertSame([$staff->getKey()], ChatUsers::query()->pluck('id')->all());
        $this->assertNotNull(app(ChatManager::class)->for('admin')?->references->get('note'));
        $this->assertNull(app(ChatManager::class)->for('volunteer')?->references->get('note'));
        $this->assertNotSame('fuchsia', config('filament-chat.ui.color'));
    }

    public function test_each_panel_has_its_own_chat_route(): void
    {
        $this->assertSame('/volunteer/talk', parse_url(Chat::getUrl(panel: 'volunteer'), PHP_URL_PATH));
        $this->assertSame('/admin/chat', parse_url(Chat::getUrl(panel: 'admin'), PHP_URL_PATH));
    }

    public function test_deprecated_manager_properties_proxy_the_current_panel(): void
    {
        Filament::setCurrentPanel('volunteer');
        app(ChatManager::class)->avatarUsing = fn (): string => 'x';
        $this->assertNotNull(app(ChatManager::class)->for('volunteer')?->avatarUsing);
        $this->assertNull(app(ChatManager::class)->for('admin')?->avatarUsing);
        $this->assertSame('volunteer', app(ChatManager::class)->panelId);
    }

    public function test_settings_follow_the_panel_of_each_request_and_livewire_updates_keep_the_panel(): void
    {
        $this->assertContains(SetUpPanel::class, Livewire::getPersistentMiddleware());
        $vol = $this->user(['name' => 'Vol Ann']);
        $this->actingAs($vol)->get('/volunteer/talk')->assertOk();
        $this->assertSame('fuchsia', ChatConfig::color());
        Filament::setCurrentPanel('admin');
        $this->assertSame('primary', ChatConfig::color(), 'nothing is memoised across a panel switch');
    }

    public function test_registering_the_same_panel_again_replaces_its_settings_without_adding_the_page_or_hooks_twice(): void
    {
        $panel = Filament::getPanel('volunteer');
        $hooks = $this->renderHookCount($panel);
        $pages = $panel->getPages();

        FilamentChatPlugin::make()->color('danger')->register($panel);

        $this->assertSame(['admin', 'volunteer'], array_keys(app(ChatManager::class)->panels()));
        $this->assertSame('danger', app(ChatManager::class)->for('volunteer')?->setting('ui.color'));
        $this->assertSame('chat', ChatConfig::slug('volunteer'), 'replaced, not merged');
        $this->assertSame($hooks, $this->renderHookCount($panel));
        $this->assertSame($pages, $panel->getPages());
    }

    public function test_hooks_registered_before_any_panel_reach_every_chat_panel_once(): void
    {
        $manager = new ChatManager;
        $manager->allowMultiplePanels();
        $this->app->instance(ChatManager::class, $manager);
        // An extension's service provider (or Chat Pro listed before the chat plugin): no chat panel yet.
        $manager->hooks->register(ChatHook::COMPOSER_TOOLS, fn (): string => '<b data-early></b>');

        $shared = FilamentChatPlugin::make()->renderHook(ChatHook::COMPOSER_TOOLS, fn (): string => '<b data-own></b>');
        $shared->register(Panel::make()->id('first')->path('first'));
        $shared->register(Panel::make()->id('second')->path('second'));
        FilamentChatPlugin::make()->register(Panel::make()->id('third')->path('third'));

        foreach (['first', 'second', 'third'] as $id) {
            $html = $manager->for($id)?->hooks->render(ChatHook::COMPOSER_TOOLS, new ChatWindow)->toHtml() ?? '';
            $this->assertSame(1, substr_count($html, 'data-early'), $id);
        }

        $first = $manager->for('first')?->hooks->render(ChatHook::COMPOSER_TOOLS, new ChatWindow)->toHtml() ?? '';
        $this->assertSame(1, substr_count($first, 'data-own'));
        $this->assertLessThan(strpos($first, 'data-early'), strpos($first, 'data-own'), 'the plugin\'s own first, as registered');
    }

    private function renderHookCount(Panel $panel): int
    {
        /** @var array<string, list<mixed>> $hooks */
        $hooks = (new ReflectionProperty(Panel::class, 'renderHooks'))->getValue($panel);

        return array_sum(array_map(count(...), $hooks));
    }
}
