import { useState, useMemo, useEffect, useRef } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Users, ShieldCheck, UserCheck, UserX, Plus, AlertCircle } from 'lucide-react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import { PageHeader } from '@/Components/ui';
import type { PageProps } from '@/types';
import UserStatsCard from './components/UserStatsCard';
import UserFilters from './components/UserFilters';
import UserTable from './components/UserTable';
import Pagination from './components/Pagination';
import UserStatusConfirmationModal from './components/UserStatusConfirmationModal';
import UserDeleteConfirmationModal from './components/UserDeleteConfirmationModal';
import ToastNotification, { type ToastMessage } from './components/ToastNotification';
import type { KelolaAkunUser } from './types';
import { seederUsers, seederStats, roleOptions as defaultRoleOptions } from './data';

// ─────────────────────────────────────────────
// Props interface
// ─────────────────────────────────────────────
interface StatsData {
    totalUsers: number;
    totalUsersThisMonth: number;
    adminInternal: number;
    customer: number;
    inactiveAccounts: number;
}

interface PaginatedUsers {
    data: KelolaAkunUser[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

interface CompanyOption {
    id: string;
    name: string;
    company_name?: string;
    email?: string;
    pic_name?: string;
    phone?: string;
}

interface Filters {
    search?: string;
    role?: string;
    status?: string;
    company_id?: string;
    per_page?: string;
}

interface KelolaAkunProps extends PageProps {
    users?: PaginatedUsers;
    stats?: StatsData;
    availableRoles?: string[];
    companies?: CompanyOption[];
    filters?: Filters;
    flash?: {
        success?: string;
        error?: string;
    };
}

const ITEMS_PER_PAGE = 5;

// ─────────────────────────────────────────────
// Kelola Akun Page
// ─────────────────────────────────────────────
export default function Index() {
    const pageProps = usePage<KelolaAkunProps>().props;
    const { users, stats, availableRoles, companies = [], filters, auth } = pageProps;

    // ── Access control ──
    const isSuperAdmin = useMemo(() => {
        if (!auth?.user) return true;
        const roles = auth.user.roles || [];
        return roles.includes('super-admin') || roles.includes('Super Admin');
    }, [auth]);

    // Determine if server data is present (even when result set is empty).
    const hasServerData = Boolean(users && Array.isArray(users.data));

    // Base user list: server data if available, otherwise exact AdminUserSeeder data
    const [localUsers, setLocalUsers] = useState<KelolaAkunUser[]>(seederUsers);
    const baseUsers: KelolaAkunUser[] = hasServerData ? (users as PaginatedUsers).data : localUsers;
    const isEmptyServerResult = hasServerData && (users as PaginatedUsers).data.length === 0;

    const [search, setSearch] = useState(filters?.search ?? '');
    const [roleFilter, setRoleFilter] = useState(filters?.role ?? 'All Roles');
    const [statusFilter, setStatusFilter] = useState(filters?.status ?? 'All Statuses');
    const [companyFilter, setCompanyFilter] = useState(filters?.company_id ?? '');
    const [currentPage, setCurrentPage] = useState(users?.current_page ?? 1);
    const [isSearching, setIsSearching] = useState(false);
    const searchDebounceRef = useRef<ReturnType<typeof setTimeout> | null>(null);

    const isFirstFilterRunRef = useRef(true);
    const skipNextFilterEffectRef = useRef(false);

    const cancelPendingSearch = () => {
        if (searchDebounceRef.current) {
            clearTimeout(searchDebounceRef.current);
            searchDebounceRef.current = null;
        }
    };

    const fetchFiltered = (params: { search: string; role: string; status: string; company_id?: string; page?: string | number }) => {
        router.get('/kelola-akun', params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => setIsSearching(true),
            onFinish: () => setIsSearching(false),
        });
    };

    // Single debounced server search (400ms) for search + role + status + company.
    useEffect(() => {
        if (!hasServerData) return;
        if (isFirstFilterRunRef.current) {
            isFirstFilterRunRef.current = false;
            return;
        }
        if (skipNextFilterEffectRef.current) {
            skipNextFilterEffectRef.current = false;
            return;
        }
        cancelPendingSearch();
        searchDebounceRef.current = setTimeout(() => {
            fetchFiltered({ search, role: roleFilter, status: statusFilter, company_id: companyFilter });
        }, 400);
        return () => {
            cancelPendingSearch();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search, roleFilter, statusFilter, companyFilter]);

    const serverPage = users?.current_page;
    useEffect(() => {
        setCurrentPage(serverPage ?? 1);
    }, [serverPage]);

    const serverSearch = filters?.search;
    useEffect(() => {
        if (serverSearch !== undefined) setSearch(serverSearch);
    }, [serverSearch]);

    const serverRole = filters?.role;
    useEffect(() => {
        if (serverRole !== undefined) setRoleFilter(serverRole);
    }, [serverRole]);

    const serverStatus = filters?.status;
    useEffect(() => {
        if (serverStatus !== undefined) setStatusFilter(serverStatus);
    }, [serverStatus]);

    const serverCompany = filters?.company_id;
    useEffect(() => {
        if (serverCompany !== undefined) setCompanyFilter(serverCompany);
    }, [serverCompany]);

    // State for Status Confirmation Modal, Delete Confirmation Modal & Toast
    const [modalUser, setModalUser] = useState<KelolaAkunUser | null>(null);
    const [isSubmittingStatus, setIsSubmittingStatus] = useState(false);
    const [updatingUserId, setUpdatingUserId] = useState<string | null>(null);
    const [deleteModalUser, setDeleteModalUser] = useState<KelolaAkunUser | null>(null);
    const [isSubmittingDelete, setIsSubmittingDelete] = useState(false);
    const [toast, setToast] = useState<ToastMessage | null>(null);

    // Filtered users (works for both server fallback and local client filter)
    const filteredUsers = useMemo(() => {
        if (hasServerData) return baseUsers; // Server already filtered

        return baseUsers.filter((user) => {
            const matchSearch =
                search === '' ||
                user.name.toLowerCase().includes(search.toLowerCase()) ||
                user.email.toLowerCase().includes(search.toLowerCase()) ||
                (user.companyName && user.companyName.toLowerCase().includes(search.toLowerCase()));

            const matchRole =
                roleFilter === 'All Roles' || roleFilter === 'Semua Role' || user.role === roleFilter;

            const matchStatus =
                statusFilter === 'All Statuses' || statusFilter === 'Semua Status' || user.status === statusFilter || (statusFilter === 'Active' && (user.status === 'Active' || user.status === 'Aktif')) || (statusFilter === 'Inactive' && (user.status === 'Inactive' || user.status === 'Tidak Aktif'));

            const matchCompany =
                !companyFilter || user.customerId === companyFilter || user.companyName === companyFilter;

            return matchSearch && matchRole && matchStatus && matchCompany;
        });
    }, [baseUsers, search, roleFilter, statusFilter, companyFilter, hasServerData]);

    // Computed stats
    const displayStats: StatsData = useMemo(() => {
        if (stats) return stats;

        const total = baseUsers.length;
        const customerCount = baseUsers.filter((u) => u.role === 'Customer').length;
        const adminCount = total - customerCount;
        const inactiveCount = baseUsers.filter((u) => u.status === 'Inactive').length;

        return {
            totalUsers: total,
            totalUsersThisMonth: total,
            adminInternal: adminCount,
            customer: customerCount,
            inactiveAccounts: inactiveCount,
        };
    }, [stats, baseUsers]);

    // Available role options
    const roleOptions = availableRoles && availableRoles.length > 0
        ? ['All Roles', ...availableRoles]
        : Array.from(defaultRoleOptions);

    // Handlers
    const hasActiveFilters = search !== '' || (roleFilter !== 'All Roles' && roleFilter !== 'Semua Role') || (statusFilter !== 'All Statuses' && statusFilter !== 'Semua Status') || companyFilter !== '';

    const handleSearchChange = (value: string) => {
        setSearch(value);
    };

    const handleSearchSubmit = () => {
        if (!hasServerData) return;
        cancelPendingSearch();
        fetchFiltered({ search, role: roleFilter, status: statusFilter, company_id: companyFilter });
    };

    const handleRoleChange = (value: string) => {
        setRoleFilter(value);
    };

    const handleStatusChange = (value: string) => {
        setStatusFilter(value);
    };

    const handleCompanyFilterChange = (value: string) => {
        setCompanyFilter(value);
    };

    const handleReset = () => {
        cancelPendingSearch();
        skipNextFilterEffectRef.current = true;
        setSearch('');
        setRoleFilter('All Roles');
        setStatusFilter('All Statuses');
        setCompanyFilter('');
        setCurrentPage(1);
        if (hasServerData) {
            fetchFiltered({ search: '', role: 'All Roles', status: 'All Statuses', company_id: '' });
        } else {
            skipNextFilterEffectRef.current = false;
        }
    };

    const handlePageChange = (page: number) => {
        setCurrentPage(page);
        if (hasServerData) {
            cancelPendingSearch();
            fetchFiltered({ search, role: roleFilter, status: statusFilter, company_id: companyFilter, page: String(page) });
        }
    };

    // Status toggle handlers
    const handleStatusToggleClick = (user: KelolaAkunUser) => {
        setModalUser(user);
    };

    const handleConfirmStatusChange = () => {
        if (!modalUser) return;

        const nextStatus = modalUser.status === 'Active' ? 'Inactive' : 'Active';
        const actionLabel = nextStatus === 'Active' ? 'activated' : 'deactivated';

        setIsSubmittingStatus(true);
        setUpdatingUserId(modalUser.id);

        const updateLocal = () => {
            setLocalUsers((prev) =>
                prev.map((u) => (u.id === modalUser.id ? { ...u, status: nextStatus } : u))
            );
        };

        if (hasServerData) {
            router.patch(
                `/kelola-akun/${modalUser.id}/status`,
                { status: nextStatus },
                {
                    preserveScroll: true,
                    preserveState: false,
                    onSuccess: () => {
                        updateLocal();
                        setIsSubmittingStatus(false);
                        setUpdatingUserId(null);
                        setModalUser(null);
                    },
                    onError: (errs) => {
                        setIsSubmittingStatus(false);
                        setUpdatingUserId(null);
                        setModalUser(null);
                        const msg = (errs as Record<string, string>)?.status || 'Failed to update account status.';
                        setToast({
                            id: String(Date.now()),
                            type: 'error',
                            message: msg,
                        });
                    },
                }
            );
        } else {
            setTimeout(() => {
                updateLocal();
                setIsSubmittingStatus(false);
                setUpdatingUserId(null);
                setModalUser(null);
                setToast({
                    id: String(Date.now()),
                    type: 'success',
                    message: `✅ Account ${modalUser.name} has been ${actionLabel}.`,
                });
            }, 300);
        }
    };

    // Delete user handlers
    const handleDeleteClick = (user: KelolaAkunUser) => {
        setDeleteModalUser(user);
    };

    const handleConfirmDelete = () => {
        if (!deleteModalUser) return;

        setIsSubmittingDelete(true);

        const updateLocal = () => {
            setLocalUsers((prev) => prev.filter((u) => u.id !== deleteModalUser.id));
        };

        if (hasServerData) {
            router.delete(`/users/${deleteModalUser.id}`, {
                preserveScroll: true,
                preserveState: false,
                onSuccess: () => {
                    updateLocal();
                    setIsSubmittingDelete(false);
                    setDeleteModalUser(null);
                },
                onError: (errs) => {
                    setIsSubmittingDelete(false);
                    setDeleteModalUser(null);
                    const msg = (errs as Record<string, string>)?.error || (errs as Record<string, string>)?.message || 'Failed to delete user.';
                    setToast({
                        id: String(Date.now()),
                        type: 'error',
                        message: msg,
                    });
                },
            });
        } else {
            setTimeout(() => {
                updateLocal();
                setIsSubmittingDelete(false);
                setDeleteModalUser(null);
                setToast({
                    id: String(Date.now()),
                    type: 'success',
                    message: '✅ User deleted successfully.',
                });
            }, 300);
        }
    };

    // Pagination bounds
    const totalPages = hasServerData ? ((users as PaginatedUsers).last_page ?? 1) : Math.max(1, Math.ceil(filteredUsers.length / ITEMS_PER_PAGE));
    const paginatedUsers = hasServerData ? filteredUsers : filteredUsers.slice((currentPage - 1) * ITEMS_PER_PAGE, currentPage * ITEMS_PER_PAGE);
    const totalItems = hasServerData ? ((users as PaginatedUsers).total ?? filteredUsers.length) : filteredUsers.length;

    return (
        <DashboardLayout>
            <Head title="Account Management — Global Trans Djaya" />

            {/* Floating Toast Notification */}
            <ToastNotification toast={toast} onClose={() => setToast(null)} />

            {/* Status Confirmation Modal */}
            <UserStatusConfirmationModal
                isOpen={modalUser !== null}
                user={modalUser}
                onClose={() => setModalUser(null)}
                onConfirm={handleConfirmStatusChange}
                isSubmitting={isSubmittingStatus}
            />

            {/* Delete Confirmation Modal */}
            <UserDeleteConfirmationModal
                isOpen={deleteModalUser !== null}
                user={deleteModalUser}
                onClose={() => setDeleteModalUser(null)}
                onConfirm={handleConfirmDelete}
                isSubmitting={isSubmittingDelete}
            />

            {!isSuperAdmin ? (
                <div className="bg-white rounded-xl border border-red-100 shadow-sm p-8 text-center my-8">
                    <div
                        className="flex items-center justify-center rounded-full mx-auto mb-4"
                        style={{ width: 56, height: 56, backgroundColor: '#fef2f2' }}
                    >
                        <AlertCircle size={28} className="text-red-500" strokeWidth={1.8} />
                    </div>
                    <h2 className="text-lg font-bold text-slate-900 mb-1">Access Denied</h2>
                    <p className="text-sm text-slate-500 max-w-md mx-auto">
                        The <strong>Account Management</strong> page is only accessible to users with the <strong>super-admin</strong> role.
                    </p>
                </div>
            ) : (
                <>
                    {/* ── Header ── */}
                    <div className="mb-6">
                        <PageHeader
                            title="Account Management"
                            subtitle="Manage all user accounts including roles, PT/Perusahaan association, status, and recent activity."
                            actions={
                                <Link
                                    href="/kelola-akun/tambah"
                                    className="flex items-center justify-center gap-2 rounded-xl px-5 text-sm font-semibold shadow-lg transition-all duration-200 hover:shadow-xl hover:brightness-110 active:scale-[0.98] shrink-0 cursor-pointer w-full sm:w-auto text-decoration-none"
                                    style={{
                                        height: 44,
                                        backgroundColor: '#F6C343',
                                        color: '#06283A',
                                    }}
                                >
                                    <Plus size={18} strokeWidth={2.2} />
                                    Add New User
                                </Link>
                            }
                        />
                    </div>

                    {/* ── Stats Cards ── */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                        <UserStatsCard
                            label="Total Users"
                            value={displayStats.totalUsers.toLocaleString('en-US')}
                            subtitle={`+${displayStats.totalUsersThisMonth} users this month`}
                            icon={Users}
                            accent="#6366f1"
                        />
                        <UserStatsCard
                            label="Admin Internal"
                            value={displayStats.adminInternal.toLocaleString('en-US')}
                            subtitle="Active"
                            icon={ShieldCheck}
                            accent="#3b82f6"
                        />
                        <UserStatsCard
                            label="Customer"
                            value={displayStats.customer.toLocaleString('en-US')}
                            subtitle="Registered"
                            icon={UserCheck}
                            accent="#10b981"
                        />
                        <UserStatsCard
                            label="Inactive Accounts"
                            value={displayStats.inactiveAccounts.toLocaleString('en-US')}
                            subtitle="Needs review"
                            icon={UserX}
                            accent="#ef4444"
                        />
                    </div>

                    {/* ── Filters ── */}
                    <UserFilters
                        search={search}
                        onSearchChange={handleSearchChange}
                        onSearchSubmit={handleSearchSubmit}
                        roleFilter={roleFilter}
                        onRoleFilterChange={handleRoleChange}
                        companyFilter={companyFilter}
                        onCompanyFilterChange={handleCompanyFilterChange}
                        statusFilter={statusFilter}
                        onStatusFilterChange={handleStatusChange}
                        onReset={handleReset}
                        hasActiveFilters={hasActiveFilters}
                        roleOptions={roleOptions}
                        companies={companies}
                    />

                    {/* ── User Table ── */}
                    {isSearching && (
                        <p className="text-xs text-slate-400 mb-2" role="status">
                            Mencari…
                        </p>
                    )}
                    <UserTable
                        users={paginatedUsers}
                        onStatusToggleClick={handleStatusToggleClick}
                        onEditClick={(u) => router.get(`/users/${u.id}/edit`)}
                        onDeleteClick={handleDeleteClick}
                        updatingUserId={updatingUserId}
                    />

                    {/* ── Pagination ── */}
                    <Pagination
                        currentPage={currentPage}
                        totalPages={totalPages}
                        onPageChange={handlePageChange}
                        totalItems={totalItems}
                        itemsPerPage={hasServerData ? ((users as PaginatedUsers).per_page ?? ITEMS_PER_PAGE) : ITEMS_PER_PAGE}
                    />
                </>
            )}
        </DashboardLayout>
    );
}
