<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chuẩn bị DB riêng cho chế độ dùng chung DB với dealngon (App\Support\SiteDatabase).
 *
 * Migration này chỉ chạy ở DB RIÊNG: bật SHARED_DB thì migrate tự chạy vào DB riêng
 * (AppServiceProvider), bảng chung do migration bên dealngon quyết.
 *
 * 1. Bỏ khoá ngoại sang users ở các bảng riêng: users sẽ ở DB khác, giữ khoá ngoại là mọi lần
 *    ghi id khách của DB chung vào đây đều vỡ. Việc cascade/nullOnDelete chuyển sang
 *    SiteDatabase::forgetUser() (gọi khi xoá User).
 * 2. legacy_sub_ids: sub_id cũ của khách trang này -> id tài khoản trong DB chung, do
 *    shared-db:cutover ghi. Khách được gộp vào tài khoản dealngon sẵn có (cùng email) thì mang
 *    sub_id của tài khoản đó — đơn của link cũ (click trước lúc chuyển) về muộn vẫn phải tìm
 *    được đúng người.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->references() as $table => $column) {
            Schema::table($table, fn (Blueprint $t) => $t->dropForeign([$column]));
        }

        Schema::create('legacy_sub_ids', function (Blueprint $table) {
            $table->id();
            $table->string('sub_id', 32)->unique();
            // id trong DB chung — không khoá ngoại, users ở DB khác.
            $table->unsignedBigInteger('user_id')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_sub_ids');

        Schema::table('affiliate_links', fn (Blueprint $t) => $t->foreign('user_id')->references('id')->on('users')->nullOnDelete());
        Schema::table('shopee_orders', fn (Blueprint $t) => $t->foreign('user_id')->references('id')->on('users')->nullOnDelete());
        Schema::table('user_activities', fn (Blueprint $t) => $t->foreign('user_id')->references('id')->on('users')->nullOnDelete());
        Schema::table('zalo_chats', fn (Blueprint $t) => $t->foreign('user_id')->references('id')->on('users')->nullOnDelete());
        Schema::table('chat_conversations', fn (Blueprint $t) => $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete());
        Schema::table('chat_messages', fn (Blueprint $t) => $t->foreign('sender_id')->references('id')->on('users')->nullOnDelete());
        Schema::table('facebook_group_deals', fn (Blueprint $t) => $t->foreign('created_by')->references('id')->on('users')->nullOnDelete());
        Schema::table('facebook_post_templates', fn (Blueprint $t) => $t->foreign('created_by')->references('id')->on('users')->nullOnDelete());
    }

    /** @return array<string, string> bảng => cột trỏ tới users */
    private function references(): array
    {
        return [
            'affiliate_links' => 'user_id',
            'shopee_orders' => 'user_id',
            'user_activities' => 'user_id',
            'zalo_chats' => 'user_id',
            'chat_conversations' => 'user_id',
            'chat_messages' => 'sender_id',
            'facebook_group_deals' => 'created_by',
            'facebook_post_templates' => 'created_by',
        ];
    }
};
