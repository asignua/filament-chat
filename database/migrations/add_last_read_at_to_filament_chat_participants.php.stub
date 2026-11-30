<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.5: when a person last read a conversation (moves with the read pointer).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('filament-chat.tables.participants', 'chat_participants'), function (Blueprint $table): void {
            $table->timestamp('last_read_at')->nullable()->after('last_read_message_id');
        });
    }

    public function down(): void
    {
        Schema::table(config('filament-chat.tables.participants', 'chat_participants'), function (Blueprint $table): void {
            $table->dropColumn('last_read_at');
        });
    }
};
