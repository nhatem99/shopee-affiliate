<?php

namespace App\Support;

use App\Models\Setting;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Dùng chung DB với dealngon (SHARED_DB=true trong .env).
 *
 * Khi bật, kết nối MẶC ĐỊNH là DB chung của dealngon (kết nối "shared"): tài khoản khách, ví
 * (commissions, withdrawals, payout_accounts), điểm danh, thông báo, phân quyền — một khách là
 * một tài khoản, một ví trên cả hai trang. Mọi thứ riêng của trang này nằm lại ở DB riêng cũ
 * (kết nối DB_CONNECTION): cài đặt, api_configs (tài khoản affiliate riêng), link/short link,
 * kho mã + flash sale (claim_url mang mmp_pid của tài khoản này), Facebook, Zalo, chat hỗ trợ,
 * đơn Shopee của tài khoản affiliate này, cùng session/cache/queue.
 *
 * Model riêng của trang dùng trait UsesSiteDatabase; model không có trait là model chung.
 * Truy vấn thô (DB::table, DB::transaction) vào bảng riêng phải đi qua lớp này — DB:: trơn là
 * kết nối mặc định, tức DB của dealngon.
 *
 * Tắt (mặc định, và khi chạy test) thì name() trả null: mọi thứ về một kết nối như trước.
 */
class SiteDatabase
{
    /** Tên kết nối tới DB chung của dealngon — config/database.php. */
    public const SHARED = 'shared';

    /** Đã chạy shared-db:cutover (đổi id khách cũ sang id DB chung) — giá trị là thời điểm chạy. */
    public const CUTOVER_KEY = 'shared_db_cutover_at';

    /**
     * Bảng nằm ở DB chung — tietkiemvi đọc/ghi thẳng vào DB của dealngon. Cấu trúc các bảng này
     * do repo dealngon quyết (migration chạy bên đó); shared-db:check so cột của chúng với bản
     * dựng ở DB riêng để phát hiện lệch.
     */
    public const SHARED_TABLES = [
        'users',
        'password_reset_tokens',
        'commissions',
        'withdrawals',
        'payout_accounts',
        'check_ins',
        'notifications',
        'roles',
        'permissions',
        'model_has_roles',
        'model_has_permissions',
        'role_has_permissions',
    ];

    /**
     * Cột ở bảng RIÊNG trỏ tới users. Không còn khoá ngoại (users có thể nằm ở DB khác — migration
     * prepare_for_shared_database), nên hai việc khoá ngoại từng làm phải làm bằng code: dọn khi
     * xoá khách (forgetUser) và đổi id cũ sang id DB chung lúc chuyển (shared-db:cutover).
     *
     * 'cascade' = xoá dòng theo khách, 'null' = giữ dòng, bỏ liên kết — đúng như khoá ngoại cũ.
     */
    public const USER_REFERENCES = [
        'affiliate_links' => ['user_id' => 'null'],
        'shopee_orders' => ['user_id' => 'null'],
        'user_activities' => ['user_id' => 'null'],
        'zalo_chats' => ['user_id' => 'null'],
        'chat_conversations' => ['user_id' => 'cascade'],
        'chat_messages' => ['sender_id' => 'null'],
        'facebook_group_deals' => ['created_by' => 'null'],
        'facebook_post_templates' => ['created_by' => 'null'],
    ];

    public static function enabled(): bool
    {
        return config('database.site_connection') !== null;
    }

    /** Kết nối của dữ liệu riêng trang; null = kết nối mặc định (chưa dùng chung DB). */
    public static function name(): ?string
    {
        return config('database.site_connection');
    }

    /**
     * Kết nối tới DB riêng của trang, bật hay tắt dùng chung đều đúng: tắt thì DB riêng chính là
     * kết nối mặc định.
     */
    public static function localName(): string
    {
        return self::name() ?? (string) config('database.default');
    }

    public static function connection(): Connection
    {
        return DB::connection(self::name());
    }

    public static function table(string $table): Builder
    {
        return self::connection()->table($table);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function transaction(Closure $callback, int $attempts = 1): mixed
    {
        return self::connection()->transaction($callback, $attempts);
    }

    /**
     * Việc khoá ngoại cascadeOnDelete / nullOnDelete từng làm khi xoá một khách (User::booted).
     * Khách bị xoá bên dealngon thì không ai gọi hàm này — dòng ở đây giữ id đã xoá, vô hại vì
     * id tự tăng không bao giờ cấp lại cho người khác.
     */
    public static function forgetUser(int $userId): void
    {
        foreach (self::USER_REFERENCES as $table => $columns) {
            foreach ($columns as $column => $onDelete) {
                $rows = self::table($table)->where($column, $userId);

                $onDelete === 'cascade' ? $rows->delete() : $rows->update([$column => null]);
            }
        }
    }

    /**
     * Đã bật dùng chung mà chưa chạy shared-db:cutover thì các bảng riêng còn giữ id khách CŨ —
     * id 5 cũ giờ là một người khác trong DB chung (hội thoại chat, đơn hàng hiện nhầm người).
     */
    public static function awaitingCutover(): bool
    {
        return self::enabled() && Setting::get(self::CUTOVER_KEY) === null;
    }
}
