<?php

namespace App\Console\Commands;

use App\Services\CashbackService;
use App\Support\SiteDatabase;
use Illuminate\Console\Command;

/**
 * Tính lại tiền hoàn từ các đơn Shopee đã nhập — đúng việc chạy sau mỗi lần admin nhập báo cáo.
 * Cần ngay sau khi bật dùng chung DB với dealngon: hoa hồng theo đơn của trang này được ghi lại
 * vào ví chung.
 */
class CashbackSync extends Command
{
    protected $signature = 'cashback:sync';

    protected $description = 'Tính lại tiền hoàn từ đơn Shopee đã nhập vào ví khách';

    public function handle(CashbackService $cashback): int
    {
        if (SiteDatabase::awaitingCutover()) {
            $this->error('Đã bật SHARED_DB nhưng chưa chạy shared-db:cutover — đơn Shopee còn mang id khách cũ, cộng bây giờ là cộng nhầm người.');

            return self::FAILURE;
        }

        $summary = $cashback->sync();

        $this->info(sprintf(
            'Tỉ lệ %s%%, %d đơn: tạo %d, sửa %d, thu hồi %d khoản.',
            $summary['rate'], $summary['orders'], $summary['created'], $summary['updated'], $summary['revoked'],
        ));

        return self::SUCCESS;
    }
}
