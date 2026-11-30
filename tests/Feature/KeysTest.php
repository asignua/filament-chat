<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Feature;

use Asignua\FilamentChat\Models\Message;
use Asignua\FilamentChat\Support\ChatUsers;
use Asignua\FilamentChat\Support\Keys;
use Asignua\FilamentChat\Support\References\ReferenceType;
use Asignua\FilamentChat\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Workbench\App\Models\Note;
use Workbench\App\Models\Token;
use Workbench\App\Models\User;

/**
 * Turning keys from outside / from a string column into keys a model accepts: an int only for an
 * integer key, a string key never cast.
 */
class KeysTest extends TestCase
{
    public function test_negative_numbers_are_not_keys_to_read_back(): void
    {
        $this->assertSame('-5', Keys::normalize('-5'));
        $this->assertNull(Keys::normalize(-3));
        $this->assertSame('-10:-5', Keys::pair('-5', '-10'));
        $this->assertSame('2:10', Keys::pair('10', '2'));
    }

    public function test_a_19_digit_key_fits_an_integer_model(): void
    {
        $this->assertSame(PHP_INT_MAX, Keys::forModel(IntKeyed::class, (string) PHP_INT_MAX));
        $this->assertSame(1_000_000_000_000_000_000, Keys::forModel(IntKeyed::class, '1000000000000000000'));
        $this->assertSame(1_000_000_000_000_000_000, Keys::forModel(new IntKeyed, 1_000_000_000_000_000_000));
        $this->assertSame(1_000_000_000_000_000_000, ReferenceType::make('note', Note::class)->key('1000000000000000000'));

        // Beyond PHP_INT_MAX there is no such integer record.
        $this->assertNull(Keys::forModel(IntKeyed::class, '9223372036854775808'));
    }

    public function test_a_zero_padded_key_stays_a_string_for_a_string_model_and_is_refused_for_an_integer_one(): void
    {
        $this->assertSame('000123', Keys::forModel(StringKeyed::class, '000123'));
        $this->assertSame('000123', ReferenceType::make('token', Token::class)->key('000123'));
        $this->assertNull(Keys::forModel(IntKeyed::class, '000123'));
        $this->assertNull(ReferenceType::make('note', Note::class)->key('000123'));
    }

    public function test_a_numeric_key_of_a_string_model_stays_a_string(): void
    {
        $this->assertSame('42', Keys::forModel(StringKeyed::class, '42'));
        $this->assertSame('42', Keys::forModel(StringKeyed::class, 42));
        $this->assertSame('42', ReferenceType::make('token', Token::class)->key('42'));
        $this->assertSame(42, Keys::forModel(IntKeyed::class, '42'));
    }

    public function test_the_person_key_follows_the_user_model(): void
    {
        if (User::usesUuidKeys()) {
            $this->assertSame('42', ChatUsers::key('42'));
            $this->assertSame('000123', ChatUsers::key('000123'));
            $this->assertSame(['42', '000123'], ChatUsers::keys(['42', 42, '000123']));
        } else {
            $this->assertSame(42, ChatUsers::key('42'));
            $this->assertNull(ChatUsers::key('000123'));
            $this->assertSame(PHP_INT_MAX, ChatUsers::key((string) PHP_INT_MAX));
            $this->assertSame([42], ChatUsers::keys(['42', 42, '000123', 'abc']));
        }
    }

    public function test_what_is_no_key(): void
    {
        foreach ([null, '', '  ', [], ['1'], 1.5, true, str_repeat('a', 65)] as $id) {
            $this->assertNull(Keys::forModel(StringKeyed::class, $id));
            $this->assertNull(Keys::forModel(IntKeyed::class, $id));
        }

        $this->assertNull(Keys::forModel(IntKeyed::class, -1));
        $this->assertNull(Keys::forModel(IntKeyed::class, '-1'));
        $this->assertNull(Keys::forModel(IntKeyed::class, '1e3'));
        $this->assertNull(Keys::forModel(IntKeyed::class, 'abc'));
        $this->assertSame(0, Keys::forModel(IntKeyed::class, '0'));
    }

    public function test_normalize_turns_only_canonical_integers_into_ints(): void
    {
        $this->assertSame(42, Keys::normalize('42'));
        $this->assertSame(0, Keys::normalize('0'));
        $this->assertSame(0, Keys::normalize(0));
        $this->assertSame(PHP_INT_MAX, Keys::normalize((string) PHP_INT_MAX));
        $this->assertSame('000123', Keys::normalize('000123'));
        $this->assertSame('9223372036854775808', Keys::normalize('9223372036854775808'));
        $this->assertSame('01J8Z3', Keys::normalize('01J8Z3'));
        $this->assertNull(Keys::normalize(''));
        $this->assertNull(Keys::normalize([1]));
    }

    public function test_a_stored_reference_reads_back(): void
    {
        $message = new Message;

        foreach (['0' => 0, '42' => 42, '000123' => '000123', '1000000000000000000' => 1_000_000_000_000_000_000] as $stored => $expected) {
            $message->setRawAttributes(['reference_id' => (string) $stored]);
            $this->assertSame($expected, $message->reference_id);
        }
    }

    public function test_the_direct_key(): void
    {
        $this->assertSame('2:10', Keys::pair(10, 2));
        $this->assertSame('2:10', Keys::pair('10', '2'));
        $this->assertSame('2:10', Keys::pair('10', 2));
        $this->assertSame('a:b', Keys::pair('b', 'a'));
        $this->assertSame('000123:123', Keys::pair('123', '000123'));
        $this->assertSame('9:1000000000000000000', Keys::pair('1000000000000000000', 9));
    }
}

class IntKeyed extends Model {}

class StringKeyed extends Model
{
    protected $keyType = 'string';

    public $incrementing = false;
}
