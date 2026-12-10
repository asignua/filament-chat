<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Data\AgentAuthor;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Agent authors: a message from code under a name and an avatar, with no user account.
 */
class AgentAuthorTest extends TestCase
{
    public function test_a_valid_agent_author_is_built_and_trimmed(): void
    {
        $agent = new AgentAuthor('triage', '  Triage agent ', 'https://cdn.example/t.png');

        $this->assertSame('Triage agent', $agent->name);
        $this->assertSame(['key' => 'triage', 'name' => 'Triage agent', 'avatar' => 'https://cdn.example/t.png'], $agent->toArray());
        $this->assertSame('T', $agent->initial());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidIdentities(): array
    {
        return [
            'empty key' => ['', 'Name'],
            'upper case key' => ['Triage', 'Name'],
            'leading dash' => ['-x', 'Name'],
            'long key' => [str_repeat('a', 65), 'Name'],
            'key with space' => ['a b', 'Name'],
            'empty name' => ['triage', ''],
            'blank name' => ['triage', '   '],
            'long name' => ['triage', str_repeat('a', 256)],
        ];
    }

    #[DataProvider('invalidIdentities')]
    public function test_invalid_keys_and_names_are_rejected(string $key, string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AgentAuthor($key, $name);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeAvatars(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'protocol relative' => ['//evil.example/x.png'],
            'backslash' => ['/\\evil.example/x.png'],
            'data' => ['data:image/png;base64,AA'],
            'ftp' => ['ftp://x'],
            'relative' => ['relative.png'],
            'too long' => ['https://x.example/'.str_repeat('a', 2040)],
        ];
    }

    #[DataProvider('unsafeAvatars')]
    public function test_unsafe_avatars_are_rejected(string $avatar): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AgentAuthor('triage', 'Triage', $avatar);
    }

    public function test_safe_avatars_are_accepted(): void
    {
        $this->assertSame('/storage/bots/t.png', (new AgentAuthor('triage', 'Triage', '/storage/bots/t.png'))->avatar);
        $this->assertSame('HTTPS://cdn.example/t.png', (new AgentAuthor('triage', 'Triage', 'HTTPS://cdn.example/t.png'))->avatar);
        $this->assertNull((new AgentAuthor('triage', 'Triage'))->avatar);
    }

    public function test_an_empty_avatar_means_initials(): void
    {
        $this->assertNull((new AgentAuthor('triage', 'Triage', ''))->avatar);
        $this->assertNull((new AgentAuthor('triage', 'Triage', '  '))->avatar);
        $this->assertNull(AgentAuthor::fromArray(['key' => 'triage', 'name' => 'Triage', 'avatar' => ''])?->avatar);
    }

    public function test_from_array_ignores_garbage(): void
    {
        $this->assertNull(AgentAuthor::fromArray(null));
        $this->assertNull(AgentAuthor::fromArray([]));
        $this->assertNull(AgentAuthor::fromArray(['key' => 'X', 'name' => 'n']));
        $this->assertNull(AgentAuthor::fromArray('str'));
        $this->assertNull(AgentAuthor::fromArray(['key' => 'x', 'name' => 5]));
        $this->assertSame('x', AgentAuthor::fromArray(['key' => 'x', 'name' => 'n'])?->key);
    }

    public function test_a_message_row_with_agent_json_is_an_agent_message(): void
    {
        $person = $this->user();
        $conversation = $this->group($person, 'Team', $this->user());
        $message = $this->agentMessage($conversation->id, 'triage');
        $human = $this->send($conversation, $person, 'Hi');

        $this->assertTrue($message->isAgent());
        $this->assertFalse($message->isSystem());
        $this->assertSame('Triage agent', $message->authorName());
        $this->assertSame('a:triage', $message->authorKey());
        $this->assertFalse($human->isAgent());
        $this->assertNull($human->agent());
        $this->assertSame('u:'.$person->getKey(), $human->authorKey());
    }

    public function test_the_profile_seam_overrides_the_snapshot(): void
    {
        $conversation = $this->group($this->user(), 'Team', $this->user());
        $message = $this->agentMessage($conversation->id, 'triage');
        app(ChatManager::class)->agentProfileUsing(fn (string $key, AgentAuthor $snapshot): AgentAuthor => new AgentAuthor($key, 'Triage v2', null));

        $this->assertSame('Triage v2', $message->authorName());
        $this->assertNull($message->agent()?->avatar);

        app(ChatManager::class)->agentProfileUsing(fn (): ?AgentAuthor => null);

        $this->assertSame('Triage agent', $message->authorName());
        $this->assertSame('https://cdn.example/t.png', $message->agent()?->avatar);
    }

    public function test_the_profile_seam_is_asked_once_per_key(): void
    {
        $conversation = $this->group($this->user(), 'Team', $this->user());
        $calls = 0;
        app(ChatManager::class)->agentProfileUsing(function () use (&$calls): ?AgentAuthor {
            $calls++;

            return null;
        });

        foreach (['triage', 'triage', 'triage', 'claude'] as $key) {
            $this->agentMessage($conversation->id, $key)->authorName();
        }

        $this->assertSame(2, $calls);
    }

    public function test_the_profile_memo_lasts_one_request_not_the_process(): void
    {
        $conversation = $this->group($this->user(), 'Team', $this->user());
        $message = $this->agentMessage($conversation->id, 'triage');
        $name = 'Triage v2';
        app(ChatManager::class)->agentProfileUsing(function (string $key) use (&$name): AgentAuthor {
            return new AgentAuthor($key, $name);
        });

        $this->assertSame('Triage v2', $message->authorName());

        $name = 'Triage v3';
        $this->assertSame('Triage v2', $message->authorName());

        app()->forgetScopedInstances();

        $this->assertSame('Triage v3', $message->authorName());
    }

    public function test_a_renamed_agent_keeps_each_message_s_own_snapshot_without_a_resolver_answer(): void
    {
        $conversation = $this->group($this->user(), 'Team', $this->user());

        foreach ([false, true] as $withResolver) {
            app(ChatManager::class)->agentProfileUsing($withResolver ? fn (): ?AgentAuthor => null : null);
            $old = $this->agentMessage($conversation->id, 'triage', 'Old name');
            $new = $this->agentMessage($conversation->id, 'triage', 'New name');

            $this->assertSame('Old name', $old->authorName());
            $this->assertSame('New name', $new->authorName());
        }
    }

    public function test_the_resolver_cannot_change_the_key(): void
    {
        $conversation = $this->group($this->user(), 'Team', $this->user());
        $message = $this->agentMessage($conversation->id, 'triage');
        app(ChatManager::class)->agentProfileUsing(fn (): AgentAuthor => new AgentAuthor('other', 'Other'));

        $this->assertSame('triage', $message->agent()?->key);
        $this->assertSame('Other', $message->agent()->name);
        $this->assertSame('a:triage', $message->authorKey());
    }

    public function test_agent_messages_are_unavailable_without_the_column(): void
    {
        $conversation = $this->group($this->user(), 'Team', $this->user());
        $this->assertTrue(ChatConfig::agentMessagesAvailable());
        $message = $this->agentMessage($conversation->id, 'triage');

        Schema::table('chat_messages', fn ($table) => $table->dropColumn('agent'));
        app(ChatManager::class)->agentColumn = null;

        $this->assertFalse(ChatConfig::agentMessagesAvailable());
        $this->assertFalse(Message::query()->findOrFail($message->id)->isAgent());
    }

    private function agentMessage(int $conversationId, string $key, string $name = 'Triage agent'): Message
    {
        $message = new Message;
        $message->forceFill([
            'conversation_id' => $conversationId,
            'user_id' => null,
            'body' => 'Hello from '.$key,
            'agent' => ['key' => $key, 'name' => $name, 'avatar' => 'https://cdn.example/t.png'],
        ])->save();

        return $message;
    }
}
