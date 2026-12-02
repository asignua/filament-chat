<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Livewire\Concerns;

use Asignua\FilamentChat\Support\ChatManager;

/**
 * A chat component refuses every request (403) while the panel's closedUsing() closes the chat.
 */
trait RefusesClosedChat
{
    public function bootRefusesClosedChat(): void
    {
        abort_if(app(ChatManager::class)->closed(), 403);
    }
}
