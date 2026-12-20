<?php

namespace App\Models;

use App\Models\Concerns\UsesSiteDatabase;
use Illuminate\Database\Eloquent\Model;

class ShortLink extends Model
{
    use UsesSiteDatabase;

    protected $fillable = [
        'code',
        'target_url',
        'target_hash',
        'source',
        'product_name',
        'product_image',
        'clicks',
    ];

    protected $casts = [
        'clicks' => 'integer',
    ];
}
