<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\User;
use App\Notifications\CustomerAccountCreatedNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerAccountEmailNotificationTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;

    private Customer $companyA;

    private Customer $companyB;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'super-admin']);
        Role::firstOrCreate(['name' => 'staff']);
        Role::firstOrCreate(['name' => 'customer']);

        $uniq = uniqid('cust_mail_');

        $this->superAdmin = User::create([
            'name' => 'Super Admin Notif',
            'email' => "superadmin_{$uniq}@gtd.co.id",
            'phone' => '081122334455',
            'password' => Hash::make('AdminPass@123'),
            'status' => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->superAdmin->assignRole('super-admin');

        $this->companyA = Customer::create([
            'company_name' => 'PT Nusantara Logistik '.$uniq,
            'pic_name' => 'PIC Nusantara',
            'email' => "corp_a_{$uniq}@nusantara.co.id",
            'phone' => '081234567891',
        ]);

        $this->companyB = Customer::create([
            'company_name' => 'PT Samudra Cargo '.$uniq,
            'pic_name' => 'PIC Samudra',
            'email' => "corp_b_{$uniq}@samudra.co.id",
            'phone' => '081234567892',
        ]);
    }

    public function test_creating_customer_account_sends_single_html_email_to_selected_company_email_without_plaintext_password(): void
    {
        Notification::fake();
        config(['app.url' => 'https://portal.gtd-movelog.test']);

        $uniq = uniqid('u_');
        $userEmail = "personal_user_{$uniq}@gmail.com";
        $rawPassword = 'TempPassword@123!';

        $response = $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Budi Customer',
            'email' => $userEmail,
            'phone' => '081299998888',
            'role' => 'customer',
            'company_id' => (string) $this->companyA->id,
            'password' => $rawPassword,
            'password_confirmation' => $rawPassword,
            'status' => 'active',
        ]);

        $response->assertRedirect('/kelola-akun');
        $response->assertSessionHas('success');
        $response->assertSessionMissing('warning');

        $createdUser = User::where('email', $userEmail)->first();
        $this->assertNotNull($createdUser);
        $this->assertEquals((string) $this->companyA->id, (string) $createdUser->customer_id);
        $this->assertTrue($createdUser->hasRole('customer'));

        Notification::assertSentOnDemandTimes(CustomerAccountCreatedNotification::class, 1);

        Notification::assertSentOnDemand(
            CustomerAccountCreatedNotification::class,
            function (CustomerAccountCreatedNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($userEmail, $rawPassword, $createdUser) {
                // Must route strictly to the selected PT's email, not Super Admin, user email, or another PT.
                $targetEmail = $notifiable->routeNotificationFor('mail');
                if ($targetEmail !== $this->companyA->email) {
                    return false;
                }
                if (in_array($targetEmail, [$this->superAdmin->email, $userEmail, $this->companyB->email], true)) {
                    return false;
                }

                // Relation must already be persisted in DB when notification is dispatched.
                $freshUser = User::find($createdUser->id);
                if (! $freshUser || (string) $freshUser->customer_id !== (string) $this->companyA->id) {
                    return false;
                }

                $mail = $notification->toMail($notifiable);
                $html = (string) $mail->render();

                $this->assertSame(['mail'], $channels);
                $this->assertSame('Your GTD-MoveLog Account Has Been Created', $mail->subject);
                $this->assertStringContainsString($this->companyA->company_name, $html);
                $this->assertStringContainsString('Budi Customer', $html);
                $this->assertStringContainsString($userEmail, $html);
                $this->assertStringContainsString('https://portal.gtd-movelog.test/login', $html);
                $this->assertStringContainsString('https://portal.gtd-movelog.test/activate-account/', $html);
                $this->assertStringContainsString('Activate Account &amp; Set Password', $html);
                $this->assertStringNotContainsString($rawPassword, $html);

                return true;
            }
        );

        // Dedicated activation token must be stored hashed in user_activation_tokens (not password_reset_tokens).
        $this->assertDatabaseHas('user_activation_tokens', [
            'user_id' => $createdUser->id,
            'used_at' => null,
        ]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $userEmail]);
    }

    public function test_activation_link_in_email_allows_customer_to_set_initial_password_and_login(): void
    {
        Notification::fake();

        $uniq = uniqid('act_');
        $userEmail = "activate_{$uniq}@gtd.co.id";
        $tempPassword = 'TempPassword@123!';
        $chosenPassword = 'MyNewSecurePass@2026!';

        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Siti Aktivasi',
            'email' => $userEmail,
            'phone' => '081377776666',
            'role' => 'customer',
            'company_id' => (string) $this->companyA->id,
            'password' => $tempPassword,
            'password_confirmation' => $tempPassword,
            'status' => 'active',
        ])->assertRedirect('/kelola-akun');

        $capturedActivationUrl = null;
        Notification::assertSentOnDemand(
            CustomerAccountCreatedNotification::class,
            function (CustomerAccountCreatedNotification $notification) use (&$capturedActivationUrl) {
                $capturedActivationUrl = $notification->activationUrl;

                return true;
            }
        );

        $this->assertNotNull($capturedActivationUrl);
        $path = parse_url($capturedActivationUrl, PHP_URL_PATH);
        $token = basename((string) $path);

        // Log out Super Admin so customer uses guest activation/password setup route.
        $this->post('/logout');

        $this->get('/activate-account/'.$token)
            ->assertOk();

        $this->post('/activate-account', [
            'token' => $token,
            'email' => $userEmail,
            'password' => $chosenPassword,
            'password_confirmation' => $chosenPassword,
        ])->assertRedirect('/login');

        // Customer can now sign in with the newly set password.
        $this->post('/login', [
            'email' => $userEmail,
            'password' => $chosenPassword,
        ])->assertRedirect('/customer/dashboard');

        $this->assertAuthenticated();
    }

    public function test_mail_failure_does_not_rollback_account_creation_and_provides_warning_feedback(): void
    {
        Log::spy();

        Notification::shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('SMTP server unreachable'));

        $uniq = uniqid('fail_');
        $userEmail = "cust_fail_{$uniq}@gtd.co.id";

        $response = $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Customer Mail Fail',
            'email' => $userEmail,
            'phone' => '081355554444',
            'role' => 'customer',
            'company_id' => (string) $this->companyA->id,
            'password' => 'Password@123',
            'password_confirmation' => 'Password@123',
            'status' => 'active',
        ]);

        $response->assertRedirect('/kelola-akun');
        $response->assertSessionHas('success');
        $response->assertSessionHas('warning');

        $this->assertStringContainsString($this->companyA->email, (string) session('warning'));

        // Account and PT relation must remain persisted despite mail failure.
        $user = User::where('email', $userEmail)->first();
        $this->assertNotNull($user);
        $this->assertEquals((string) $this->companyA->id, (string) $user->customer_id);
        $this->assertTrue($user->hasRole('customer'));

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => $message === 'customer.account_created.email_failed'
                && ($context['company_email'] ?? null) === $this->companyA->email
                && ($context['user_email'] ?? null) === $userEmail)
            ->once();
    }

    public function test_missing_company_email_skips_sending_and_warns_super_admin(): void
    {
        Notification::fake();
        Log::spy();

        $uniq = uniqid('noemail_');
        $companyWithoutEmail = Customer::create([
            'company_name' => 'PT Tanpa Email '.$uniq,
            'pic_name' => 'PIC Kosong',
            'email' => null,
            'phone' => '081200001111',
        ]);

        $userEmail = "cust_no_pt_email_{$uniq}@user.co.id";

        $response = $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Customer Tanpa Email PT',
            'email' => $userEmail,
            'phone' => '081200002222',
            'role' => 'customer',
            'company_id' => (string) $companyWithoutEmail->id,
            'password' => 'Password@123',
            'password_confirmation' => 'Password@123',
            'status' => 'active',
        ]);

        $response->assertRedirect('/kelola-akun');
        $response->assertSessionHas('success');
        $response->assertSessionHas('warning');
        $this->assertStringContainsString($companyWithoutEmail->company_name, (string) session('warning'));

        Notification::assertNothingSent();

        $user = User::where('email', $userEmail)->first();
        $this->assertNotNull($user);
        $this->assertEquals((string) $companyWithoutEmail->id, (string) $user->customer_id);
    }

    public function test_invalid_company_email_skips_sending_and_warns_super_admin(): void
    {
        Notification::fake();

        $uniq = uniqid('badmail_');
        $companyWithInvalidEmail = Customer::create([
            'company_name' => 'PT Email Rusak '.$uniq,
            'pic_name' => 'PIC Rusak',
            'email' => 'bukan-format-email',
            'phone' => '081200003333',
        ]);

        $userEmail = "cust_bad_pt_email_{$uniq}@user.co.id";

        $response = $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Customer Email PT Rusak',
            'email' => $userEmail,
            'phone' => '081200004444',
            'role' => 'customer',
            'company_id' => (string) $companyWithInvalidEmail->id,
            'password' => 'Password@123',
            'password_confirmation' => 'Password@123',
            'status' => 'active',
        ]);

        $response->assertRedirect('/kelola-akun');
        $response->assertSessionHas('success');
        $response->assertSessionHas('warning');

        Notification::assertNothingSent();
        $this->assertDatabaseHas('users', [
            'email' => $userEmail,
            'customer_id' => $companyWithInvalidEmail->id,
        ]);
    }

    public function test_creating_non_customer_role_does_not_send_customer_email_notification(): void
    {
        Notification::fake();

        $uniq = uniqid('staff_');
        $staffEmail = "staff_no_mail_{$uniq}@gtd.co.id";

        $response = $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'Staff Internal',
            'email' => $staffEmail,
            'phone' => '081299990000',
            'role' => 'staff',
            'company_id' => (string) $this->companyA->id,
            'password' => 'Password@123',
            'password_confirmation' => 'Password@123',
            'status' => 'active',
        ]);

        $response->assertRedirect('/kelola-akun');
        $response->assertSessionHas('success', 'New account created successfully.');
        $response->assertSessionMissing('warning');

        Notification::assertNothingSent();

        $user = User::where('email', $staffEmail)->first();
        $this->assertNotNull($user);
        $this->assertNull($user->customer_id);
        $this->assertTrue($user->hasRole('staff'));
    }

    public function test_create_page_and_companies_endpoint_include_company_email(): void
    {
        $this->actingAs($this->superAdmin)->get('/kelola-akun/tambah')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('KelolaAkun/TambahAkun', false)
                ->where('companies', fn ($companies) => collect($companies)->contains(
                    fn ($c) => $c['id'] === (string) $this->companyA->id
                        && $c['email'] === $this->companyA->email
                ))
            );

        $this->actingAs($this->superAdmin)->getJson('/kelola-akun/companies')
            ->assertOk()
            ->assertJsonFragment([
                'id' => (string) $this->companyA->id,
                'name' => $this->companyA->company_name,
                'email' => $this->companyA->email,
            ]);
    }

    public function test_end_to_end_array_mailer_delivers_mime_email_only_to_selected_company_address(): void
    {
        config(['mail.default' => 'array']);
        config(['app.url' => 'https://portal.gtd-movelog.test']);

        /** @var \Illuminate\Mail\Transport\ArrayTransport $transport */
        $transport = app('mailer')->getSymfonyTransport();
        $transport->flush();

        $uniq = uniqid('e2e_');
        $userEmail = "e2e_customer_{$uniq}@gtd.co.id";
        $rawPassword = 'TempPassword@123!';

        $this->actingAs($this->superAdmin)->post('/kelola-akun/tambah', [
            'name' => 'E2E Customer User',
            'email' => $userEmail,
            'phone' => '081233334444',
            'role' => 'customer',
            'company_id' => (string) $this->companyB->id,
            'password' => $rawPassword,
            'password_confirmation' => $rawPassword,
            'status' => 'active',
        ])->assertRedirect('/kelola-akun');

        $messages = $transport->messages();
        $this->assertCount(1, $messages);

        /** @var \Symfony\Component\Mime\Email $email */
        $email = $messages[0]->getOriginalMessage();
        $toAddresses = array_map(fn ($addr) => $addr->getAddress(), $email->getTo());

        $this->assertSame([$this->companyB->email], $toAddresses);
        $this->assertNotContains($this->companyA->email, $toAddresses);
        $this->assertNotContains($this->superAdmin->email, $toAddresses);
        $this->assertNotContains($userEmail, $toAddresses);

        $htmlBody = (string) $email->getHtmlBody();
        $this->assertStringContainsString($this->companyB->company_name, $htmlBody);
        $this->assertStringContainsString('E2E Customer User', $htmlBody);
        $this->assertStringContainsString($userEmail, $htmlBody);
        $this->assertStringContainsString('https://portal.gtd-movelog.test/activate-account/', $htmlBody);
        $this->assertStringNotContainsString($rawPassword, $htmlBody);
    }
}
