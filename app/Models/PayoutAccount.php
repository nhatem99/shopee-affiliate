<?php

namespace App\Models;

use App\Models\Concerns\UsesSharedDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'provider', 'account_number', 'account_name'])]
class PayoutAccount extends Model
{
    use HasFactory, UsesSharedDatabase;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
