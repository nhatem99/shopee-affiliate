<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AffiliateLink;
use App\Models\ShopeeOrder;
use App\Models\User;
use App\Services\CashbackService;
use App\Services\MembershipTierService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function __construct(
        private CashbackService $cashback,
        private MembershipTierService $tiers,
    ) {}

    public function index(Request $request): Response
    {
        $paginator = $this->filteredQuery($request)
            // Tính bằng SQL thay vì gọi approvedCommissionTotal()/reservedWithdrawalTotal() trên
            // từng dòng: 20 user/trang x 2 quan hệ = 40 truy vấn thừa cho mỗi lần mở trang.
            ->withSum(['commissions as approved_commission_total' => fn (Builder $q) => $q->where('status', 'approved')], 'amount')
            ->withSum(['withdrawals as reserved_withdrawal_total' => fn (Builder $q) => $q->whereIn('status', ['pending', 'approved', 'completed'])], 'amount')
            // Ai vừa vào web nằm trên cùng. DESC đẩy NULL (chưa từng vào) xuống cuối ở cả MySQL lẫn SQLite.
            ->orderByDesc('last_seen_at')
            ->latest()
            ->paginate(20);

        $userIds = $paginator->getCollection()->pluck('id')->all();

        // Cùng công thức với trang Đơn hàng của khách (OrderHistoryController): tỉ lệ nền + thưởng
        // hạng của từng người, nhân với hoa hồng ròng của các đơn CHƯA chốt (status pending) —
        // đây là số admin cần để ước lượng quỹ hoàn tiền sắp phải trả, không phải tiền đã chắc chắn.
        $baseRate = $this->cashback->rate();
        $bonusRates = $this->tiers->bonusRatesFor($userIds);

        // Đếm riêng chứ không withCount('affiliateLinks'): withCount là subquery chạy trên kết nối
        // của users — dùng chung DB với dealngon thì nó đếm affiliate_links của DB chung, không
        // phải link khách tạo ở trang này (nằm ở DB riêng).
        $linkCounts = AffiliateLink::whereIn('user_id', $userIds)
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) as links_count')
            ->pluck('links_count', 'user_id');

        $pendingNetByUser = ShopeeOrder::whereIn('user_id', $userIds)
            ->where('status', 'pending')
            ->groupBy('user_id')
            ->selectRaw('user_id, SUM(net_commission) as net_total')
            ->pluck('net_total', 'user_id');

        $users = $paginator
            ->through(function (User $u) use ($baseRate, $bonusRates, $pendingNetByUser, $linkCounts) {
                $rate = $baseRate > 0 ? min(100.0, $baseRate + (float) ($bonusRates[$u->id] ?? 0.0)) : 0.0;
                $pendingNet = (float) ($pendingNetByUser[$u->id] ?? 0);

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'phone' => $u->phone,
                    'sub_id' => $u->sub_id,
                    'role' => $u->role,
                    'links_count' => (int) ($linkCounts[$u->id] ?? 0),
                    'approved_commission' => (float) $u->approved_commission_total,
                    'available_balance' => (float) $u->approved_commission_total - (float) $u->reserved_withdrawal_total,
                    'pending_estimate' => $rate > 0 ? round($pendingNet * $rate / 100, 2) : null,
                    'banned_at' => $u->banned_at?->toDateTimeString(),
                    'banned_reason' => $u->banned_reason,
                    'created_at' => $u->created_at->toDateString(),
                    'last_seen_at' => $u->last_seen_at?->toDateTimeString(),
                    // "x phút trước" tính ở server theo múi giờ app — máy admin có thể đặt múi giờ khác.
                    'last_seen_human' => $u->last_seen_at?->locale('vi')->diffForHumans(),
                ];
            })
            ->withQueryString();

        return Inertia::render('Admin/Users', [
            'users' => $users,
            'filters' => [
                'q' => $request->input('q', ''),
                'role' => $request->input('role', ''),
                'status' => $request->input('status', ''),
            ],
            'stats' => [
                'total' => User::count(),
                'admins' => User::where('role', 'admin')->count(),
                'banned' => User::whereNotNull('banned_at')->count(),
                'new_30d' => User::where('created_at', '>=', now()->subDays(30))->count(),
            ],
            'currentUserId' => $request->user()->id,
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($user->id)],
        ]);

        $user->update($data);

        return back()->with('success', 'Đã cập nhật thông tin tài khoản.');
    }

    /**
     * Đổi quyền. Cập nhật CẢ cột users.role lẫn role của Spatie: AdminMiddleware đọc cột role
     * (qua isAdmin()), còn các chỗ dùng can()/hasRole() đọc bảng của Spatie — lệch nhau là sinh
     * ra tài khoản "nửa admin" rất khó lần ra.
     */
    public function updateRole(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', 'in:user,admin'],
        ]);

        // Tự hạ quyền chính mình là cách nhanh nhất để khoá cả nhà ngoài cửa khi chỉ còn một admin.
        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages([
                'role' => 'Không thể tự đổi quyền của chính mình.',
            ]);
        }

        $user->forceFill(['role' => $data['role']])->save();
        $user->syncRoles([$data['role']]);

        return back()->with('success', 'Đã đổi quyền tài khoản.');
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', Password::min(8)->mixedCase()->numbers()],
        ]);

        $user->update(['password' => $data['password']]);

        return back()->with('success', 'Đã đặt lại mật khẩu.');
    }

    public function ban(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'banned_reason' => ['nullable', 'string', 'max:255'],
        ]);

        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages([
                'banned_reason' => 'Không thể tự khoá tài khoản của chính mình.',
            ]);
        }

        if ($user->isAdmin()) {
            throw ValidationException::withMessages([
                'banned_reason' => 'Hạ quyền tài khoản quản trị trước khi khoá.',
            ]);
        }

        $user->forceFill([
            'banned_at' => now(),
            'banned_reason' => $data['banned_reason'] ?? null,
        ])->save();

        return back()->with('success', 'Đã khoá tài khoản.');
    }

    public function unban(User $user): RedirectResponse
    {
        $user->forceFill(['banned_at' => null, 'banned_reason' => null])->save();

        return back()->with('success', 'Đã mở khoá tài khoản.');
    }

    private function filteredQuery(Request $request): Builder
    {
        return User::query()
            ->when($request->filled('q'), function (Builder $query) use ($request) {
                $term = '%'.$request->string('q')->trim().'%';

                $query->where(fn (Builder $q) => $q
                    ->where('name', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('phone', 'like', $term)
                    ->orWhere('sub_id', 'like', $term));
            })
            ->when($request->input('role') !== null && $request->input('role') !== '',
                fn (Builder $q) => $q->where('role', $request->input('role')))
            ->when($request->input('status') === 'banned', fn (Builder $q) => $q->whereNotNull('banned_at'))
            ->when($request->input('status') === 'active', fn (Builder $q) => $q->whereNull('banned_at'));
    }
}
