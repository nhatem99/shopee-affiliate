<?php

namespace App\Models;

use App\Models\Concerns\UsesSiteDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['source', 'label', 'sort_order', 'is_featured'])]
class VoucherButtonConfig extends Model
{
    use UsesSiteDatabase;

    protected function casts(): array
    {
        return [
            'is_featured' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
