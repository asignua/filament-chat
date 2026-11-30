<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.11: the referenced record's key becomes a string, so records with UUID / ULID keys can be attached.
 * Installs from 1.11 on create the column as a string already; then this does nothing. Existing integer
 * keys stay as they are ("42").
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->isString()) {
            return;
        }

        Schema::table($this->tableName(), function (Blueprint $table): void {
            $table->string('reference_id', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Keys that are not numbers (UUID / ULID) would not survive the way back; leave the column as it is.
    }

    private function isString(): bool
    {
        return in_array(Schema::getColumnType($this->tableName(), 'reference_id'), ['string', 'varchar', 'char', 'text'], true);
    }

    private function tableName(): string
    {
        return (string) config('filament-chat.tables.messages', 'chat_messages');
    }
};
