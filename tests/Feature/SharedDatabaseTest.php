<?php

namespace Tests\Feature;

use App\Models\AffiliateLink;
use App\Models\BlockedIp;
use App\Models\ChatConversation;
use App\Models\Commission;
use App\Models\Concerns\UsesSharedDatabase;
use App\Models\Concerns\UsesSiteDatabase;
use App\Models\LegacySubId;
use App\Models\Setting;
use App\Models\ShopeeOrder;
use App\Models\User;
use App\Services\ChatService;
use App\Services\ShopeeReportImportService;
use App\Support\SiteDatabase;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Tests\TestCase;

/**
 * Dùng chung DB với dealngon (App\Support\SiteDatabase). Test dựng hai DB thật: DB riêng là kết
 * nối sqlite mặc định của bộ test, DB chung là một file sqlite khác ở kết nối "shared".
 */
class SharedDatabaseTest extends TestCase
{
    // Lớp chặn migrate (AppServiceProvider) nghe CommandStarting — bộ test mặc định không phát
    // sự kiện này, production thì có.
    use RefreshDatabase, WithConsoleEvents;

    /**
     * Ghi cố định: RefreshDatabase mặc định đọc lại kết nối mặc định lúc dọn test, mà test ở đây
     * đổi mặc định sang "shared" — nó sẽ rollback nhầm kết nối, bỏ ngỏ transaction của DB riêng.
     */
    protected $connectionsToTransact = ['sqlite'];

    /** Model dùng chung (UsesSharedDatabase) — mọi model khác trong app/Models mang UsesSiteDatabase. */
    private const SHARED_MODELS = [
        'CheckIn', 'Commission', 'PayoutAccount', 'User', 'Withdrawal',
    ];

    private ?string $sharedFile = null;

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->sharedFile !== null) {
            @unlink($this->sharedFile);
        }
    }

    /**
     * Dựng DB chung (đủ bảng như dealngon cần cho các test này) và, khi $enable, bật SHARED_DB
     * y như config/database.php làm: mặc định = shared, dữ liệu riêng ở sqlite.
     */
    private function sharedDatabase(bool $enable = true): void
    {
        $this->sharedFile = tempnam(sys_get_temp_dir(), 'shared-db');

        config(['database.connections.shared' => [
            'driver' => 'sqlite',
            'url' => null,
            'database' => $this->sharedFile,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge('shared');

        Artisan::call('migrate', ['--database' => 'shared']);

        Schema::connection('shared')->create('import_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('source', 30);
            $table->string('table_name', 60);
            $table->string('old_id', 64);
            $table->string('new_id', 64);
            $table->timestamps();
            $table->unique(['source', 'table_name', 'old_id']);
        });

        if ($enable) {
            config(['database.default' => 'shared', 'database.site_connection' => 'sqlite']);
        }
    }

    private function shared(): Connection
    {
        return DB::connection('shared');
    }

    private function local(): Connection
    {
        return DB::connection('sqlite');
    }

    private function order(?int $userId): ShopeeOrder
    {
        return ShopeeOrder::create(['order_id' => 'DON'.random_int(1, 99999), 'item_id' => '1', 'model_id' => '', 'status' => 'pending', 'net_commission' => 0, 'user_id' => $userId]);
    }

    private function cutoverFlag(): ?string
    {
        return $this->local()->table('settings')->where('key', SiteDatabase::CUTOVER_KEY)->value('value');
    }

    private function markCutoverDone(): void
    {
        Setting::set(SiteDatabase::CUTOVER_KEY, now()->toIso8601String());
    }

    // ── Phân loại model ─────────────────────────────────────────────────────────────────────

    /**
     * Thêm model mới mà quên xếp nó vào DB nào là lỗi lặng lẽ: model riêng mà thiếu trait thì
     * bật SHARED_DB nó đọc/ghi thẳng vào DB của dealngon.
     */
    public function test_every_model_is_either_shared_or_site_only(): void
    {
        foreach (File::files(app_path('Models')) as $file) {
            $name = $file->getFilenameWithoutExtension();
            $class = 'App\\Models\\'.$name;
            $traits = class_uses_recursive($class);
            $usesSite = in_array(UsesSiteDatabase::class, $traits, true);
            $usesShared = in_array(UsesSharedDatabase::class, $traits, true);
            $table = (new $class)->getTable();

            $this->assertNotSame($usesSite, $usesShared, "{$class} phải mang ĐÚNG MỘT trong hai: UsesSiteDatabase (dữ liệu riêng trang) hoặc UsesSharedDatabase (dữ liệu chung).");

            if (in_array($name, self::SHARED_MODELS, true)) {
                $this->assertTrue($usesShared, "{$class} là model chung, phải mang UsesSharedDatabase.");
                $this->assertContains($table, SiteDatabase::SHARED_TABLES, "Bảng {$table} của model chung phải nằm trong SiteDatabase::SHARED_TABLES.");
            } else {
                $this->assertTrue($usesSite, "{$class} chưa được xếp: thêm UsesSiteDatabase (dữ liệu riêng trang) hoặc thêm vào SHARED_MODELS của test này.");
                $this->assertNotContains($table, SiteDatabase::SHARED_TABLES, "{$class} mang UsesSiteDatabase nhưng bảng {$table} lại là bảng chung.");
            }
        }
    }

    public function test_switched_off_everything_stays_on_the_default_connection(): void
    {
        $this->assertFalse(SiteDatabase::enabled());
        $this->assertNull((new Setting)->getConnectionName());
        $this->assertSame(config('database.default'), SiteDatabase::localName());
    }

    // ── Bật dùng chung ──────────────────────────────────────────────────────────────────────

    public function test_customer_data_goes_to_the_shared_database_and_site_data_stays_local(): void
    {
        $this->sharedDatabase();

        $user = $this->createUser(['email' => 'khach@example.com']);
        Setting::set('community_url', 'https://zalo.me/g/rieng');
        $this->order($user->id);

        $this->assertSame(1, $this->shared()->table('users')->where('email', 'khach@example.com')->count());
        $this->assertSame(0, $this->local()->table('users')->where('email', 'khach@example.com')->count());

        $this->assertSame(1, $this->local()->table('settings')->where('key', 'community_url')->count());
        $this->assertSame(0, $this->shared()->table('settings')->where('key', 'community_url')->count());

        $this->assertSame(1, $this->local()->table('shopee_orders')->count());
        $this->assertSame(0, $this->shared()->table('shopee_orders')->count());
    }

    public function test_database_validation_rules_check_the_site_database(): void
    {
        $this->sharedDatabase();
        BlockedIp::create(['ip_address' => '1.2.3.4']);

        $validator = Validator::make(['ip' => '1.2.3.4'], ['ip' => [Rule::unique(BlockedIp::class, 'ip_address')]]);

        $this->assertTrue($validator->fails());
    }

    /**
     * affiliate_link_id của commissions trỏ vào affiliate_links CÙNG DB (DB chung). Tra ở DB
     * riêng là ra link của một người khác trùng id.
     */
    public function test_commission_link_is_read_from_the_same_database_as_the_commission(): void
    {
        $this->sharedDatabase();
        $user = $this->createUser();

        $this->shared()->table('affiliate_links')->insert(['id' => 7, 'user_id' => $user->id, 'original_url' => 'https://shopee.vn/a', 'platform' => 'shopee', 'product_name' => 'Bên dealngon', 'created_at' => now(), 'updated_at' => now()]);
        $this->local()->table('affiliate_links')->insert(['id' => 7, 'original_url' => 'https://shopee.vn/b', 'platform' => 'shopee', 'product_name' => 'Của người khác', 'created_at' => now(), 'updated_at' => now()]);
        Commission::create(['user_id' => $user->id, 'affiliate_link_id' => 7, 'amount' => 1000, 'status' => 'approved']);

        $this->assertSame('Bên dealngon', Commission::with('affiliateLink')->first()->affiliateLink->product_name);
    }

    public function test_migrate_without_database_option_runs_on_the_site_database(): void
    {
        $this->sharedDatabase();

        $dir = storage_path('framework/testing/shared-db-migration');
        File::ensureDirectoryExists($dir);
        File::put($dir.'/2099_01_01_000000_create_probe_table.php', <<<'PHP'
            <?php
            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;
            return new class extends Migration {
                public function up(): void { Schema::create('shared_db_probe', fn (Blueprint $t) => $t->id()); }
                public function down(): void { Schema::dropIfExists('shared_db_probe'); }
            };
            PHP);

        try {
            Artisan::call('migrate', ['--path' => $dir, '--realpath' => true]);
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertTrue(Schema::connection('sqlite')->hasTable('shared_db_probe'));
        $this->assertFalse(Schema::connection('shared')->hasTable('shared_db_probe'));
    }

    public function test_web_is_closed_until_cutover_has_run(): void
    {
        $this->sharedDatabase();

        $this->get('/')->assertStatus(503);

        $this->markCutoverDone();

        $this->get('/')->assertOk();
    }

    public function test_admin_pages_count_and_search_across_both_databases(): void
    {
        $this->sharedDatabase();
        $this->markCutoverDone();

        $admin = $this->createAdmin();
        $customer = $this->createUser(['name' => 'Nguyen Thi Khach', 'email' => 'khach@example.com']);
        AffiliateLink::create(['user_id' => $customer->id, 'original_url' => 'https://shopee.vn/x', 'platform' => 'shopee']);
        AffiliateLink::create(['user_id' => $customer->id, 'original_url' => 'https://shopee.vn/y', 'platform' => 'shopee']);
        app(ChatService::class)->sendFromUser($customer, 'Em cần hỗ trợ');

        $this->actingAs($admin)->get('/admin/users?q=khach@example.com')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('users.data.0.links_count', 2));

        $this->actingAs($admin)->get('/admin/chats?q=Khach')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('conversations.data', 1)->where('conversations.data.0.email', 'khach@example.com'));
    }

    public function test_deleting_a_customer_cleans_their_site_rows(): void
    {
        $this->sharedDatabase();
        $user = $this->createUser();
        app(ChatService::class)->sendFromUser($user, 'Xin chào');
        $order = $this->order($user->id);

        User::destroy($user->id);

        $this->assertSame(0, ChatConversation::count());
        $this->assertNull($order->fresh()->user_id);
    }

    /**
     * Mã cũ "u7k2m9" của một khách đã được gộp vào tài khoản A, trong khi tài khoản B của DB chung
     * đang mang đúng mã đó: đơn click TRƯỚC lúc chuyển là của A, từ lúc chuyển là của B.
     */
    public function test_report_import_resolves_old_sub_ids_by_click_time(): void
    {
        $this->sharedDatabase();
        $old = $this->createUser(['sub_id' => 'aaaaaaaaaa']);
        $current = $this->createUser(['sub_id' => 'u7k2m9']);
        LegacySubId::create(['sub_id' => 'u7k2m9', 'user_id' => $old->id]);
        Setting::set(SiteDatabase::CUTOVER_KEY, '2026-09-01T00:00:00+07:00');

        $path = tempnam(sys_get_temp_dir(), 'shopee').'.csv';
        file_put_contents($path, "\xEF\xBB\xBF".file_get_contents(base_path('tests/Fixtures/shopee-report.csv')));
        app(ShopeeReportImportService::class)->import($path);

        // Click 27/08 — link cũ.
        $this->assertSame($old->id, ShopeeOrder::where('order_id', '260827EWCNNXPJ')->value('user_id'));
        // Click 09/09 — sau lúc chuyển.
        $this->assertSame($current->id, ShopeeOrder::where('order_id', '260909JA8XKJ9J')->value('user_id'));
    }

    // ── shared-db:cutover ───────────────────────────────────────────────────────────────────

    /**
     * Web cũ: admin #1, khách X #2, khách Y #3. Nhập khách đã đưa X sang DB chung thành #3 và
     * gộp Y vào tài khoản dealngon #2 (cùng email) — hai id đổi chéo nhau, đổi thẳng một lượt là
     * đè lẫn nhau.
     */
    private function legacySite(): void
    {
        $this->sharedDatabase(enable: false);
        $now = now();
        $importedAt = $now->copy()->subDay();
        $before = $now->copy()->subDays(2);

        foreach ([[1, 'admin@cu.vn', 'admin', 'subadmin00'], [2, 'x@example.com', 'user', 'subxxxxxxx'], [3, 'y@example.com', 'user', 'subyyyyyyy']] as [$id, $email, $role, $sub]) {
            $this->local()->table('users')->insert(['id' => $id, 'name' => $email, 'email' => $email, 'password' => 'x', 'role' => $role, 'sub_id' => $sub, 'created_at' => $before, 'updated_at' => $before]);
        }

        foreach ([[1, 'admin@dealngon.vn', 'admin', 'dnadmin000'], [2, 'y@example.com', 'user', 'dnyyyyyyyy'], [3, 'x@example.com', 'user', 'subxxxxxxx'], [4, 'd4@dealngon.vn', 'user', 'dn44444444']] as [$id, $email, $role, $sub]) {
            $this->shared()->table('users')->insert(['id' => $id, 'name' => $email, 'email' => $email, 'password' => 'x', 'role' => $role, 'sub_id' => $sub, 'created_at' => $before, 'updated_at' => $before]);
        }

        $map = fn (string $table, int $old, int $new) => $this->shared()->table('import_mappings')->insert(['source' => 'legacy', 'table_name' => $table, 'old_id' => (string) $old, 'new_id' => (string) $new, 'created_at' => $importedAt, 'updated_at' => $importedAt]);
        $map('users', 2, 3);
        $map('users', 3, 2);

        // Chat: X và Y mỗi người một hội thoại; admin cũ trả lời X.
        $this->local()->table('chat_conversations')->insert([
            ['id' => 1, 'user_id' => 2, 'created_at' => $before, 'updated_at' => $before],
            ['id' => 2, 'user_id' => 3, 'created_at' => $before, 'updated_at' => $before],
        ]);
        $this->local()->table('chat_messages')->insert([
            ['conversation_id' => 1, 'sender_id' => 2, 'from_admin' => false, 'body' => 'X hỏi', 'created_at' => $before, 'updated_at' => $before],
            ['conversation_id' => 1, 'sender_id' => 1, 'from_admin' => true, 'body' => 'Admin đáp', 'created_at' => $before, 'updated_at' => $before],
        ]);

        // Đơn Shopee của Y — và bản sao Nhập khách đã chép sang DB chung.
        $order = ['order_id' => 'DON1', 'item_id' => '1', 'model_id' => '', 'status' => 'completed', 'net_commission' => 10000, 'user_sub_id' => 'subyyyyyyy', 'created_at' => $before, 'updated_at' => $before];
        $this->local()->table('shopee_orders')->insert($order + ['user_id' => 3]);
        $this->shared()->table('shopee_orders')->insert($order + ['id' => 50, 'user_id' => 2]);
        $map('shopee_orders', 1, 50);

        // Lệnh rút của Y: lúc nhập còn chờ, sau đó admin web cũ đã chi.
        $withdrawal = ['provider' => 'momo', 'account_number' => '0900000000', 'account_name' => 'Y', 'amount' => 50000, 'created_at' => $before];
        $this->local()->table('withdrawals')->insert($withdrawal + ['id' => 1, 'user_id' => 3, 'status' => 'completed', 'completed_at' => $now, 'updated_at' => $now]);
        $this->shared()->table('withdrawals')->insert($withdrawal + ['id' => 40, 'user_id' => 2, 'status' => 'pending', 'updated_at' => $before]);
        $map('withdrawals', 1, 40);

        // Thưởng của X đã nhập, rồi bị thu hồi ở web cũ.
        $this->shared()->table('commissions')->insert(['id' => 30, 'user_id' => 3, 'type' => 'welcome_bonus', 'order_id' => 'WELCOME-2', 'amount' => 5000, 'status' => 'approved', 'created_at' => $before, 'updated_at' => $before]);
        $map('commissions', 9, 30);

        // Thưởng "WELCOME-3" của Y bị Nhập khách ghép vào "WELCOME-3" của khách dealngon #4.
        $this->shared()->table('commissions')->insert(['id' => 31, 'user_id' => 4, 'type' => 'welcome_bonus', 'order_id' => 'WELCOME-3', 'amount' => 5000, 'status' => 'approved', 'created_at' => $before, 'updated_at' => $before]);
        $this->local()->table('commissions')->insert(['id' => 10, 'user_id' => 3, 'type' => 'welcome_bonus', 'order_id' => 'WELCOME-3', 'amount' => 5000, 'status' => 'approved', 'created_at' => $before, 'updated_at' => $before]);
        $map('commissions', 10, 31);

        $this->local()->table('facebook_post_templates')->insert(['name' => 'Mẫu', 'caption' => 'x', 'created_by' => 1, 'created_at' => $before, 'updated_at' => $before]);
    }

    public function test_cutover_preview_changes_nothing(): void
    {
        $this->legacySite();

        $this->artisan('shared-db:cutover')->assertSuccessful();

        $this->assertSame(2, $this->local()->table('chat_conversations')->where('id', 1)->value('user_id'));
        $this->assertSame('pending', $this->shared()->table('withdrawals')->where('id', 40)->value('status'));
        $this->assertNull($this->cutoverFlag());
    }

    public function test_cutover_requires_maintenance_mode(): void
    {
        $this->legacySite();

        $this->artisan('shared-db:cutover', ['--apply' => true])->assertFailed();

        $this->assertNull($this->cutoverFlag());
    }

    public function test_cutover_moves_ids_reconciles_money_and_runs_only_once(): void
    {
        $this->legacySite();
        Setting::set('maintenance_mode', '1');

        $this->artisan('shared-db:cutover', ['--apply' => true])
            ->expectsOutputToContain('đã bị xoá ở web cũ sau lần nhập')
            ->assertSuccessful();

        // Id đổi chéo không đè lẫn nhau.
        $this->assertSame(3, $this->local()->table('chat_conversations')->where('id', 1)->value('user_id'));
        $this->assertSame(2, $this->local()->table('chat_conversations')->where('id', 2)->value('user_id'));
        $this->assertSame(3, $this->local()->table('chat_messages')->where('body', 'X hỏi')->value('sender_id'));
        $this->assertNull($this->local()->table('chat_messages')->where('body', 'Admin đáp')->value('sender_id'));
        $this->assertSame(2, $this->local()->table('shopee_orders')->where('order_id', 'DON1')->value('user_id'));
        $this->assertNull($this->local()->table('facebook_post_templates')->value('created_by'));

        // sub_id cũ của Y (đã gộp vào tài khoản mang mã khác) vẫn tìm ra Y.
        $this->assertSame(2, $this->local()->table('legacy_sub_ids')->where('sub_id', 'subyyyyyyy')->value('user_id'));

        // Tiền: lệnh rút đã chi ở đây được chép sang.
        $this->assertSame('completed', $this->shared()->table('withdrawals')->where('id', 40)->value('status'));

        // Thưởng thu hồi ở web cũ: chỉ báo, không tự xoá.
        $this->assertSame(1, $this->shared()->table('commissions')->where('id', 30)->count());

        // Thưởng bị ghép nhầm: khoản của khách dealngon #4 không bị đụng, Y có khoản riêng.
        $this->assertSame(4, $this->shared()->table('commissions')->where('id', 31)->value('user_id'));
        $copy = $this->shared()->table('commissions')->where('order_id', 'TKV-WELCOME-3')->first();
        $this->assertSame(2, (int) $copy->user_id);
        $this->assertEquals(5000, $copy->amount);
        $this->assertSame((string) $copy->id, $this->shared()->table('import_mappings')->where(['table_name' => 'commissions', 'old_id' => '10'])->value('new_id'));

        // Bản sao đơn ở DB chung được gỡ — từ giờ chỉ trang này xử lý đơn của tài khoản này.
        $this->assertSame(0, $this->shared()->table('shopee_orders')->count());

        $this->assertNotNull($this->cutoverFlag());

        // Chạy lại không đổi id thêm lần nữa.
        $this->artisan('shared-db:cutover', ['--apply' => true])->assertSuccessful();
        $this->assertSame(3, $this->local()->table('chat_conversations')->where('id', 1)->value('user_id'));
    }

    public function test_cutover_refuses_while_a_customer_with_data_is_not_imported(): void
    {
        $this->legacySite();
        Setting::set('maintenance_mode', '1');
        $this->local()->table('users')->insert(['id' => 4, 'name' => 'Z', 'email' => 'z@example.com', 'password' => 'x', 'role' => 'user', 'sub_id' => 'subzzzzzzz', 'created_at' => now(), 'updated_at' => now()]);
        $this->local()->table('chat_conversations')->insert(['id' => 3, 'user_id' => 4, 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('shared-db:cutover', ['--apply' => true])->assertFailed();

        $this->assertSame(2, $this->local()->table('chat_conversations')->where('id', 1)->value('user_id'));
        $this->assertNull($this->cutoverFlag());
    }

    public function test_cutover_refuses_when_dealngon_changed_a_row_that_also_changed_here(): void
    {
        $this->legacySite();
        Setting::set('maintenance_mode', '1');
        // Admin dealngon đã từ chối đúng lệnh rút đó sau lần nhập.
        $this->shared()->table('withdrawals')->where('id', 40)->update(['status' => 'rejected', 'updated_at' => now()]);

        $this->artisan('shared-db:cutover', ['--apply' => true])->assertFailed();

        $this->assertSame('rejected', $this->shared()->table('withdrawals')->where('id', 40)->value('status'));
    }

    public function test_cutover_keeps_dealngon_rows_that_only_changed_there(): void
    {
        $this->legacySite();
        Setting::set('maintenance_mode', '1');
        // Khách đã sang dùng dealngon: lệnh rút còn chờ lúc nhập, ở đây không ai đụng nữa, admin
        // dealngon chi xong. Bản cũ ở đây không được kéo nó về "pending".
        $before = now()->subDays(2);
        $this->local()->table('withdrawals')->where('id', 1)->update(['status' => 'pending', 'completed_at' => null, 'updated_at' => $before]);
        $this->shared()->table('withdrawals')->where('id', 40)->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
        // Đơn của tài khoản này bị nhập báo cáo bên dealngon sau lần nhập khách.
        $this->shared()->table('shopee_orders')->update(['status' => 'cancelled', 'updated_at' => now()]);

        $this->artisan('shared-db:cutover', ['--apply' => true])
            ->expectsOutputToContain('giữ bản dealngon: 1 dòng')
            ->expectsOutputToContain('được cập nhật ở dealngon sau lần nhập')
            ->assertSuccessful();

        $this->assertSame('completed', $this->shared()->table('withdrawals')->where('id', 40)->value('status'));
        $this->assertNotNull($this->cutoverFlag());
    }

    /**
     * Máy cũ mất, trang dựng lại trên máy mới với DB riêng trống và SHARED_DB bật ngay từ đầu:
     * không có id nào để đổi, đơn của tài khoản này lấy lại từ bản Nhập khách ở DB chung.
     */
    public function test_fresh_site_takes_back_its_orders_without_maintenance(): void
    {
        $this->sharedDatabase();
        $at = now()->subMonth();
        $user = fn (int $id, string $sub) => $this->shared()->table('users')->insert(['id' => $id, 'name' => "K{$id}", 'email' => "k{$id}@example.com", 'password' => 'x', 'role' => 'user', 'sub_id' => $sub, 'created_at' => $at, 'updated_at' => $at]);
        $user(7, 'subdealngo');   // khách web cũ bị gộp vào tài khoản dealngon sẵn có
        $user(8, 'subkeptsam');   // khách web cũ giữ nguyên sub_id
        $line = ['item_id' => '1', 'model_id' => '', 'status' => 'completed', 'net_commission' => 10000, 'created_at' => $at, 'updated_at' => $at];
        $this->shared()->table('shopee_orders')->insert([
            ['id' => 50, 'order_id' => 'DON50', 'user_id' => 7, 'user_sub_id' => 'subcuwebcu'] + $line,
            ['id' => 51, 'order_id' => 'DON51', 'user_id' => 8, 'user_sub_id' => 'subkeptsam'] + $line,
            ['id' => 60, 'order_id' => 'DON60', 'user_id' => 7, 'user_sub_id' => 'subdealngo'] + $line, // đơn của chính dealngon
        ]);
        foreach ([['users', 3, 7], ['users', 4, 8], ['shopee_orders', 12, 50], ['shopee_orders', 13, 51]] as [$table, $old, $new]) {
            $this->shared()->table('import_mappings')->insert(['source' => 'legacy', 'table_name' => $table, 'old_id' => (string) $old, 'new_id' => (string) $new, 'created_at' => $at, 'updated_at' => $at]);
        }

        $this->get('/')->assertStatus(503);

        $this->artisan('shared-db:cutover', ['--apply' => true])
            ->expectsOutputToContain('lấy lại 2 dòng đơn')
            ->assertSuccessful();

        $this->assertSame(['DON50', 'DON51'], $this->local()->table('shopee_orders')->orderBy('order_id')->pluck('order_id')->all());
        $this->assertSame(7, (int) $this->local()->table('shopee_orders')->where('order_id', 'DON50')->value('user_id'));
        $this->assertSame([60], $this->shared()->table('shopee_orders')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(7, (int) $this->local()->table('legacy_sub_ids')->where('sub_id', 'subcuwebcu')->value('user_id'));
        $this->assertNotNull($this->cutoverFlag());
    }

    public function test_cash_sync_command_refuses_before_cutover(): void
    {
        $this->sharedDatabase();

        $this->artisan('cashback:sync')->assertFailed();

        $this->markCutoverDone();
        $this->artisan('cashback:sync')->assertSuccessful();
    }

    /** Hàm dọn khi xoá khách và lệnh chuyển cùng đọc một danh sách — bảng nào cũng phải có thật. */
    public function test_every_user_reference_column_exists(): void
    {
        foreach (SiteDatabase::USER_REFERENCES as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} không tồn tại.");
            }
        }

        $this->assertInstanceOf(Model::class, new LegacySubId);
    }
}
