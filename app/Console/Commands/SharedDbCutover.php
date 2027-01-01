<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\SharedDatabase\Cutover;
use App\Services\SharedDatabase\SchemaCheck;
use Illuminate\Console\Command;

/**
 * Chuyển trang này sang DB chung với dealngon — một lần duy nhất. Thứ tự đầy đủ ở CLAUDE.md,
 * mục "Dùng chung DB với dealngon". Lý do từng bước: App\Services\SharedDatabase\Cutover.
 *
 *   php artisan shared-db:cutover           # xem trước, không đổi gì
 *   php artisan shared-db:cutover --apply   # thực hiện (web phải đang bảo trì)
 */
class SharedDbCutover extends Command
{
    protected $signature = 'shared-db:cutover
        {--apply : Thực hiện; bỏ trống thì chỉ xem trước}
        {--force : Chạy dù còn việc cần người quyết (khách chưa nhập, tiền lệch đã bị sửa bên dealngon, web chưa bảo trì)}';

    protected $description = 'Chuyển sang DB chung với dealngon: đổi id khách cũ, khớp tiền, giữ sub_id cũ (chạy một lần)';

    public function handle(SchemaCheck $check, Cutover $cutover): int
    {
        $schema = $check->run();

        foreach ($schema['errors'] as $error) {
            $this->error('  x '.$error);
        }

        if ($schema['errors'] !== []) {
            $this->error('DB chung chưa dùng được — xem shared-db:check.');

            return self::FAILURE;
        }

        $plan = $cutover->plan();

        if ($plan['done_at'] !== null) {
            $this->info("Đã chuyển sang DB chung lúc {$plan['done_at']} — không chạy lại (id khách đã đổi, đổi lần nữa là sai).");

            return self::SUCCESS;
        }

        $this->report($plan);

        $force = (bool) $this->option('force');
        $blocking = $cutover->blocking($plan);

        if ($blocking !== []) {
            $this->newLine();

            foreach ($blocking as $item) {
                $this->error('  x '.$item);
            }

            if (! $force) {
                $this->error('Còn việc cần xử lý trước (hoặc chạy với --force để bỏ qua).');

                return self::FAILURE;
            }

            $this->warn('--force: bỏ qua các mục trên.');
        }

        if (! $this->option('apply')) {
            $this->newLine();
            $this->info($plan['fresh']
                ? 'Xem trước xong, chưa đổi gì. Chạy lại với --apply.'
                : 'Xem trước xong, chưa đổi gì. Bật bảo trì rồi chạy lại với --apply.');

            return self::SUCCESS;
        }

        // Trang mới không có khách nào ở đây để đổi id, và web còn 503 tới khi chuyển xong
        // (EnsureSharedDatabaseReady) — không cần bảo trì.
        if (! $plan['fresh'] && ! Setting::getBool('maintenance_mode', false) && ! app()->isDownForMaintenance() && ! $force) {
            $this->error('Web chưa bảo trì: khách đang dùng thì dữ liệu ghi sau lúc chuyển vẫn mang id cũ. Bật bảo trì (Admin → Cài đặt) rồi chạy lại.');

            return self::FAILURE;
        }

        $cutover->apply($plan);

        $this->newLine();
        $this->info('Đã chuyển. Tiếp theo:');

        if ($plan['fresh']) {
            $this->line('  1. Admin → Cấu hình API / Cài đặt: nhập lại tài khoản affiliate + tỉ lệ hoàn tiền của trang này');
            $this->line('  2. Nhập báo cáo Shopee mới nhất của tài khoản này ở /admin/shopee-orders, rồi php artisan cashback:sync');

            return self::SUCCESS;
        }

        $this->line('  1. .env: SHARED_DB=true, rồi php artisan config:cache && php artisan queue:restart');
        $this->line('  2. php artisan cashback:sync   (tính lại hoa hồng theo đơn Shopee của trang này vào ví chung)');
        $this->line('  3. Đăng nhập admin bằng tài khoản admin của dealngon, kiểm tra rồi tắt bảo trì.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function report(array $plan): void
    {
        $moved = collect($plan['legacy_sub_ids'])->count();

        $this->info('Khách');
        $this->line(sprintf('  %d khách đã có tài khoản trong DB chung (ghi lại %d sub_id cũ)', count($plan['user_map']), $moved));
        $this->line(sprintf('  %d tài khoản admin bỏ qua (dùng admin của dealngon), %d khách chưa nhập nhưng không có dữ liệu gì', $plan['admins'], $plan['unmapped_without_data']));

        foreach ($plan['email_mismatches'] as $line) {
            $this->warn('  ! khác email: '.$line);
        }

        $this->info('Đổi id khách ở dữ liệu riêng của trang');

        foreach ($plan['references'] as $ref => $r) {
            if ($r['mapped'] + $r['unlinked'] === 0) {
                continue;
            }

            $this->line(sprintf('  %-32s %6d dòng đổi id, %d dòng %s', $ref, $r['mapped'], $r['unlinked'],
                $r['on_delete'] === 'cascade' ? 'XOÁ (khách không còn)' : 'bỏ liên kết (admin / khách không còn)'));
        }

        $this->info('Tiền (đổi sau lần Nhập khách)');
        $this->line(sprintf('  khớp lại theo bên này: %d hoa hồng/thưởng, %d lệnh rút',
            count($plan['fix']['commissions'] ?? []), count($plan['fix']['withdrawals'] ?? [])));

        if ($plan['kept_shared'] !== []) {
            $this->line(sprintf('  giữ bản dealngon: %d dòng chỉ bên đó sửa sau lần nhập (%s%s)', count($plan['kept_shared']),
                implode('; ', array_slice($plan['kept_shared'], 0, 5)), count($plan['kept_shared']) > 5 ? '; ...' : ''));
        }

        $copied = $plan['insert']['commissions'] ?? [];

        if ($copied !== []) {
            $this->line(sprintf('  chép lại %d khoản (%sđ) bị Nhập khách ghép nhầm vào khoản cùng mã của người khác — order_id thêm tiền tố %s',
                count($copied), number_format(array_sum(array_column($copied, 'amount')), 0, ',', '.'), Cutover::COPY_PREFIX));
        }

        foreach ($plan['revoked_here'] as $line) {
            $this->warn('  ! '.$line);
        }
        $this->line(sprintf('  %d khoản hoa hồng theo đơn Shopee: cashback:sync tính lại sau khi bật SHARED_DB', $plan['resync']));

        if ($plan['missing_payout_accounts'] > 0) {
            $this->warn(sprintf('  ! %d tài khoản nhận tiền (MoMo/ZaloPay) thêm sau lần nhập — khách phải thêm lại', $plan['missing_payout_accounts']));
        }

        $this->info('Đơn Shopee của tài khoản affiliate trang này');

        if ($plan['fresh']) {
            $this->line(sprintf('  trang mới (DB riêng chưa có khách): lấy lại %d dòng đơn từ bản Nhập khách ở DB chung, gỡ bản đó (từ giờ chỉ trang này xử lý)', count($plan['restore_orders'])));
            $this->line(sprintf('  dựng %d sub_id cũ từ các đơn đó', count($plan['legacy_sub_ids'])));

            if ($plan['restore_sub_id_conflicts'] > 0) {
                $this->warn(sprintf('  ! %d sub_id cũ ra hai khách khác nhau — bỏ qua, đơn mới mang mã đó phải gán tay', $plan['restore_sub_id_conflicts']));
            }

            return;
        }

        $this->line(sprintf('  gỡ %d dòng bản sao ở DB chung (từ giờ chỉ trang này xử lý)', count($plan['detach_orders'])));

        if ($plan['orders_updated_in_shared'] > 0) {
            $this->warn(sprintf('  ! %d dòng trong số đó được cập nhật ở dealngon sau lần nhập — sau khi chuyển, nhập báo cáo Shopee mới nhất của tài khoản này ở /admin/shopee-orders của trang này TRƯỚC khi chạy cashback:sync', $plan['orders_updated_in_shared']));
        }

        if ($plan['orders_without_local_copy'] > 0) {
            $this->warn(sprintf('  ! %d dòng bản sao không còn ở đây — để nguyên ở DB chung', $plan['orders_without_local_copy']));
        }
    }
}
