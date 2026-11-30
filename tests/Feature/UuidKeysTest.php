<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Data\GroupData;
use Asignua\FilamentChat\Notifications\MentionNotification;
use Asignua\FilamentChat\Policies\MessagePolicy;
use Asignua\FilamentChat\Repositories\ConversationRepository;
use Asignua\FilamentChat\Services\ChatService;
use Asignua\FilamentChat\Support\ChatConfig;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\ReadStatus;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Workbench\App\Models\User;

/**
 * The paths that used to cast a person's key to int. The suite runs twice (integer keys, and UUID
 * keys with FILAMENT_CHAT_TEST_USER_KEY=uuid), so every test here holds for both.
 */
class UuidKeysTest extends TestCase
{
    public function test_the_user_columns_follow_the_user_model(): void
    {
        $type = Schema::getColumnType(ChatConfig::table('participants'), 'user_id');

        if (User::usesUuidKeys()) {
            $this->assertIsString($this->user()->getKey());
            $this->assertNotContains($type, ['integer', 'bigint', 'int']);
        } else {
            $this->assertIsInt($this->user()->getKey());
            $this->assertContains($type, ['integer', 'bigint', 'int']);
        }
    }

    public function test_one_direct_conversation_per_pair(): void
    {
        [$a, $b] = [$this->user(), $this->user()];

        $first = $this->direct($a, $b);

        $this->assertSame($first->id, $this->direct($b, $a)->id);
        $this->assertSame(Keys::pair($a->getKey(), $b->getKey()), $first->direct_key);
        $this->assertSame([$a->getKey(), $b->getKey()], array_values(array_intersect(
            [$a->getKey(), $b->getKey()],
            app(ConversationRepository::class)->activeMemberIds($first),
        )));
    }

    public function test_writing_to_oneself_is_refused(): void
    {
        $me = $this->user();

        $this->expectException(\InvalidArgumentException::class);
        $this->direct($me, $me);
    }

    public function test_a_group_from_form_keys(): void
    {
        [$me, $olga, $ivan] = [$this->user(), $this->user(), $this->user()];

        // Keys from a form arrive as strings.
        $group = app(ChatService::class)->createGroup(
            GroupData::fromArray(['title' => 'Team', 'member_ids' => [(string) $olga->getKey(), (string) $ivan->getKey()]]),
            $me,
        );

        $this->assertCount(3, app(ConversationRepository::class)->activeMemberIds($group));
        $this->assertTrue(Keys::same($group->created_by_user_id, $me->getKey()));
    }

    public function test_a_mention_notifies_and_the_author_may_edit(): void
    {
        Notification::fake();
        [$me, $olga] = [$this->user(['name' => 'Me']), $this->user(['name' => 'Olga'])];
        $group = $this->group($me, 'Team', $olga);

        $message = $this->send($group, $me, 'hi @Olga');

        Notification::assertSentTo($olga, MentionNotification::class);
        $this->assertTrue(Keys::in($olga->getKey(), $message->fresh()?->mentionIds() ?? []));
        $this->assertTrue(MessagePolicy::editableBy($message, $me));
        $this->assertFalse(MessagePolicy::editableBy($message, $olga));
    }

    public function test_read_status_and_finding_people(): void
    {
        [$me, $olga] = [$this->user(), $this->user()];
        $conversation = $this->direct($me, $olga);
        $message = $this->send($conversation, $me, 'hello');
        app(ChatService::class)->markRead($conversation, $olga, $message->id);

        $status = ReadStatus::for($conversation->participants()->with('user')->get(), $me->getKey());

        $this->assertTrue($status->isRead($message->id));
        $this->assertTrue(Keys::same(ChatUsers::findChattable((string) $olga->getKey())?->getKey(), $olga->getKey()));
        $this->assertNull(ChatUsers::findChattable(''));
    }

    public function test_keys(): void
    {
        $this->assertSame(42, Keys::normalize('42'));
        $this->assertSame('01J0ABCDEF', Keys::normalize('01J0ABCDEF'));
        $this->assertNull(Keys::normalize(''));
        $this->assertSame(0, Keys::normalize(0)); // a stored 0 reads back as 0
        $this->assertNull(Keys::normalize(['x']));
        $this->assertTrue(Keys::same(42, '42'));
        $this->assertSame('2:10', Keys::pair(10, 2));
        $this->assertSame('2:10', Keys::pair('10', '2'));
        $this->assertSame('a:b', Keys::pair('b', 'a'));
        $this->assertSame([1, 'x'], Keys::many([1, '1', 'x', null, '']));
    }
}
