<?php

namespace App\Models;

use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use Database\Factories\CustomerFeedbackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'phone', 'type', 'message', 'status', 'is_approved', 'publication_consent', 'internal_notes', 'content_hash', 'ip_address'])]
class CustomerFeedback extends Model
{
    /** @use HasFactory<CustomerFeedbackFactory> */
    use HasFactory;

    protected $table = 'customer_feedback';

    protected function casts(): array
    {
        return [
            'type' => FeedbackType::class,
            'status' => FeedbackStatus::class,
            'is_approved' => 'boolean',
            'publication_consent' => 'boolean',
        ];
    }

    public function images(): HasMany
    {
        return $this->hasMany(CustomerFeedbackImage::class);
    }

    public function publicName(): string
    {
        return trim((string) $this->name) !== '' ? $this->name : 'عميل';
    }
}
