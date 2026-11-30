<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.7: when each person was last seen in the chat (presence). One row per person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->tableName(), function (Blueprint $table): void {
            $table->foreignIdFor($this->userModel(), 'user_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestamp('last_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        return (string) config('filament-chat.tables.presences', 'chat_presences');
    }

    private function userModel(): \Illuminate\Database\Eloquent\Model
    {
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
        $model = config('filament-chat.users.model') ?? config('auth.providers.users.model');

        return new $model;
    }
};
