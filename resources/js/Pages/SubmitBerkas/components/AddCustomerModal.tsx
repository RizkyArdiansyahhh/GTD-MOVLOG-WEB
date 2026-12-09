import React, { useState, useRef, useEffect } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import axios from 'axios';
import type { Customer } from '../types/SubmitBerkas';
import {
    customerSchema,
    DEFAULT_CUSTOMER_VALUES,
    type CustomerFormValues,
} from '../schemas/customerSchema';

interface AddCustomerModalProps {
    isOpen?: boolean;
    existingCustomers?: Customer[];
    onClose: () => void;
    onCustomerCreated: (customer: Customer) => void;
}

interface ApiErrorResponse {
    message?: string;
    errors?: Record<string, string[]>;
}

const BACKEND_FIELD_MAP: Record<string, keyof CustomerFormValues> = {
    company_name: 'companyName',
    pic_name: 'picName',
    phone: 'phone',
    email: 'email',
    address: 'address',
};

export function AddCustomerModal({
    isOpen = false,
    existingCustomers = [],
    onClose,
    onCustomerCreated,
}: AddCustomerModalProps) {
    const [successMsg, setSuccessMsg] = useState<string | null>(null);
    const abortControllerRef = useRef<AbortController | null>(null);

    const {
        register,
        handleSubmit,
        reset,
        setError,
        clearErrors,
        formState: { errors, isSubmitting, isValid },
    } = useForm<CustomerFormValues>({
        resolver: zodResolver(customerSchema),
        defaultValues: DEFAULT_CUSTOMER_VALUES,
        mode: 'onChange',
    });

    // Reset state setiap kali modal ditutup
    useEffect(() => {
        if (!isOpen) {
            reset(DEFAULT_CUSTOMER_VALUES);
            setSuccessMsg(null);
        }
    }, [isOpen, reset]);

    if (!isOpen) return null;

    const handleClose = () => {
        abortControllerRef.current?.abort();
        reset(DEFAULT_CUSTOMER_VALUES);
        setSuccessMsg(null);
        onClose();
    };

    const onSubmit = async (cleanData: CustomerFormValues) => {
        clearErrors('root');

        // Cek duplikasi nama perusahaan di daftar lokal
        const isDuplicate = existingCustomers.some(
            (c) => c.companyName.trim().toLowerCase() === cleanData.companyName.toLowerCase()
        );
        if (isDuplicate) {
            setError('companyName', {
                type: 'manual',
                message: 'Nama perusahaan ini sudah terdaftar di daftar customer.',
            });
            return;
        }

        const controller = new AbortController();
        abortControllerRef.current = controller;

        try {
            const response = await axios.post(
                '/submit-berkas/customers',
                {
                    company_name: cleanData.companyName,
                    address: cleanData.address,
                    phone: cleanData.phone,
                    email: cleanData.email,
                    pic_name: cleanData.picName,
                },
                { signal: controller.signal }
            );

            const saved = response.data.customer;
            const newCustomer: Customer = {
                id: saved.id,
                companyName: saved.company_name || cleanData.companyName,
                address: saved.address || cleanData.address,
                phone: saved.phone || cleanData.phone,
                email: saved.email || cleanData.email,
                picName: saved.pic_name || cleanData.picName,
            };

            setSuccessMsg('Customer berhasil ditambahkan');

            await new Promise((resolve) => setTimeout(resolve, 800));
            onCustomerCreated(newCustomer);
            handleClose();
        } catch (err: unknown) {
            if (axios.isCancel(err)) return;

            if (axios.isAxiosError<ApiErrorResponse>(err)) {
                const backendErrors = err.response?.data?.errors;
                if (backendErrors) {
                    let hasFieldError = false;
                    for (const [backendKey, messages] of Object.entries(backendErrors)) {
                        const frontendKey = BACKEND_FIELD_MAP[backendKey];
                        if (frontendKey && messages?.[0]) {
                            setError(frontendKey, {
                                type: 'server',
                                message: messages[0],
                            });
                            hasFieldError = true;
                        }
                    }
                    if (hasFieldError) return;
                }

                setError('root', {
                    type: 'server',
                    message:
                        err.response?.data?.message ||
                        'Gagal menambahkan customer baru. Silakan coba lagi.',
                });
                return;
            }

            setError('root', {
                type: 'server',
                message: 'Gagal menambahkan customer baru. Silakan coba lagi.',
            });
        } finally {
            abortControllerRef.current = null;
        }
    };

    const isFormDisabled = isSubmitting || successMsg !== null;
    const isSubmitDisabled = !isValid || isFormDisabled;

    const getInputClass = (hasError: boolean) =>
        `w-full px-3.5 py-2 rounded-lg border text-xs text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 transition-all ${
            hasError
                ? 'border-rose-300 bg-rose-50/30 focus:ring-rose-500/15 focus:border-rose-500'
                : 'border-slate-200 bg-white focus:ring-[#06283A]/15 focus:border-[#06283A]'
        }`;

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="add-customer-modal-title"
            className="fixed inset-0 z-50 bg-[#06283A]/40 backdrop-blur-[1px] flex items-center justify-center p-4"
            onClick={isFormDisabled ? undefined : handleClose}
        >
            {successMsg && (
                <div className="fixed top-6 left-1/2 -translate-x-1/2 z-50 bg-emerald-600 text-white px-5 py-2.5 rounded-full shadow-lg text-xs font-semibold flex items-center gap-2">
                    <span className="w-2 h-2 rounded-full bg-white" />
                    {successMsg}
                </div>
            )}

            <div
                onClick={(e) => e.stopPropagation()}
                className="bg-white rounded-xl border border-slate-200 w-full max-w-md shadow-xl overflow-hidden"
            >
                {/* Modal Header */}
                <div className="px-6 py-4 border-b border-slate-100 flex items-center justify-between bg-slate-50/50">
                    <div>
                        <h3 id="add-customer-modal-title" className="text-base font-bold text-[#06283A]">
                            Tambah Customer Baru
                        </h3>
                        <p className="text-xs text-slate-500 mt-0.5">
                            Seluruh kolom bertanda <span className="text-rose-500 font-semibold">*</span> wajib diisi.
                        </p>
                    </div>

                    <button
                        type="button"
                        onClick={handleClose}
                        disabled={isFormDisabled}
                        className="text-slate-400 hover:text-slate-700 text-lg leading-none px-1.5 py-0.5 rounded cursor-pointer transition-colors"
                        aria-label="Tutup"
                    >
                        &times;
                    </button>
                </div>

                {/* Form Input dengan React Hook Form */}
                <form onSubmit={handleSubmit(onSubmit)} noValidate className="p-6 space-y-4">
                    {/* Nama Perusahaan */}
                    <div>
                        <label
                            htmlFor="customer-companyName"
                            className="block text-xs font-semibold text-slate-700 mb-1.5"
                        >
                            Nama Perusahaan <span className="text-rose-500">*</span>
                        </label>
                        <input
                            id="customer-companyName"
                            type="text"
                            disabled={isFormDisabled}
                            aria-invalid={Boolean(errors.companyName)}
                            placeholder="Contoh: PT Sumber Logistik Bersama"
                            className={getInputClass(Boolean(errors.companyName))}
                            {...register('companyName')}
                        />
                        {errors.companyName && (
                            <p role="alert" className="text-[11px] font-medium text-rose-600 mt-1">
                                {errors.companyName.message}
                            </p>
                        )}
                    </div>

                    {/* PIC & Telepon */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label
                                htmlFor="customer-picName"
                                className="block text-xs font-semibold text-slate-700 mb-1.5"
                            >
                                Nama PIC <span className="text-rose-500">*</span>
                            </label>
                            <input
                                id="customer-picName"
                                type="text"
                                disabled={isFormDisabled}
                                aria-invalid={Boolean(errors.picName)}
                                placeholder="Penanggung jawab"
                                className={getInputClass(Boolean(errors.picName))}
                                {...register('picName')}
                            />
                            {errors.picName && (
                                <p role="alert" className="text-[11px] font-medium text-rose-600 mt-1">
                                    {errors.picName.message}
                                </p>
                            )}
                        </div>

                        <div>
                            <label
                                htmlFor="customer-phone"
                                className="block text-xs font-semibold text-slate-700 mb-1.5"
                            >
                                No. Telepon / WA <span className="text-rose-500">*</span>
                            </label>
                            <input
                                id="customer-phone"
                                type="tel"
                                inputMode="tel"
                                disabled={isFormDisabled}
                                aria-invalid={Boolean(errors.phone)}
                                placeholder="0812xxxxxxxx"
                                className={getInputClass(Boolean(errors.phone))}
                                {...register('phone')}
                            />
                            {errors.phone && (
                                <p role="alert" className="text-[11px] font-medium text-rose-600 mt-1">
                                    {errors.phone.message}
                                </p>
                            )}
                        </div>
                    </div>

                    {/* Email Perusahaan */}
                    <div>
                        <label
                            htmlFor="customer-email"
                            className="block text-xs font-semibold text-slate-700 mb-1.5"
                        >
                            Email Perusahaan <span className="text-rose-500">*</span>
                        </label>
                        <input
                            id="customer-email"
                            type="email"
                            disabled={isFormDisabled}
                            aria-invalid={Boolean(errors.email)}
                            placeholder="admin@perusahaan.co.id"
                            className={getInputClass(Boolean(errors.email))}
                            {...register('email')}
                        />
                        {errors.email && (
                            <p role="alert" className="text-[11px] font-medium text-rose-600 mt-1">
                                {errors.email.message}
                            </p>
                        )}
                    </div>

                    {/* Alamat Lengkap */}
                    <div>
                        <label
                            htmlFor="customer-address"
                            className="block text-xs font-semibold text-slate-700 mb-1.5"
                        >
                            Alamat Lengkap <span className="text-rose-500">*</span>
                        </label>
                        <textarea
                            id="customer-address"
                            rows={2}
                            disabled={isFormDisabled}
                            aria-invalid={Boolean(errors.address)}
                            placeholder="Jl. Industri Raya Blok A No. 12, Jakarta"
                            className={`${getInputClass(Boolean(errors.address))} resize-none`}
                            {...register('address')}
                        />
                        {errors.address && (
                            <p role="alert" className="text-[11px] font-medium text-rose-600 mt-1">
                                {errors.address.message}
                            </p>
                        )}
                    </div>

                    {errors.root?.message && (
                        <div
                            role="alert"
                            className="px-3.5 py-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700"
                        >
                            {errors.root.message}
                        </div>
                    )}

                    <div className="pt-2 border-t border-slate-100">
                        <button
                            type="submit"
                            disabled={isSubmitDisabled}
                            className={`w-full py-2.5 px-4 rounded-lg text-xs font-semibold transition-all ${
                                isSubmitDisabled
                                    ? 'bg-slate-200 text-slate-400 cursor-not-allowed'
                                    : 'bg-[#06283A] hover:bg-[#09354F] text-white cursor-pointer shadow-xs'
                            }`}
                        >
                            {isSubmitting ? 'Menyimpan...' : successMsg ? 'Tersimpan' : 'Simpan Customer'}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
