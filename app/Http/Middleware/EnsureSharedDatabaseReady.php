<?php

namespace App\Http\Middleware;

use App\Support\SiteDatabase;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Đã bật SHARED_DB mà chưa chạy shared-db:cutover thì đóng web: các bảng riêng (chat, đơn
 * Shopee, link) còn mang id khách CŨ, mà id cũ giờ là một người khác trong DB chung — mở web là
 * khách thấy hội thoại, đơn hàng của người khác.
 */
class EnsureSharedDatabaseReady
{
    public function handle(Request $request, Closure $next): Response
    {
        if (SiteDatabase::awaitingCutover()) {
            abort(503, 'Hệ thống đang chuyển dữ liệu, vui lòng quay lại sau ít phút.');
        }

        return $next($request);
    }
}
