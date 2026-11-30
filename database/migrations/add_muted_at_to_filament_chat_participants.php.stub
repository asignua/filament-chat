<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.11: a person muted a conversation (no bell, no toast, not in the total unread count; a mention still rings).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('filament-chat.tables.participants', 'chat_participants'), function (Blueprint $table): void {
            $table->timestamp('muted_at')->nullable()->after('left_at');
        });
    }

    public function down(): void
    {
        Schema::table(config('filament-chat.tables.participants', 'chat_participants'), function (Blueprint $table): void {
            $table->dropColumn('muted_at');
        });
    }
};
