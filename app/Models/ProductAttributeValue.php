<?php

namespace App\Models;

use App\Enums\AttributeType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['product_id', 'attribute_id', 'attribute_option_id', 'value_string', 'value_number', 'value_boolean', 'value_date', 'value_json'])]
class ProductAttributeValue extends Model
{
    protected function casts(): array
    {
        return ['value_number' => 'decimal:6', 'value_boolean' => 'boolean', 'value_date' => 'date', 'value_json' => 'array'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function attribute(): BelongsTo
    {
        return $this->belongsTo(Attribute::class);
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(AttributeOption::class, 'attribute_option_id');
    }

    public function displayValue(): string
    {
        return match ($this->attribute->type) {
            AttributeType::Boolean => $this->value_boolean ? 'نعم' : 'لا',
            AttributeType::Number => trim(($this->value_number ?? '').' '.($this->attribute->configuration['unit'] ?? '')),
            AttributeType::Date => $this->value_date?->format('Y-m-d') ?? '—',
            AttributeType::Select => $this->option?->label ?? '—',
            AttributeType::MultiSelect => collect($this->value_json ?? [])->join('، '),
            default => $this->value_string ?? '—',
        };
    }
}
