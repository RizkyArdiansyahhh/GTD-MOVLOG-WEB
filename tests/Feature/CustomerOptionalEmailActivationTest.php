<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\User;
use App\Models\UserActivationToken;
use App\Notifications\CustomerAccountCreatedNotification;
use App\Services\AccountActivationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerOptionalEmailActivationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Customer $companyA;

    private Customer $companyB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin Activation',
            'email' => 'superadmin.act@gtd.co.id',
            'password' => Hash::make('AdminPass@123'),
            'status' => UserStatus::Active,
        ]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->companyA = Customer::create([
            'company_name' => 'PT Nusantara Abadi',
            'pic_name' => 'PIC Nusantara',
            'email' => 'pt.nusantara@gtd.co.id',
            'phone' => '081211112222',
        ]);

        $this->companyB = Customer::create([
            'company_name' => 'PT Samudra Raya',
            'pic_name' => 'PIC Samudra',
            'email' => 'pt.samudra@gtd.co.id',
            'phone' => '081233334444',
        ]);
    }

    public function test_customer_can_be_created_with_null_or_blank_email_and_multiple_null_emails_are_allowed(): void
    {
        Notification::fake();

        // 1. Create with explicit null email
        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Customer Tanpa Email 1',
            'email' => null,
            'phone' => '081200001111',
            'role' => UserRole::Customer->value,
            'company_id' => (string) $this->companyA->id,
            'password' => 'TempPass@123',
            'password_confirmation' => 'TempPass@123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun')->assertSessionHasNoErrors();

        // 2. Create with whitespace/empty string email -> stored as SQL NULL
        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Customer Tanpa Email 2',
            'email' => '   ',
            'phone' => '081200002222',
            'role' => UserRole::Customer->value,
            'company_id' => (string) $this->companyB->id,
            'password' => 'TempPass@123',
            'password_confirmation' => 'TempPass@123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun')->assertSessionHasNoErrors();

        $user1 = User::where('name', 'Customer Tanpa Email 1')->firstOrFail();
        $user2 = User::where('name', 'Customer Tanpa Email 2')->firstOrFail();

        $this->assertNull($user1->email);
        $this->assertNull($user2->email);
        $this->assertSame((string) $this->companyA->id, (string) $user1->customer_id);
        $this->assertSame((string) $this->companyB->id, (string) $user2->customer_id);
        $this->assertTrue($user1->hasRole(UserRole::Customer->value));
        $this->assertTrue($user2->hasRole(UserRole::Customer->value));

        $this->assertSame(2, User::whereNull('email')->count());
    }

    public function test_postgresql_preserves_partial_unique_index_for_non_null_active_emails_alongside_multiple_nulls(): void
    {
        $this->assertSame('pgsql', DB::getDriverName());

        $now = now();
        DB::table('users')->insert([
            [
                'id' => (string) Str::ulid(),
                'name' => 'PG Null 1',
                'email' => null,
                'password' => Hash::make('Secret@123'),
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => (string) Str::ulid(),
                'name' => 'PG Null 2',
                'email' => null,
                'password' => Hash::make('Secret@123'),
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);

        $this->assertSame(2, DB::table('users')->whereNull('email')->count());

        DB::table('users')->insert([
            'id' => (string) Str::ulid(),
            'name' => 'PG Active Email',
            'email' => 'unique.active@gmail.com',
            'password' => Hash::make('Secret@123'),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('users')->insert([
            'id' => (string) Str::ulid(),
            'name' => 'PG Duplicate Active Case',
            'email' => 'UNIQUE.ACTIVE@GMAIL.COM',
            'password' => Hash::make('Secret@123'),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);
    }

    public function test_customer_with_valid_email_and_duplicate_active_email_behavior(): void
    {
        Notification::fake();

        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Customer With Email',
            'email' => 'Customer.Valid@Gmail.com',
            'role' => UserRole::Customer->value,
            'company_id' => (string) $this->companyA->id,
            'password' => 'TempPass@123',
            'password_confirmation' => 'TempPass@123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'customer.valid@gmail.com',
            'customer_id' => $this->companyA->id,
        ]);

        // Case-insensitive duplicate active email must be rejected.
        $this->actingAs($this->superAdmin)
            ->from('/kelola-akun/tambah')
            ->post('/kelola-akun/tambah', [
                'name' => 'Customer Duplicate Email',
                'email' => 'CUSTOMER.VALID@GMAIL.COM',
                'role' => UserRole::Customer->value,
                'company_id' => (string) $this->companyB->id,
                'password' => 'TempPass@123',
                'password_confirmation' => 'TempPass@123',
                'status' => UserStatus::Active->value,
            ])
            ->assertRedirect('/kelola-akun/tambah')
            ->assertSessionHasErrors(['email' => 'This email address is already registered.']);
    }

    public function test_non_customer_roles_still_require_email(): void
    {
        foreach ([UserRole::Staff->value, UserRole::Supervisor->value, UserRole::SuperAdmin->value] as $role) {
            $this->actingAs($this->superAdmin)
                ->from('/kelola-akun/tambah')
                ->post('/kelola-akun/tambah', [
                    'name' => "User {$role}",
                    'email' => null,
                    'role' => $role,
                    'password' => 'TempPass@123',
                    'password_confirmation' => 'TempPass@123',
                    'status' => UserStatus::Active->value,
                ])
                ->assertRedirect('/kelola-akun/tambah')
                ->assertSessionHasErrors(['email']);
        }
    }

    public function test_activation_email_is_sent_to_company_when_customer_email_is_null_and_token_is_hashed(): void
    {
        Notification::fake();
        config(['app.url' => 'https://portal.gtd-movelog.test']);

        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Customer Null Email',
            'email' => null,
            'role' => UserRole::Customer->value,
            'company_id' => (string) $this->companyA->id,
            'password' => 'TempPass@123',
            'password_confirmation' => 'TempPass@123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun');

        $user = User::where('name', 'Customer Null Email')->firstOrFail();
        $this->assertNull($user->email);

        $capturedRawToken = null;
        Notification::assertSentOnDemandTimes(CustomerAccountCreatedNotification::class, 1);
        Notification::assertSentOnDemand(
            CustomerAccountCreatedNotification::class,
            function (CustomerAccountCreatedNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$capturedRawToken) {
                $target = $notifiable->routeNotificationFor('mail');
                if ($target !== $this->companyA->email) {
                    return false;
                }

                $mail = $notification->toMail($notifiable);
                $html = (string) $mail->render();

                $this->assertNull($notification->email);
                $this->assertStringContainsString('https://portal.gtd-movelog.test/activate-account/', $html);
                $this->assertStringContainsString('Not set yet (will be entered during activation)', $html);
                $this->assertStringContainsString($this->companyA->company_name, $html);

                $capturedRawToken = basename((string) parse_url($notification->activationUrl, PHP_URL_PATH));

                return true;
            }
        );

        $this->assertNotNull($capturedRawToken);

        $storedToken = UserActivationToken::where('user_id', $user->id)->firstOrFail();
        $this->assertNotSame($capturedRawToken, $storedToken->token_hash);
        $this->assertSame(hash('sha256', $capturedRawToken), $storedToken->token_hash);
        $this->assertNull($storedToken->used_at);
        $this->assertTrue($storedToken->expires_at->isFuture());
    }

    public function test_missing_company_email_and_mail_failure_are_handled_gracefully_for_null_email_customer(): void
    {
        Notification::fake();

        $companyWithoutEmail = Customer::create([
            'company_name' => 'PT Tanpa Email Corp',
            'pic_name' => 'PIC',
            'email' => null,
            'phone' => '081255556666',
        ]);

        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Customer Missing PT Mail',
            'email' => null,
            'role' => UserRole::Customer->value,
            'company_id' => (string) $companyWithoutEmail->id,
            'password' => 'TempPass@123',
            'password_confirmation' => 'TempPass@123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun')
            ->assertSessionHas('warning');

        Notification::assertNothingSent();

        Notification::shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('SMTP down'));

        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Customer SMTP Fail',
            'email' => null,
            'role' => UserRole::Customer->value,
            'company_id' => (string) $this->companyA->id,
            'password' => 'TempPass@123',
            'password_confirmation' => 'TempPass@123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun')
            ->assertSessionHas('warning');
    }

    public function test_customer_with_null_email_activates_account_with_personal_email_and_password_and_can_login(): void
    {
        Notification::fake();

        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Budi Aktivasi',
            'email' => null,
            'role' => UserRole::Customer->value,
            'company_id' => (string) $this->companyA->id,
            'password' => 'TempPass@123',
            'password_confirmation' => 'TempPass@123',
            'status' => UserStatus::Pending->value,
        ])->assertRedirect('/kelola-akun');

        $customer = User::where('name', 'Budi Aktivasi')->firstOrFail();

        $activationUrl = null;
        Notification::assertSentOnDemand(
            CustomerAccountCreatedNotification::class,
            function (CustomerAccountCreatedNotification $notification) use (&$activationUrl) {
                $activationUrl = $notification->activationUrl;

                return true;
            }
        );

        $rawToken = basename((string) parse_url((string) $activationUrl, PHP_URL_PATH));

        $this->post('/logout');

        // Activation page renders editable personal email field.
        $this->get('/activate-account/'.$rawToken)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/ActivateAccount', false)
                ->where('tokenStatus', 'valid')
                ->where('account.name', 'Budi Aktivasi')
                ->where('account.companyName', $this->companyA->company_name)
                ->where('account.hasEmail', false)
                ->where('account.email', null)
            );

        // Submit activation with mixed-case/padded personal email.
        $this->post('/activate-account', [
            'token' => $rawToken,
            'email' => '  Budi.Personal@Gmail.COM ',
            'password' => 'StrongPass@2026!',
            'password_confirmation' => 'StrongPass@2026!',
        ])->assertRedirect('/login')
            ->assertSessionHas('success');

        $customer->refresh();
        $this->assertSame('budi.personal@gmail.com', $customer->email);
        $this->assertNotNull($customer->email_verified_at);
        $this->assertSame(UserStatus::Active, $customer->status);
        $this->assertTrue(Hash::check('StrongPass@2026!', $customer->password));

        // Token is consumed and cannot be reused.
        $tokenRecord = UserActivationToken::where('user_id', $customer->id)->firstOrFail();
        $this->assertNotNull($tokenRecord->used_at);

        $this->get('/activate-account/'.$rawToken)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/ActivateAccount', false)
                ->where('tokenStatus', 'used')
                ->where('account', null)
            );

        $this->post('/activate-account', [
            'token' => $rawToken,
            'email' => 'another@gmail.com',
            'password' => 'StrongPass@2026!',
            'password_confirmation' => 'StrongPass@2026!',
        ])->assertSessionHasErrors(['token']);

        // Activated customer can sign in via Web and API.
        $this->post('/login', [
            'email' => 'Budi.Personal@Gmail.com',
            'password' => 'StrongPass@2026!',
        ])->assertRedirect('/customer/dashboard');
        $this->post('/logout');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'budi.personal@gmail.com',
            'password' => 'StrongPass@2026!',
        ])->assertOk()->assertJsonPath('data.user.email', 'budi.personal@gmail.com');
    }

    public function test_activation_validation_rejects_invalid_duplicate_and_mismatch_without_partial_update(): void
    {
        User::factory()->create([
            'email' => 'taken.email@gmail.com',
            'status' => UserStatus::Active,
        ]);

        $customer = User::factory()->create([
            'name' => 'Unactivated Customer',
            'email' => null,
            'email_verified_at' => null,
            'status' => UserStatus::Pending,
        ]);
        $customer->assignRole(UserRole::Customer->value);

        $service = app(AccountActivationService::class);
        $rawToken = $service->issueToken($customer);

        // Duplicate active email (case-insensitive)
        $this->post('/activate-account', [
            'token' => $rawToken,
            'email' => 'TAKEN.EMAIL@GMAIL.COM',
            'password' => 'StrongPass@2026!',
            'password_confirmation' => 'StrongPass@2026!',
        ])->assertSessionHasErrors(['email' => 'This email address is already registered.']);

        // Invalid email format
        $this->post('/activate-account', [
            'token' => $rawToken,
            'email' => 'not-an-email',
            'password' => 'StrongPass@2026!',
            'password_confirmation' => 'StrongPass@2026!',
        ])->assertSessionHasErrors(['email']);

        // Password mismatch
        $this->post('/activate-account', [
            'token' => $rawToken,
            'email' => 'valid.fresh@gmail.com',
            'password' => 'StrongPass@2026!',
            'password_confirmation' => 'MismatchPass@2026!',
        ])->assertSessionHasErrors(['password']);

        // Verify no partial update occurred and token is still unused.
        $customer->refresh();
        $this->assertNull($customer->email);
        $this->assertNull($customer->email_verified_at);
        $this->assertSame(UserStatus::Pending, $customer->status);
        $this->assertNull(UserActivationToken::where('user_id', $customer->id)->firstOrFail()->used_at);
    }

    public function test_expired_invalid_superseded_and_concurrent_tokens_cannot_activate_account(): void
    {
        $customer = User::factory()->create([
            'email' => null,
            'email_verified_at' => null,
            'status' => UserStatus::Pending,
        ]);
        $customer->assignRole(UserRole::Customer->value);

        $service = app(AccountActivationService::class);

        // Superseded token is invalidated when issuing a new token.
        $firstToken = $service->issueToken($customer);
        $secondToken = $service->issueToken($customer);

        $this->get('/activate-account/'.$firstToken)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tokenStatus', 'invalid'));

        // Expired token is rejected.
        UserActivationToken::where('token_hash', hash('sha256', $secondToken))
            ->update(['expires_at' => now()->subMinute()]);

        $this->get('/activate-account/'.$secondToken)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tokenStatus', 'expired'));

        $this->post('/activate-account', [
            'token' => $secondToken,
            'email' => 'expired.attempt@gmail.com',
            'password' => 'StrongPass@2026!',
            'password_confirmation' => 'StrongPass@2026!',
        ])->assertSessionHasErrors(['token']);

        // Invalid token string is rejected.
        $this->get('/activate-account/invalid-garbage-token')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tokenStatus', 'invalid'));

        // Fresh token: first activation succeeds, second concurrent attempt fails cleanly.
        $freshToken = $service->issueToken($customer);
        $activated = $service->activate($freshToken, 'first.winner@gmail.com', 'StrongPass@2026!');
        $this->assertSame('first.winner@gmail.com', $activated->email);

        $this->expectException(ValidationException::class);
        $service->activate($freshToken, 'second.loser@gmail.com', 'StrongPass@2026!');
    }

    public function test_existing_customer_email_cannot_be_overwritten_during_activation(): void
    {
        $customer = User::factory()->create([
            'email' => 'preset.customer@gmail.com',
            'email_verified_at' => null,
            'status' => UserStatus::Active,
        ]);
        $customer->assignRole(UserRole::Customer->value);

        $token = app(AccountActivationService::class)->issueToken($customer);

        $this->post('/activate-account', [
            'token' => $token,
            'email' => 'hijack.other@gmail.com',
            'password' => 'StrongPass@2026!',
            'password_confirmation' => 'StrongPass@2026!',
        ])->assertSessionHasErrors(['email']);

        $customer->refresh();
        $this->assertSame('preset.customer@gmail.com', $customer->email);
    }

    public function test_null_email_customer_cannot_login_and_password_reset_blocks_unactivated_customers(): void
    {
        $nullEmailCustomer = User::factory()->create([
            'email' => null,
            'password' => Hash::make('Secret@123'),
            'email_verified_at' => null,
            'status' => UserStatus::Active,
        ]);
        $nullEmailCustomer->assignRole(UserRole::Customer->value);

        $this->post('/login', [
            'email' => '',
            'password' => 'Secret@123',
        ])->assertSessionHasErrors(['email']);

        $this->postJson('/api/v1/auth/login', [
            'email' => '',
            'password' => 'Secret@123',
        ])->assertUnprocessable();

        // Customer with email set by Admin, but NOT activated yet (email_verified_at = null),
        // must not use /forgot-password or /reset-password as an activation shortcut.
        $unactivatedCustomer = User::factory()->create([
            'email' => 'unactivated.cust@gmail.com',
            'password' => Hash::make('OldTemp@123'),
            'email_verified_at' => null,
            'status' => UserStatus::Active,
        ]);
        $unactivatedCustomer->assignRole(UserRole::Customer->value);

        Notification::fake();
        $this->post('/forgot-password', [
            'email' => 'unactivated.cust@gmail.com',
        ])->assertSessionHas('success');

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'unactivated.cust@gmail.com']);

        // Even if a reset token existed, POST /reset-password refuses unactivated customer accounts.
        $resetToken = Password::broker()->createToken($unactivatedCustomer);
        $this->post('/reset-password', [
            'token' => $resetToken,
            'email' => 'unactivated.cust@gmail.com',
            'password' => 'BypassPass@2026!',
            'password_confirmation' => 'BypassPass@2026!',
        ])->assertSessionHasErrors(['email']);

        $unactivatedCustomer->refresh();
        $this->assertTrue(Hash::check('OldTemp@123', $unactivatedCustomer->password));
        $this->assertNull($unactivatedCustomer->email_verified_at);

        // Once activated, password reset works normally even when other users have NULL emails.
        $activationToken = app(AccountActivationService::class)->issueToken($unactivatedCustomer);
        app(AccountActivationService::class)->activate($activationToken, 'unactivated.cust@gmail.com', 'Activated@2026!');

        $this->post('/forgot-password', [
            'email' => 'unactivated.cust@gmail.com',
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'unactivated.cust@gmail.com']);
    }

    public function test_admin_can_update_null_email_customer_and_later_add_email_without_clearing_existing_emails(): void
    {
        $customer = User::factory()->create([
            'name' => 'Null Email Customer',
            'email' => null,
            'customer_id' => $this->companyA->id,
            'status' => UserStatus::Active,
        ]);
        $customer->assignRole(UserRole::Customer->value);

        // Update name while keeping email NULL.
        $this->actingAs($this->superAdmin)->put("/users/{$customer->id}", [
            'name' => 'Renamed Null Customer',
            'email' => '',
            'role' => UserRole::Customer->value,
            'customer_id' => (string) $this->companyA->id,
            'status' => UserStatus::Active->value,
        ])->assertRedirect(route('kelola-akun'))->assertSessionHasNoErrors();

        $customer->refresh();
        $this->assertSame('Renamed Null Customer', $customer->name);
        $this->assertNull($customer->email);

        // Later admin adds a valid email address.
        $this->actingAs($this->superAdmin)->put("/users/{$customer->id}", [
            'name' => 'Renamed Null Customer',
            'email' => 'AddedLater@Gmail.com',
            'role' => UserRole::Customer->value,
            'customer_id' => (string) $this->companyA->id,
            'status' => UserStatus::Active->value,
        ])->assertRedirect(route('kelola-akun'))->assertSessionHasNoErrors();

        $customer->refresh();
        $this->assertSame('addedlater@gmail.com', $customer->email);

        // Attempting to clear an existing non-null email back to NULL must be rejected.
        $this->actingAs($this->superAdmin)
            ->from("/users/{$customer->id}/edit")
            ->put("/users/{$customer->id}", [
                'name' => 'Should Not Clear Email',
                'email' => '',
                'role' => UserRole::Customer->value,
                'customer_id' => (string) $this->companyA->id,
                'status' => UserStatus::Active->value,
            ])
            ->assertRedirect("/users/{$customer->id}/edit")
            ->assertSessionHasErrors(['email']);

        $customer->refresh();
        $this->assertSame('addedlater@gmail.com', $customer->email);
    }

    public function test_staff_and_existing_customer_login_remain_functional(): void
    {
        $staff = User::factory()->create([
            'email' => 'staff.active@gtd.co.id',
            'password' => Hash::make('StaffPass@123'),
            'status' => UserStatus::Active,
        ]);
        $staff->assignRole(UserRole::Staff->value);

        $this->post('/login', [
            'email' => 'staff.active@gtd.co.id',
            'password' => 'StaffPass@123',
        ])->assertRedirect('/');
        $this->post('/logout');

        $customer = User::factory()->create([
            'email' => 'existing.customer@gtd.co.id',
            'password' => Hash::make('CustPass@123'),
            'customer_id' => $this->companyA->id,
            'status' => UserStatus::Active,
        ]);
        $customer->assignRole(UserRole::Customer->value);

        $this->post('/login', [
            'email' => 'existing.customer@gtd.co.id',
            'password' => 'CustPass@123',
        ])->assertRedirect('/customer/dashboard');
    }
}
