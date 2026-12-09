import React, { type ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

export interface BreadcrumbItem {
    label: ReactNode;
    href?: string;
}

export interface PageHeaderProps {
    title: ReactNode;
    subtitle?: ReactNode;
    badge?: ReactNode;
    actions?: ReactNode;
    breadcrumbs?: BreadcrumbItem[] | ReactNode;
    className?: string;
}

function isBreadcrumbItemArray(value: unknown): value is BreadcrumbItem[] {
    return (
        Array.isArray(value) &&
        value.length > 0 &&
        typeof value[0] === 'object' &&
        value[0] !== null &&
        !React.isValidElement(value[0]) &&
        'label' in value[0]
    );
}

/**
 * Standardized Page Header Component for GTD MoveLog LMS.
 * Ensures consistent title typography, subtitle spacing, and responsive layout across all pages.
 */
export default function PageHeader({
    title,
    subtitle,
    badge,
    actions,
    breadcrumbs,
    className = '',
}: PageHeaderProps) {
    const renderBreadcrumbs = () => {
        if (!breadcrumbs) return null;

        if (isBreadcrumbItemArray(breadcrumbs)) {
            return (
                <nav
                    aria-label="Breadcrumb"
                    className="mb-1 flex items-center gap-1 text-[11px] text-slate-400 flex-wrap"
                >
                    {breadcrumbs.map((item, idx) => {
                        const isLast = idx === breadcrumbs.length - 1;
                        return (
                            <React.Fragment key={idx}>
                                {idx > 0 && (
                                    <ChevronRight size={11} className="text-slate-300 shrink-0" />
                                )}
                                {item.href && !isLast ? (
                                    <Link
                                        href={item.href}
                                        className="font-medium text-slate-400 hover:text-[#06283A] transition-colors"
                                    >
                                        {item.label}
                                    </Link>
                                ) : (
                                    <span
                                        className={
                                            isLast
                                                ? 'font-medium text-slate-600'
                                                : 'text-slate-400'
                                        }
                                    >
                                        {item.label}
                                    </span>
                                )}
                            </React.Fragment>
                        );
                    })}
                </nav>
            );
        }

        return <div className="mb-1">{breadcrumbs}</div>;
    };

    return (
        <div
            className={`flex flex-col sm:flex-row sm:items-center justify-between gap-3 ${className}`}
        >
            <div className="min-w-0">
                {renderBreadcrumbs()}
                <div className="flex flex-wrap items-center gap-2">
                    <h1 className="text-lg font-semibold text-[#06283A] tracking-tight leading-snug truncate sm:text-clip">
                        {title}
                    </h1>
                    {badge && <div className="shrink-0">{badge}</div>}
                </div>
                {subtitle && (
                    <p className="text-xs text-slate-500 mt-0.5 leading-relaxed">{subtitle}</p>
                )}
            </div>
            {actions && (
                <div className="flex flex-wrap items-center gap-2.5 shrink-0 self-start sm:self-auto">
                    {actions}
                </div>
            )}
        </div>
    );
}
