import React from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import { ChevronRight, ArrowLeft, Shield, User as UserIcon, Lock, CheckCircle2, Building2 } from 'lucide-react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import type { PageProps } from '@/types';

// ─────────────────────────────────────────────
// Types
// ─────────────────────────────────────────────
interface CompanyOption {
    id: string;
    name: string;
    company_name?: string;
    email?: string;
    pic_name?: string;
    phone?: string;
}

interface UserEditData {
    id: string;
    name: string;
    email: string;
    role: string;
    status: string;
    phone?: string | null;
    customer_id?: string | null;
}

interface EditUserProps extends PageProps {
    user: UserEditData;
    companies: CompanyOption[];
}

// ─────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────

/**
 * Map Spatie role names or display labels to enum value.
 */
function normalizeRole(role: string): string {
    const r = role.toLowerCase();
    if (r === 'super admin' || r === 'super-admin') return 'super-admin';
    if (r === 'supervisor') return 'supervisor';
    if (r === 'staff') return 'staff';
    if (r === 'field worker' || r === 'field-worker') return 'field-worker';
    if (r === 'customer') return 'customer';
    return r;
}

/**
 * Map status string or enum to normalized status value.
 */
function normalizeStatus(status: string): string {
    const s = status.toLowerCase();
    if (s === 'aktif' || s === 'active') return 'active';
    if (s === 'tidak aktif' || s === 'inactive') return 'inactive';
    if (s === 'pending' || s === 'pending verification') return 'pending';
    return s;
}

/** Returns true if the given role value is Customer. */
function isCustomerRole(roleValue: string): boolean {
    return roleValue.toLowerCase() === 'customer';
}

// ─────────────────────────────────────────────
// Component
// ─────────────────────────────────────────────
export default function Edit({ user, companies = [] }: EditUserProps) {
    const initialRole   = normalizeRole(user.role || 'staff');
    const initialStatus = normalizeStatus(user.status || 'active');

    const { data, setData, put, processing, errors } = useForm({
        name:                 user.name || '',
        email:                user.email || '',
        phone:                user.phone || '',
        role:                 initialRole,
        status:               initialStatus,
        customer_id:          user.customer_id || '',
        password:             '',
        password_confirmation: '',
    });

    // Derived flag: is the currently selected role "customer"?
    const isCustomer = isCustomerRole(data.role);
    const selectedCompany = companies.find((c) => c.id === data.customer_id);

    // When the role dropdown changes, clear customer_id if switching away from Customer
    const handleRoleChange = (selectedRole: string) => {
        const nextIsCustomer = isCustomerRole(selectedRole);
        setData((prev) => ({
            ...prev,
            role:        selectedRole,
            customer_id: nextIsCustomer ? prev.customer_id : '',
        }));
    };

    const handleCompanyChange = (companyId: string) => {
        const chosen = companies.find((c) => c.id === companyId);
        setData((prev) => ({
            ...prev,
            customer_id: companyId,
            email: prev.email || chosen?.email || '',
            phone: prev.phone || chosen?.phone || '',
            name: prev.name || chosen?.pic_name || chosen?.name || '',
        }));
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        put(`/users/${user.id}`, {
            preserveScroll: true,
        });
    };

    // Compound error for company field (backend returns either company_id or customer_id)
    const companyError = errors.customer_id || (errors as Record<string, string>).company_id;

    return (
        <DashboardLayout>
            <Head title={`Edit User ${user.name} — Global Trans Djaya`} />

            <div className="max-w-4xl mx-auto space-y-6">
                {/* ── Breadcrumb & Navigation Header ── */}
                <div>
                    <nav className="flex items-center gap-2 text-sm text-slate-500 mb-2">
                        <Link
                            href="/kelola-akun"
                            className="hover:text-[#06283A] transition-colors flex items-center gap-1 font-medium"
                        >
                            <ArrowLeft size={16} />
                            Kelola Akun
                        </Link>
                        <ChevronRight size={14} className="text-slate-400" />
                        <span className="text-slate-900 font-semibold">Edit User</span>
                    </nav>
                    <h1 className="text-2xl font-bold" style={{ color: '#06283A' }}>
                        Edit User
                    </h1>
                    <p className="text-sm text-slate-500 mt-1">
                        Update user information and system access permissions for <strong>{user.name}</strong>.
                    </p>
                </div>

                {/* ── Main Form Card ── */}
                <form
                    onSubmit={handleSubmit}
                    className="bg-white rounded-xl border border-slate-200 shadow-sm p-6 sm:p-8 space-y-8"
                >
                    {/* ── Section 1: Personal Information ── */}
                    <div className="space-y-4">
                        <div className="flex items-center gap-2 pb-2 border-b border-slate-100">
                            <UserIcon size={18} className="text-[#06283A]" />
                            <h2 className="text-base font-bold" style={{ color: '#06283A' }}>
                                Personal Information
                            </h2>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                            {/* Full Name */}
                            <div>
                                <label className="block text-xs font-semibold text-slate-700 mb-1.5">
                                    Full Name <span className="text-red-500">*</span>
                                </label>
                                <input
                                    type="text"
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    placeholder="Masukkan nama lengkap"
                                    className={`w-full rounded-xl border px-3.5 py-2.5 text-sm transition-all focus:outline-none focus:ring-2 ${
                                        errors.name
                                            ? 'border-red-300 focus:border-red-500 focus:ring-red-200'
                                            : 'border-slate-200 focus:border-[#F6C343] focus:ring-[#F6C343]/20'
                                    }`}
                                />
                                {errors.name && (
                                    <p className="mt-1 text-xs text-red-500 font-medium">{errors.name}</p>
                                )}
                            </div>

                            {/* Email */}
                            <div>
                                <label className="block text-xs font-semibold text-slate-700 mb-1.5">
                                    Email Address <span className="text-red-500">*</span>
                                </label>
                                <input
                                    type="email"
                                    value={data.email}
                                    onChange={(e) => setData('email', e.target.value)}
                                    placeholder="contoh@email.com"
                                    className={`w-full rounded-xl border px-3.5 py-2.5 text-sm transition-all focus:outline-none focus:ring-2 ${
                                        errors.email
                                            ? 'border-red-300 focus:border-red-500 focus:ring-red-200'
                                            : 'border-slate-200 focus:border-[#F6C343] focus:ring-[#F6C343]/20'
                                    }`}
                                />
                                {errors.email && (
                                    <p className="mt-1 text-xs text-red-500 font-medium">{errors.email}</p>
                                )}
                            </div>

                            {/* Phone */}
                            <div>
                                <label className="block text-xs font-semibold text-slate-700 mb-1.5">
                                    Phone Number
                                </label>
                                <input
                                    type="tel"
                                    value={data.phone}
                                    onChange={(e) => setData('phone', e.target.value)}
                                    placeholder="08xxxxxxxxxx"
                                    className={`w-full rounded-xl border px-3.5 py-2.5 text-sm transition-all focus:outline-none focus:ring-2 ${
                                        errors.phone
                                            ? 'border-red-300 focus:border-red-500 focus:ring-red-200'
                                            : 'border-slate-200 focus:border-[#F6C343] focus:ring-[#F6C343]/20'
                                    }`}
                                />
                                {errors.phone && (
                                    <p className="mt-1 text-xs text-red-500 font-medium">{errors.phone}</p>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* ── Section 2: Access & Role ── */}
                    <div className="space-y-4">
                        <div className="flex items-center gap-2 pb-2 border-b border-slate-100">
                            <Shield size={18} className="text-[#06283A]" />
                            <h2 className="text-base font-bold" style={{ color: '#06283A' }}>
                                Access & Role
                            </h2>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                            {/* Role */}
                            <div className={isCustomer ? '' : 'sm:col-span-2'}>
                                <label className="block text-xs font-semibold text-slate-700 mb-1.5">
                                    Role <span className="text-red-500">*</span>
                                </label>
                                <select
                                    value={data.role}
                                    onChange={(e) => handleRoleChange(e.target.value)}
                                    className={`w-full rounded-xl border px-3.5 py-2.5 text-sm bg-white transition-all focus:outline-none focus:ring-2 ${
                                        errors.role
                                            ? 'border-red-300 focus:border-red-500 focus:ring-red-200'
                                            : 'border-slate-200 focus:border-[#F6C343] focus:ring-[#F6C343]/20'
                                    }`}
                                >
                                    <option value="super-admin">Super Admin</option>
                                    <option value="supervisor">Supervisor</option>
                                    <option value="staff">Staff</option>
                                    <option value="field-worker">Field Worker</option>
                                    <option value="customer">Customer</option>
                                </select>
                                {errors.role && (
                                    <p className="mt-1 text-xs text-red-500 font-medium">{errors.role}</p>
                                )}
                            </div>

                            {/* Status */}
                            <div>
                                <label className="block text-xs font-semibold text-slate-700 mb-1.5">
                                    Account Status <span className="text-red-500">*</span>
                                </label>
                                <select
                                    value={data.status}
                                    onChange={(e) => setData('status', e.target.value)}
                                    className={`w-full rounded-xl border px-3.5 py-2.5 text-sm bg-white transition-all focus:outline-none focus:ring-2 ${
                                        errors.status
                                            ? 'border-red-300 focus:border-red-500 focus:ring-red-200'
                                            : 'border-slate-200 focus:border-[#F6C343] focus:ring-[#F6C343]/20'
                                    }`}
                                >
                                    <option value="active">Active</option>
                                    <option value="inactive">Inactive</option>
                                    <option value="pending">Pending Verification</option>
                                </select>
                                {errors.status && (
                                    <p className="mt-1 text-xs text-red-500 font-medium">{errors.status}</p>
                                )}
                            </div>

                            {/* Company Name — shown only when role is Customer */}
                            {isCustomer && (
                                <div className="sm:col-span-2 p-4 rounded-xl border border-amber-200 bg-amber-50/60 space-y-3">
                                    <div className="flex items-center gap-2">
                                        <Building2 size={16} className="text-amber-700" />
                                        <label className="block text-xs font-bold text-amber-950">
                                            Perusahaan / PT Customer (Data Submit Dokumen) <span className="text-red-500">*</span>
                                        </label>
                                    </div>
                                    <select
                                        id="customer_id"
                                        value={data.customer_id || ''}
                                        onChange={(e) => handleCompanyChange(e.target.value)}
                                        className={`w-full rounded-xl border px-3.5 py-2.5 text-sm bg-white transition-all focus:outline-none focus:ring-2 ${
                                            companyError
                                                ? 'border-red-300 focus:border-red-500 focus:ring-red-200'
                                                : 'border-slate-200 focus:border-[#F6C343] focus:ring-[#F6C343]/20'
                                        }`}
                                    >
                                        <option value="">-- Pilih PT dari Halaman Submit Dokumen --</option>
                                        {companies.map((company) => (
                                            <option key={company.id} value={company.id}>
                                                {company.name || company.company_name}
                                            </option>
                                        ))}
                                    </select>
                                    {companies.length === 0 && (
                                        <p className="text-xs text-amber-600 mt-1">
                                            No companies available. Please create a customer in Submit Berkas first.
                                        </p>
                                    )}
                                    {companyError && (
                                        <p className="mt-1 text-xs text-red-500 font-medium">{companyError}</p>
                                    )}
                                    {selectedCompany && (
                                        <div className="p-3 bg-white/80 rounded-lg border border-amber-100 text-xs text-amber-900 flex flex-wrap gap-x-4 gap-y-1">
                                            <span><strong>PIC:</strong> {selectedCompany.pic_name || '-'}</span>
                                            <span><strong>Email PT:</strong> {selectedCompany.email || '-'}</span>
                                            <span><strong>No. Telp:</strong> {selectedCompany.phone || '-'}</span>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>

                    {/* ── Section 3: Password ── */}
                    <div className="space-y-4">
                        <div className="flex items-center gap-2 pb-2 border-b border-slate-100">
                            <Lock size={18} className="text-[#06283A]" />
                            <h2 className="text-base font-bold" style={{ color: '#06283A' }}>
                                Password
                            </h2>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                            {/* Password (Optional) */}
                            <div>
                                <label className="block text-xs font-semibold text-slate-700 mb-1">
                                    Password <span className="text-slate-400 font-normal">(optional)</span>
                                </label>
                                <p className="text-[11px] text-slate-400 mb-1.5">
                                    Leave blank if you do not wish to change the password.
                                </p>
                                <input
                                    type="password"
                                    value={data.password}
                                    onChange={(e) => setData('password', e.target.value)}
                                    placeholder="••••••••"
                                    className={`w-full rounded-xl border px-3.5 py-2.5 text-sm transition-all focus:outline-none focus:ring-2 ${
                                        errors.password
                                            ? 'border-red-300 focus:border-red-500 focus:ring-red-200'
                                            : 'border-slate-200 focus:border-[#F6C343] focus:ring-[#F6C343]/20'
                                    }`}
                                />
                                {errors.password && (
                                    <p className="mt-1 text-xs text-red-500 font-medium">{errors.password}</p>
                                )}
                            </div>

                            {/* Confirm Password (Optional) */}
                            <div>
                                <label className="block text-xs font-semibold text-slate-700 mb-1">
                                    Confirm Password <span className="text-slate-400 font-normal">(optional)</span>
                                </label>
                                <p className="text-[11px] text-slate-400 mb-1.5">
                                    Repeat the new password entered above.
                                </p>
                                <input
                                    type="password"
                                    value={data.password_confirmation}
                                    onChange={(e) => setData('password_confirmation', e.target.value)}
                                    placeholder="••••••••"
                                    className={`w-full rounded-xl border px-3.5 py-2.5 text-sm transition-all focus:outline-none focus:ring-2 ${
                                        errors.password_confirmation
                                            ? 'border-red-300 focus:border-red-500 focus:ring-red-200'
                                            : 'border-slate-200 focus:border-[#F6C343] focus:ring-[#F6C343]/20'
                                    }`}
                                />
                                {errors.password_confirmation && (
                                    <p className="mt-1 text-xs text-red-500 font-medium">
                                        {errors.password_confirmation}
                                    </p>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* ── Bottom Action Buttons ── */}
                    <div className="flex items-center justify-between pt-6 border-t border-slate-100">
                        {/* Cancel Button (Bottom Left) */}
                        <Link
                            href="/kelola-akun"
                            className="px-5 py-2.5 rounded-xl border border-slate-200 text-slate-700 text-sm font-semibold hover:bg-slate-50 transition-colors inline-flex items-center justify-center cursor-pointer"
                        >
                            Cancel
                        </Link>

                        {/* Save Changes Button (Bottom Right) */}
                        <button
                            type="submit"
                            disabled={processing}
                            className="px-6 py-2.5 rounded-xl text-sm font-semibold shadow-md transition-all duration-200 hover:brightness-110 active:scale-[0.98] cursor-pointer flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
                            style={{
                                backgroundColor: '#F6C343',
                                color: '#06283A',
                            }}
                        >
                            {processing ? (
                                <span>Saving...</span>
                            ) : (
                                <>
                                    <CheckCircle2 size={16} />
                                    Save Changes
                                </>
                            )}
                        </button>
                    </div>
                </form>
            </div>
        </DashboardLayout>
    );
}
