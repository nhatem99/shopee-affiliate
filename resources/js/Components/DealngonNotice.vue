<script setup>
import { watch, onUnmounted } from 'vue'
import { useCashback } from '@/composables/useCashback'

// Hộp thông báo BẮT BUỘC cho khách ĐÃ đăng nhập khi đang mời sang dealngon (DealngonInvite): hoàn
// tiền đã chuyển sang đó, tài khoản/ví/lịch sử của khách cũ đã được chuyển theo. Hiện ở mọi trang,
// không có nút đóng — lối duy nhất là sang dealngon. Khách vãng lai không thấy gì về dealngon.
// AppLayout chỉ gắn component này cho khách đăng nhập, không phải admin.
const { dealngonUrl, dealngonHost } = useCashback()

// Khoá cuộn trang phía sau trong lúc hộp đang che.
watch(dealngonUrl, (url) => {
    document.documentElement.style.overflow = url ? 'hidden' : ''
}, { immediate: true })
onUnmounted(() => {
    document.documentElement.style.overflow = ''
})
</script>

<template>
    <div
        v-if="dealngonUrl"
        class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center bg-black/60 px-4 pb-6 sm:pb-0"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="dealngon-notice-title"
    >
        <div class="w-full max-w-md rounded-3xl bg-[var(--color-surface)] border border-[var(--color-line)] p-6 shadow-2xl text-center">
            <p class="text-4xl mb-2">📢</p>
            <h2 id="dealngon-notice-title" class="text-lg font-black text-[var(--color-ink)]">Hoàn tiền đã chuyển sang {{ dealngonHost }}</h2>
            <p class="mt-2 text-sm text-[var(--color-muted)] leading-relaxed">
                Tietkiemvi đang xây dựng lại — từ nay mua hàng qua <b class="text-[var(--color-ink)]">{{ dealngonHost }}</b> mới được hoàn tiền.
                Đăng nhập bên đó bằng đúng email, mật khẩu hoặc Google như ở đây; số dư ví và lịch sử của bạn đã được chuyển theo.
            </p>
            <a
                :href="dealngonUrl"
                class="btn-fire mt-5 w-full px-6 py-3.5 rounded-2xl flex items-center justify-center gap-2 text-base no-underline"
            >Sang {{ dealngonHost }} →</a>
        </div>
    </div>
</template>
