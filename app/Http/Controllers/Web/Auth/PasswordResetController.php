<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PasswordService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Password Reset Controller (Web)
 *
 * Guest-only forgot/reset password flow using Laravel's password broker.
 * Responses are intentionally generic so callers cannot enumerate
 * registered email addresses.
 */
class PasswordResetController extends Controller
{
    /**
     * Single source of truth for the forgot-password response.
     *
     * Must be returned verbatim for registered, unregistered, throttled,
     * and mail-transport-failure cases so callers cannot enumerate
     * registered email addresses.
     */
    public const GENERIC_SUCCESS = 'If the email address is registered, a password reset link has been sent.';

    /**
     * GET /forgot-password
     */
    public function create(): Response
    {
        return Inertia::render('Auth/ForgotPassword');
    }

    /**
     * POST /forgot-password
     * Send the reset link. Always responds with success to prevent
     * user enumeration, whether or not the email is registered.
     */
    public function store(Request $request): RedirectResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge([
                'email' => User::normalizeEmail($request->input('email')),
            ]);
        }

        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = (string) $request->input('email');

        $targetUser = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        // Prevent unactivated customer accounts from using password reset as an activation shortcut.
        if ($targetUser && $targetUser->hasRole(UserRole::Customer->value) && $targetUser->email_verified_at === null) {
            Log::warning('password.reset.blocked_unactivated_customer', [
                'user_id' => (string) $targetUser->id,
                'ip' => $request->ip(),
            ]);

            return back()->with('success', self::GENERIC_SUCCESS);
        }

        try {
            $status = Password::sendResetLink($request->only('email'));

            Log::info('password.reset.link_requested', [
                'email' => $email,
                'status' => $status,
                'ip' => $request->ip(),
            ]);

            if ($status !== Password::RESET_LINK_SENT) {
                Log::warning('password.reset.link_not_sent', [
                    'email' => $email,
                    'status' => $status,
                    'ip' => $request->ip(),
                ]);
            }
        } catch (Throwable $e) {
            Log::error('password.reset.mail_failed', [
                'email' => $email,
                'ip' => $request->ip(),
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
        }

        return back()->with('success', self::GENERIC_SUCCESS);
    }

    /**
     * GET /reset-password/{token}
     */
    public function edit(Request $request, string $token): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'token' => $token,
            'email' => (string) $request->query('email', ''),
        ]);
    }

    /**
     * POST /reset-password
     * Reset the password, invalidate the token, then redirect to login
     * for a manual sign-in (no auto-login).
     *
     * @throws ValidationException
     */
    public function update(Request $request): RedirectResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge([
                'email' => User::normalizeEmail($request->input('email')),
            ]);
        }

        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => [
                'required',
                'string',
                'confirmed',
                PasswordRule::min(8)->letters()->mixedCase()->numbers()->symbols(),
            ],
        ]);

        $email = (string) $request->input('email');
        $targetUser = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if ($targetUser && $targetUser->hasRole(UserRole::Customer->value) && $targetUser->email_verified_at === null) {
            throw ValidationException::withMessages([
                'email' => [__(Password::INVALID_USER)],
            ]);
        }

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user) use ($request) {
                app(PasswordService::class)
                    ->updatePassword($user, $request->input('password'));

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }

        return redirect()->route('login')
            ->with('success', 'Your password has been reset. Please sign in with your new password.');
    }
}
