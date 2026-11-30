<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\PanelScope;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * A single-panel 1.11 host that updated the package and ran none of the 1.12 migrations, with Eloquent in strict mode:
 * even with the panel scope asked for, the chat works as before.
 */
class WithoutPanelAndSubjectMigrationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Model::shouldBeStrict();
    }

    protected function tearDown(): void
    {
        Model::shouldBeStrict(false);

        parent::tearDown();
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../workbench/database/migrations');

        foreach (['create_filament_chat_tables', 'add_reply_to_filament_chat_messages', 'add_last_read_at_to_filament_chat_participants', 'create_filament_chat_presences_table', 'add_tenant_to_filament_chat_conversations', 'change_reference_id_to_string_on_filament_chat_messages', 'add_muted_at_to_filament_chat_participants'] as $name) {
            (include __DIR__.'/../../database/migrations/'.$name.'.php.stub')->up();
        }
    }

    public function test_a_single_panel_host_upgrades_without_running_migrations(): void
    {
        app(ChatManager::class)->scopeConversationsByPanel();
        [$a, $b] = [$this->user(), $this->user()];
        $c = $this->direct($a, $b);
        $this->send($c, $a, 'Hello');
        $this->assertSame(Keys::pair($a->getKey(), $b->getKey()), $c->direct_key, 'the key of 1.11');
        $this->assertSame($c->id, $this->direct($b, $a)->id);
        $this->assertFalse(ChatConfig::panelsAvailable());
        $this->assertFalse(PanelScope::active());
        $this->assertSame([$c->id], app(ConversationRepository::class)->listFor($b)->modelKeys());
        $this->assertSame(1, app(ConversationRepository::class)->unreadTotalFor($b));
        $this->assertStringStartsWith('http://localhost/admin/chat?c=', Chat::urlFor($c, $b));
        $this->assertTrue(Gate::forUser($b)->allows('send', $c));
    }

    public function test_record_conversations_are_refused_without_the_subject_columns(): void
    {
        $this->assertFalse(ChatConfig::subjectsAvailable());
        $this->expectException(InvalidArgumentException::class);
        app(ConversationRepository::class)->createForSubject($this->note(), $this->user());
    }
}
