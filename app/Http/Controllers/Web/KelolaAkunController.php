<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\DTOs\UserDTO;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\ToggleUserStatusRequest;
use App\Models\Customer;
use App\Models\User;
use App\Notifications\CustomerAccountCreatedNotification;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kelola Akun Controller (Web / Inertia)
 *
 * Handles the account management page for super-admin users.
 * Fetches real user data from the database with search, role filter,
 * and status filter support.
 */
class KelolaAkunController extends Controller
{
    /**
     * Map Spatie role names to Indonesian display labels.
     */
    private const ROLE_MAP = [
        'super-admin'  => 'Super Admin',
        'supervisor'   => 'Supervisor',
        'staff'        => 'Staff',
        'customer'     => 'Customer',
        'field-worker' => 'Field Worker',
    ];

    public function __construct(
        private readonly UserService $userService,
    ) {}

    /**
     * GET /kelola-akun
     * Display the account management listing page.
     */
    public function index(Request $request): Response
    {
        $perPage = (int) $request->input('per_page', 10);

        // Delegate filtering/pagination to Service → Repository (layered architecture).
        $users = $this->userService->listFiltered(
            $request->only(['search', 'role', 'status', 'company_id']),
            $perPage
        );

        // ── Transform users for frontend ──
        $transformedUsers = $users->through(function (User $user) {
            $firstRole = $user->roles->first()?->name;

            return [
                'id' => (string) $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->status === UserStatus::Active ? 'Active' : 'Inactive',
                'role' => $this->mapRoleLabel($firstRole),
                'avatarUrl' => $user->avatar_url
                    ?? 'https://ui-avatars.com/api/?name='.urlencode($user->name).'&background=F5B800&color=fff&bold=true&size=128',
                'phone' => $user->phone,
                'companyName' => $user->customer?->company_name,
                'customerId' => $user->customer_id,
                'createdAt' => $user->created_at?->toISOString(),
            ];
        });

        // ── Stats ──
        $totalUsers = User::count();
        $inactiveUsers = User::where('status', UserStatus::Inactive)->count();

        // Count users by internal roles (non-customer)
        $internalRoles = ['super-admin', 'supervisor', 'staff', 'field-worker'];
        $adminInternal = User::whereHas('roles', function ($q) use ($internalRoles) {
            $q->whereIn('name', $internalRoles);
        })->where('status', UserStatus::Active)->count();

        $customerCount = User::whereHas('roles', function ($q) {
            $q->where('name', 'customer');
        })->count();

        // Available display labels for filter dropdown
        $availableRoles = array_values(self::ROLE_MAP);

        // Available companies list (from registered customers in Submit Berkas)
        $companies = Customer::orderBy('company_name', 'asc')
            ->get(['id', 'company_name', 'email', 'pic_name', 'phone'])
            ->unique('company_name')
            ->values()
            ->map(fn (Customer $customer) => [
                'id' => (string) $customer->id,
                'name' => $customer->company_name,
                'company_name' => $customer->company_name,
                'email' => $customer->email,
                'pic_name' => $customer->pic_name,
                'phone' => $customer->phone,
            ])
            ->all();

        return Inertia::render('KelolaAkun/Index', [
            'users' => $transformedUsers,
            'stats' => [
                'totalUsers' => $totalUsers,
                'totalUsersThisMonth' => User::where('created_at', '>=', now()->startOfMonth())->count(),
                'adminInternal' => $adminInternal,
                'customer' => $customerCount,
                'inactiveAccounts' => $inactiveUsers,
            ],
            'availableRoles' => $availableRoles,
            'companies' => $companies,
            'filters' => $request->only(['search', 'role', 'status', 'company_id', 'per_page']),
        ]);
    }

    /**
     * PATCH /kelola-akun/{user}/status
     * Toggle or update account status for a specific user.
     */
    public function toggleStatus(ToggleUserStatusRequest $request, User $user)
    {
        // Business Rule Safeguard: Prevent self-deactivation of currently logged-in user
        if ($request->user() && $user->id === $request->user()->id) {
            $statusInput = strtolower($request->input('status', ''));
            if (in_array($statusInput, ['tidak aktif', 'inactive'])) {
                return redirect()->back()->withErrors([
                    'status' => 'You cannot deactivate your own account.',
                ]);
            }
        }

        $validated = $request->validated();

        $newStatusValue = match (strtolower($validated['status'])) {
            'active' => UserStatus::Active->value,
            'inactive' => UserStatus::Inactive->value,
            default => UserStatus::Inactive->value,
        };

        $user->update([
            'status' => $newStatusValue,
        ]);

        $actionLabel = $newStatusValue === UserStatus::Active->value ? 'activated' : 'deactivated';

        return redirect()->to('/kelola-akun')->with('success', "Account {$user->name} has been {$actionLabel}.");
    }

    /**
     * GET /kelola-akun/companies
     * Retrieve available companies for customer account assignment.
     */
    public function getCompanies(): JsonResponse
    {
        $companies = Customer::orderBy('company_name', 'asc')
            ->get(['id', 'company_name', 'email', 'pic_name', 'phone'])
            ->unique('company_name')
            ->values()
            ->map(fn (Customer $customer) => [
                'id' => (string) $customer->id,
                'name' => $customer->company_name,
                'company_name' => $customer->company_name,
                'email' => $customer->email,
                'pic_name' => $customer->pic_name,
                'phone' => $customer->phone,
            ])
            ->all();

        return response()->json($companies);
    }

    /**
     * GET /kelola-akun/tambah
     * Show the Tambah Akun (Add Account) form.
     */
    public function create(): Response
    {
        $availableRoles = collect(UserRole::cases())->map(fn (UserRole $role) => [
            'value' => $role->value,
            'label' => $role->label(),
        ])->values()->all();

        $companies = Customer::orderBy('company_name', 'asc')
            ->get(['id', 'company_name', 'email', 'pic_name', 'phone'])
            ->unique('company_name')
            ->values()
            ->map(fn (Customer $customer) => [
                'id' => (string) $customer->id,
                'name' => $customer->company_name,
                'company_name' => $customer->company_name,
                'email' => $customer->email,
                'pic_name' => $customer->pic_name,
                'phone' => $customer->phone,
            ])
            ->all();

        return Inertia::render('KelolaAkun/TambahAkun', [
            'availableRoles' => $availableRoles,
            'companies' => $companies,
        ]);
    }

    /**
     * POST /kelola-akun/tambah
     * Store a newly created user from the Tambah Akun form.
     */
    public function store(StoreUserRequest $request): RedirectResponse
    {
        $plainPassword = (string) $request->input('password');
        $user = $this->userService->create(UserDTO::from($request->validated()));

        $isCustomer = in_array(strtolower((string) $request->input('role')), [
            UserRole::Customer->value,
            'customer',
        ], true) || !empty($user->customer_id);

        if ($isCustomer && !empty($user->email)) {
            try {
                $customer = $user->customer_id ? Customer::find($user->customer_id) : null;
                $companyName = $customer ? $customer->company_name : '';

                $notification = new CustomerAccountCreatedNotification(
                    name: $user->name,
                    email: $user->email,
                    plainPassword: $plainPassword,
                    companyName: $companyName,
                );

                $user->notify($notification);

                // Jika PT memiliki email resmi terdaftar dan berbeda dari email user,
                // kirimkan juga ke email PT tersebut agar pasti sampai.
                if ($customer && !empty($customer->email) && strcasecmp($customer->email, $user->email) !== 0) {
                    Notification::route('mail', $customer->email)->notify($notification);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to send CustomerAccountCreatedNotification: ' . $e->getMessage());
            }
        }

        return redirect()->route('kelola-akun')
            ->with('success', 'New account created successfully.');
    }

    /**
     * Map Spatie role names to Indonesian display labels.
     */
    private function mapRoleLabel(?string $role): string
    {
        if (! $role) {
            return 'No Role';
        }

        return self::ROLE_MAP[strtolower($role)] ?? ucfirst($role);
    }

    /**
     * Unmap display label back to Spatie role name.
     */
    private function unmapRoleLabel(string $label): string
    {
        $flipped = array_flip(self::ROLE_MAP);

        return $flipped[$label] ?? strtolower($label);
    }
}
