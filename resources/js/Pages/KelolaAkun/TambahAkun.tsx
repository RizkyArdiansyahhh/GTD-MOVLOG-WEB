import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronRight, Save, X, Eye, EyeOff, Sparkles, Info, Building2, CheckCircle2 } from 'lucide-react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import type { PageProps } from '@/types';
import ToastNotification, { type ToastMessage } from './components/ToastNotification';

// ─────────────────────────────────────────────
// Props interface
// ─────────────────────────────────────────────
interface RoleOption {
    value: string;
    label: string;
}

interface CompanyOption {
    id: string;
    name: string;
    company_name?: string;
    email?: string;
    pic_name?: string;
    phone?: string;
}

interface TambahAkunProps extends PageProps {
    availableRoles: RoleOption[];
    companies: CompanyOption[];
}

// ─────────────────────────────────────────────
// Form data interface
// ─────────────────────────────────────────────
interface FormData {
    name: string;
    email: string;
    phone: string;
    role: string;
    company_id: string;
    password: string;
    password_confirmation: string;
    status: string;
}

// ─────────────────────────────────────────────
// Tambah Akun Page
// ─────────────────────────────────────────────
export default function TambahAkun() {
    const { availableRoles, companies = [], errors } = usePage<TambahAkunProps>().props;

    const [form, setForm] = useState<FormData>({
        name: '',
        email: '',
        phone: '',
        role: '',
        company_id: '',
        password: '',
        password_confirmation: '',
        status: 'active',
    });

    const [clientErrors, setClientErrors] = useState<Record<string, string>>({});
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [showPassword, setShowPassword] = useState(false);
    const [showConfirmPassword, setShowConfirmPassword] = useState(false);
    const [toast, setToast] = useState<ToastMessage | null>(null);

    // Check if currently selected role is Customer
    const isCustomerRole = (roleValue: string) => {
        return roleValue.toLowerCase() === 'customer';
    };

    const isCustomer = isCustomerRole(form.role);
    const selectedCompanyObj = companies.find((c) => c.id === form.company_id);

    const handleChange = (field: keyof FormData, value: string) => {
        setForm((prev) => ({ ...prev, [field]: value }));
        if (clientErrors[field]) {
            setClientErrors((prev) => {
                const next = { ...prev };
                delete next[field];
                return next;
            });
        }
    };

    const handleRoleChange = (selectedRole: string) => {
        const nextIsCustomer = isCustomerRole(selectedRole);
        setForm((prev) => ({
            ...prev,
            role: selectedRole,
            // Clear company if role is changed from Customer to another role
            company_id: nextIsCustomer ? prev.company_id : '',
        }));

        setClientErrors((prev) => {
            const next = { ...prev };
            delete next.role;
            if (!nextIsCustomer) {
                delete next.company_id;
            }
            return next;
        });
    };

    const handleCompanyChange = (companyId: string) => {
        const selectedCompany = companies.find((c) => c.id === companyId);
        setForm((prev) => ({
            ...prev,
            company_id: companyId,
            // If selecting a company and role is empty, automatically assign customer role
            role: companyId && !prev.role ? 'customer' : prev.role || 'customer',
            // Pre-fill email, phone, and name from customer data if not yet filled or matching previous prefill
            email: selectedCompany?.email || prev.email,
            phone: selectedCompany?.phone || prev.phone,
            name: selectedCompany?.pic_name || selectedCompany?.name || prev.name,
        }));

        if (clientErrors.company_id) {
            setClientErrors((prev) => {
                const next = { ...prev };
                delete next.company_id;
                return next;
            });
        }
    };

    const generateRandomPassword = () => {
        const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        const lower = 'abcdefghijkmnpqrstuvwxyz';
        const numbers = '23456789';
        const special = '!@#$%^&*';
        const all = upper + lower + numbers + special;
        let pwd = '';
        pwd += upper[Math.floor(Math.random() * upper.length)];
        pwd += lower[Math.floor(Math.random() * lower.length)];
        pwd += numbers[Math.floor(Math.random() * numbers.length)];
        pwd += special[Math.floor(Math.random() * special.length)];
        for (let i = 0; i < 8; i++) {
            pwd += all[Math.floor(Math.random() * all.length)];
        }
        const shuffled = pwd.split('').sort(() => 0.5 - Math.random()).join('');
        setForm((prev) => ({
            ...prev,
            password: shuffled,
            password_confirmation: shuffled,
        }));
        setShowPassword(true);
        setShowConfirmPassword(true);
        setToast({
            id: String(Date.now()),
            type: 'success',
            message: 'Generated random secure password!',
        });
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();

        // Frontend validation: Company Name is required when role is Customer
        if (isCustomer && !form.company_id) {
            setClientErrors((prev) => ({
                ...prev,
                company_id: 'Company Name is required when the selected role is Customer.',
            }));
            setToast({
                id: String(Date.now()),
                type: 'error',
                message: 'Pilih PT / Perusahaan untuk akun customer ini.',
            });
            return;
        }

        setIsSubmitting(true);

        const payload = {
            ...form,
            company_id: isCustomer ? form.company_id : null,
        };

        router.post('/kelola-akun/tambah', payload as any, {
            preserveScroll: true,
            onSuccess: () => {
                setIsSubmitting(false);
            },
            onError: (errs) => {
                setIsSubmitting(false);
                const firstErrorMessage =
                    errs?.company_id ||
                    errs?.customer_id ||
                    errs?.role ||
                    errs?.email ||
                    errs?.password ||
                    'Failed to create account. Please check the entered data.';
                setToast({
                    id: String(Date.now()),
                    type: 'error',
                    message: firstErrorMessage,
                });
            },
        });
    };

    // Validation errors from server
    const serverErrors = errors as Record<string, string>;
    const companyError = clientErrors.company_id || serverErrors.company_id || serverErrors.customer_id;

    return (
        <DashboardLayout>
            <Head title="Add Account — Global Trans Djaya" />

            {/* Floating Toast Notification */}
            <ToastNotification toast={toast} onClose={() => setToast(null)} />

            {/* ── Breadcrumb ── */}
            <nav className="flex items-center gap-1.5 text-sm mb-4 flex-wrap">
                <Link
                    href="/kelola-akun"
                    className="font-medium transition-colors duration-150 hover:opacity-80"
                    style={{ color: '#F6C343' }}
                >
                    Account Management
                </Link>
                <ChevronRight size={14} className="text-slate-400 shrink-0" />
                <span className="font-medium text-slate-500">Add Account</span>
            </nav>

            {/* ── Page Title ── */}
            <h1
                className="text-2xl font-bold"
                style={{ color: '#06283A' }}
            >
                Add Account
            </h1>
            <p className="text-sm text-slate-500 mt-1 mb-6">
                Buat akun pengguna baru dengan role, relasi PT customer (dari Submit Dokumen), dan kredensial login.
            </p>

            {/* ── Form Card ── */}
            <div className="max-w-3xl mx-auto">
                <form onSubmit={handleSubmit}>
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">

                        {/* ── Section: Hubungkan ke Perusahaan / PT (Data Submit Dokumen) ── */}
                        <div className="p-6 sm:p-8 bg-slate-50/50 border-b border-slate-100">
                            <div className="flex items-center gap-2.5 mb-1.5">
                                <div className="w-8 h-8 rounded-lg bg-amber-100 text-amber-800 flex items-center justify-center shrink-0">
                                    <Building2 size={18} />
                                </div>
                                <div>
                                    <h2
                                        className="text-base font-bold"
                                        style={{ color: '#06283A' }}
                                    >
                                        Hubungkan ke PT / Perusahaan Customer
                                    </h2>
                                    <p className="text-xs text-slate-500">
                                        Data PT berasal dari pendaftaran di halaman <strong>Submit Dokumen</strong>.
                                    </p>
                                </div>
                            </div>

                            <div className="mt-4">
                                <label
                                    htmlFor="company_id"
                                    className="block text-sm font-medium mb-1.5"
                                    style={{ color: '#06283A' }}
                                >
                                    Pilih PT / Perusahaan {isCustomer && <span className="text-red-500">*</span>}
                                </label>
                                <select
                                    id="company_id"
                                    value={form.company_id}
                                    onChange={(e) => handleCompanyChange(e.target.value)}
                                    className={`w-full rounded-xl px-4 text-sm text-slate-700 border outline-none cursor-pointer transition-all duration-150 focus:ring-2 focus:ring-amber-100 ${
                                        companyError
                                            ? 'border-red-300 focus:border-red-400'
                                            : 'border-slate-200 focus:border-amber-300'
                                    }`}
                                    style={{ height: 44, backgroundColor: '#FFFFFF' }}
                                >
                                    <option value="">-- Pilih PT dari Halaman Submit Dokumen --</option>
                                    {companies.map((company) => (
                                        <option key={company.id} value={company.id}>
                                            {company.name || company.company_name}
                                        </option>
                                    ))}
                                </select>
                                {companies.length === 0 && (
                                    <p className="text-xs text-amber-600 mt-1.5">
                                        Belum ada PT terdaftar. Silakan daftarkan PT baru terlebih dahulu melalui form customer di halaman{' '}
                                        <Link href="/submit-berkas" className="underline font-semibold hover:text-amber-800">
                                            Submit Dokumen
                                        </Link>.
                                    </p>
                                )}
                                {companyError && (
                                    <p className="text-xs text-red-500 mt-1">{companyError}</p>
                                )}

                                {/* Selected PT Details Preview Card */}
                                {selectedCompanyObj && (
                                    <div className="mt-3.5 p-4 rounded-xl border border-amber-200 bg-amber-50/70 text-xs text-amber-900 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
                                        <div className="space-y-1">
                                            <p className="font-bold text-sm text-amber-950 flex items-center gap-1.5">
                                                <Building2 size={16} className="text-amber-700" />
                                                {selectedCompanyObj.name || selectedCompanyObj.company_name}
                                            </p>
                                            <p className="text-amber-800">
                                                <strong>PIC:</strong> {selectedCompanyObj.pic_name || '-'} &nbsp;|&nbsp; <strong>Email PT:</strong> {selectedCompanyObj.email || '-'} &nbsp;|&nbsp; <strong>No. Telp:</strong> {selectedCompanyObj.phone || '-'}
                                            </p>
                                            <p className="text-emerald-700 font-medium flex items-center gap-1">
                                                <CheckCircle2 size={13} />
                                                Akun ini akan diidentifikasi sebagai perwakilan resmi dari PT ini.
                                            </p>
                                        </div>
                                        <span className="shrink-0 px-2.5 py-1 rounded-md bg-amber-200/80 font-semibold text-amber-900">
                                            Data PT Terpilih
                                        </span>
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* ── Section: Data Pribadi & Kontak ── */}
                        <div className="p-6 sm:p-8">
                            <h2
                                className="text-base font-bold mb-5"
                                style={{ color: '#06283A' }}
                            >
                                Data Akun & Kontak
                            </h2>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-5">
                                {/* Nama Lengkap */}
                                <div className="md:col-span-2">
                                    <label
                                        htmlFor="name"
                                        className="block text-sm font-medium mb-1.5"
                                        style={{ color: '#06283A' }}
                                    >
                                        Nama Lengkap Akun / PIC <span className="text-red-500">*</span>
                                    </label>
                                    <input
                                        id="name"
                                        type="text"
                                        value={form.name}
                                        onChange={(e) => handleChange('name', e.target.value)}
                                        placeholder="Masukkan nama lengkap akun atau PIC"
                                        className={`w-full rounded-xl px-4 text-sm text-slate-700 placeholder-slate-400 border outline-none transition-all duration-150 focus:ring-2 focus:ring-amber-100 ${
                                            serverErrors.name
                                                ? 'border-red-300 focus:border-red-400'
                                                : 'border-slate-200 focus:border-amber-300'
                                        }`}
                                        style={{ height: 44, backgroundColor: '#F8FAFC' }}
                                    />
                                    {serverErrors.name && (
                                        <p className="text-xs text-red-500 mt-1">{serverErrors.name}</p>
                                    )}
                                </div>

                                {/* Email */}
                                <div>
                                    <label
                                        htmlFor="email"
                                        className="block text-sm font-medium mb-1.5"
                                        style={{ color: '#06283A' }}
                                    >
                                        Email Login PT <span className="text-red-500">*</span>
                                    </label>
                                    <input
                                        id="email"
                                        type="email"
                                        value={form.email}
                                        onChange={(e) => handleChange('email', e.target.value)}
                                        placeholder="contoh@perusahaan.co.id"
                                        className={`w-full rounded-xl px-4 text-sm text-slate-700 placeholder-slate-400 border outline-none transition-all duration-150 focus:ring-2 focus:ring-amber-100 ${
                                            serverErrors.email
                                                ? 'border-red-300 focus:border-red-400'
                                                : 'border-slate-200 focus:border-amber-300'
                                        }`}
                                        style={{ height: 44, backgroundColor: '#F8FAFC' }}
                                    />
                                    {serverErrors.email && (
                                        <p className="text-xs text-red-500 mt-1">{serverErrors.email}</p>
                                    )}
                                </div>

                                {/* Nomor Telepon */}
                                <div>
                                    <label
                                        htmlFor="phone"
                                        className="block text-sm font-medium mb-1.5"
                                        style={{ color: '#06283A' }}
                                    >
                                        Nomor Telepon / WhatsApp
                                    </label>
                                    <input
                                        id="phone"
                                        type="tel"
                                        value={form.phone}
                                        onChange={(e) => handleChange('phone', e.target.value)}
                                        placeholder="08xxxxxxxxxx"
                                        className={`w-full rounded-xl px-4 text-sm text-slate-700 placeholder-slate-400 border outline-none transition-all duration-150 focus:ring-2 focus:ring-amber-100 ${
                                            serverErrors.phone
                                                ? 'border-red-300 focus:border-red-400'
                                                : 'border-slate-200 focus:border-amber-300'
                                        }`}
                                        style={{ height: 44, backgroundColor: '#F8FAFC' }}
                                    />
                                    {serverErrors.phone && (
                                        <p className="text-xs text-red-500 mt-1">{serverErrors.phone}</p>
                                    )}
                                </div>
                            </div>
                        </div>

                        {/* ── Divider ── */}
                        <div className="border-t border-slate-100" />

                        {/* ── Section: Akses Sistem & Role ── */}
                        <div className="p-6 sm:p-8">
                            <h2
                                className="text-base font-bold mb-5"
                                style={{ color: '#06283A' }}
                            >
                                Role & Password
                            </h2>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-5">
                                {/* Role */}
                                <div className="md:col-span-2">
                                    <label
                                        htmlFor="role"
                                        className="block text-sm font-medium mb-1.5"
                                        style={{ color: '#06283A' }}
                                    >
                                        Role Pengguna <span className="text-red-500">*</span>
                                    </label>
                                    <select
                                        id="role"
                                        value={form.role}
                                        onChange={(e) => handleRoleChange(e.target.value)}
                                        className={`w-full rounded-xl px-4 text-sm text-slate-700 border outline-none cursor-pointer transition-all duration-150 focus:ring-2 focus:ring-amber-100 ${
                                            serverErrors.role || clientErrors.role
                                                ? 'border-red-300 focus:border-red-400'
                                                : 'border-slate-200 focus:border-amber-300'
                                        }`}
                                        style={{ height: 44, backgroundColor: '#F8FAFC' }}
                                    >
                                        <option value="">-- Pilih Role --</option>
                                        {availableRoles?.map((role) => (
                                            <option key={role.value} value={role.value}>
                                                {role.label}
                                            </option>
                                        ))}
                                    </select>
                                    {(serverErrors.role || clientErrors.role) && (
                                        <p className="text-xs text-red-500 mt-1">
                                            {serverErrors.role || clientErrors.role}
                                        </p>
                                    )}
                                </div>

                                {/* Customer Email Notification Notice Banner */}
                                {isCustomer && (
                                    <div className="md:col-span-2 flex items-start gap-3 p-4 bg-amber-50/80 border border-amber-200 rounded-xl text-amber-900 text-xs leading-relaxed">
                                        <Info size={16} className="text-amber-600 shrink-0 mt-0.5" />
                                        <div>
                                            <p className="font-semibold text-amber-900">Notifikasi Email Otomatis</p>
                                            <p className="text-amber-800 mt-0.5">
                                                Setelah akun ini dibuat, sistem akan otomatis mengirimkan email ke <strong>{form.email || 'alamat email customer'}</strong> yang berisi detail login (email & password sementara) beserta link akses ke GTD MoveLog.
                                            </p>
                                        </div>
                                    </div>
                                )}

                                {/* Temporary Password with Auto-generate Button */}
                                <div>
                                    <div className="flex items-center justify-between mb-1.5">
                                        <label
                                            htmlFor="password"
                                            className="block text-sm font-medium"
                                            style={{ color: '#06283A' }}
                                        >
                                            Temporary Password <span className="text-red-500">*</span>
                                        </label>
                                        <button
                                            type="button"
                                            onClick={generateRandomPassword}
                                            className="inline-flex items-center gap-1 text-xs font-semibold text-amber-700 hover:text-amber-800 transition-colors cursor-pointer"
                                        >
                                            <Sparkles size={13} />
                                            Generate Random
                                        </button>
                                    </div>
                                    <div className="relative">
                                        <input
                                            id="password"
                                            type={showPassword ? 'text' : 'password'}
                                            value={form.password}
                                            onChange={(e) => handleChange('password', e.target.value)}
                                            placeholder="Min. 8 characters (mixed case, number)"
                                            className={`w-full rounded-xl px-4 pr-11 text-sm text-slate-700 placeholder-slate-400 border outline-none transition-all duration-150 focus:ring-2 focus:ring-amber-100 ${
                                                serverErrors.password
                                                    ? 'border-red-300 focus:border-red-400'
                                                    : 'border-slate-200 focus:border-amber-300'
                                            }`}
                                            style={{ height: 44, backgroundColor: '#F8FAFC' }}
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setShowPassword(!showPassword)}
                                            className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 transition-colors"
                                            tabIndex={-1}
                                        >
                                            {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                                        </button>
                                    </div>
                                    {serverErrors.password && (
                                        <p className="text-xs text-red-500 mt-1">{serverErrors.password}</p>
                                    )}
                                </div>

                                {/* Confirm Password */}
                                <div>
                                    <div className="mb-1.5">
                                        <label
                                            htmlFor="password_confirmation"
                                            className="block text-sm font-medium"
                                            style={{ color: '#06283A' }}
                                        >
                                            Confirm Password <span className="text-red-500">*</span>
                                        </label>
                                    </div>
                                    <div className="relative">
                                        <input
                                            id="password_confirmation"
                                            type={showConfirmPassword ? 'text' : 'password'}
                                            value={form.password_confirmation}
                                            onChange={(e) => handleChange('password_confirmation', e.target.value)}
                                            placeholder="Repeat password"
                                            className={`w-full rounded-xl px-4 pr-11 text-sm text-slate-700 placeholder-slate-400 border outline-none transition-all duration-150 focus:ring-2 focus:ring-amber-100 ${
                                                serverErrors.password_confirmation
                                                    ? 'border-red-300 focus:border-red-400'
                                                    : 'border-slate-200 focus:border-amber-300'
                                            }`}
                                            style={{ height: 44, backgroundColor: '#F8FAFC' }}
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setShowConfirmPassword(!showConfirmPassword)}
                                            className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 transition-colors"
                                            tabIndex={-1}
                                        >
                                            {showConfirmPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                                        </button>
                                    </div>
                                    {serverErrors.password_confirmation && (
                                        <p className="text-xs text-red-500 mt-1">{serverErrors.password_confirmation}</p>
                                    )}
                                </div>
                            </div>
                        </div>

                        {/* ── Footer Actions ── */}
                        <div className="border-t border-slate-100 px-6 sm:px-8 py-5">
                            <div className="flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-between gap-3">
                                {/* Cancel */}
                                <Link
                                    href="/kelola-akun"
                                    className="flex items-center justify-center gap-2 rounded-xl px-5 text-sm font-semibold border border-slate-200 text-slate-600 hover:bg-slate-50 hover:text-slate-800 transition-all duration-200 active:scale-[0.98]"
                                    style={{ height: 44 }}
                                >
                                    <X size={16} strokeWidth={2.2} />
                                    Cancel
                                </Link>

                                {/* Save User */}
                                <button
                                    type="submit"
                                    disabled={isSubmitting}
                                    className="flex items-center justify-center gap-2 rounded-xl px-6 text-sm font-semibold shadow-lg transition-all duration-200 hover:shadow-xl hover:brightness-110 active:scale-[0.98] disabled:opacity-60 disabled:cursor-not-allowed cursor-pointer"
                                    style={{
                                        height: 44,
                                        backgroundColor: '#F6C343',
                                        color: '#06283A',
                                    }}
                                >
                                    <Save size={16} strokeWidth={2.2} />
                                    {isSubmitting ? 'Saving...' : 'Save User'}
                                </button>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </DashboardLayout>
    );
}
