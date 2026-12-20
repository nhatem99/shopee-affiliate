<?php

use App\Http\Controllers\ZaloWebhookController;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\BlockIps;
use App\Http\Middleware\EnsureCustomerAuthEnabled;
use App\Http\Middleware\EnsureSharedDatabaseReady;
use App\Http\Middleware\EnsureUserNotBanned;
use App\Http\Middleware\GeoBlock;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\MaintenanceMode;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TouchLastSeen;
use App\Services\TrackingService;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Webhook Zalo Bot nằm ngoài nhóm web: không CSRF, không session, không GeoBlock,
            // không chế độ bảo trì. Xác thực bằng header secret trong controller.
            Route::post('/webhooks/zalo', ZaloWebhookController::class)
                ->middleware('throttle:120,1')
                ->name('zalo.webhook');

            // Bot đăng nhóm Facebook (đường bot gọi nằm ngoài nhóm web) + trang admin của nó.
            require base_path('routes/facebook-groups.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Đứng TRƯỚC session/đăng nhập: chưa chạy shared-db:cutover thì chưa được đọc gì theo id
        // khách — xem EnsureSharedDatabaseReady.
        $middleware->web(prepend: [
            EnsureSharedDatabaseReady::class,
        ], append: [
            HandleInertiaRequests::class,
            EnsureUserNotBanned::class,
            BlockIps::class,
            GeoBlock::class,
            MaintenanceMode::class,
            TouchLastSeen::class,
        ]);
        $middleware->append(SecurityHeaders::class);
        $middleware->alias([
            'auth.admin' => AdminMiddleware::class,
            'customer.auth.enabled' => EnsureCustomerAuthEnabled::class,
        ]);
        // Chỉ tin cậy Nginx chạy trên CHÍNH VPS này (proxy tới php-fpm qua localhost) —
        // trước đây dùng at: '*' (tin mọi nguồn) khiến bất kỳ ai cũng tự đặt được header
        // X-Forwarded-For để giả IP (ảnh hưởng rate limiting + tracking theo IP sai lệch).
        $middleware->trustProxies(at: ['127.0.0.1', '::1'], headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (ThrottleRequestsException $e) {
            $request = request();
            app(TrackingService::class)->logSecurityEvent('rate_limited', $request, [
                'metadata' => ['path' => $request->path()],
            ]);
        });
    })->create();
