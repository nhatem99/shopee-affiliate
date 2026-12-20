<?php

namespace App\Models;

use App\Models\Concerns\UsesSharedDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id', 'affiliate_link_id', 'type', 'amount', 'tier_bonus_rate', 'status', 'order_id',
    'confirmed_at', 'paid_at',
])]
class Commission extends Model
{
    use HasFactory, UsesSharedDatabase;

    /** Hoa hồng thật từ đơn hàng — loại mặc định. */
    public const TYPE_CASHBACK = 'cashback';

    /** Tiền thưởng khi đăng ký (xem WelcomeBonusService). Không phải tiền từ đơn nào. */
    public const TYPE_WELCOME_BONUS = 'welcome_bonus';

    /** Quà điểm danh hằng ngày (xem DailyCheckInService). Cũng không phải tiền từ đơn nào. */
    public const TYPE_CHECKIN = 'checkin';

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            // Phần thưởng hạng đã dùng để tính khoản này, đóng băng lúc ghi — xem
            // MembershipTierService và CashbackService::award.
            'tier_bonus_rate' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function affiliateLink(): BelongsTo
    {
        // affiliate_link_id trỏ vào affiliate_links CÙNG DB với commissions — khoá ngoại nằm ở đó.
        // Dùng chung DB với dealngon thì đó là affiliate_links của DB chung; tra ở DB riêng của
        // trang (nơi AffiliateLink vẫn ở) là gắn nhầm sang link của người khác trùng id.
        $related = (new AffiliateLink)->setConnection($this->getConnectionName());

        return $this->newBelongsTo($related->newQuery(), $this, 'affiliate_link_id', $related->getKeyName(), 'affiliateLink');
    }
}
