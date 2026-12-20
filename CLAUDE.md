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

### Chạy chung VPS với dealngon (từ 12/2026)

VPS cũ (`103.74.100.15`) đã ngừng; tietkiemvi chạy trên VPS dealngon `103.69.97.154`, cạnh `/var/www/zalobot`:

| | |
|---|---|
| App | `/var/www/tietkiemvi.com`, nginx `sites-available/tietkiemvi.com`, PHP-FPM 8.4 dùng chung |
| DB riêng | MySQL `tietkiemvi`, tài khoản `tietkiemvi` |
| DB chung | DB của dealngon, tài khoản `tietkiemvi_chung` (chỉ `SELECT, INSERT, UPDATE, DELETE`) |
| Nền | supervisor `tietkiemvi-queue`, cron `/etc/cron.d/tietkiemvi` (`schedule:run` bằng www-data) |
| Deploy | merge vào `main` → CI xanh → `deploy.yml` SSH bằng khoá bị ép chạy `/root/update-tietkiemvi.sh` (bản gốc ở `deploy/vps/`) |

Cài lần đầu: chép `deploy/vps/setup-tietkiemvi.sh` lên VPS rồi `bash /root/setup-tietkiemvi.sh` (root). Script hỏi
thêm deploy key đọc repo, tạo DB + tài khoản MySQL, ghi `.env` (`SHARED_DB=true`), migrate, chạy
`shared-db:cutover` chế độ **trang mới** (DB riêng chưa có khách: lấy lại đơn Shopee của tài khoản này từ
bản Nhập khách ở DB chung, dựng `legacy_sub_ids`, không cần bảo trì), nginx + certbot, queue, cron, và in
khoá riêng để đặt vào secret `VPS_SSH_KEY` (`VPS_HOST=103.69.97.154`, `VPS_USER=root`). Sau đó, ở Admin:
nhập lại Cấu hình API + Cài đặt (dữ liệu trên máy cũ mất), nhập báo cáo Shopee mới nhất, `cashback:sync`.

Trang đang chạy có khách ở DB riêng (không phải trang mới) thì `shared-db:cutover` đổi id khách theo
`import_mappings`, khớp tiền (chỉ bên này sửa sau lần nhập → chép sang; chỉ dealngon sửa → giữ bản dealngon;
cả hai cùng sửa → chặn), và đòi bảo trì.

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
