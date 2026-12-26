import * as React from 'react';
import { cva, type VariantProps } from 'class-variance-authority';
import { Loader2 } from 'lucide-react';
import { cn } from '@/lib/utils';

const buttonVariants = cva(
    [
        'inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-lg',
        'font-[\'Poppins\',sans-serif] text-xs font-semibold leading-none',
        'transition-colors duration-150 cursor-pointer select-none',
        'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-1',
        'active:scale-[0.985]',
        'disabled:pointer-events-none disabled:opacity-50',
        '[&_svg]:pointer-events-none [&_svg]:shrink-0',
    ].join(' '),
    {
        variants: {
            variant: {
                primary:
                    'bg-[#06283A] text-white shadow-sm hover:bg-[#0A3D5C] active:bg-[#051F2D] focus-visible:ring-[#06283A]/40',
                secondary:
                    'bg-slate-100 text-[#06283A] hover:bg-slate-200/80 active:bg-slate-200 focus-visible:ring-slate-400/50',
                outline:
                    'border border-slate-200 bg-white text-[#06283A] hover:border-slate-300 hover:bg-slate-50 active:bg-slate-100 focus-visible:ring-[#06283A]/25',
                ghost:
                    'bg-transparent text-slate-600 hover:bg-slate-100 hover:text-[#06283A] active:bg-slate-200/70 focus-visible:ring-slate-400/40',
                destructive:
                    'bg-red-600 text-white shadow-sm hover:bg-red-700 active:bg-red-800 focus-visible:ring-red-500/40',
                icon:
                    'bg-transparent text-slate-500 hover:bg-slate-100 hover:text-[#06283A] active:bg-slate-200/70 focus-visible:ring-[#06283A]/25',
            },
            size: {
                sm: 'h-8 px-3 text-xs [&_svg]:h-3.5 [&_svg]:w-3.5',
                default: 'h-9 px-4 text-xs [&_svg]:h-4 [&_svg]:w-4',
                lg: 'h-11 px-5 text-sm [&_svg]:h-4 [&_svg]:w-4',
                icon: 'h-8 w-8 p-0 [&_svg]:h-4 [&_svg]:w-4',
                'icon-sm': 'h-7 w-7 p-0 [&_svg]:h-3.5 [&_svg]:w-3.5',
            },
        },
        defaultVariants: {
            variant: 'primary',
            size: 'default',
        },
    },
);

export interface ButtonProps
    extends React.ButtonHTMLAttributes<HTMLButtonElement>,
        VariantProps<typeof buttonVariants> {
    /** Shows a spinner and blocks duplicate clicks while an async action runs. */
    loading?: boolean;
}

const Button = React.forwardRef<HTMLButtonElement, ButtonProps>(
    (
        {
            className,
            variant,
            size,
            type = 'button',
            loading = false,
            disabled,
            children,
            ...props
        },
        ref,
    ) => {
        const isDisabled = Boolean(disabled || loading);

        return (
            <button
                ref={ref}
                type={type}
                disabled={isDisabled}
                aria-busy={loading || undefined}
                className={cn(buttonVariants({ variant, size }), className)}
                {...props}
            >
                {loading && <Loader2 className="animate-spin" aria-hidden="true" />}
                {children}
            </button>
        );
    },
);
Button.displayName = 'Button';

export { Button, buttonVariants };
