<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.12: the record a conversation is about — only needed for record conversations (Chat Pro). `subject_type` is the
 * record's morph class, `subject_id` its key as a string, and the unique `subject_key` keeps one conversation per
 * record (and tenant / panel). Null on every other conversation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('filament-chat.tables.conversations', 'chat_conversations'), function (Blueprint $table): void {
            $table->string('subject_type')->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->char('subject_key', 64)->nullable()->unique();
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::table(config('filament-chat.tables.conversations', 'chat_conversations'), function (Blueprint $table): void {
            $table->dropIndex(['subject_type', 'subject_id']);
            $table->dropUnique(['subject_key']);
            $table->dropColumn(['subject_type', 'subject_id', 'subject_key']);
        });
    }
};
