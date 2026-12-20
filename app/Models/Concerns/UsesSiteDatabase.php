<?php

namespace App\Models\Concerns;

use App\Support\SiteDatabase;

/**
 * Model của dữ liệu riêng trang — luôn ở DB riêng, kể cả khi dùng chung DB với dealngon. Xem
 * SiteDatabase. Tắt dùng chung thì không làm gì: model chạy trên kết nối mặc định như cũ.
 */
trait UsesSiteDatabase
{
    public function initializeUsesSiteDatabase(): void
    {
        if (($site = SiteDatabase::name()) !== null) {
            $this->setConnection($site);
        }
    }
}
