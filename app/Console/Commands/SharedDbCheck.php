<?php

namespace App\Console\Commands;

use App\Services\SharedDatabase\SchemaCheck;
use App\Support\SiteDatabase;
use Illuminate\Console\Command;

/**
 * Kiểm tra DB chung của dealngon có dùng được cho code trang này không. Chạy trước khi bật
 * SHARED_DB, và sau mỗi lần dealngon đổi cấu trúc các bảng chung.
 *
 *   php artisan shared-db:check
 */
class SharedDbCheck extends Command
{
    protected $signature = 'shared-db:check';

    protected $description = 'Kiểm tra DB chung của dealngon (SHARED_DB_*) có khớp với code trang này không';

    public function handle(SchemaCheck $check): int
    {
        $this->line(sprintf(
            'DB chung: %s:%s/%s — %s',
            config('database.connections.shared.host'),
            config('database.connections.shared.port'),
            config('database.connections.shared.database'),
            SiteDatabase::enabled() ? 'ĐANG dùng chung (SHARED_DB=true)' : 'chưa bật SHARED_DB',
        ));

        $result = $check->run();

        foreach ($result['warnings'] as $warning) {
            $this->warn('  ! '.$warning);
        }

        foreach ($result['errors'] as $error) {
            $this->error('  x '.$error);
        }

        if ($result['errors'] !== []) {
            $this->error('DB chung chưa dùng được cho trang này.');

            return self::FAILURE;
        }

        $this->info('DB chung khớp với code trang này.');

        return self::SUCCESS;
    }
}
