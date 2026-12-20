# Shopee Affiliate Platform

Nền tảng tạo affiliate link Shopee, xây dựng bằng **Laravel 13 + Vue 3 (Inertia.js)**.

---

## Tech Stack

| Layer | Technology |
|-------|-----------|
| Backend | Laravel 13, PHP 8.3+, SQLite (dev) |
| Frontend | Vue 3, Inertia.js, Pinia 3, Tailwind CSS 4 |
| Build | Vite 8 |
| Auth | Laravel Sanctum + Spatie Permission (RBAC) |
| Testing | PHPUnit 12.5 |

---

## Commands

### Development

```bash
composer dev            # Start Laravel + Queue + Vite concurrently (recommended)
php artisan serve       # Only HTTP server (port 8000)
npm run dev             # Only Vite HMR dev server
composer setup          # First-time: install deps, key:generate, migrate, build
```

### Database

```bash
php artisan migrate
php artisan migrate:fresh --seed
php artisan db:seed --class=AdminUserSeeder
php artisan db:seed --class=ApiConfigSeeder
php artisan tinker
```

### Testing

```bash
composer test                           # All tests
php artisan test                        # Verbose
php artisan test --filter=ClassName
php artisan test --coverage
```

### Code Quality

```bash
./vendor/bin/pint                       # Format all PHP files
./vendor/bin/pint --test                # Dry-run check only
./vendor/bin/pint app/Http/Controllers  # Format specific path
```

### Build

```bash
npm run build           # Production Vite build → public/build/
```

---

## Architecture

### Backend Layout

```
app/
├── Http/
│   ├── Controllers/
│   │   ├── AffiliateController.php       ← scan URL + history
│   │   ├── Admin/
│   │   │   ├── DashboardController.php   ← stats aggregation
│   │   │   ├── OrderController.php       ← commission CRUD
│   │   │   └── ApiConfigController.php   ← API credentials
│   │   └── Auth/                         ← Login, Register, OTP
│   └── Middleware/
│       └── AdminMiddleware.php
├── Models/
│   ├── User.php            HasRoles (Spatie), wallet_balance
│   ├── AffiliateLink.php   original_url → affiliate_url, platform, product_*
│   ├── Commission.php      amount, status (pending/approved/paid)
│   ├── Voucher.php         code, discount_type, discount_value
│   └── ApiConfig.php       provider, credentials (JSON), is_active
└── Services/               ← all business logic lives here
    ├── ShopeeApiService.php          (155 lines) HMAC-SHA256 auth
    ├── AffiliateScanOrchestrator.php (119 lines) full scan workflow
    ├── UrlValidationService.php      (62 lines)  platform detection
    └── AccessTradeService.php        (59 lines)  link generation
```

### Frontend Layout

```
resources/js/
├── app.js                  ← Vue + Pinia + Inertia bootstrap
├── Pages/
│   ├── Home.vue            ← URL scanner input (public)
│   ├── History.vue         ← scan history (auth)
│   ├── Result.vue          ← scan result display
│   ├── Auth/               ← Login.vue, Register.vue
│   └── Admin/              ← Dashboard.vue, Orders.vue, ApiConfig.vue
├── Components/
│   ├── BottomNav.vue
│   ├── CouponTicket.vue
│   ├── LoadingSkeleton.vue
│   └── SavingsSummary.vue
├── Layouts/
│   ├── AppLayout.vue       ← main user layout
│   └── AdminLayout.vue     ← admin panel layout
└── Stores/
    ├── useAffiliateStore.js
    ├── useAuthStore.js
    └── useAdminStore.js
```

### Routes

| Path | Middleware | Handler |
|------|-----------|---------|
| `GET /` | — | Home scanner |
| `POST /affiliate/scan` | throttle:affiliate-scan | Scan URL → affiliate link |
| `POST /link-hoan-tien` | throttle:affiliate-scan | Ô dán link khi TẮT "Lấy mã giảm giá trên web" (mặc định từ 17/10/2026): link `s.shopee.vn/an_redir` sub_id `CB-<mã khách>---`, khách vãng lai `CB` — CashbackLinkService. `/voucher/resolve`, `/voucher/shorten`, `/huong-dan` chỉ chạy khi bật |
| `GET /history` | auth | User scan history |
| `GET /admin/dashboard` | auth, admin | Admin stats |
| `GET/PATCH /admin/orders` | auth, admin | Commission management |
| `GET/POST /admin/api-config` | auth, admin | API credentials |
| `/login`, `/register` | guest | Auth pages |
| `/auth/otp/*` | guest | OTP verification |

---

## Database Schema

| Table | Key Columns |
|-------|------------|
| `users` | name, email, phone, otp_code, otp_expires_at, wallet_balance |
| `affiliate_links` | user_id, original_url, affiliate_url, platform, product_name, product_image, product_price |
| `vouchers` | affiliate_link_id, code, discount_type, discount_value, expires_at |
| `commissions` | user_id, affiliate_link_id, amount, status (pending/approved/paid) |
| `api_configs` | provider (shopee/accesstrade), credentials (JSON), is_active |

---

## Dùng chung DB với dealngon (`SHARED_DB=true`)

Bật công tắc thì một khách là một tài khoản, một ví trên cả tietkiemvi lẫn dealngon. Kết nối mặc định
khi đó là DB MySQL của dealngon (kết nối `shared`, biến `SHARED_DB_*`); `DB_*` vẫn là DB riêng của
trang. Tắt (mặc định, và khi chạy test) thì mọi thứ chạy trên một DB như trước. Lõi: `App\Support\SiteDatabase`.

| DB chung (dealngon) — model mang `UsesSharedDatabase` | DB riêng — model mang `UsesSiteDatabase` |
|---|---|
| `users`, `commissions`, `withdrawals`, `payout_accounts`, `check_ins`, `notifications`, bảng phân quyền Spatie, `password_reset_tokens` | `settings`, `api_configs` (tài khoản affiliate riêng), `affiliate_links`/`vouchers`, `short_links`, `voucher_refs`, `voucher_offers`, `flash_sale_items` (claim_url mang mmp_pid riêng), `facebook_*`, `zalo_*`, `chat_*`, `shopee_orders` (đơn của tài khoản affiliate trang này), `user_activities`, `legacy_sub_ids`, session/cache/queue |

Quy tắc khi viết code:
- Model mới phải mang đúng một trong hai trait — `SharedDatabaseTest` bắt lỗi quên.
- Truy vấn thô vào bảng riêng: `SiteDatabase::table()` / `SiteDatabase::transaction()`, không `DB::` trơn (đó là DB dealngon).
  Luật validate: `Rule::exists(Model::class, …)` / `Rule::unique(Model::class, …)`, không ghi tên bảng.
- Không `whereHas` / `withCount` / `join` giữa model chung và model riêng (subquery chạy trên kết nối
  của một bên, đọc nhầm bảng cùng tên ở DB kia) — tra id trước rồi `whereIn`.
- Bảng riêng không có khoá ngoại sang `users`; danh sách cột trỏ tới khách ở `SiteDatabase::USER_REFERENCES`
  (dọn khi xoá khách + đổi id lúc chuyển). Thêm cột như vậy thì thêm vào đó.
- Cấu trúc bảng chung do migration bên **dealngon** quyết. Bật SHARED_DB thì `migrate`/`db:*` tự chạy vào DB
  riêng. dealngon chỉ được THÊM cột có mặc định/cho phép trống vào bảng chung; `php artisan shared-db:check`
  so cột hai bên, chạy lại mỗi khi dealngon đổi bảng chung.
- Không chạy ở đây (dealngon lo): `tiers:refresh` (tự bỏ qua), `users:notify-dealngon` (từ chối).
- Đơn Shopee của trang này chỉ trang này xử lý (`CashbackService::sync` đọc `shopee_orders` riêng, ghi
  `commissions` chung). Đơn click trước lúc chuyển tra sub_id cũ trong `legacy_sub_ids`.

### Các bước chuyển (một lần)

Phần chạy trên VPS này đã gói trong workflow **Shared DB (dealngon)** (`.github/workflows/shared-db.yml`, chạy tay,
bước `key` → `tunnel` → `preview` → `cutover`; mật khẩu MySQL ở secret `SHARED_DB_PASSWORD`). Phần bên VPS
dealngon (user MySQL, user `dbtunnel`) phải làm tay — khoá deploy bên đó chỉ chạy `update.sh`.

1. **VPS dealngon** (`103.69.97.154`): tạo user MySQL riêng cho tietkiemvi chỉ có `SELECT, INSERT, UPDATE,
   DELETE` trên DB của dealngon. Không mở 3306 ra ngoài: từ VPS tietkiemvi mở đường hầm SSH bằng khoá riêng
   (`authorized_keys` bên dealngon: `restrict,port-forwarding,permitopen="127.0.0.1:3306"`), ví dụ
   `ssh -N -L 127.0.0.1:3307:127.0.0.1:3306 …` chạy bằng systemd/autossh.
2. Backup cả hai DB (mysqldump). Sau bước 6 không quay lại được bằng cách tắt công tắc — id ở DB riêng đã đổi.
3. Deploy nhánh này lên tietkiemvi; thêm `SHARED_DB_*` vào `.env` (vẫn `SHARED_DB=false`),
   `php artisan config:cache`, rồi `php artisan shared-db:check` phải xanh.
4. Bật bảo trì tietkiemvi (Admin → Cài đặt).
5. Xuất khách lần cuối (`tools/export-customers.php` của repo dealngon, chạy ở đây) → dealngon Admin → Nhập khách.
   Khách đã được nhập sang dealngon từ 10/2026 (đang dùng tài khoản bên đó): lần này chỉ thêm phần phát sinh
   sau đó, nhập lại không nhân đôi (`import_mappings`).
6. `php artisan shared-db:cutover` (xem trước) → xử lý các mục chặn → `php artisan shared-db:cutover --apply`.
   Khoản tiền đã nhập mà hai bên lệch nhau: chỉ bên này sửa sau lần nhập → chép sang; chỉ dealngon sửa → giữ bản
   dealngon; cả hai cùng sửa → chặn, sửa tay.
7. `.env`: `SHARED_DB=true` → `php artisan config:cache` → `php artisan queue:restart`.
8. Nếu bước 6 báo đơn được cập nhật ở dealngon sau lần nhập: nhập báo cáo Shopee mới nhất của tài khoản trang
   này ở `/admin/shopee-orders` trước. Rồi `php artisan cashback:sync` (hoa hồng theo đơn Shopee vào ví chung).
9. Đăng nhập admin bằng tài khoản admin **của dealngon** (admin cũ ở đây không được chuyển), kiểm tra,
   cân nhắc tắt "Mời khách sang dealngon" và bật lại đăng nhập khách (đang tắt từ 22/10/2026), rồi tắt bảo trì. Từ đây không dùng Nhập khách cho trang này nữa.

---

## Key Conventions

- **Services handle all logic** — controllers only call services, no business logic in controllers
- **Inertia for all pages** — no separate JSON API; use `Inertia::render()` and `router.post()` on frontend
- **Pinia stores** — one store per domain (affiliate, auth, admin); no Vuex
- **Tailwind utility-first** — no custom CSS except `resources/css/app.css` root entry
- **PHP PSR-12** via Laravel Pint — run pint before committing PHP files
- **Migrations reversible** — always implement `down()` method
- **Sanctum + Spatie** — user roles: `user` (default), `admin`

---

## Environment Variables

```env
# Shopee API (stored in api_configs table, NOT .env in production)
SHOPEE_APP_ID=
SHOPEE_APP_SECRET=
SHOPEE_PARTNER_ID=

# AccessTrade
ACCESS_TRADE_API_KEY=

# Database (local = sqlite, prod = mysql)
DB_CONNECTION=sqlite

# App
APP_URL=http://localhost:8000
APP_ENV=local
APP_DEBUG=true
```

Admin credentials: seeded via `database/seeders/AdminUserSeeder.php`.

---

## External APIs

### Shopee API
- Auth: HMAC-SHA256 signature with timestamp + partner_id + path
- Credentials managed via `ApiConfig` model (admin can update via `/admin/api-config`)
- Service: `app/Services/ShopeeApiService.php`

### AccessTrade API
- Generates affiliate commission links
- Service: `app/Services/AccessTradeService.php`

### Supported Platforms (UrlValidationService)
- Shopee, Lazada, Tiki, TikTok Shop
