import { Head, useForm } from '@inertiajs/react';
import { Eye, EyeOff, Loader2 } from 'lucide-react';
import { useState, type FormEventHandler } from 'react';
import Toast from '@/Components/Toast';

export default function Login() {
    const { data, setData, post, processing, errors } = useForm({
        email: '',
        password: '',
        remember: false,
    });

    const [showPassword, setShowPassword] = useState(false);
    const [showForgotHint, setShowForgotHint] = useState(false);

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post('/login');
    };

    return (
        <>
            <Head title="Sign In — Global Trans Djaya" />
            <Toast />

            <div className="min-h-screen flex bg-white font-body">
                {/* ══════════════════════════════════════════════════
                    LEFT PANEL — Visual Hero (Desktop)
                    ══════════════════════════════════════════════════ */}
                <div className="hidden lg:flex lg:w-1/2 relative overflow-hidden bg-[#06283A] select-none">
                    <img
                        src="/service-vessel.png"
                        alt="Global Trans Djaya Maritime Logistics"
                        className="absolute inset-0 w-full h-full object-cover"
                    />
                    <div className="absolute inset-0 bg-gradient-to-t from-[#06283A]/90 via-[#06283A]/35 to-[#06283A]/45" />

                    <div className="relative z-10 flex flex-col justify-between p-10 xl:p-14 w-full">
                        {/* Top-left Brand */}
                        <div className="flex items-center gap-3">
                            <div className="w-10 h-10 rounded-full bg-white flex items-center justify-center p-1.5 shadow-sm">
                                <img
                                    src="/logo.png"
                                    alt="Global Trans Djaya"
                                    className="w-full h-full object-contain"
                                />
                            </div>
                            <span className="text-white font-semibold text-base tracking-tight">
                                Global Trans Djaya
                            </span>
                        </div>

                        {/* Bottom-left Headline (static, no carousel) */}
                        <div className="max-w-md space-y-2.5">
                            <h2 className="text-white font-bold text-3xl xl:text-[34px] leading-tight tracking-tight">
                                Track every shipment with precision
                            </h2>
                            <p className="text-white/80 text-sm leading-relaxed">
                                Real-time vessel &amp; fleet monitoring, packing list progress, and checkpoint verification in one workspace.
                            </p>
                        </div>
                    </div>
                </div>

                {/* ══════════════════════════════════════════════════
                    RIGHT PANEL — Clean Sign-In Form
                    ══════════════════════════════════════════════════ */}
                <div className="w-full lg:w-1/2 flex flex-col justify-between bg-white px-6 py-8 sm:px-10 lg:px-14">
                    {/* Top Bar (Mobile Brand only) */}
                    <div className="flex lg:hidden items-center gap-2.5">
                        <div className="w-9 h-9 rounded-full bg-zinc-100 border border-zinc-200 flex items-center justify-center p-1.5">
                            <img
                                src="/logo.png"
                                alt="Global Trans Djaya"
                                className="w-full h-full object-contain"
                            />
                        </div>
                        <span className="text-[#0F172A] font-semibold text-sm">
                            Global Trans Djaya
                        </span>
                    </div>

                    {/* Centered Form */}
                    <div className="w-full max-w-[390px] mx-auto my-auto py-8">
                        <div className="mb-7">
                            <h1 className="text-2xl sm:text-[26px] font-bold text-[#0F172A] tracking-tight">
                                Welcome Back to GTD!
                            </h1>
                            <p className="text-xs sm:text-sm text-zinc-400 mt-1">
                                Sign in to your account
                            </p>
                        </div>

                        <form onSubmit={submit} className="space-y-4">
                            {/* Email */}
                            <div>
                                <label
                                    htmlFor="login-email"
                                    className="block text-xs font-medium text-zinc-600 mb-1.5"
                                >
                                    Your Email
                                </label>
                                <input
                                    id="login-email"
                                    type="email"
                                    value={data.email}
                                    onChange={(e) => setData('email', e.target.value)}
                                    placeholder="name@company.com"
                                    autoComplete="email"
                                    className="w-full px-3.5 py-2.5 rounded-xl bg-white border border-zinc-200 text-[#0F172A] placeholder-zinc-400 focus:outline-none focus:border-[#0F172A] focus:ring-2 focus:ring-[#0F172A]/10 transition-all text-sm"
                                />
                                {errors.email && (
                                    <p className="mt-1.5 text-xs text-red-600">
                                        {errors.email}
                                    </p>
                                )}
                            </div>

                            {/* Password */}
                            <div>
                                <label
                                    htmlFor="login-password"
                                    className="block text-xs font-medium text-zinc-600 mb-1.5"
                                >
                                    Password
                                </label>
                                <div className="relative">
                                    <input
                                        id="login-password"
                                        type={showPassword ? 'text' : 'password'}
                                        value={data.password}
                                        onChange={(e) => setData('password', e.target.value)}
                                        placeholder="••••••••"
                                        autoComplete="current-password"
                                        className="w-full pl-3.5 pr-11 py-2.5 rounded-xl bg-white border border-zinc-200 text-[#0F172A] placeholder-zinc-400 focus:outline-none focus:border-[#0F172A] focus:ring-2 focus:ring-[#0F172A]/10 transition-all text-sm"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => setShowPassword(!showPassword)}
                                        className="absolute right-3 top-1/2 -translate-y-1/2 text-zinc-400 hover:text-zinc-700 transition-colors cursor-pointer"
                                        aria-label={showPassword ? 'Hide password' : 'Show password'}
                                    >
                                        {showPassword ? <EyeOff size={17} /> : <Eye size={17} />}
                                    </button>
                                </div>
                                {errors.password && (
                                    <p className="mt-1.5 text-xs text-red-600">
                                        {errors.password}
                                    </p>
                                )}
                            </div>

                            {/* Remember Me & Forgot Password */}
                            <div className="flex items-center justify-between pt-0.5">
                                <label
                                    htmlFor="remember-me"
                                    className="inline-flex items-center gap-2 text-xs text-zinc-600 cursor-pointer select-none"
                                >
                                    <input
                                        id="remember-me"
                                        type="checkbox"
                                        checked={data.remember}
                                        onChange={(e) => setData('remember', e.target.checked)}
                                        className="h-4 w-4 rounded border-zinc-300 text-[#0F172A] focus:ring-[#0F172A]/20 accent-[#0F172A] cursor-pointer"
                                    />
                                    <span>Remember Me</span>
                                </label>

                                <button
                                    type="button"
                                    onClick={() => setShowForgotHint((v) => !v)}
                                    className="text-xs text-zinc-400 hover:text-[#0F172A] transition-colors cursor-pointer"
                                >
                                    Forgot Password?
                                </button>
                            </div>

                            {showForgotHint && (
                                <div className="rounded-xl bg-zinc-50 border border-zinc-200 px-3.5 py-2.5 text-xs text-zinc-600">
                                    Hubungi Super Admin untuk reset kata sandi akun Anda.
                                </div>
                            )}

                            {/* Login Button */}
                            <div className="pt-2">
                                <button
                                    id="login-submit"
                                    type="submit"
                                    disabled={processing}
                                    className="w-full py-3 px-4 rounded-xl bg-[#0F172A] hover:bg-[#1E293B] disabled:opacity-60 disabled:cursor-not-allowed text-white font-semibold text-sm transition-colors flex items-center justify-center gap-2 cursor-pointer shadow-sm"
                                >
                                    {processing ? (
                                        <>
                                            <Loader2 size={16} className="animate-spin" />
                                            <span>Signing in...</span>
                                        </>
                                    ) : (
                                        <span>Login</span>
                                    )}
                                </button>
                            </div>
                        </form>
                    </div>

                    {/* Footer */}
                    <div className="text-center text-[11px] text-zinc-400">
                        &copy; {new Date().getFullYear()} Global Trans Djaya. Internal Logistics Portal.
                    </div>
                </div>
            </div>
        </>
    );
}
