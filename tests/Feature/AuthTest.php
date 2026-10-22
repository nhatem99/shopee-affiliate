<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    // ── Login ────────────────────────────────────────────────────────────────

    public function test_login_page_is_accessible_to_guests(): void
    {
        $this->get('/login')->assertOk();
    }

    public function test_authenticated_user_is_redirected_away_from_login(): void
    {
        $user = $this->createUser();
        $this->actingAs($user)->get('/login')->assertRedirect('/');
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $user = $this->createUser(['password' => 'password123']);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $user = $this->createUser();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_login_requires_email_and_password(): void
    {
        $this->post('/login', [])->assertSessionHasErrors(['email', 'password']);
    }

    public function test_admin_cannot_login_via_customer_login_page(): void
    {
        $admin = $this->createAdmin(['password' => 'password123']);

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'password123',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    // ── Admin login ──────────────────────────────────────────────────────────

    public function test_admin_login_page_is_accessible_to_guests(): void
    {
        $this->get('/admin/login')->assertOk();
    }

    public function test_admin_can_login_via_admin_login_page(): void
    {
        $admin = $this->createAdmin(['password' => 'password123']);

        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'password123',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin);
    }

    public function test_regular_user_cannot_login_via_admin_login_page(): void
    {
        $user = $this->createUser(['password' => 'password123']);

        $this->post('/admin/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    // ── Register ─────────────────────────────────────────────────────────────

    public function test_register_page_is_accessible_to_guests(): void
    {
        $this->get('/register')->assertOk();
    }

    public function test_user_can_register_with_valid_data(): void
    {
        $this->setUpRoles();

        // RegisterController bắt Password::min(8)->mixedCase()->numbers() — mật khẩu toàn chữ
        // thường sẽ trượt validation, redirect ngược về '/' (không có referer) nên
        // assertRedirect('/') vẫn xanh mà assertAuthenticated() thì đỏ, rất dễ đọc nhầm.
        $this->post('/register', [
            'name' => 'Nguyen Van A',
            'email' => 'test@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertRedirect('/');

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'test@example.com']);
    }

    public function test_register_fails_with_duplicate_email(): void
    {
        $existing = $this->createUser(['email' => 'taken@example.com']);

        $this->post('/register', [
            'name' => 'Other User',
            'email' => 'taken@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('email');
    }

    public function test_register_fails_when_password_not_confirmed(): void
    {
        $this->setUpRoles();

        $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password123',
            'password_confirmation' => 'different',
        ])->assertSessionHasErrors('password');
    }

    public function test_register_fails_when_password_too_short(): void
    {
        $this->setUpRoles();

        $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertSessionHasErrors('password');
    }

    // ── Logout ───────────────────────────────────────────────────────────────

    public function test_authenticated_user_can_logout(): void
    {
        $user = $this->createUser();

        $this->actingAs($user)
            ->post('/logout')
            ->assertRedirect('/');

        $this->assertGuest();
    }

    public function test_guest_cannot_access_logout(): void
    {
        $this->post('/logout')->assertRedirect('/login');
    }

    // ── Admin tắt đăng nhập / đăng ký cho khách ─────────────────────────────

    public function test_disabling_customer_auth_blocks_customer_login_and_register(): void
    {
        Setting::set('customer_auth_enabled', '0');
        $user = $this->createUser(['password' => 'password123']);

        $this->get('/login')->assertRedirect(route('home'));
        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertRedirect(route('home'));
        $this->assertGuest();

        $this->get('/register')->assertRedirect(route('home'));
        $this->post('/register', [
            'name' => 'Khach Moi',
            'email' => 'khachmoi@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertRedirect(route('home'));
        $this->assertDatabaseMissing('users', ['email' => 'khachmoi@example.com']);

        $this->get('/auth/google/redirect')->assertRedirect(route('home'));

        $this->get('/')->assertInertia(fn ($page) => $page->where('settings.customerAuthEnabled', false));
    }

    public function test_admin_can_still_login_when_customer_auth_is_disabled(): void
    {
        Setting::set('customer_auth_enabled', '0');
        $admin = $this->createAdmin(['password' => 'password123']);

        $this->get('/admin/login')->assertOk();
        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'password123',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin);
    }

    public function test_logged_in_customer_keeps_session_when_customer_auth_is_disabled(): void
    {
        Setting::set('customer_auth_enabled', '0');
        $user = $this->createUser();

        $this->actingAs($user)->get('/history')->assertOk();
    }
}
