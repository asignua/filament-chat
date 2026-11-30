<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.12: the panel a conversation belongs to — only needed when conversations are scoped by panel (Chat Pro's `panel`
 * scope). Null — a conversation of every panel, how every row was until now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('filament-chat.tables.conversations', 'chat_conversations'), function (Blueprint $table): void {
            $table->string('panel_id', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table(config('filament-chat.tables.conversations', 'chat_conversations'), function (Blueprint $table): void {
            $table->dropIndex(['panel_id']);
            $table->dropColumn('panel_id');
        });
    }
};
