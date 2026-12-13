<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\BusinessException;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Notifications\CustomerAccountCreatedNotification;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserEmailReuseAndDeletionTest extends TestCase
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
            'name' => 'Super Admin Test',
            'email' => 'superadmin@gtd.co.id',
            'password' => Hash::make('AdminPass@123'),
            'status' => UserStatus::Active,
        ]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->companyA = Customer::create([
            'company_name' => 'PT Alpha Logistik',
            'pic_name' => 'PIC Alpha',
            'email' => 'alpha.corp@gtd.co.id',
            'phone' => '081211112222',
        ]);

        $this->companyB = Customer::create([
            'company_name' => 'PT Beta Maritim',
            'pic_name' => 'PIC Beta',
            'email' => 'beta.corp@gtd.co.id',
            'phone' => '081233334444',
        ]);
    }

    public function test_create_account_with_unused_email_succeeds(): void
    {
        Notification::fake();

        $response = $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Staff Baru',
            'email' => 'staff.unused@gmail.com',
            'phone' => '081234567890',
            'role' => UserRole::Staff->value,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'status' => UserStatus::Active->value,
        ]);

        $response->assertRedirect('/kelola-akun');
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'staff.unused@gmail.com',
            'deleted_at' => null,
        ]);
    }

    public function test_create_another_active_account_with_same_email_is_rejected(): void
    {
        User::factory()->create([
            'email' => 'active.dup@gmail.com',
            'status' => UserStatus::Active,
        ]);

        $response = $this->actingAs($this->superAdmin)
            ->from('/kelola-akun/tambah')
            ->post('/kelola-akun/tambah', [
                'name' => 'Duplicate User',
                'email' => 'active.dup@gmail.com',
                'role' => UserRole::Staff->value,
                'password' => 'Password123',
                'password_confirmation' => 'Password123',
                'status' => UserStatus::Active->value,
            ]);

        $response->assertRedirect('/kelola-akun/tambah');
        $response->assertSessionHasErrors([
            'email' => 'This email address is already registered.',
        ]);
    }

    public function test_permanently_delete_account_then_reuse_email_succeeds(): void
    {
        $user = User::factory()->create([
            'email' => 'perm.delete@gmail.com',
            'status' => UserStatus::Active,
        ]);
        $user->assignRole(UserRole::Staff->value);
        $userId = $user->id;

        $user->forceDelete();

        $this->assertDatabaseMissing('users', ['id' => $userId]);

        $response = $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Recreated After ForceDelete',
            'email' => 'perm.delete@gmail.com',
            'role' => UserRole::Staff->value,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'status' => UserStatus::Active->value,
        ]);

        $response->assertRedirect('/kelola-akun');
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'perm.delete@gmail.com',
            'name' => 'Recreated After ForceDelete',
            'deleted_at' => null,
        ]);
    }

    public function test_soft_delete_account_then_reuse_email_succeeds_across_web_and_api(): void
    {
        $original = User::factory()->create([
            'name' => 'Original User',
            'email' => 'reusable.user@gmail.com',
            'status' => UserStatus::Active,
        ]);
        $original->assignRole(UserRole::Staff->value);

        // Soft-delete via the actual DELETE /users/{user} endpoint used by Kelola Akun.
        $this->actingAs($this->superAdmin)
            ->delete("/users/{$original->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('users', ['id' => $original->id]);

        // Reuse via Web Kelola Akun.
        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Second User Web',
            'email' => 'reusable.user@gmail.com',
            'role' => UserRole::Staff->value,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun')->assertSessionHasNoErrors();

        $second = User::where('email', 'reusable.user@gmail.com')->first();
        $this->assertNotNull($second);
        $this->assertNotSame($original->id, $second->id);

        // Soft-delete the second user via API and reuse via API.
        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson("/api/v1/users/{$second->id}")
            ->assertNoContent();

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/v1/users', [
                'name' => 'Third User API',
                'email' => 'reusable.user@gmail.com',
                'role' => UserRole::Staff->value,
                'password' => 'Password123',
                'password_confirmation' => 'Password123',
                'status' => UserStatus::Active->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'reusable.user@gmail.com');

        $this->assertSame(3, User::withTrashed()->where('email', 'reusable.user@gmail.com')->count());
        $this->assertSame(1, User::where('email', 'reusable.user@gmail.com')->count());
    }

    public function test_restore_soft_deleted_account_when_email_is_already_reused_is_rejected_safely(): void
    {
        $oldUser = User::factory()->create([
            'email' => 'restore.conflict@gmail.com',
            'status' => UserStatus::Active,
        ]);
        $oldUser->delete();

        $newUser = User::factory()->create([
            'email' => 'Restore.Conflict@gmail.com',
            'status' => UserStatus::Active,
        ]);

        try {
            $oldUser->restore();
            $this->fail('Expected BusinessException when restoring user with reused email.');
        } catch (BusinessException $e) {
            $this->assertSame('EMAIL_ALREADY_IN_USE', $e->getErrorCode());
            $this->assertStringContainsString('already registered to an active account', $e->getMessage());
        }

        $this->assertSoftDeleted('users', ['id' => $oldUser->id]);
        $this->assertDatabaseHas('users', ['id' => $newUser->id, 'deleted_at' => null]);
    }

    public function test_restore_soft_deleted_account_when_email_is_unused_succeeds(): void
    {
        $user = User::factory()->create([
            'email' => 'restore.safe@gmail.com',
            'status' => UserStatus::Active,
        ]);
        $user->delete();
        $this->assertSoftDeleted('users', ['id' => $user->id]);

        $this->assertTrue($user->restore());
        $this->assertDatabaseHas('users', ['id' => $user->id, 'deleted_at' => null]);
    }

    public function test_update_account_without_changing_email_succeeds(): void
    {
        $user = User::factory()->create([
            'name' => 'Before Update',
            'email' => 'unchanged.email@gmail.com',
            'status' => UserStatus::Active,
        ]);
        $user->assignRole(UserRole::Staff->value);

        $response = $this->actingAs($this->superAdmin)->put("/users/{$user->id}", [
            'name' => 'After Update',
            'email' => 'Unchanged.Email@gmail.com',
            'role' => UserRole::Staff->value,
            'status' => UserStatus::Active->value,
        ]);

        $response->assertRedirect(route('kelola-akun'));
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'After Update',
            'email' => 'unchanged.email@gmail.com',
        ]);
    }

    public function test_update_account_using_another_active_users_email_with_different_casing_is_rejected(): void
    {
        $otherActive = User::factory()->create([
            'email' => 'taken.active@gmail.com',
            'status' => UserStatus::Active,
        ]);
        $target = User::factory()->create([
            'email' => 'target.user@gmail.com',
            'status' => UserStatus::Active,
        ]);
        $target->assignRole(UserRole::Staff->value);

        $response = $this->actingAs($this->superAdmin)
            ->from("/users/{$target->id}/edit")
            ->put("/users/{$target->id}", [
                'name' => 'Target Updated',
                'email' => 'TAKEN.ACTIVE@GMAIL.COM',
                'role' => UserRole::Staff->value,
                'status' => UserStatus::Active->value,
            ]);

        $response->assertRedirect("/users/{$target->id}/edit");
        $response->assertSessionHasErrors([
            'email' => 'This email address is already registered.',
        ]);

        $this->assertDatabaseHas('users', ['id' => $otherActive->id, 'email' => 'taken.active@gmail.com']);
        $this->assertDatabaseHas('users', ['id' => $target->id, 'email' => 'target.user@gmail.com']);
    }

    public function test_reuse_email_with_different_letter_casing_normalizes_and_follows_case_insensitive_policy(): void
    {
        $first = User::factory()->create([
            'email' => '  MixedCase.User@Gmail.COM ',
            'status' => UserStatus::Active,
        ]);

        // Stored normalized to lowercase & trimmed.
        $this->assertSame('mixedcase.user@gmail.com', $first->email);

        // Active duplicate with different casing must be rejected.
        $this->actingAs($this->superAdmin)
            ->from('/kelola-akun/tambah')
            ->post('/kelola-akun/tambah', [
                'name' => 'Case Collision',
                'email' => 'MIXEDCASE.USER@GMAIL.COM',
                'role' => UserRole::Staff->value,
                'password' => 'Password123',
                'password_confirmation' => 'Password123',
                'status' => UserStatus::Active->value,
            ])
            ->assertSessionHasErrors(['email' => 'This email address is already registered.']);

        // Soft-delete first user, then reuse with mixed casing.
        $this->actingAs($this->superAdmin)->delete("/users/{$first->id}");

        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Reused With Mixed Case',
            'email' => 'MixedCase.User@Gmail.com',
            'role' => UserRole::Staff->value,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun')->assertSessionHasNoErrors();

        $reused = User::where('email', 'mixedcase.user@gmail.com')->first();
        $this->assertNotNull($reused);
        $this->assertSame('mixedcase.user@gmail.com', $reused->email);
    }

    public function test_case_insensitive_login_and_password_reset_work_after_email_normalization(): void
    {
        $user = User::factory()->create([
            'email' => 'CaseLogin@GTD.co.id',
            'password' => Hash::make('InitialPass@123'),
            'status' => UserStatus::Active,
        ]);
        $user->assignRole(UserRole::Staff->value);

        // API login with uppercase email.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'CASELOGIN@gtd.co.id',
            'password' => 'InitialPass@123',
        ])->assertOk()->assertJsonPath('data.user.email', 'caselogin@gtd.co.id');

        // Web login with mixed-case email.
        $this->post('/login', [
            'email' => '  CaseLogin@GTD.CO.ID ',
            'password' => 'InitialPass@123',
        ])->assertRedirect('/');
        $this->post('/logout');

        // Forgot password + reset password with mixed-case email.
        Notification::fake();
        $this->post('/forgot-password', [
            'email' => 'CASELOGIN@GTD.CO.ID',
        ])->assertSessionHas('success');

        $token = Password::broker()->createToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'CaseLogin@Gtd.Co.Id',
            'password' => 'NewSecurePass@123!',
            'password_confirmation' => 'NewSecurePass@123!',
        ])->assertRedirect('/login');

        $this->post('/login', [
            'email' => 'caselogin@gtd.co.id',
            'password' => 'NewSecurePass@123!',
        ])->assertRedirect('/');
    }

    public function test_create_customer_account_with_reused_email_sends_notification_to_new_account_company(): void
    {
        Notification::fake();
        config(['app.url' => 'https://portal.gtd-movelog.test']);

        $sharedEmail = 'customer.reuse@gmail.com';

        // 1. Create original customer account linked to Company A, then soft-delete it.
        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Old Customer Alpha',
            'email' => $sharedEmail,
            'role' => UserRole::Customer->value,
            'company_id' => (string) $this->companyA->id,
            'password' => 'TempPass@123',
            'password_confirmation' => 'TempPass@123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun');

        $oldCustomer = User::where('email', $sharedEmail)->firstOrFail();
        $this->assertDatabaseHas('user_activation_tokens', [
            'user_id' => $oldCustomer->id,
            'used_at' => null,
        ]);

        $this->actingAs($this->superAdmin)->delete("/users/{$oldCustomer->id}");

        // Old activation token must be cleared upon deletion.
        $this->assertDatabaseMissing('user_activation_tokens', ['user_id' => $oldCustomer->id]);

        Notification::fake();

        // 2. Create new customer account with same email (different case) linked to Company B.
        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'New Customer Beta',
            'email' => 'Customer.Reuse@Gmail.com',
            'role' => UserRole::Customer->value,
            'company_id' => (string) $this->companyB->id,
            'password' => 'TempPass@123',
            'password_confirmation' => 'TempPass@123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun')->assertSessionHasNoErrors();

        $newCustomer = User::where('email', $sharedEmail)->firstOrFail();
        $this->assertNotSame($oldCustomer->id, $newCustomer->id);
        $this->assertSame((string) $this->companyB->id, (string) $newCustomer->customer_id);

        Notification::assertSentOnDemandTimes(CustomerAccountCreatedNotification::class, 1);
        Notification::assertSentOnDemand(
            CustomerAccountCreatedNotification::class,
            function (CustomerAccountCreatedNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($sharedEmail) {
                return $notifiable->routeNotificationFor('mail') === $this->companyB->email
                    && $notification->name === 'New Customer Beta'
                    && $notification->email === $sharedEmail
                    && $notification->companyName === $this->companyB->company_name;
            }
        );

        $this->assertDatabaseHas('user_activation_tokens', [
            'user_id' => $newCustomer->id,
            'used_at' => null,
        ]);
    }

    public function test_delete_account_with_historical_reports_preserves_records_and_revokes_sanctum_tokens(): void
    {
        $this->seed([
            CheckpointSeeder::class,
            ReportTemplateSeeder::class,
        ]);

        $worker = User::factory()->create([
            'name' => 'Worker With History',
            'email' => 'worker.history@gmail.com',
            'status' => UserStatus::Active,
        ]);
        $worker->assignRole(UserRole::FieldWorker->value);

        $token = $worker->createToken('mobile-app');
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);

        $session = ShippingSession::create([
            'customer_id' => $this->companyA->id,
            'created_by' => $worker->id,
            'assignment_no' => 'ASG-HIST-001',
            'cargo_name' => 'Excavator',
            'total_quantity' => 1,
            'unit' => 'UNIT',
            'status' => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $checkpoint = Checkpoint::orderBy('sequence')->firstOrFail();
        $sessionCheckpoint = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id' => $checkpoint->id,
            'pic_user_id' => $worker->id,
            'status' => SessionCheckpointStatus::IN_PROGRESS,
        ]);

        $template = ReportTemplate::firstOrFail();

        $report = Report::create([
            'session_checkpoint_id' => $sessionCheckpoint->id,
            'report_template_id' => $template->id,
            'report_type' => ReportType::Checkpoint,
            'status' => ReportStatus::IN_PROGRESS,
            'created_by' => $worker->id,
            'scope' => 'CHECKPOINT',
            'description' => 'Historical operational report',
        ]);

        // Soft-delete user via controller.
        $this->actingAs($this->superAdmin)
            ->delete("/users/{$worker->id}")
            ->assertRedirect();

        // User is soft-deleted, Sanctum tokens are revoked, historical records remain intact.
        $this->assertSoftDeleted('users', ['id' => $worker->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $worker->id]);
        $this->assertDatabaseHas('shipping_sessions', ['id' => $session->id, 'created_by' => $worker->id]);
        $this->assertDatabaseHas('reports', ['id' => $report->id, 'created_by' => $worker->id]);

        // Email can immediately be reused for a new user.
        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Replacement Worker',
            'email' => 'worker.history@gmail.com',
            'role' => UserRole::FieldWorker->value,
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'status' => UserStatus::Active->value,
        ])->assertRedirect('/kelola-akun')->assertSessionHasNoErrors();
    }

    public function test_postgresql_partial_unique_index_enforces_case_insensitive_uniqueness_for_active_users_only(): void
    {
        $this->assertSame('pgsql', DB::getDriverName());

        $indexes = DB::select("SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'users'");
        $indexMap = collect($indexes)->keyBy('indexname');

        $this->assertFalse($indexMap->has('users_email_unique'));
        $this->assertTrue($indexMap->has('users_email_unique_active'));
        $this->assertStringContainsString('lower((email)::text)', strtolower($indexMap->get('users_email_unique_active')->indexdef));
        $this->assertStringContainsString('deleted_at is null', strtolower($indexMap->get('users_email_unique_active')->indexdef));

        $now = now();
        $firstId = (string) Str::ulid();

        DB::table('users')->insert([
            'id' => $firstId,
            'name' => 'PG Active User',
            'email' => 'pg.direct@example.com',
            'password' => Hash::make('Secret@123'),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);

        // Direct SQL insert of active duplicate with different casing MUST fail at PostgreSQL level.
        // Wrap in a savepoint so PostgreSQL does not abort the outer RefreshDatabase transaction.
        $exceptionThrown = false;
        try {
            DB::transaction(function () use ($now): void {
                DB::table('users')->insert([
                    'id' => (string) Str::ulid(),
                    'name' => 'PG Duplicate Upper',
                    'email' => 'PG.Direct@Example.com',
                    'password' => Hash::make('Secret@123'),
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            $exceptionThrown = true;
            $this->assertStringContainsString('users_email_unique_active', $e->getMessage());
        }

        $this->assertTrue($exceptionThrown, 'PostgreSQL partial unique index should reject duplicate active email regardless of case.');

        // Soft-delete first row directly in DB, then direct SQL insert of the same email MUST succeed.
        DB::table('users')->where('id', $firstId)->update(['deleted_at' => $now]);

        $secondId = (string) Str::ulid();
        DB::table('users')->insert([
            'id' => $secondId,
            'name' => 'PG Reused After SoftDelete',
            'email' => 'pg.direct@example.com',
            'password' => Hash::make('Secret@123'),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);

        $this->assertDatabaseHas('users', ['id' => $secondId, 'email' => 'pg.direct@example.com', 'deleted_at' => null]);
    }
}
