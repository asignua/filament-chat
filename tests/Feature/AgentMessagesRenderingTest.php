<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Data\AgentAuthor;
use Asignua\FilamentChat\Data\MessageData;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Tests\TestCase;
use Livewire\Livewire;

/**
 * Agent messages in the chat window: they look like a person's — name, avatar, series, quote — also in a direct conversation.
 */
class AgentMessagesRenderingTest extends TestCase
{
    private function agentSend(Conversation $conversation, AgentAuthor $agent, string $body = 'On it', ?string $replyTo = null): Message
    {
        return app(ChatService::class)->sendAsAgent($conversation, $agent, new MessageData($body, replyTo: $replyTo));
    }

    private function triage(?string $avatar = 'https://cdn.example/t.png'): AgentAuthor
    {
        return new AgentAuthor('triage', 'Triage agent', $avatar);
    }

    /**
     * The markup without Livewire's block comments, so a text search is not split by them.
     */
    private function plain(string $html): string
    {
        return (string) preg_replace('/<!--.*?-->/s', '', $html);
    }

    public function test_an_agent_message_shows_name_and_avatar_in_a_group(): void
    {
        $ann = $this->user(['name' => 'Ann']);
        $group = $this->group($ann, 'Team', $this->user());
        $this->agentSend($group, $this->triage());
        $this->actingAs($ann);

        Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)
            ->assertSee('Triage agent')
            ->assertSeeHtml('src="https://cdn.example/t.png"')
            ->assertSeeHtml('data-fchat-agent="triage"');
    }

    public function test_initials_are_shown_without_an_avatar_url(): void
    {
        $ann = $this->user(['name' => 'Ann']);
        $group = $this->group($ann, 'Team', $this->user());
        $this->agentSend($group, $this->triage(null));
        $this->actingAs($ann);

        $html = Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)
            ->assertSee('Triage agent')
            ->assertDontSeeHtml('<img data-fchat-avatar')
            ->assertSeeHtml('fchat-group-avatar')
            ->html();

        $this->assertMatchesRegularExpression('/fchat-group-avatar[^>]*>\s*T\s*<\/span>/', $this->plain($html));
    }

    public function test_in_a_direct_conversation_the_agent_is_named_but_the_person_is_not(): void
    {
        [$ann, $bob] = [$this->user(['name' => 'Ann']), $this->user(['name' => 'Bob'])];
        $direct = $this->direct($ann, $bob);
        $this->send($direct, $bob, 'Hi Ann');
        $this->agentSend($direct, $this->triage());
        $this->actingAs($ann);

        $html = Livewire::test(ChatWindow::class)
            ->call('open', $direct->ulid)
            ->assertSee('Hi Ann')
            ->assertSee('On it')
            ->html();

        // One author line in the feed (the agent's); the list's preview names it too.
        $this->assertSame(1, substr_count($html, 'fchat-author fi-color'));
        $this->assertStringContainsString('Triage agent', $html);
        $this->assertStringNotContainsString('Bob:', $html);
    }

    public function test_the_avatars_toggle_hides_the_agent_avatar_but_not_its_name(): void
    {
        config(['filament-chat.features.avatars' => false]);
        $ann = $this->user(['name' => 'Ann']);
        $group = $this->group($ann, 'Team', $this->user());
        $this->agentSend($group, $this->triage());
        $this->actingAs($ann);

        Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)
            ->assertSee('Triage agent')
            ->assertDontSeeHtml('data-fchat-avatar')
            ->assertDontSeeHtml('src="https://cdn.example/t.png"');
    }

    public function test_an_agent_and_a_user_with_the_same_key_are_separate_series(): void
    {
        $ann = $this->user(['name' => 'Ann']);
        $bob = $this->user(['name' => 'Bob']);
        $group = $this->group($ann, 'Team', $bob);
        // The agent key equals the user's key: a UUID in UUID mode (it matches the key pattern), 1 in int mode.
        $this->send($group, $bob, 'From the person');
        $this->agentSend($group, new AgentAuthor((string) $bob->getKey(), 'Same key agent'), 'From the agent');
        $this->actingAs($ann);

        $html = Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)
            ->assertSee('Same key agent')
            ->html();

        $this->assertSame(2, substr_count($html, 'fchat-author fi-color'));
    }

    public function test_two_deleted_account_messages_in_a_row_each_get_an_unknown_user_line(): void
    {
        $ann = $this->user(['name' => 'Ann']);
        $bob = $this->user(['name' => 'Bob']);
        $group = $this->group($ann, 'Team', $bob);
        $this->send($group, $bob, 'One');
        $this->send($group, $bob, 'Two');
        Message::query()->update(['user_id' => null]);
        $this->actingAs($ann);

        $html = Livewire::test(ChatWindow::class)->call('open', $group->ulid)->html();

        $this->assertSame(2, substr_count($this->plain($html), __('filament-chat::chat.unknown_user')));
        $this->assertSame(2, substr_count($html, 'fchat-author fi-color'));
    }

    public function test_two_agents_in_a_row_are_two_series(): void
    {
        $ann = $this->user(['name' => 'Ann']);
        $group = $this->group($ann, 'Team', $this->user());
        $this->agentSend($group, $this->triage());
        $this->agentSend($group, new AgentAuthor('claude', 'Claude'));
        $this->actingAs($ann);

        $html = Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)
            ->assertSee('Triage agent')
            ->assertSee('Claude')
            ->html();

        $this->assertSame(2, substr_count($html, 'fchat-author fi-color'));
    }

    public function test_replying_to_an_agent_message_names_the_agent(): void
    {
        $ann = $this->user(['name' => 'Ann']);
        $direct = $this->direct($ann, $this->user(['name' => 'Bob']));
        $agentMessage = $this->agentSend($direct, $this->triage(), 'Please confirm');
        $this->actingAs($ann);

        $window = Livewire::test(ChatWindow::class)
            ->call('open', $direct->ulid)
            ->call('startReply', $agentMessage->ulid)
            ->assertSeeHtml('fchat-replying');

        $this->assertMatchesRegularExpression('/'.preg_quote(__('filament-chat::chat.replying_to'), '/').'\s*<span class="font-semibold">Triage agent</', $this->plain($window->html()));

        $window->set('body', 'Confirmed')
            ->call('send')
            ->assertSeeHtml('data-fchat-quote="'.$agentMessage->ulid.'"');

        $this->assertMatchesRegularExpression('/data-fchat-quote="'.$agentMessage->ulid.'".*?<span[^>]*>\s*Triage agent\s*<\/span>/s', $this->plain($window->html()));
    }

    public function test_the_list_preview_names_the_agent(): void
    {
        $ann = $this->user(['name' => 'Ann']);
        $group = $this->group($ann, 'Team', $this->user());
        $direct = $this->direct($ann, $this->user(['name' => 'Bob']));
        $this->agentSend($group, $this->triage(), 'Group news');
        $this->agentSend($direct, $this->triage(), 'Direct news');
        $this->actingAs($ann);

        $html = $this->plain(Livewire::test(ChatWindow::class)->html());

        $this->assertMatchesRegularExpression('/Triage agent:\s*Group news/', $html);
        $this->assertMatchesRegularExpression('/Triage agent:\s*Direct news/', $html);
    }

    public function test_an_agent_name_is_escaped_everywhere(): void
    {
        $ann = $this->user(['name' => 'Ann']);
        $group = $this->group($ann, 'Team', $this->user());
        $message = $this->agentSend($group, new AgentAuthor('evil', '<b>Bot</b>'));
        $this->actingAs($ann);

        Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)
            ->assertSeeHtml('&lt;b&gt;Bot&lt;/b&gt;')
            ->assertDontSeeHtml('<b>Bot</b>');

        $data = (new NewMessageNotification($group, $message))->toDatabase($ann);

        $this->assertStringContainsString('&lt;b&gt;Bot&lt;/b&gt;', $data['title']);
        $this->assertStringNotContainsString('<b>Bot</b>', $data['title']);
    }
}
