<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyBusinessSummary extends Model
{
    protected $fillable = ['business_date', 'revision', 'status', 'requested_by', 'snapshot', 'message', 'delivered_parts', 'generated_at', 'sent_at', 'error_message'];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'snapshot' => 'array', 'generated_at' => 'datetime', 'sent_at' => 'datetime'];
    }
}
