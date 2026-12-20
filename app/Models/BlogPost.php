<?php

namespace App\Models;

use App\Models\Concerns\UsesSiteDatabase;
use Illuminate\Database\Eloquent\Model;

class BlogPost extends Model
{
    use UsesSiteDatabase;

    protected $fillable = [
        'title',
        'slug',
        'excerpt',
        'body',
        'published_at',
    ];

    protected $casts = [
        'published_at' => 'datetime',
    ];

    public function scopePublished($query)
    {
        return $query->whereNotNull('published_at')->where('published_at', '<=', now());
    }
}
