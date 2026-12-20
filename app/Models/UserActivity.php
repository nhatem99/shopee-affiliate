<?php

namespace App\Models;

use App\Models\Concerns\UsesSiteDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id', 'session_id', 'event_type', 'url', 'platform',
    'product_name', 'voucher_code', 'source', 'ip_address', 'user_agent',
    'device_type', 'browser', 'os_name', 'country', 'city', 'metadata',
    'traffic_source', 'referrer_host', 'utm_source', 'utm_medium', 'utm_campaign',
])]
class UserActivity extends Model
{
    use HasFactory, UsesSiteDatabase;

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
