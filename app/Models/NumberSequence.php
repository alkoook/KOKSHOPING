<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['document_type', 'year', 'last_number'])]
class NumberSequence extends Model
{
    protected function casts(): array
    {
        return ['year' => 'integer', 'last_number' => 'integer'];
    }
}
