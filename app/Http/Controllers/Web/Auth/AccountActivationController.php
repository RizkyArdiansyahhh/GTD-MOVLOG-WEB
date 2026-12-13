<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ActivateAccountRequest;
use App\Services\AccountActivationService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Handles customer account activation links sent to company email addresses.
 */
class AccountActivationController extends Controller
{
    public function __construct(
        private readonly AccountActivationService $accountActivationService,
    ) {}

    /**
     * GET /activate-account/{token}
     */
    public function show(string $token): Response
    {
        $inspection = $this->accountActivationService->inspectTokenStatus($token);
        $record = $inspection['token'];
        $user = $record?->user;

        return Inertia::render('Auth/ActivateAccount', [
            'token' => $inspection['status'] === 'valid' ? $token : '',
            'tokenStatus' => $inspection['status'],
            'account' => $user ? [
                'name' => $user->name,
                'companyName' => $user->customer?->company_name,
                'email' => $user->email,
                'hasEmail' => $user->email !== null,
            ] : null,
        ]);
    }

    /**
     * POST /activate-account
     */
    public function store(ActivateAccountRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $this->accountActivationService->activate(
            rawToken: (string) $validated['token'],
            emailInput: $validated['email'] ?? null,
            plainPassword: (string) $validated['password'],
        );

        return redirect()->route('login')
            ->with('success', 'Your account has been activated. Please sign in with your personal email and password.');
    }
}
