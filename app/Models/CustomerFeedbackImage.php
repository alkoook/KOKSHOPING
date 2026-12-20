<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['customer_feedback_id', 'path', 'mime_type', 'size', 'width', 'height'])]
class CustomerFeedbackImage extends Model
{
    protected $table = 'customer_feedback_images';

    protected function casts(): array
    {
        return ['size' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }

    public function feedback(): BelongsTo
    {
        return $this->belongsTo(CustomerFeedback::class);
    }
}
