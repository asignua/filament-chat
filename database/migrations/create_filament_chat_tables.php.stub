<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = config('filament-chat.tables');
        // The user key type follows the user model: bigint, UUID (HasUuids / string key) or ULID (HasUlids).
        $users = $this->userModel();

        Schema::create($tables['conversations'], function (Blueprint $table) use ($users): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('type');
            $table->string('title')->nullable();
            $table->foreignIdFor($users, 'created_by_user_id')->nullable()->constrained()->nullOnDelete();
            // "{smaller id}:{bigger id}" of a direct conversation — one per pair of people.
            $table->string('direct_key')->nullable()->unique();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create($tables['participants'], function (Blueprint $table) use ($tables, $users): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('conversation_id')->constrained($tables['conversations'])->cascadeOnDelete();
            $table->foreignIdFor($users, 'user_id')->constrained()->cascadeOnDelete();
            // The last message this person has read; anything newer (and not theirs) is unread.
            $table->unsignedBigInteger('last_read_message_id')->nullable();
            $table->timestamp('joined_at')->nullable();
            // Left a group: keeps the history up to this moment, can no longer write.
            $table->timestamp('left_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id']);
            $table->index(['user_id', 'left_at']);
        });

        Schema::create($tables['messages'], function (Blueprint $table) use ($tables, $users): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('conversation_id')->constrained($tables['conversations'])->cascadeOnDelete();
            $table->foreignIdFor($users, 'user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            // A record of your panel the message points at: reference key + record key
            // (a string, so integer, UUID and ULID keys fit).
            $table->string('reference_type')->nullable();
            $table->string('reference_id', 64)->nullable();
            // Keys of the members mentioned with "@Name".
            $table->json('mentions')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'id']);
        });

        Schema::create($tables['reactions'], function (Blueprint $table) use ($tables, $users): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('chat_message_id')->constrained($tables['messages'])->cascadeOnDelete();
            $table->foreignIdFor($users, 'user_id')->constrained()->cascadeOnDelete();
            $table->string('reaction', 16);
            $table->timestamps();

            $table->unique(['chat_message_id', 'user_id']);
        });
    }

    public function down(): void
    {
        $tables = config('filament-chat.tables');

        Schema::dropIfExists($tables['reactions']);
        Schema::dropIfExists($tables['messages']);
        Schema::dropIfExists($tables['participants']);
        Schema::dropIfExists($tables['conversations']);
    }

    private function userModel(): \Illuminate\Database\Eloquent\Model
    {
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
        $model = config('filament-chat.users.model') ?? config('auth.providers.users.model');

        return new $model;
    }

    private function usersTable(): string
    {
        return $this->userModel()->getTable();
    }
};
