<?php

namespace App\Models\Concerns;

use App\Support\SiteDatabase;

/**
 * Model của dữ liệu chung (khách, ví) — xem SiteDatabase.
 *
 * Phải ghi kết nối RA TƯỜNG MINH dù vẫn là kết nối mặc định: Eloquent cho model ở đầu kia của
 * một quan hệ mượn kết nối của model đang gọi nếu nó không có kết nối riêng. Thiếu dòng này thì
 * $chatConversation->user (chat ở DB riêng) đi tìm khách trong bảng users CŨ của DB riêng — ra
 * đúng một người khác trùng id.
 *
 * Lấy theo kết nối mặc định lúc tạo model chứ không ghi cứng "shared": lúc migrate, mặc định bị
 * chuyển sang DB riêng (AppServiceProvider) và migration nào đụng model này cũng phải ở lại đó.
 */
trait UsesSharedDatabase
{
    public function initializeUsesSharedDatabase(): void
    {
        if (SiteDatabase::enabled()) {
            $this->setConnection(config('database.default'));
        }
    }
}
