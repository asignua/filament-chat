<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Livewire\ChatDock;
use Asignua\FilamentChat\Livewire\ChatWindow;
use Asignua\FilamentChat\Models\Conversation;
use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Pages\Chat;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Tests\TestCase;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Filament\Forms\Components\Select;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

class ChatWindowTest extends TestCase
{
    public function test_page_opens_the_conversation_from_the_address(): void
    {
        $me = $this->user();
        $colleague = $this->user(['name' => 'Olga']);
        $conversation = $this->direct($me, $colleague);
        $this->send($conversation, $colleague, 'Hello from the test');

        $this->actingAs($me)
            ->get(Chat::urlFor($conversation))
            ->assertOk()
            ->assertSee('Hello from the test')
            ->assertSee('Olga');
    }

    public function test_back_and_forward_in_the_browser_follow_the_address(): void
    {
        $me = $this->user();
        $first = $this->direct($me, $this->user());
        $second = $this->direct($me, $this->user());
        $hidden = $this->direct($this->user(), $this->user());
        $this->actingAs($me);

        Livewire::test(ChatWindow::class, ['conversation' => $first->ulid])
            ->assertSet('address', $first->ulid)
            ->set('address', $second->ulid)
            ->assertSet('conversation', $second->ulid)
            ->assertDispatched(ChatWindow::EVENT_OPENED, conversation: $second->ulid)
            ->set('address', $hidden->ulid)          // not theirs: nothing changes, the address is put back
            ->assertSet('conversation', $second->ulid)
            ->assertSet('address', $second->ulid)
            ->set('address', 'no-such-conversation')
            ->assertSet('conversation', $second->ulid)
            ->set('address', null)
            ->assertSet('conversation', null)
            ->assertSet('address', null);
    }

    public function test_the_open_conversation_cannot_be_set_from_the_browser(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(ChatWindow::class)->set('conversation', $conversation->ulid);
    }

    public function test_the_slide_over_keeps_nothing_in_the_address(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        Livewire::test(ChatWindow::class, ['conversation' => $conversation->ulid, 'compact' => true])
            ->assertSet('conversation', $conversation->ulid)
            ->assertSet('address', null);
    }

    public function test_reconnect_script_is_rendered_with_realtime(): void
    {
        $me = $this->user();

        Livewire::actingAs($me)->test(ChatWindow::class)->assertSee('filamentChatReconnect')->assertSee('state_change');
    }

    public function test_poll_is_the_refresh_and_does_not_mark_read_while_hidden(): void
    {
        $me = $this->user();
        $other = $this->user(['name' => 'Olga']);
        $conversation = $this->direct($me, $other);

        $window = Livewire::actingAs($me)->test(ChatWindow::class, ['conversation' => $conversation->ulid])
            ->call('setDocumentHidden', true);
        $this->send($conversation, $other, 'Missed while offline');
        $window->call('poll');

        $this->assertSame(1, app(ConversationRepository::class)->unreadTotalFor($me));

        $window->call('setDocumentHidden', false)->call('poll');
        $this->assertSame(0, app(ConversationRepository::class)->unreadTotalFor($me));
    }

    public function test_no_reconnect_script_without_realtime(): void
    {
        config()->set('filament-chat.realtime.enabled', false);
        $me = $this->user();

        Livewire::actingAs($me)->test(ChatWindow::class)->assertDontSee('filamentChatReconnect');
        Livewire::actingAs($me)->test(ChatDock::class)->assertDontSee('filamentChatReconnect');
    }

    public function test_page_size_cannot_be_set_from_the_browser(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->set('limit', 10_000_000);
    }

    public function test_opening_marks_read_and_sending_appends(): void
    {
        $me = $this->user();
        $colleague = $this->user();
        $conversation = $this->direct($me, $colleague);
        $this->send($conversation, $colleague, 'Question');
        $this->actingAs($me);

        $this->assertSame(1, app(ConversationRepository::class)->unreadTotalFor($me));

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertSee('Question')
            ->set('body', 'Answer')
            ->call('send')
            ->assertSet('body', '')
            ->assertSee('Answer')
            ->assertDispatched(ChatWindow::EVENT_SENT);

        $this->assertSame(0, app(ConversationRepository::class)->unreadTotalFor($me));
        $this->assertSame(2, Message::query()->count());
    }

    public function test_own_message_shows_sent_then_read(): void
    {
        $me = $this->user();
        $colleague = $this->user();
        $conversation = $this->direct($me, $colleague);
        $message = $this->send($conversation, $me, 'Look');
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertSeeHtml('title="'.__('filament-chat::chat.status_sent').'"');

        app(ConversationRepository::class)->markRead($conversation, $colleague, $message->id);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertSeeHtml('title="'.__('filament-chat::chat.status_read').'"');
    }

    public function test_refused_message_does_not_report_sent(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->set('body', '   ')
            ->call('send')
            ->assertNotDispatched(ChatWindow::EVENT_SENT)
            ->assertNotified(__('filament-chat::chat.error_empty'));
    }

    public function test_a_foreign_conversation_does_not_open(): void
    {
        $conversation = $this->direct($this->user(), $this->user());
        $this->actingAs($this->user());

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertSet('conversation', null);
    }

    public function test_hidden_window_does_not_mark_messages_read(): void
    {
        $me = $this->user();
        $colleague = $this->user();
        $conversation = $this->direct($me, $colleague);
        $this->send($conversation, $colleague, 'Unseen');
        $this->actingAs($me);

        $window = Livewire::test(ChatWindow::class, ['compact' => true])
            ->set('documentHidden', false)
            ->call('setVisible', false)
            ->call('open', $conversation->ulid);

        $this->assertSame(1, app(ConversationRepository::class)->unreadTotalFor($me));

        $window->call('setVisible', true);

        $this->assertSame(0, app(ConversationRepository::class)->unreadTotalFor($me));
    }

    public function test_older_messages_load_on_demand(): void
    {
        config(['filament-chat.messages.page_size' => 2]);
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());

        foreach (['alpha-msg', 'beta-msg', 'gamma-msg'] as $body) {
            $this->send($conversation, $me, $body);
        }

        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertDontSee('alpha-msg')
            ->assertSee('gamma-msg')
            ->assertSee(__('filament-chat::chat.load_older'))
            ->call('loadOlder')
            ->assertSee('alpha-msg')
            ->assertDontSee(__('filament-chat::chat.load_older'));
    }

    public function test_new_group_and_direct_from_the_window(): void
    {
        $me = $this->user();
        $colleague = $this->user();
        $inactive = $this->user(['is_active' => false]);
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->callAction('newDirect', ['user_id' => $colleague->id])
            ->callAction('newGroup', ['title' => 'Team', 'member_ids' => [$colleague->id]])
            ->assertSet('conversation', fn (?string $ulid): bool => $ulid !== null);

        $this->assertSame(2, Conversation::query()->count());

        Livewire::test(ChatWindow::class)->callAction('newDirect', ['user_id' => $inactive->id]);

        $this->assertSame(2, Conversation::query()->count());
    }

    public function test_recipient_selects_open_with_the_first_people_and_hint_at_search(): void
    {
        $me = $this->user(['name' => 'Aaron Me']);
        $this->user(['name' => 'Bea Few']);
        $this->actingAs($me);

        $this->assertSame(['Bea Few'], array_values(ChatUsers::preload($me)));
        $this->assertNull(ChatUsers::preloadHint($me));

        foreach (range(1, ChatUsers::PRELOAD + 4) as $i) {
            $this->user(['name' => sprintf('Colleague %02d', $i)]);
        }

        $total = ChatUsers::PRELOAD + 5;
        $preload = ChatUsers::preload($me);
        $hint = __('filament-chat::chat.people_preload_hint', ['count' => ChatUsers::PRELOAD, 'total' => $total]);

        $this->assertCount(ChatUsers::PRELOAD, $preload);
        $this->assertNotContains('Aaron Me', $preload);
        $this->assertSame('Bea Few', array_values($preload)[0]);
        $this->assertSame('Colleague 19', array_values($preload)[ChatUsers::PRELOAD - 1]);
        $this->assertSame($hint, ChatUsers::preloadHint($me));

        $opensWithPreload = fn (Select $field): bool => $field->getOptions() === $preload;

        Livewire::test(ChatWindow::class)
            ->mountAction('newDirect')
            ->assertFormFieldExists('user_id', 'mountedActionSchema0', $opensWithPreload);

        Livewire::test(ChatWindow::class)
            ->mountAction('newGroup')
            ->assertFormFieldExists('member_ids', 'mountedActionSchema0', $opensWithPreload);
    }

    public function test_group_actions_follow_the_policy(): void
    {
        $me = $this->user();
        $colleague = $this->user();
        $group = $this->group($me, 'Team', $colleague);
        $direct = $this->direct($me, $colleague);

        $this->actingAs($colleague);
        Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)
            ->assertViewHas('canManage', false)
            ->assertViewHas('canLeave', true);

        $this->actingAs($me);
        Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)
            ->assertViewHas('canManage', true)
            ->mountAction('manageGroup')
            ->assertSchemaStateSet(['member_ids' => [$colleague->id]], 'mountedActionSchema0');

        Livewire::test(ChatWindow::class)
            ->call('open', $direct->ulid)
            ->assertViewHas('canManage', false)
            ->assertViewHas('canLeave', false);
    }

    public function test_member_who_left_sees_the_feed_but_cannot_write_or_react(): void
    {
        $me = $this->user();
        $leaves = $this->user();
        $group = $this->group($me, 'Team', $leaves, $this->user());
        $message = $this->send($group, $me, 'Before leaving');
        app(ChatService::class)->leave($group, $leaves);
        $this->actingAs($leaves);

        Livewire::test(ChatWindow::class)
            ->call('open', $group->ulid)
            ->assertSee('Before leaving')
            ->assertSee(__('filament-chat::chat.left_hint'))
            ->call('react', $message->ulid, 'like');

        $this->assertSame(0, $message->reactions()->count());
    }

    public function test_reaction_chip_appears_and_unknown_reaction_is_ignored(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $message = $this->send($conversation, $me, 'hi');
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->call('react', $message->ulid, 'nope')
            ->call('react', $message->ulid, 'heart')
            ->assertSeeHtml('❤️</span>');

        $this->assertSame(1, $message->reactions()->count());
    }

    public function test_only_a_new_message_scrolls_the_feed(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        $window = Livewire::test(ChatWindow::class)->call('open', $conversation->ulid);

        $window->call('onChatUpdated', ['conversation' => $conversation->ulid, 'message' => null])
            ->assertNotDispatched(ChatWindow::EVENT_SCROLL);
        $window->call('onChatUpdated', ['conversation' => $conversation->ulid, 'message' => 'x'])
            ->assertDispatched(ChatWindow::EVENT_SCROLL);
    }

    public function test_composer_blocks_are_keyed_against_browser_extensions(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->call('open', $conversation->ulid)
            ->assertSeeHtml('wire:key="fchat-list"')
            ->assertSeeHtml('wire:key="fchat-conversation"')
            ->assertSeeHtml('wire:key="fchat-composer"')
            ->assertSeeHtml('data-gramm="false"');
    }

    /**
     * A double quote inside an inline Alpine object (even in a JS comment) ends the HTML attribute: the browser then
     * sees a truncated x-data, Alpine throws, and the composer silently loses Enter-to-send and auto-grow (v1.4.0).
     */
    public function test_every_inline_alpine_object_reaches_the_browser_whole(): void
    {
        $me = $this->user();
        $conversation = $this->direct($me, $this->user());
        $this->actingAs($me);

        $html = Livewire::test(ChatWindow::class)->call('open', $conversation->ulid)->html();

        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        $objects = 0;
        $composer = false;

        foreach ((new DOMXPath($document))->query('//*[@x-data]') ?: [] as $element) {
            $value = trim($element instanceof DOMElement ? $element->getAttribute('x-data') : '');

            if (!str_starts_with($value, '{')) {
                continue;
            }

            $objects++;
            $this->assertStringEndsWith('}', $value, 'Truncated x-data: '.mb_substr($value, -120));
            $this->assertSame(substr_count($value, '{'), substr_count($value, '}'), 'Unbalanced x-data: '.mb_substr($value, 0, 120));
            $composer = $composer || str_contains($value, 'cancelReply');
        }

        $this->assertGreaterThan(0, $objects);
        $this->assertTrue($composer, 'The composer x-data (with its key handler) did not survive parsing.');
    }

    public function test_panel_window_announces_it_is_ready(): void
    {
        $this->actingAs($this->user());

        Livewire::test(ChatWindow::class, ['compact' => true])->assertDispatched(ChatWindow::EVENT_READY);
        Livewire::test(ChatWindow::class)->assertNotDispatched(ChatWindow::EVENT_READY);
    }

    public function test_dock_shows_the_unread_counter_and_toasts_foreign_messages(): void
    {
        $me = $this->user();
        $colleague = $this->user(['name' => 'Olga']);
        $conversation = $this->direct($me, $colleague);
        $message = $this->send($conversation, $colleague, 'Urgent');
        $this->actingAs($me);

        Livewire::test(ChatDock::class)
            ->assertSet('unread', 1)
            ->call('onChatUpdated', [
                'conversation' => $conversation->ulid,
                'message' => $message->ulid,
                'author' => (string) $colleague->id,
            ])
            ->assertNotified(__('filament-chat::chat.notification_title', ['who' => 'Olga']));
    }

    public function test_dock_stays_quiet_when_the_panel_shows_that_conversation(): void
    {
        $me = $this->user();
        $colleague = $this->user();
        $conversation = $this->direct($me, $colleague);
        $message = $this->send($conversation, $colleague, 'Seen anyway');
        $this->actingAs($me);

        Livewire::test(ChatDock::class)
            ->call('setPanelOpen', true)
            ->call('rememberConversation', $conversation->ulid)
            ->call('onChatUpdated', [
                'conversation' => $conversation->ulid,
                'message' => $message->ulid,
                'author' => (string) $colleague->id,
            ])
            ->assertNotNotified();

        Livewire::test(ChatDock::class, ['quiet' => true])
            ->call('onChatUpdated', [
                'conversation' => $conversation->ulid,
                'message' => $message->ulid,
                'author' => (string) $colleague->id,
            ])
            ->assertNotNotified();
    }

    public function test_dock_and_slide_over_are_not_rendered_on_the_chat_page(): void
    {
        $this->actingAs($this->user())
            ->get('/admin/chat')
            ->assertOk()
            ->assertDontSee('filament-chat-panel-window', false)
            ->assertDontSee('filament-chat-toggle', false);
    }

    public function test_pinned_slide_over_shifts_the_page_before_first_paint(): void
    {
        $this->actingAs($this->user())
            ->get('/admin/notes')
            ->assertOk()
            ->assertSee('filament-chat.pinned', false)
            ->assertSee('fchat-pinned', false)
            ->assertSee('window.filamentChatBadge', false);
    }

    public function test_the_list_does_not_preview_messages_written_after_i_left(): void
    {
        $me = $this->user();
        $olga = $this->user(['name' => 'Olga']);
        $ivan = $this->user(['name' => 'Ivan']);
        $group = $this->group($olga, 'Team', $me, $ivan);
        $this->send($group, $olga, 'Visible before leaving');
        app(ChatService::class)->leave($group, $me);
        $this->travel(1)->minutes();
        $this->send($group, $olga, 'Written after I left');
        $this->actingAs($me);

        Livewire::test(ChatWindow::class)
            ->assertSee('Visible before leaving')
            ->assertDontSee('Written after I left')
            ->call('open', $group->ulid)
            ->assertDontSee('Written after I left');
    }
}
