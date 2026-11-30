<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * A direct conversation (exactly two people), a group (a title and members) or a record conversation (one per record,
 * its title is the record's — {@see \Asignua\FilamentChat\Models\Conversation::titleFor()}).
 */
enum ConversationType: string implements HasLabel
{
    case Direct = 'direct';
    case Group = 'group';
    case Record = 'record';

    public function getLabel(): string
    {
        return __('filament-chat::chat.type_'.$this->value);
    }
}
