<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['expense_id', 'disk', 'path', 'original_name', 'mime_type', 'size'])]
class ExpenseAttachment extends Model
{
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
