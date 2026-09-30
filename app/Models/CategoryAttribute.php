<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['category_id', 'attribute_id', 'is_required', 'is_filterable', 'is_variant_axis', 'sort_order'])]
class CategoryAttribute extends Model
{
    public $timestamps = false;

    protected $table = 'category_attribute';

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'is_filterable' => 'boolean',
            'is_variant_axis' => 'boolean',
        ];
    }
}
