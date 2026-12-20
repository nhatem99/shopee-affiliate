<?php

namespace App\Services\SharedDatabase;

use App\Models\Setting;
use App\Support\SiteDatabase;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Chuyển trang này sang DB chung với dealngon — chạy MỘT lần (shared-db:cutover), lúc web đang
 * bảo trì, SAU khi đã nhập khách của trang này vào dealngon (Admin dealngon → Nhập khách).
 *
 * Công cụ Nhập khách của dealngon chép khách + ví sang DB chung với id MỚI và ghi cặp id cũ -> mới
 * vào import_mappings (source "legacy"). Lớp này dựa vào đó để:
 *
 *  1. Đổi id khách cũ -> id DB chung ở các bảng RIÊNG còn ở lại (chat, đơn Shopee, link, Zalo,
 *     lịch sử hoạt động — SiteDatabase::USER_REFERENCES). Không đổi thì khách id 5 cũ thấy chat,
 *     đơn hàng của người mang id 5 trong DB chung.
 *  2. Ghi sub_id cũ -> tài khoản mới (legacy_sub_ids): khách được gộp vào tài khoản dealngon cùng
 *     email mang sub_id của tài khoản đó, đơn của link cũ về muộn vẫn phải tìm ra họ.
 *  3. Khớp tiền đã đổi SAU lần nhập: Nhập khách chỉ thêm dòng còn thiếu, không cập nhật dòng đã
 *     nhập — lệnh rút được chi ở đây sau lần nhập thì DB chung vẫn ghi "chờ duyệt". Dòng bên DB
 *     chung chưa ai đụng kể từ lúc nhập thì chép theo bên này; đã bị sửa bên dealngon thì là xung
 *     đột, để người quyết. Khoản bị xoá ở đây sau lần nhập (thưởng thu hồi) chỉ được báo ra.
 *     Nhập khách so trùng commissions theo order_id, nên thưởng "WELCOME-5" / "CHECKIN-5-..." của
 *     khách #5 ở đây bị ghép vào khoản của khách #5 bên dealngon (người khác) — khách mất khoản
 *     đó. Khoản như vậy được chép lại thành dòng riêng; dòng của người khác không bao giờ bị sửa.
 *     Hoa hồng của đơn Shopee không so ở đây: đơn Shopee của tài khoản trang này vẫn ở DB riêng,
 *     lần đồng bộ hoàn tiền kế tiếp (CashbackService::sync) tự tạo/sửa/thu hồi theo đơn.
 *  4. Gỡ bản sao đơn Shopee mà Nhập khách đã chép sang DB chung: từ giờ đơn của tài khoản trang này
 *     chỉ do trang này xử lý. Để lại thì đồng bộ hoàn tiền của dealngon chạy trên bản sao đã cũ,
 *     giành nhau với bên này (đơn bị huỷ bên này thu hồi, bên kia cộng lại).
 */
class Cutover
{
    /** CustomerImportService::SOURCE bên dealngon. */
    public const IMPORT_SOURCE = 'legacy';

    /**
     * Đổi id hai bước qua vùng id "tạm" cộng thêm số này: đổi thẳng 5 -> 9 trong khi còn dòng 9
     * cũ chưa đổi là đè lẫn nhau (và đụng unique của chat_conversations.user_id).
     */
    private const OFFSET = 1_000_000_000_000;

    /** Không so khi khớp tiền: khoá, khoá ngoại (đã đổi id) và mốc thời gian. */
    private const COMPARE_SKIP = ['id', 'user_id', 'affiliate_link_id', 'created_at', 'updated_at'];

    private const CHUNK = 500;

    /** Tiền tố order_id của khoản chép lại vì bị Nhập khách ghép nhầm — xem copyFor(). */
    public const COPY_PREFIX = 'TKV-';

    private Connection $local;

    private Connection $shared;

    /**
     * @return array<string, mixed>
     */
    public function plan(): array
    {
        $this->connect();

        $doneAt = $this->local->table('settings')->where('key', SiteDatabase::CUTOVER_KEY)->value('value');

        if ($doneAt !== null) {
            return ['done_at' => $doneAt];
        }

        $plan = [
            'done_at' => null,
            // DB riêng chưa có khách nào: trang dựng lại từ đầu trên máy mới (máy cũ mất dữ liệu).
            'fresh' => $this->local->table('users')->doesntExist(),
            'restore_orders' => [],
            'restore_sub_id_conflicts' => 0,
            'user_map' => [],
            'legacy_sub_ids' => [],
            'admins' => 0,
            'unmapped' => [],
            'unmapped_without_data' => 0,
            'email_mismatches' => [],
            'references' => [],
            'fix' => [],
            'kept_shared' => [],
            'insert' => [],
            'revoked_here' => [],
            'missing' => [],
            'conflicts' => [],
            'resync' => 0,
            'detach_orders' => [],
            'orders_without_local_copy' => 0,
            'orders_updated_in_shared' => 0,
            'missing_payout_accounts' => 0,
        ];

        $this->planUsers($plan);
        $this->planReferences($plan);
        $this->planMoney($plan);

        if ($plan['fresh']) {
            $this->planRestore($plan);
        } else {
            $this->planOrders($plan);
        }

        return $plan;
    }

    /**
     * Việc bắt buộc người quyết trước khi chạy — rỗng là chạy được.
     *
     * @param  array<string, mixed>  $plan
     * @return list<string>
     */
    public function blocking(array $plan): array
    {
        $blocking = [];

        foreach ($plan['unmapped'] as $u) {
            $blocking[] = "Khách #{$u['id']} <{$u['email']}> chưa được nhập vào dealngon nhưng có {$u['rows']} dòng dữ liệu — chạy Nhập khách lần cuối rồi chạy lại.";
        }

        foreach ($plan['missing'] as $table => $ids) {
            $blocking[] = count($ids)." dòng {$table} ở đây chưa có trong DB chung (#".implode(', #', array_slice($ids, 0, 10)).(count($ids) > 10 ? ', ...' : '').') — chạy Nhập khách lần cuối rồi chạy lại.';
        }

        foreach ($plan['conflicts'] as $conflict) {
            $blocking[] = $conflict;
        }

        return $blocking;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    public function apply(array $plan): void
    {
        $this->connect();

        // DB chung trước: lỗi giữa chừng ở DB riêng thì chạy lại vẫn ra đúng (dòng đã khớp không
        // còn lệch, bản sao đã gỡ không còn) — còn cờ "đã chuyển" chỉ ghi ở bước DB riêng cuối.
        $this->shared->transaction(function () use ($plan) {
            foreach ($plan['fix'] as $table => $rows) {
                foreach ($rows as $id => $changes) {
                    $this->shared->table($table)->where('id', $id)->update($changes);
                }
            }

            foreach ($plan['insert'] as $table => $rows) {
                foreach ($rows as $oldId => $row) {
                    // Chạy lại sau một lần lỗi giữa chừng: bản chép đã có thì thôi.
                    if (($row['order_id'] ?? null) !== null && $this->shared->table($table)->where('order_id', $row['order_id'])->exists()) {
                        continue;
                    }

                    $newId = $this->shared->table($table)->insertGetId($row);

                    $this->shared->table('import_mappings')
                        ->where(['source' => self::IMPORT_SOURCE, 'table_name' => $table, 'old_id' => (string) $oldId])
                        ->update(['new_id' => (string) $newId, 'updated_at' => now()]);
                }
            }

            foreach (array_chunk($plan['detach_orders'], self::CHUNK) as $chunk) {
                $this->shared->table('shopee_orders')->whereIn('id', $chunk)->delete();
            }
        });

        // Trang mới: chép đơn về đây TRƯỚC rồi mới gỡ ở DB chung — lỗi giữa chừng thì chạy lại
        // vẫn còn một bản (dòng đã chép bị bỏ qua, sub_id cũ dựng lại từ chính các dòng ở đây).
        if ($plan['restore_orders'] !== []) {
            $this->local->transaction(function () use ($plan) {
                $existing = $this->orderLines($this->local->table('shopee_orders')->get(['order_id', 'item_id', 'model_id']));

                foreach (array_chunk($plan['restore_orders'], self::CHUNK) as $chunk) {
                    $rows = array_values(array_filter($chunk, fn (array $row) => ! isset($existing[$this->orderLine((object) $row)])));

                    if ($rows !== []) {
                        $this->local->table('shopee_orders')->insert($rows);
                    }
                }
            });

            foreach (array_chunk(array_keys($plan['restore_orders']), self::CHUNK) as $chunk) {
                $this->shared->table('shopee_orders')->whereIn('id', $chunk)->delete();
            }
        }

        $this->local->transaction(function () use ($plan) {
            // Trang mới: không có id cũ nào ở đây — đơn vừa lấy về đã mang id DB chung, đổi nữa
            // là xoá mất chủ của chúng.
            if (! $plan['fresh']) {
                foreach (SiteDatabase::USER_REFERENCES as $table => $columns) {
                    foreach ($columns as $column => $onDelete) {
                        $this->remap($table, $column, $onDelete, $plan['user_map']);
                    }
                }
            }

            $this->local->table('legacy_sub_ids')->delete();
            $now = now();

            foreach (array_chunk($plan['legacy_sub_ids'], self::CHUNK, true) as $chunk) {
                $this->local->table('legacy_sub_ids')->insert(array_map(
                    fn (string $subId, int $userId) => ['sub_id' => $subId, 'user_id' => $userId, 'created_at' => $now, 'updated_at' => $now],
                    array_keys($chunk),
                    array_values($chunk),
                ));
            }

            // Session cũ gắn id khách cũ. Tên cookie cũng đã đổi khi bật SHARED_DB
            // (config/session.php), đây là dọn nốt.
            if ($this->local->getSchemaBuilder()->hasTable('sessions')) {
                $this->local->table('sessions')->delete();
            }

            // Qua model (cùng kết nối DB riêng, vẫn trong transaction này) để bản cài đặt đã nạp
            // trong tiến trình cũng thấy ngay.
            Setting::set(SiteDatabase::CUTOVER_KEY, $now->toIso8601String());
        });
    }

    private function connect(): void
    {
        $this->local = DB::connection(SiteDatabase::localName());
        $this->shared = DB::connection(SiteDatabase::SHARED);
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function planUsers(array &$plan): void
    {
        $mapping = $this->mappings('users');
        $sharedEmails = $this->sharedValues('users', array_column($mapping, 'new'), 'email');

        foreach ($this->local->table('users')->orderBy('id')->get(['id', 'email', 'role', 'sub_id']) as $user) {
            $newId = $mapping[(string) $user->id]['new'] ?? null;

            if ($newId !== null && array_key_exists($newId, $sharedEmails)) {
                $plan['user_map'][(int) $user->id] = $newId;

                if ((string) $user->sub_id !== '') {
                    $plan['legacy_sub_ids'][(string) $user->sub_id] = $newId;
                }

                if (mb_strtolower((string) $sharedEmails[$newId]) !== mb_strtolower((string) $user->email)) {
                    $plan['email_mismatches'][] = "#{$user->id} <{$user->email}> -> tài khoản DB chung #{$newId} <{$sharedEmails[$newId]}>";
                }

                continue;
            }

            // Admin không được Nhập khách chuyển sang (bên kia có admin riêng): dòng trỏ tới admin
            // (người tạo bài Facebook, người trả lời chat) chỉ bỏ liên kết.
            if ($user->role === 'admin') {
                $plan['admins']++;

                continue;
            }

            $rows = $this->rowsOwnedBy((int) $user->id);

            if ($rows > 0) {
                $plan['unmapped'][] = ['id' => (int) $user->id, 'email' => (string) $user->email, 'rows' => $rows];
            } else {
                $plan['unmapped_without_data']++;
            }
        }
    }

    private function rowsOwnedBy(int $userId): int
    {
        $rows = 0;

        foreach (SiteDatabase::USER_REFERENCES as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $rows += $this->local->table($table)->where($column, $userId)->count();
            }
        }

        foreach (['commissions', 'withdrawals', 'payout_accounts'] as $table) {
            $rows += $this->local->table($table)->where('user_id', $userId)->count();
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function planReferences(array &$plan): void
    {
        foreach (SiteDatabase::USER_REFERENCES as $table => $columns) {
            foreach ($columns as $column => $onDelete) {
                $counts = $this->local->table($table)->whereNotNull($column)
                    ->groupBy($column)
                    ->selectRaw($this->local->getQueryGrammar()->wrap($column).' as ref, COUNT(*) as n')
                    ->pluck('n', 'ref');

                $mapped = $counts->filter(fn ($n, $ref) => isset($plan['user_map'][(int) $ref]))->sum();

                $plan['references']["{$table}.{$column}"] = [
                    'mapped' => (int) $mapped,
                    'unlinked' => (int) ($counts->sum() - $mapped),
                    'on_delete' => $onDelete,
                ];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function planMoney(array &$plan): void
    {
        $localOrderIds = $this->local->table('shopee_orders')->distinct()->pluck('order_id')->flip();

        foreach (['commissions', 'withdrawals'] as $table) {
            $mapping = $this->mappings($table);
            $localRows = $this->local->table($table)->get()->keyBy('id');
            $sharedRows = $this->sharedRows($table, array_column($mapping, 'new'));
            $orderLinked = fn (object $row) => $table === 'commissions' && $row->order_id !== null && isset($localOrderIds[$row->order_id]);

            foreach ($localRows as $id => $row) {
                if ($orderLinked($row)) {
                    $plan['resync']++;

                    continue;
                }

                // Dòng của admin / khách chưa nhập: đã báo ở phần khách.
                if (! isset($plan['user_map'][(int) $row->user_id])) {
                    continue;
                }

                $map = $mapping[(string) $id] ?? null;
                $shared = $map !== null ? ($sharedRows[$map['new']] ?? null) : null;

                if ($shared === null) {
                    $plan['missing'][$table][] = (int) $id;

                    continue;
                }

                // Nhập khách so trùng commissions chỉ theo order_id: "WELCOME-5" của khách #5 ở
                // đây bị coi là trùng với "WELCOME-5" của khách #5 BÊN DEALNGON — một người khác —
                // và cặp id trỏ vào khoản của người đó. Không bao giờ sửa dòng đó; chép khoản của
                // khách này thành một dòng riêng.
                if ((int) $shared->user_id !== $plan['user_map'][(int) $row->user_id]) {
                    $plan['insert'][$table][(int) $id] = $this->copyFor($row, $plan['user_map'][(int) $row->user_id]);

                    continue;
                }

                $changes = $this->diff($row, $shared);

                if ($changes === []) {
                    continue;
                }

                // Khách đã dùng tài khoản bên dealngon từ lần nhập: dòng chỉ bên đó sửa thì bên đó
                // đúng, giữ nguyên. Chỉ dòng chỉ bên này sửa mới chép sang; hai bên cùng sửa thì
                // không đoán được bên nào đúng.
                if ($this->untouchedSinceImport($shared, $map)) {
                    $plan['fix'][$table][(int) $shared->id] = $changes + ['updated_at' => $row->updated_at];
                } elseif (! $this->changedHereSinceImport($row, $map)) {
                    $plan['kept_shared'][] = "{$table} #{$shared->id} (".implode(', ', array_keys($changes)).')';
                } else {
                    $plan['conflicts'][] = "{$table} #{$id} ở đây khác #{$shared->id} ở DB chung (".implode(', ', array_keys($changes)).') và CẢ HAI bên đã sửa dòng đó sau lần nhập — sửa tay cho khớp.';
                }
            }

            // Đã nhập nhưng giờ không còn ở đây (thưởng bị thu hồi sau lần nhập): chỉ báo, không
            // tự xoá — dòng ở đây mất rồi, không còn gì để chắc dòng bên kia đúng là của khách đó
            // (xem chỗ so trùng order_id ở trên). Dòng thuộc người ngoài danh sách khách đã nhập
            // thì chắc chắn không phải của mình, bỏ qua.
            $importedUsers = array_flip($plan['user_map']);

            foreach ($mapping as $oldId => $map) {
                $shared = $sharedRows[$map['new']] ?? null;

                if ($shared === null || $localRows->has((int) $oldId) || $orderLinked($shared) || ! isset($importedUsers[(int) $shared->user_id])) {
                    continue;
                }

                $plan['revoked_here'][] = "{$table} #{$shared->id} ở DB chung (khách #{$shared->user_id}, ".number_format((float) $shared->amount, 0, ',', '.').'đ) đã bị xoá ở web cũ sau lần nhập — xoá tay nếu đúng.';
            }
        }

        $payoutMapping = $this->mappings('payout_accounts');
        $plan['missing_payout_accounts'] = $this->local->table('payout_accounts')->get(['id', 'user_id'])
            ->filter(fn ($row) => isset($plan['user_map'][(int) $row->user_id]) && ! isset($payoutMapping[(string) $row->id]))
            ->count();
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function planOrders(array &$plan): void
    {
        $mapping = $this->mappings('shopee_orders');

        if ($mapping === []) {
            return;
        }

        $localLines = $this->local->table('shopee_orders')->get(['order_id', 'item_id', 'model_id'])
            ->map(fn ($o) => $o->order_id.'|'.$o->item_id.'|'.$o->model_id)
            ->flip();

        $importedAt = array_column($mapping, 'at', 'new');

        foreach (array_chunk(array_column($mapping, 'new'), self::CHUNK) as $chunk) {
            foreach ($this->shared->table('shopee_orders')->whereIn('id', $chunk)->get(['id', 'order_id', 'item_id', 'model_id', 'updated_at']) as $order) {
                if (isset($localLines[$order->order_id.'|'.$order->item_id.'|'.$order->model_id])) {
                    $plan['detach_orders'][] = (int) $order->id;

                    // Bản ở DB chung đã được cập nhật sau lần nhập (báo cáo của tài khoản này bị nhập
                    // bên dealngon): gỡ nó đi thì trạng thái mới nhất chỉ còn trong file báo cáo.
                    $at = $importedAt[(int) $order->id] ?? null;

                    if ($at !== null && $order->updated_at !== null && Carbon::parse($order->updated_at)->gt(Carbon::parse($at))) {
                        $plan['orders_updated_in_shared']++;
                    }
                } else {
                    $plan['orders_without_local_copy']++;
                }
            }
        }
    }

    /**
     * Trang dựng lại từ đầu: đơn Shopee của tài khoản affiliate trang này chỉ còn ở bản Nhập khách
     * đã chép sang DB chung (user_id đã là id DB chung). Lấy về đây — từ giờ chỉ trang này xử lý
     * chúng, như planOrders() — và dựng sub_id cũ từ chính các đơn đó: khách bị gộp vào tài khoản
     * dealngon sẵn có mang sub_id khác, link cũ của họ vẫn ra đơn mang sub_id cũ.
     *
     * @param  array<string, mixed>  $plan
     */
    private function planRestore(array &$plan): void
    {
        $columns = array_flip($this->local->getSchemaBuilder()->getColumnListing('shopee_orders'));
        $orders = $this->local->table('shopee_orders')->get()->all();

        foreach (array_chunk(array_column($this->mappings('shopee_orders'), 'new'), self::CHUNK) as $chunk) {
            foreach ($this->shared->table('shopee_orders')->whereIn('id', $chunk)->get() as $order) {
                $row = array_intersect_key((array) $order, $columns);
                unset($row['id']);
                $plan['restore_orders'][(int) $order->id] = $row;
                $orders[] = $order;
            }
        }

        $conflicts = [];

        foreach ($orders as $order) {
            $subId = (string) ($order->user_sub_id ?? '');

            if ($subId === '' || $order->user_id === null) {
                continue;
            }

            $known = $plan['legacy_sub_ids'][$subId] ?? null;

            if ($known === null) {
                $plan['legacy_sub_ids'][$subId] = (int) $order->user_id;
            } elseif ($known !== (int) $order->user_id) {
                $conflicts[$subId] = true;
            }
        }

        // Một sub_id ra hai người: không đoán, đơn mới mang mã đó để admin gán tay.
        foreach (array_keys($conflicts) as $subId) {
            unset($plan['legacy_sub_ids'][$subId]);
        }

        $plan['restore_sub_id_conflicts'] = count($conflicts);
    }

    /**
     * @param  iterable<object>  $orders
     * @return array<string, int>
     */
    private function orderLines(iterable $orders): array
    {
        $lines = [];

        foreach ($orders as $order) {
            $lines[$this->orderLine($order)] = 1;
        }

        return $lines;
    }

    private function orderLine(object $order): string
    {
        return ($order->order_id ?? '').'|'.($order->item_id ?? '').'|'.($order->model_id ?? '');
    }

    /**
     * Cặp id cũ -> mới do Nhập khách của dealngon ghi.
     *
     * @return array<string, array{new: int, at: ?string}>
     */
    private function mappings(string $table): array
    {
        return $this->shared->table('import_mappings')
            ->where('source', self::IMPORT_SOURCE)
            ->where('table_name', $table)
            ->get(['old_id', 'new_id', 'created_at'])
            ->mapWithKeys(fn ($m) => [(string) $m->old_id => ['new' => (int) $m->new_id, 'at' => $m->created_at]])
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, mixed>
     */
    private function sharedValues(string $table, array $ids, string $column): array
    {
        $values = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $values += $this->shared->table($table)->whereIn('id', $chunk)->pluck($column, 'id')->all();
        }

        return $values;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    private function sharedRows(string $table, array $ids): array
    {
        $rows = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ($this->shared->table($table)->whereIn('id', $chunk)->get() as $row) {
                $rows[(int) $row->id] = $row;
            }
        }

        return $rows;
    }

    /**
     * Bản chép một khoản tiền của khách này sang DB chung, mang id tài khoản mới. order_id thêm
     * tiền tố TKV-: giữ nguyên là đụng unique với khoản của người khác (đúng lý do phải chép).
     *
     * @return array<string, mixed>
     */
    private function copyFor(object $row, int $userId): array
    {
        $copy = (array) $row;
        unset($copy['id']);
        $copy['user_id'] = $userId;

        if (array_key_exists('affiliate_link_id', $copy)) {
            $copy['affiliate_link_id'] = null;
        }

        if (($copy['order_id'] ?? null) !== null) {
            $copy['order_id'] = self::COPY_PREFIX.$copy['order_id'];
        }

        return $copy;
    }

    /**
     * Cột khác nhau giữa dòng ở đây và dòng ở DB chung, mang giá trị của bên này.
     *
     * @return array<string, mixed>
     */
    private function diff(object $local, object $shared): array
    {
        $changes = [];

        foreach ((array) $local as $column => $value) {
            if (in_array($column, self::COMPARE_SKIP, true) || ! property_exists($shared, $column)) {
                continue;
            }

            if ($this->normalize($value) !== $this->normalize($shared->{$column})) {
                $changes[$column] = $value;
            }
        }

        return $changes;
    }

    /** "5000.00" và "5000" là một số; mốc giờ so theo giây. */
    private function normalize(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            return (string) round((float) $value, 4);
        }

        return (string) $value;
    }

    /**
     * Dòng ở DB chung còn nguyên như lúc nhập (Nhập khách chép cả updated_at của bên này). Không
     * biết lúc nhập là lúc nào thì coi như đã bị sửa — không đè lên thứ không chắc.
     *
     * @param  array{new: int, at: ?string}  $map
     */
    private function untouchedSinceImport(object $shared, array $map): bool
    {
        if ($map['at'] === null) {
            return false;
        }

        return $shared->updated_at === null || Carbon::parse($shared->updated_at)->lte(Carbon::parse($map['at']));
    }

    /**
     * Dòng ở đây được sửa sau lần nhập (bản đã nhập mang updated_at cũ hơn). Không biết lúc nhập
     * hay dòng không có mốc giờ thì coi như chưa sửa: bên này không ghi gì sang, bản dealngon
     * — nơi khách đang dùng — giữ nguyên.
     *
     * @param  array{new: int, at: ?string}  $map
     */
    private function changedHereSinceImport(object $local, array $map): bool
    {
        if ($map['at'] === null || $local->updated_at === null) {
            return false;
        }

        return Carbon::parse($local->updated_at)->gt(Carbon::parse($map['at']));
    }

    /**
     * Đổi một cột trỏ tới users từ id cũ sang id DB chung; id không có trong bảng đổi thì làm như
     * khoá ngoại cũ khi xoá khách (bỏ liên kết hoặc xoá dòng).
     *
     * @param  array<int, int>  $userMap
     */
    private function remap(string $table, string $column, string $onDelete, array $userMap): void
    {
        $query = fn () => $this->local->table($table);
        $wrapped = $this->local->getQueryGrammar()->wrap($column);

        $query()->whereNotNull($column)->update([$column => $this->local->raw("{$wrapped} + ".self::OFFSET)]);

        foreach ($query()->where($column, '>=', self::OFFSET)->distinct()->pluck($column) as $shifted) {
            $old = (int) $shifted - self::OFFSET;

            if (isset($userMap[$old])) {
                $query()->where($column, $shifted)->update([$column => $userMap[$old]]);
            }
        }

        $rest = $query()->where($column, '>=', self::OFFSET);
        $onDelete === 'cascade' ? $rest->delete() : $rest->update([$column => null]);
    }
}
