<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.23: agent authors — a message from code under an agent identity (key, name, avatar), with no user account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('filament-chat.tables.messages', 'chat_messages'), function (Blueprint $table): void {
            $table->json('agent')->nullable()->after('system');
        });
    }

    public function down(): void
    {
        Schema::table(config('filament-chat.tables.messages', 'chat_messages'), function (Blueprint $table): void {
            $table->dropColumn('agent');
        });
    }
};
