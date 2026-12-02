<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.16: system messages — no author, a translation key and its parameters, shown in each reader's language.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('filament-chat.tables.messages', 'chat_messages'), function (Blueprint $table): void {
            $table->json('system')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table(config('filament-chat.tables.messages', 'chat_messages'), function (Blueprint $table): void {
            $table->dropColumn('system');
        });
    }
};
