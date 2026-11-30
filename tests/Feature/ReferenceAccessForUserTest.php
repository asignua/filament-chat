<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Notifications\NewMessageNotification;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Support\ChatManager;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\References\ReferenceType;
use Asignua\FilamentChat\Tests\TestCase;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Workbench\App\Models\Note;

/**
 * Whether a record may be seen, asked for someone other than the signed-in person — a notification's recipient,
 * a queued job's user.
 */
class ReferenceAccessForUserTest extends TestCase
{
    public function test_policy_mode_asks_the_gate_for_the_given_user(): void
    {
        [$owner, $other] = [$this->user(), $this->user()];
        $note = $this->note('Private', $owner);
        $type = app(ChatManager::class)->for('admin')?->references->get('note');
        $this->actingAs($other);
        $this->assertTrue($type->canView($note, $owner));
        $this->assertFalse($type->canView($note));
        $this->assertFalse($type->canView($note, $other));
    }

    public function test_resource_mode_runs_the_resource_check_as_that_user_and_restores_the_session(): void
    {
        config(['filament-chat.references.authorize' => 'resource']);
        [$owner, $other] = [$this->user(), $this->user()];
        $note = $this->note('Private', $owner);
        $this->actingAs($other);
        $this->assertTrue(app(ChatManager::class)->for('admin')?->references->get('note')->canView($note, $owner));
        $this->assertSame($other->getKey(), Filament::auth()->id());
    }

    public function test_without_a_current_panel_the_resource_check_runs_on_the_guard_filament_reads(): void
    {
        config([
            'filament-chat.references.authorize' => 'resource',
            'auth.guards.admin' => ['driver' => 'session', 'provider' => 'users'],
        ]);
        Filament::getPanel('admin')->authGuard('admin');
        [$owner, $other] = [$this->user(), $this->user()];
        $note = $this->note('Private', $owner);
        $type = app(ChatManager::class)->for('admin')?->references->get('note');
        Filament::setCurrentPanel(null);
        $this->actingAs($other, 'web');

        // A queue or console request: no current panel, the default panel's guard is not the default guard.
        $this->assertTrue($type->canView($note, $owner));
        $this->assertFalse($type->canView($note, $other));
        $this->assertNull(auth()->guard('admin')->user(), 'the panel guard is back to the guest');
        $this->assertSame($other->getKey(), auth()->guard('web')->id(), 'the default guard is untouched');
    }

    public function test_the_signed_in_viewer_s_own_record_title_swaps_nobody(): void
    {
        config(['filament-chat.references.authorize' => 'resource']);
        $me = $this->user();
        $conversation = app(ConversationRepository::class)->createForSubject($this->note('Mine', $me), $me);
        $this->actingAs($me);
        $message = $this->send($conversation, $me, 'Hi');
        $events = 0;
        Event::listen(Authenticated::class, function () use (&$events): void {
            $events++;
        });

        $this->assertSame('Mine', $conversation->load('participants.user')->titleFor($me));
        $this->assertStringContainsString('Mine', NewMessageNotification::title($conversation, $message, $me));
        $this->assertSame(0, $events, 'no Authenticated event for the signed-in viewer');
    }

    public function test_visible_using_closures_get_the_user_and_old_ones_keep_working(): void
    {
        $owner = $this->user();
        $note = $this->note();
        $seen = null;
        $new = ReferenceType::make('memo', Note::class)->visibleUsing(function (Note $n, ?Model $u = null) use (&$seen): bool {
            $seen = $u;

            return true;
        });
        $this->assertTrue($new->canView($note, $owner));
        $this->assertSame($owner->getKey(), $seen?->getKey());
        $this->assertFalse(ReferenceType::make('memo2', Note::class)->visibleUsing(fn (Note $n): bool => false)->canView($note, $owner));
    }

    public function test_acting_as_restores_the_previous_user_or_a_guest_even_when_the_callback_throws(): void
    {
        [$me, $someone] = [$this->user(), $this->user()];

        $this->assertSame($someone->getKey(), ChatUsers::actingAs($someone, fn (): mixed => Filament::auth()->id()));
        $this->assertNull(Filament::auth()->user(), 'a guest stays a guest');

        $this->actingAs($me);

        try {
            ChatUsers::actingAs($someone, fn () => throw new RuntimeException('boom'));
            $this->fail('the exception is rethrown');
        } catch (RuntimeException) {
        }

        $this->assertSame($me->getKey(), Filament::auth()->id());
    }

    public function test_a_record_conversation_notification_title_is_what_the_recipient_may_see(): void
    {
        [$owner, $other] = [$this->user(), $this->user()];
        $note = $this->note('Secret deal', $owner);
        $repo = app(ConversationRepository::class);
        $conversation = $repo->createForSubject($note, $owner);
        $repo->join($conversation, $other->getKey());

        // The owner (who may view the note) writes: the recipient, who may not, gets "no access" in the bell.
        $this->actingAs($owner);
        $this->send($conversation, $owner, 'Hello');
        $title = $other->notifications()->sole()->data['title'];
        $this->assertStringContainsString(e(__('filament-chat::chat.reference_hidden')), $title);
        $this->assertStringNotContainsString('Secret deal', $title);

        // The reverse: the recipient may view it — the record's title, though the sender may not.
        $this->actingAs($other);
        $this->send($conversation, $other, 'Hi back');
        $title = $owner->notifications()->sole()->data['title'];
        $this->assertStringContainsString('Secret deal', $title);
        $this->assertStringNotContainsString(e(__('filament-chat::chat.reference_hidden')), $title);
    }
}
