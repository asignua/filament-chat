<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Data\GroupData;
use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Notifications\MentionNotification;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Policies\MessagePolicy;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Tests\Concerns\WithVolunteerPanel;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Livewire;
use Workbench\App\Models\User;

/**
 * Bells built as their recipient sees the conversation, a host's Gate over direct conversations, translated group
 * titles, and the navigation item's icon and badge colour.
 */
class RecipientContextTest extends TestCase
{
    use WithVolunteerPanel;

    public function test_a_bell_names_the_author_as_the_recipient_s_panel_does(): void
    {
        $staff = $this->user(['name' => 'Bob']);
        $vol = $this->user(['name' => 'Vol Ann']);
        $other = $this->user(['name' => 'Vol Cid']);
        app(ChatManager::class)->for('volunteer')->userNameUsing = fn (Model $u): string => $u->getAttribute('name').' (team)';
        $c = $this->group($staff, 'Shifts', $vol, $other);
        $m = $this->send($c, $staff, 'hello');
        Filament::setCurrentPanel('admin');   // the sender's request

        $bell = (new NewMessageNotification($c, $m))->toDatabase($vol);
        $mention = (new MentionNotification($c, $m))->toDatabase($vol);

        $this->assertStringContainsString('Bob (team)', $bell['title']);
        $this->assertStringContainsString('Bob (team)', $mention['title']);
        $this->assertSame('admin', Filament::getCurrentPanel()?->getId(), 'the sender\'s panel comes back');
        $this->assertStringNotContainsString('(team)', (new NewMessageNotification($c, $m))->toDatabase($staff)['title']);
    }

    public function test_the_host_s_gate_decides_who_may_start_a_direct_conversation(): void
    {
        $me = $this->user(['name' => 'Org']);
        $friend = $this->user(['name' => 'Friend']);
        $stranger = $this->user(['name' => 'Stranger']);
        Gate::before(fn (User $user, string $ability, array $args): ?bool => $ability === 'startDirect' && $user->is($me)
            && (($args[1] ?? null) === null || ($args[1] instanceof Model && $args[1]->is($stranger))) ? false : null);

        $this->assertNotNull(app(ChatService::class)->startDirect($me, $friend), 'only the Gate\'s no counts');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(__('filament-chat::chat.error_cannot_start'));
        app(ChatService::class)->startDirect($me, $stranger);
    }

    public function test_the_window_hides_new_conversation_when_the_gate_says_no(): void
    {
        $me = $this->user(['name' => 'Org']);
        Gate::before(fn (User $user, string $ability): ?bool => $ability === 'startDirect' && $user->is($me) ? false : null);

        Livewire::actingAs($me)->test(ChatWindow::class)->assertActionHidden('newDirect');
        Livewire::actingAs($this->user())->test(ChatWindow::class)->assertActionVisible('newDirect');
    }

    public function test_a_model_that_translates_titles_is_followed_by_the_bell_and_the_search(): void
    {
        config(['filament-chat.models.conversation' => TranslatedConversation::class]);
        $me = $this->user(['name' => 'Reader']);
        $other = $this->user(['name' => 'Writer']);
        $c = app(ChatService::class)->createGroup(new GroupData('Modération', [$other->getKey()]), $me);
        $c = TranslatedConversation::query()->findOrFail($c->getKey());
        $m = $this->send($c, $other, 'hi');

        $this->assertStringContainsString('Moderation', (new NewMessageNotification($c, $m))->toDatabase($me)['title']);
        $this->assertSame([$c->getKey()], app(ConversationRepository::class)->listFor($me, 'moderation')->modelKeys());
        $this->assertSame([$c->getKey()], app(ConversationRepository::class)->listFor($me, 'Modération')->modelKeys());
        $this->assertSame([], app(ConversationRepository::class)->listFor($me, 'support')->modelKeys());
    }

    public function test_editing_is_a_setting_of_each_panel(): void
    {
        FilamentChatPlugin::make()->users(fn ($query) => $query->where('name', 'like', 'Vol%'))->slug('talk')->editing(false)->register(Filament::getPanel('volunteer'));
        FilamentChatPlugin::make()->editing(window: 15)->register(Filament::getPanel('admin'));
        $me = $this->user(['name' => 'Vol Ann']);
        $m = $this->send($this->group($me, 'Team', $this->user(['name' => 'Vol Bo'])), $me, 'typo');

        Filament::setCurrentPanel('volunteer');
        $this->assertFalse(MessagePolicy::editableBy($m, $me));
        Filament::setCurrentPanel('admin');
        $this->assertTrue(MessagePolicy::editableBy($m, $me));
    }

    public function test_the_navigation_icon_can_be_removed_and_the_badge_colour_set(): void
    {
        Filament::setCurrentPanel('admin');
        $this->assertNotNull(Chat::getNavigationIcon());
        $this->assertSame('danger', Chat::getNavigationBadgeColor());

        FilamentChatPlugin::make()->navigationIcon(null)->navigationBadgeColor('primary')->register(Filament::getPanel('admin'));

        $this->assertNull(Chat::getNavigationIcon());
        $this->assertSame('primary', Chat::getNavigationBadgeColor());

        FilamentChatPlugin::make()->navigationIcon('heroicon-o-inbox')->register(Filament::getPanel('admin'));
        $this->assertSame('heroicon-o-inbox', Chat::getNavigationIcon());
        $this->assertSame('danger', Chat::getNavigationBadgeColor());
    }
}

/**
 * A host's conversation model that shows its stored French group titles in English.
 */
class TranslatedConversation extends Conversation
{
    private const array ENGLISH = ['Modération' => 'Moderation'];

    public function titleFor(Model $viewer): string
    {
        return $this->isGroup() ? (self::ENGLISH[(string) $this->title] ?? (string) $this->title) : parent::titleFor($viewer);
    }

    public static function titlesMatching(string $word, Model $viewer): array
    {
        return array_keys(array_filter(self::ENGLISH, fn (string $english): bool => mb_stripos($english, $word) !== false));
    }
}
