<?php

namespace App\Models;

use App\Models\Concerns\UsesSiteDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * sub_id cũ của khách trang này -> id tài khoản trong DB chung với dealngon. shared-db:cutover
 * ghi, ShopeeReportImportService đọc cho đơn click TRƯỚC lúc chuyển — xem migration
 * prepare_for_shared_database.
 */
#[Fillable(['sub_id', 'user_id'])]
class LegacySubId extends Model
{
    use UsesSiteDatabase;
}
