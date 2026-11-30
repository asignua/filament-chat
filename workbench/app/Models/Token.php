<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A model with a UUID key, for references to records with string keys.
 *
 * @property string $id
 */
class Token extends Model
{
    use HasUuids;

    protected $guarded = [];
}
