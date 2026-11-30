<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Livewire\ChatDock;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Livewire\Livewire;

/**
 * A 1.10 host that updated the package but has not run the mute migration: everything works as before,
 * nobody can mute.
 */
class WithoutMuteMigrationTest extends TestCase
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

        foreach (['create_filament_chat_tables', 'add_reply_to_filament_chat_messages', 'add_last_read_at_to_filament_chat_participants', 'create_filament_chat_presences_table', 'add_tenant_to_filament_chat_conversations'] as $name) {
            $migration = include __DIR__.'/../../database/migrations/'.$name.'.php.stub';
            $migration->up();
        }
    }

    public function test_mute_is_unavailable_and_the_chat_works(): void
    {
        [$me, $olga] = [$this->user(), $this->user()];
        $conversation = $this->direct($me, $olga);
        $message = $this->send($conversation, $olga, 'Hi');
        $this->actingAs($me);

        $this->assertFalse(ChatConfig::muteAvailable());
        $this->assertFalse(ChatConfig::mute());
        $this->assertSame(1, app(ConversationRepository::class)->unreadTotalFor($me));
        $this->assertSame([], app(ConversationRepository::class)->mutedConversationIds($me));
        $this->assertFalse(app(ConversationRepository::class)->isMuted($conversation, $me));

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertDontSeeHtml('data-fchat-muted');

        Livewire::test(ChatDock::class)
            ->call('onChatUpdated', ['conversation' => $conversation->ulid, 'message' => $message->ulid, 'author' => (string) $olga->getKey()])
            ->assertDispatched(ChatDock::EVENT_INCOMING, muted: false);
    }

    public function test_muting_is_refused(): void
    {
        [$me, $olga] = [$this->user(), $this->user()];
        $conversation = $this->direct($me, $olga);

        $this->expectException(InvalidArgumentException::class);
        app(ChatService::class)->setMuted($conversation, $me, true);
    }
}
