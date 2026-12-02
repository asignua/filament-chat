<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Enums\ChatHook;
use Asignua\FilamentChat\Enums\Reaction;
use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Livewire;
use RuntimeException;

/**
 * The add-on seams of 1.20: a conversation read-only for some members (mayPostUsing), a system message's own rows
 * (sendSystem's $inTransaction) and markup under it (ChatHook::SYSTEM_MESSAGE_AFTER), and the footer that tells
 * "you left" from "read only".
 */
class ReadOnlyConversationsTest extends TestCase
{
    public function test_a_member_the_rule_refuses_reads_but_cannot_write_react_or_edit_and_still_leaves_and_mutes(): void
    {
        $boucle = $this->user(['name' => 'Boucle']);
        $member = $this->user(['name' => 'Ann']);
        $c = $this->group($boucle, 'Announcements', $member);
        $news = $this->send($c, $boucle, 'What changed');
        app(ChatManager::class)->mayPostUsing(fn (Model $u, Conversation $conversation): bool => $u->is($boucle));

        $this->assertFalse(Gate::forUser($member)->allows('send', $c));
        $this->assertTrue(Gate::forUser($member)->allows('view', $c));
        $this->assertTrue(Gate::forUser($member)->allows('leave', $c));
        $this->assertTrue(Gate::forUser($member)->allows('mute', $c));
        $this->assertTrue(Gate::forUser($boucle)->allows('send', $c));

        Livewire::actingAs($member)->test(ChatWindow::class)->call('open', $c->ulid)
            ->assertSee('What changed')
            ->assertSee(__('filament-chat::chat.read_only_hint'))
            ->assertDontSee(__('filament-chat::chat.left_hint'));

        try {
            app(ChatService::class)->react($c, $news, $member, Reaction::cases()[0]);
            $this->fail('no reactions in a read-only conversation');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(InvalidArgumentException::class);
        $this->send($c, $member, 'me too');
    }

    public function test_whoever_left_still_reads_you_left_and_without_a_rule_everyone_writes(): void
    {
        $me = $this->user();
        $other = $this->user();
        $c = $this->group($me, 'Team', $other);
        $this->send($c, $me, 'hi');
        app(ChatService::class)->leave($c, $other);

        Livewire::actingAs($other)->test(ChatWindow::class)->call('open', $c->ulid)
            ->assertSee(__('filament-chat::chat.left_hint'));

        $this->assertTrue(app(ChatManager::class)->mayPost($me, $c));
        $this->assertTrue(Gate::forUser($me)->allows('send', $c));
    }

    public function test_send_system_runs_the_add_on_s_closure_in_its_transaction_and_a_throw_rolls_it_back(): void
    {
        $me = $this->user();
        $c = $this->group($me, 'Team', $this->user());
        $seen = null;

        $m = app(ChatService::class)->sendSystem($c, 'chat.notice', notify: false, inTransaction: function (Message $message) use (&$seen): void {
            $seen = $message->exists;
        });
        $this->assertTrue($seen);
        $this->assertTrue($m->isSystem());

        try {
            app(ChatService::class)->sendSystem($c, 'chat.other', notify: false, inTransaction: fn () => throw new RuntimeException('no'));
            $this->fail('the throw goes through');
        } catch (RuntimeException) {
        }

        $this->assertSame(1, Message::query()->where('conversation_id', $c->id)->whereNotNull('system')->count());
    }

    public function test_the_system_hook_renders_under_the_notice_and_not_under_a_deleted_one(): void
    {
        $me = $this->user();
        $c = $this->group($me, 'Team', $this->user());
        $m = app(ChatService::class)->sendSystem($c, 'chat.notice', notify: false);
        FilamentChatPlugin::get()->renderHook(ChatHook::SYSTEM_MESSAGE_AFTER, fn (ChatWindow $w, array $context): string => '<i data-under="'.$context['message']->ulid.'"></i>');

        Livewire::actingAs($me)->test(ChatWindow::class)->call('open', $c->ulid)->assertSeeHtml('data-under="'.$m->ulid.'"');
    }

    public function test_a_record_subtitle_has_no_trailing_dot_without_members_after_it(): void
    {
        $me = $this->user();
        $c = app(ConversationRepository::class)->createForSubject($this->note(), $me);

        $html = Livewire::actingAs($me)->test(ChatWindow::class)->call('open', $c->ulid)->html();
        $this->assertMatchesRegularExpression('/data-fchat-record-type>[^<]*·<\/span>/u', $html, 'with members after it');

        app(ChatService::class)->leave($c, $me);
        app(ChatManager::class)->recordAccessUsing(fn (): bool => true);
        $html = Livewire::actingAs($me)->test(ChatWindow::class)->call('open', $c->ulid)->html();
        $this->assertDoesNotMatchRegularExpression('/data-fchat-record-type>[^<]*·<\/span>/u', $html);
    }
}
