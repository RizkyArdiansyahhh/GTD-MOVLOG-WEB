import { z } from 'zod';

export const customerSchema = z.object({
    companyName: z
        .string()
        .trim()
        .min(1, 'Nama perusahaan wajib diisi.')
        .min(3, 'Nama perusahaan minimal 3 karakter.')
        .max(255, 'Nama perusahaan maksimal 255 karakter.'),

    picName: z
        .string()
        .trim()
        .min(1, 'Nama PIC wajib diisi.')
        .min(2, 'Nama PIC minimal 2 karakter.')
        .max(255, 'Nama PIC maksimal 255 karakter.'),

    phone: z
        .string()
        .trim()
        .min(1, 'Nomor telepon wajib diisi.')
        .refine(
            (val) => /^[0-9+\-\s()]+$/.test(val),
            'Nomor telepon hanya boleh berisi angka.'
        )
        .refine((val) => {
            const digitsOnly = val.replace(/\D/g, '');
            return digitsOnly.length >= 10;
        }, 'Nomor telepon minimal 10 digit angka.')
        .refine((val) => {
            const digitsOnly = val.replace(/\D/g, '');
            return digitsOnly.length <= 15;
        }, 'Nomor telepon maksimal 15 digit angka.'),

    email: z
        .string()
        .trim()
        .min(1, 'Email perusahaan wajib diisi.')
        .max(255, 'Email maksimal 255 karakter.')
        .refine(
            (val) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val),
            'Format email tidak valid (contoh: admin@perusahaan.co.id).'
        ),

    address: z
        .string()
        .trim()
        .min(1, 'Alamat lengkap wajib diisi.')
        .min(5, 'Alamat lengkap minimal 5 karakter.')
        .max(500, 'Alamat maksimal 500 karakter.'),
});

export type CustomerFormValues = z.infer<typeof customerSchema>;

export const DEFAULT_CUSTOMER_VALUES: CustomerFormValues = {
    companyName: '',
    picName: '',
    phone: '',
    email: '',
    address: '',
};
