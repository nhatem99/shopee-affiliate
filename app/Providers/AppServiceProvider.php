<?php

namespace App\Providers;

use App\Listeners\ScheduledTaskRecorder;
use App\Support\SiteDatabase;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        RateLimiter::for('affiliate-scan', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // Khoá theo email+IP (không chỉ IP) để tránh khoá nhầm cả dãy IP dùng chung NAT
        // khi chỉ một người gõ sai mật khẩu của chính mình.
        RateLimiter::for('login', function (Request $request) {
            $key = Str::lower((string) $request->input('email')).'|'.$request->ip();

            return Limit::perMinute(5)->by($key);
        });

        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        RateLimiter::for('withdrawals', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // Điểm danh. Mỗi ngày chỉ ăn thật được 1 lượt (unique trong DB), nên giới hạn này chỉ để
        // chặn kiểu dội request vào vòng bốc quà. Khoá theo user: cả nhà dùng chung một IP là
        // chuyện bình thường, khoá theo IP là người này bấm xong người kia mất lượt.
        RateLimiter::for('checkin', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // Chat hỗ trợ. Rộng tay hơn mấy cái trên vì gõ nhiều dòng ngắn liên tiếp là cách người
        // ta nhắn tin bình thường, nhưng vẫn đủ chặn kiểu dội hàng trăm dòng vào hộp thư admin.
        RateLimiter::for('chat', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });

        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // Ghi lịch sử chạy của mọi job theo lịch vào scheduled_task_runs (xem /admin/scheduler).
        // Một instance dùng chung cho cả ba event để nối được starting → finished của cùng job.
        $recorder = new ScheduledTaskRecorder;
        Event::listen(ScheduledTaskStarting::class, [$recorder, 'starting']);
        Event::listen(ScheduledTaskFinished::class, [$recorder, 'finished']);
        Event::listen(ScheduledTaskFailed::class, [$recorder, 'failed']);

        // Dùng chung DB với dealngon: kết nối mặc định là DB của dealngon, nên migrate / db:seed /
        // db:wipe... không ghi --database sẽ chạy vào DB riêng của trang. Cấu trúc bảng chung do
        // migration bên dealngon quyết; bên này mà migrate:fresh nhầm vào đó là mất sạch khách
        // của cả hai trang. (Tài khoản MySQL của DB chung cũng không nên có quyền ALTER/DROP.)
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (! SiteDatabase::enabled() || $event->command === null) {
                return;
            }

            if (! Str::startsWith($event->command, ['migrate', 'db:', 'schema:'])) {
                return;
            }

            if (! $event->input->hasParameterOption('--database')) {
                DB::setDefaultConnection(SiteDatabase::localName());
            }
        });
    }
}
