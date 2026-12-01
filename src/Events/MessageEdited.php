<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Events;

use Asignua\FilamentChat\Models\Message;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A message's text was changed by ChatService::edit() — a plain Laravel event, dispatched once the transaction has
 * committed. `$editor` is who changed it, `$previousBody` the text before. For extensions: audit logs, indexing.
 */
class MessageEdited
{
    use Dispatchable;

    public function __construct(
        public readonly Message $message,
        public readonly Model $editor,
        public readonly string $previousBody,
    ) {}
}
