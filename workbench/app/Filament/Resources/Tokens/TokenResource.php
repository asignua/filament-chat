<?php

declare(strict_types=1);

namespace Workbench\App\Filament\Resources\Tokens;

use Filament\Resources\Resource;
use Workbench\App\Models\Token;

/**
 * A resource of a UUID-keyed model, for references to records with string keys.
 */
class TokenResource extends Resource
{
    protected static ?string $model = Token::class;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getPages(): array
    {
        return [];
    }
}
