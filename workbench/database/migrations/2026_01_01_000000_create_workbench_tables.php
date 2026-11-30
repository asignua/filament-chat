<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Workbench\App\Models\User;

return new class extends Migration
{
    public function up(): void
    {
        $uuid = User::usesUuidKeys();

        Schema::create('users', function (Blueprint $table) use ($uuid): void {
            $uuid ? $table->uuid('id')->primary() : $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) use ($uuid): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $uuid ? $table->uuidMorphs('notifiable') : $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('notes', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->foreignIdFor(User::class, 'owner_id')->nullable();
            $table->timestamps();
        });

        // A record with a UUID key, for references.
        Schema::create('tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->timestamps();
        });
    }
};
