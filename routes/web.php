<?php

use App\Http\Controllers\Admin\ActivityController;
use App\Http\Controllers\Admin\AlertController;
use App\Http\Controllers\Admin\ApiConfigController;
use App\Http\Controllers\Admin\BlockedIpController;
use App\Http\Controllers\Admin\ChatController as AdminChatController;
use App\Http\Controllers\Admin\ConsoleController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\LogController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PromoContentController;
use App\Http\Controllers\Admin\SchedulerController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\ShopeeOrderController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\VoucherButtonConfigController;
use App\Http\Controllers\Admin\WithdrawalController as AdminWithdrawalController;
use App\Http\Controllers\Admin\ZaloBotController;
use App\Http\Controllers\Admin\ZaloNickController;
use App\Http\Controllers\AffiliateController;
use App\Http\Controllers\Auth\AdminLoginController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\CashbackLinkController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\CheckInController;
use App\Http\Controllers\FlashSaleController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrderHistoryController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ShopeeVoucherController;
use App\Http\Controllers\ShortLinkController;
use App\Http\Controllers\TrackingController;
use App\Http\Controllers\VoucherCatalogController;
use App\Http\Controllers\WithdrawalController;
use App\Services\CashbackLeaderboardService;
use App\Services\CashbackService;
use App\Services\MembershipTierService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Home
Route::get('/', [HomeController::class, 'index'])->name('home');

// Auth (guests only)
Route::middleware('guest')->group(function () {
    // /admin/login là lối vào riêng, duy nhất của admin — tách khỏi /login của khách để
    // admin luôn tự vào được (kể cả khi bật "Chế độ bảo trì" hay tắt đăng nhập khách) và không
    // lộ ra menu công khai.
    Route::get('/admin/login', [AdminLoginController::class, 'show'])->name('admin.login');
    Route::post('/admin/login', [AdminLoginController::class, 'store'])->middleware('throttle:login')->name('admin.login.store');

    // Lối vào của KHÁCH — Admin → Cài đặt → "Đăng nhập / Đăng ký cho khách" tắt được cả nhóm
    // (về trang chủ). /login chặn admin, admin dùng /admin/login nên tắt không tự khoá mình.
    // Khi bật "Chế độ bảo trì", các trang này cũng bị chặn như mọi trang khác của khách.
    Route::middleware('customer.auth.enabled')->group(function () {
        Route::get('/login', [LoginController::class, 'show'])->name('login');
        Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login');
        Route::get('/register', [RegisterController::class, 'show'])->name('register');
        Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:register');
        Route::get('/auth/google/redirect', [GoogleController::class, 'redirect'])->name('google.redirect');
        Route::get('/auth/google/callback', [GoogleController::class, 'callback'])->name('google.callback');
    });
});

Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');
// Thoát chế độ "xem như khách" của admin — chỉ cần auth vì lúc này phiên đang là khách, không
// qua được auth.admin; ImpersonationService tự kiểm tra id admin lưu trong session.
Route::post('/impersonate/leave', [ImpersonationController::class, 'stop'])->middleware('auth')->name('impersonate.leave');

// Hai route POST bên dưới trả Inertia::render thẳng từ POST, nên sau lần quét đầu URL của trang
// chính là URL POST đó. Từ đó, lỗi trả bằng back() (kể cả ValidationException của validate())
// đi vòng: POST → GET chính URL này → về /, và flash `errors` bị tiêu ở hop giữa — trang chủ
// hiện "thành công" trống, khách tưởng nút Dán chết. reflash() giữ flash sống thêm đúng một hop.
$redirectHomeKeepingFlash = function (Request $request) {
    $request->session()->reflash();

    return redirect()->route('home');
};

// Affiliate scan (throttled, open to all)
// GET fallback: redirect home if user refreshes after a scan
Route::get('/affiliate/scan', $redirectHomeKeepingFlash);
Route::post('/affiliate/scan', [AffiliateController::class, 'scan'])
    ->middleware('throttle:affiliate-scan')
    ->name('affiliate.scan');

// Web tắt lấy mã (CashbackLinkService::voucherToolEnabled): dán link Shopee → link hoàn tiền mang
// mã khách, khách vãng lai nhận link không mã. Lưới GET như /voucher/resolve bên dưới.
Route::get('/link-hoan-tien', $redirectHomeKeepingFlash);
Route::post('/link-hoan-tien', [CashbackLinkController::class, 'store'])
    ->middleware('throttle:affiliate-scan')
    ->name('cashback.link');

// tietkiemvi.com public voucher tool — no auth required
// GET fallback: redirect home if user refreshes after a resolve
Route::get('/voucher/resolve', $redirectHomeKeepingFlash);
Route::post('/voucher/resolve', [ShopeeVoucherController::class, 'resolve'])
    ->middleware('throttle:affiliate-scan')
    ->name('voucher.resolve');

// Short-link cloaking cho link affiliate: /go/{code} -> 302 -> link Shopee thật (mmp_pid của mình)
Route::post('/voucher/shorten', [ShortLinkController::class, 'store'])
    ->middleware('throttle:affiliate-scan')
    ->name('voucher.shorten');
Route::get('/go/{code}', [ShortLinkController::class, 'redirect'])->name('go');
// Chế độ mã YTB, bước 1: khách tự mở link YouTube của ganma (302 nguyên bản) để Shopee ghi
// nhận mã trên máy khách, rồi mới bấm Facebook/Mua ngay — xem ShortLinkController::activateYoutube.
Route::get('/ytb/{ref}', [ShortLinkController::class, 'activateYoutube'])->name('voucher.ytb');

// Theo dõi hành vi frontend (copy mã...), mở cho khách, chung throttle chống spam
Route::post('/track/event', [TrackingController::class, 'store'])
    ->middleware('throttle:affiliate-scan')
    ->name('track.event');

// Giải thích hoàn tiền — trang riêng để thanh điều hướng dưới và bài đăng trỏ tới được.
// Chương trình chưa bật (tỉ lệ = 0) thì không có gì để giải thích: đá về trang chủ thay vì
// hiện một trang nói về thứ hệ thống đang không trả đồng nào.
Route::get('/hoan-tien', function (Request $request, CashbackService $cashback, CashbackLeaderboardService $leaderboard, MembershipTierService $tiers) {
    abort_if($cashback->rate() <= 0, 404);

    return Inertia::render('Cashback', [
        'leaderboard' => $leaderboard->forMonth($request->user()),
        'membershipTiers' => $tiers->enabled() ? $tiers->publicTiers($request->user()) : null,
    ]);
})->name('cashback.info');

// Huong dan lay ma — trang cong khai, co URL rieng de dan vao bai dang Facebook/Zalo.
Route::get('/huong-dan', [GuideController::class, 'index'])->name('guide');

// Kho ma giam gia toan san — trang cong khai, khach xem ma khong can dan link san pham.
// Khong dat duoi 'auth': day la trang di SEO, phai mo cho ca khach vang lai va bo tim kiem.
Route::get('/ma-giam-gia', [VoucherCatalogController::class, 'index'])->name('vouchers.catalog');
// Nguon du lieu cho cuon vo tan. Throttle rong tay hon 'affiliate-scan' vi day chi la doc
// DB, khong goi sang ben thu ba — nhung van co tran de khong ai keo het bang bang mot vong lap.
Route::get('/api/vouchers', [VoucherCatalogController::class, 'feed'])
    ->middleware('throttle:60,1')
    ->name('vouchers.catalog.feed');

// Flash Sale toan san — cung mot kieu voi /ma-giam-gia: trang cong khai, khong can dan link.
Route::get('/flashsale', [FlashSaleController::class, 'index'])->name('flashsale.catalog');
Route::get('/api/flashsale', [FlashSaleController::class, 'feed'])
    ->middleware('throttle:60,1')
    ->name('flashsale.catalog.feed');

// Blog
Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');

// Authenticated user routes
Route::middleware('auth')->group(function () {
    Route::get('/history', [AffiliateController::class, 'history'])->name('history');
    // Lich su tung don mua kem so tien hoan cua don do.
    Route::get('/don-hang', [OrderHistoryController::class, 'index'])->name('orders');
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile');
    Route::patch('/profile', [ProfileController::class, 'updateProfile'])->name('profile.update');
    Route::get('/profile/thong-tin', [ProfileController::class, 'info'])->name('profile.info');
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar'])->name('profile.avatar');
    Route::delete('/profile/avatar', [ProfileController::class, 'destroyAvatar'])->name('profile.avatar.destroy');
    Route::post('/profile/payout', [ProfileController::class, 'storePayoutAccount'])->name('profile.payout');
    Route::get('/profile/mat-khau', [ProfileController::class, 'password'])->name('profile.password.edit');
    Route::post('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:login')->name('profile.password');
    Route::post('/withdrawals', [WithdrawalController::class, 'store'])->middleware('throttle:withdrawals')->name('withdrawals.store');
    Route::get('/vi/lich-su', [ProfileController::class, 'walletHistory'])->name('wallet.history');
    // Chat hỗ trợ với admin. Poll bằng chính route index (router.reload only:['messages']) nên
    // không có route "lấy tin mới" riêng — xem ChatService.
    Route::get('/ho-tro', [ChatController::class, 'index'])->name('support');
    Route::post('/ho-tro/gui', [ChatController::class, 'store'])->middleware('throttle:chat')->name('support.send');
    // Điểm danh nhận quà hằng ngày — thẻ nằm trên trang chủ, bấm xong quay về chính trang đó.
    // Throttle theo user chứ không theo IP: cả nhà dùng chung một mạng là chung một IP.
    Route::post('/diem-danh', [CheckInController::class, 'store'])
        ->middleware('throttle:checkin')
        ->name('checkin.store');
    Route::get('/thong-bao', [NotificationController::class, 'index'])->name('notifications');
    Route::post('/thong-bao/doc-het', [NotificationController::class, 'readAll'])->name('notifications.readAll');
    Route::post('/thong-bao/{id}/doc', [NotificationController::class, 'read'])->name('notifications.read');
});

// Admin routes
Route::middleware(['auth', 'auth.admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    // Chuông + badge "khách đang chờ" (tin nhắn chưa trả lời, lệnh rút chưa duyệt), AdminLayout
    // gọi lại mỗi 30 giây. Là JSON chứ không phải partial reload của Inertia: reload chạy LẠI
    // controller của trang đang mở, tức mở /admin/dashboard là cứ 30 giây chạy lại toàn bộ thống
    // kê chỉ để lấy mấy con số.
    Route::get('/alerts', [AlertController::class, 'index'])->name('alerts');
    Route::get('/activities', [ActivityController::class, 'index'])->name('activities');
    Route::get('/activities/export', [ActivityController::class, 'export'])->name('activities.export');
    Route::post('/activities/prune-bots', [ActivityController::class, 'pruneBots'])->name('activities.prune-bots');
    Route::get('/orders', [OrderController::class, 'index'])->name('orders');
    Route::patch('/orders/{commission}', [OrderController::class, 'update'])->name('orders.update');
    Route::get('/shopee-orders', [ShopeeOrderController::class, 'index'])->name('shopee-orders');
    Route::post('/shopee-orders/import', [ShopeeOrderController::class, 'import'])->name('shopee-orders.import');
    Route::get('/api-config', [ApiConfigController::class, 'index'])->name('api-config');
    Route::post('/api-config', [ApiConfigController::class, 'store'])->name('api-config.store');
    Route::post('/api-config/{config}/test', [ApiConfigController::class, 'test'])->name('api-config.test');
    Route::get('/api-config/{config}/facebook-posts', [ApiConfigController::class, 'facebookPosts'])->name('api-config.facebook-posts');
    Route::post('/api-config/{config}/probe-comment', [ApiConfigController::class, 'probeComment'])->name('api-config.probe-comment');
    Route::delete('/api-config/{config}/probe-comment', [ApiConfigController::class, 'deleteProbeComment'])->name('api-config.probe-comment.delete');
    Route::get('/withdrawals', [AdminWithdrawalController::class, 'index'])->name('withdrawals');
    Route::patch('/withdrawals/{withdrawal}', [AdminWithdrawalController::class, 'update'])->name('withdrawals.update');
    // Quan ly tai khoan khach: tim kiem, sua thong tin, doi quyen, dat lai mat khau, khoa/mo.
    Route::get('/users', [AdminUserController::class, 'index'])->name('users');
    Route::patch('/users/{user}', [AdminUserController::class, 'update'])->name('users.update');
    Route::patch('/users/{user}/role', [AdminUserController::class, 'updateRole'])->name('users.role');
    Route::post('/users/{user}/password', [AdminUserController::class, 'resetPassword'])->name('users.password');
    Route::post('/users/{user}/ban', [AdminUserController::class, 'ban'])->name('users.ban');
    Route::delete('/users/{user}/ban', [AdminUserController::class, 'unban'])->name('users.unban');
    // Admin nhảy vào tài khoản khách để xem đúng những gì khách thấy. Lối thoát là /impersonate/leave ở trên, cạnh /logout.
    Route::post('/users/{user}/impersonate', [ImpersonationController::class, 'start'])->name('users.impersonate');
    // Hộp thư hỗ trợ: khách nhắn ở /ho-tro, admin đọc và trả lời ở đây.
    Route::get('/chats', [AdminChatController::class, 'index'])->name('chats');
    Route::get('/chats/{conversation}', [AdminChatController::class, 'show'])->name('chats.show');
    Route::post('/chats/{conversation}/reply', [AdminChatController::class, 'reply'])->middleware('throttle:chat')->name('chats.reply');
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('/settings/guide-video', [SettingsController::class, 'updateGuideVideo'])->name('settings.guide-video');
    Route::delete('/settings/guide-video', [SettingsController::class, 'destroyGuideVideo'])->name('settings.guide-video.destroy');
    // Kho mẫu bài đăng để admin copy đi giới thiệu web (nhóm Facebook, Zalo, TikTok...).
    Route::get('/promo', [PromoContentController::class, 'index'])->name('promo');
    Route::post('/promo', [PromoContentController::class, 'update'])->name('promo.update');
    Route::get('/blocked-ips', [BlockedIpController::class, 'index'])->name('blocked-ips');
    Route::post('/blocked-ips', [BlockedIpController::class, 'store'])->name('blocked-ips.store');
    Route::delete('/blocked-ips/{blockedIp}', [BlockedIpController::class, 'destroy'])->name('blocked-ips.destroy');
    Route::get('/zalo-bot', [ZaloBotController::class, 'index'])->name('zalo-bot');
    Route::post('/zalo-bot/token', [ZaloBotController::class, 'saveToken'])->name('zalo-bot.token');
    Route::post('/zalo-bot/admins', [ZaloBotController::class, 'saveAdmins'])->name('zalo-bot.admins');
    Route::post('/zalo-bot/test', [ZaloBotController::class, 'sendTest'])->name('zalo-bot.test');
    Route::post('/zalo-bot/webhook', [ZaloBotController::class, 'setWebhook'])->name('zalo-bot.webhook');
    Route::delete('/zalo-bot/webhook', [ZaloBotController::class, 'deleteWebhook'])->name('zalo-bot.webhook.delete');
    // Nick Zalo cá nhân trả link trong nhóm: xem đăng nhập chưa, quét QR ngay trên web — khỏi SSH.
    Route::get('/zalo-nick', [ZaloNickController::class, 'index'])->name('zalo-nick');
    Route::get('/zalo-nick/status', [ZaloNickController::class, 'status'])->name('zalo-nick.status');
    Route::post('/zalo-nick/relogin', [ZaloNickController::class, 'relogin'])->name('zalo-nick.relogin');
    // Xem log lỗi production ngay trên web thay vì phải SSH lên server đọc storage/logs.
    Route::get('/logs', [LogController::class, 'index'])->name('logs');
    // Scheduler: cron có chạy không, job nào chạy lúc nào, bấm chạy ngay — cũng để khỏi SSH.
    Route::get('/scheduler', [SchedulerController::class, 'index'])->name('scheduler');
    Route::post('/scheduler/run', [SchedulerController::class, 'run'])->name('scheduler.run');
    Route::post('/scheduler/reel-caption-probe', [SchedulerController::class, 'probeReelCaption'])->name('scheduler.reel-probe');
    Route::post('/scheduler/reel-caption-restore', [SchedulerController::class, 'restoreReelCaption'])->name('scheduler.reel-restore');
    // Dán lệnh artisan chạy ngay trên web (chỉ lệnh trong danh sách cho phép) — cũng để khỏi SSH.
    Route::get('/console', [ConsoleController::class, 'index'])->name('console');
    Route::post('/console/run', [ConsoleController::class, 'run'])->name('console.run');
    Route::get('/voucher-buttons', [VoucherButtonConfigController::class, 'index'])->name('voucher-buttons');
    Route::patch('/voucher-buttons/{voucherButtonConfig}', [VoucherButtonConfigController::class, 'update'])->name('voucher-buttons.update');
});
