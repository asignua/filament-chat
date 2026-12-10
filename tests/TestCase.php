<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests;

use Asignua\FilamentChat\Data\GroupData;
use Asignua\FilamentChat\Data\MessageData;
use Asignua\FilamentChat\FilamentChatServiceProvider;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Services\ChatService;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Carbon\CarbonImmutable;
use Filament\Actions\ActionsServiceProvider;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;
use Workbench\App\Models\Note;
use Workbench\App\Models\User;
use Workbench\App\Policies\NotePolicy;
use Workbench\App\Providers\AdminPanelProvider;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        parent::tearDown();

        Date::useDefault();
    }

    protected function setUp(): void
    {
        // Apps may opt into immutable dates; CI runs the suite that way too.
        if (getenv('FILAMENT_TEST_IMMUTABLE_DATES') === '1') {
            Date::use(CarbonImmutable::class);
        }

        parent::setUp();

        Gate::policy(Note::class, NotePolicy::class);
        Filament::setCurrentPanel('admin');
    }

    protected function getPackageProviders($app): array
    {
        return [
            ActionsServiceProvider::class,
            BladeCaptureDirectiveServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeIconsServiceProvider::class,
            FilamentServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            LivewireServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            SupportServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentChatServiceProvider::class,
            AdminPanelProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('filament-chat.realtime.enabled', true);
        $app['config']->set('broadcasting.default', 'null');
        // Testbench's .env says CACHE_STORE=database, whose table the suite does not create.
        $app['config']->set('cache.default', 'array');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../workbench/database/migrations');

        $migration = include __DIR__.'/../database/migrations/create_filament_chat_tables.php.stub';
        $migration->up();

        $reply = include __DIR__.'/../database/migrations/add_reply_to_filament_chat_messages.php.stub';
        $reply->up();

        $readTime = include __DIR__.'/../database/migrations/add_last_read_at_to_filament_chat_participants.php.stub';
        $readTime->up();

        $presence = include __DIR__.'/../database/migrations/create_filament_chat_presences_table.php.stub';
        $presence->up();

        $tenant = include __DIR__.'/../database/migrations/add_tenant_to_filament_chat_conversations.php.stub';
        $tenant->up();

        $references = include __DIR__.'/../database/migrations/change_reference_id_to_string_on_filament_chat_messages.php.stub';
        $references->up();

        $mute = include __DIR__.'/../database/migrations/add_muted_at_to_filament_chat_participants.php.stub';
        $mute->up();

        $panel = include __DIR__.'/../database/migrations/add_panel_to_filament_chat_conversations.php.stub';
        $panel->up();

        $subject = include __DIR__.'/../database/migrations/add_subject_to_filament_chat_conversations.php.stub';
        $subject->up();

        $system = include __DIR__.'/../database/migrations/add_system_to_filament_chat_messages.php.stub';
        $system->up();

        $agent = include __DIR__.'/../database/migrations/add_agent_to_filament_chat_messages.php.stub';
        $agent->up();
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function user(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    protected function direct(User $a, User $b): Conversation
    {
        return app(ChatService::class)->startDirect($a, $b);
    }

    protected function group(User $creator, string $title, User ...$members): Conversation
    {
        return app(ChatService::class)->createGroup(
            new GroupData($title, array_map(fn (User $user): int|string => $user->getKey(), $members)),
            $creator,
        );
    }

    protected function note(string $title = 'Quarterly report', ?User $owner = null): Note
    {
        return Note::query()->create(['title' => $title, 'owner_id' => $owner?->getKey()]);
    }

    protected function send(Conversation $conversation, User $author, string $body, ?Note $note = null): Message
    {
        return app(ChatService::class)->send($conversation, $author, new MessageData(
            $body,
            $note !== null ? 'note' : null,
            $note?->id,
        ));
    }
}
