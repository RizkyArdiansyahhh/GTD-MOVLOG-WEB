<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\DTOs\UserDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Models\Customer;
use App\Services\CustomerAccountNotificationService;
use App\Services\UserService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * User Controller (Web / Inertia)
 *
 * Handles Inertia.js responses for the Admin Dashboard user management.
 * Thin controller: all business logic in UserService.
 */
class UserController extends Controller
{
    public function __construct(
        private readonly UserService $userService,
        private readonly CustomerAccountNotificationService $customerAccountNotificationService,
    ) {}

    /**
     * GET /users
     * Display the user listing page.
     */
    public function index(): Response
    {
        Gate::authorize('viewAny', \App\Models\User::class);

        $users = $this->userService->list(
            perPage: (int) request()->query('per_page', 15),
            search: request()->query('search'),
        );

        return Inertia::render('Users/Index', [
            'users'   => $users,
            'filters' => request()->only(['search', 'per_page']),
        ]);
    }

    /**
     * GET /users/create
     * Show the create user form.
     */
    public function create(): Response
    {
        Gate::authorize('create', \App\Models\User::class);

        return Inertia::render('Users/Create');
    }

    /**
     * POST /users
     * Store a newly created user.
     */
    public function store(StoreUserRequest $request): RedirectResponse
    {
        $user = $this->userService->create(UserDTO::from($request->validated()));

        $notificationResult = $this->customerAccountNotificationService->notifyCompanyAccountCreated($user);
        $flash = $this->customerAccountNotificationService->buildFlashMessages(
            $notificationResult,
            'User created successfully.',
        );

        $redirect = redirect()->route('users.index')->with('success', $flash['success']);

        if (isset($flash['warning'])) {
            $redirect->with('warning', $flash['warning']);
        }

        return $redirect;
    }

    /**
     * GET /users/{user}
     * Show a user's profile.
     */
    public function show(string $user): Response
    {
        $userData = $this->userService->findById($user);

        Gate::authorize('view', $userData);

        return Inertia::render('Users/Show', [
            'user' => $userData,
        ]);
    }

    /**
     * GET /users/{user}/edit
     * Show the edit form for a user.
     */
    public function edit(string $user): Response
    {
        $userData = $this->userService->findById($user);

        Gate::authorize('update', $userData);

        // Load customer relation so we can pass customer_id to the frontend
        $userData->loadMissing('customer');

        $companies = Customer::orderBy('company_name', 'asc')
            ->get(['id', 'company_name'])
            ->unique('company_name')
            ->values()
            ->map(fn (Customer $customer) => [
                'id'           => (string) $customer->id,
                'name'         => $customer->company_name,
                'company_name' => $customer->company_name,
            ])
            ->all();

        return Inertia::render('Users/Edit', [
            'user' => [
                'id'          => (string) $userData->id,
                'name'        => $userData->name,
                'email'       => $userData->email,
                'role'        => $userData->roles->first()?->name ?? 'staff',
                'status'      => $userData->status->value,
                'phone'       => $userData->phone,
                'customer_id' => $userData->customer_id,
            ],
            'companies' => $companies,
        ]);
    }

    /**
     * PUT /users/{user}
     * Update an existing user.
     */
    public function update(UpdateUserRequest $request, string $user): RedirectResponse
    {
        $this->userService->update($user, UserDTO::from($request->validated()));

        return redirect()->route('kelola-akun')
            ->with('success', 'User data updated successfully.');
    }

    /**
     * DELETE /users/{user}
     * Delete a user.
     */
    public function destroy(string $user)
    {
        $request = request();
        $userModel = \App\Models\User::find($user);

        if (!$userModel) {
            if ($request->expectsJson() && !$request->header('X-Inertia')) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not found.',
                ], 404);
            }
            return redirect()->back()->withErrors(['error' => 'User not found.']);
        }

        if ($request->user() && $request->user()->cannot('delete', $userModel)) {
            $msg = 'You do not have permission to delete this user.';
            if ($request->expectsJson() && !$request->header('X-Inertia')) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return redirect()->back()->withErrors(['error' => $msg]);
        }

        try {
            $this->userService->delete($user, $request->user());
        } catch (\App\Exceptions\BusinessException $e) {
            if ($request->expectsJson() && !$request->header('X-Inertia')) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            if ($request->expectsJson() && !$request->header('X-Inertia')) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not found.',
                ], 404);
            }
            return redirect()->back()->withErrors(['error' => 'User not found.']);
        } catch (\Throwable $e) {
            if ($request->expectsJson() && !$request->header('X-Inertia')) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage() ?: 'Failed to delete user.',
                ], 500);
            }
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }

        if ($request->expectsJson() && !$request->header('X-Inertia')) {
            return response()->json([
                'success' => true,
                'message' => 'User deleted successfully.',
            ]);
        }

        return redirect()->back()->with('success', 'User deleted successfully.');
    }
}
