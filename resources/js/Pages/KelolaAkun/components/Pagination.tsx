import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/Components/ui/button';

interface PaginationProps {
    currentPage: number;
    totalPages: number;
    onPageChange: (page: number) => void;
    totalItems: number;
    itemsPerPage: number;
}

export default function Pagination({
    currentPage,
    totalPages,
    onPageChange,
    totalItems,
    itemsPerPage,
}: PaginationProps) {
    if (totalPages <= 1) return null;

    const from = (currentPage - 1) * itemsPerPage + 1;
    const to = Math.min(currentPage * itemsPerPage, totalItems);

    // Generate visible page numbers
    const getPageNumbers = (): (number | '...')[] => {
        const pages: (number | '...')[] = [];

        if (totalPages <= 5) {
            for (let i = 1; i <= totalPages; i++) pages.push(i);
        } else {
            pages.push(1);
            if (currentPage > 3) pages.push('...');

            const start = Math.max(2, currentPage - 1);
            const end = Math.min(totalPages - 1, currentPage + 1);
            for (let i = start; i <= end; i++) pages.push(i);

            if (currentPage < totalPages - 2) pages.push('...');
            pages.push(totalPages);
        }

        return pages;
    };

    return (
        <div className="flex flex-col sm:flex-row items-center justify-between gap-3 mt-4 px-1">
            {/* Info */}
            <p className="text-sm text-gray-400 text-center sm:text-left">
                Showing <span className="font-semibold text-gray-600">{from}–{to}</span> of{' '}
                <span className="font-semibold text-gray-600">{totalItems}</span> users
            </p>

            {/* Page Controls */}
            <div className="flex flex-wrap items-center justify-center sm:justify-end gap-1">
                {/* Sebelumnya */}
                <Button
                    variant="ghost"
                    size="sm"
                    disabled={currentPage === 1}
                    onClick={() => onPageChange(currentPage - 1)}
                >
                    <ChevronLeft size={15} />
                    Previous
                </Button>

                {/* Page Numbers */}
                {getPageNumbers().map((page, idx) =>
                    page === '...' ? (
                        <span
                            key={`ellipsis-${idx}`}
                            className="inline-flex h-8 w-8 items-center justify-center text-xs text-slate-400"
                        >
                            …
                        </span>
                    ) : (
                        <Button
                            key={page}
                            variant={currentPage === page ? 'primary' : 'ghost'}
                            size="icon"
                            onClick={() => onPageChange(page)}
                            aria-current={currentPage === page ? 'page' : undefined}
                        >
                            {page}
                        </Button>
                    ),
                )}

                {/* Berikutnya */}
                <Button
                    variant="ghost"
                    size="sm"
                    disabled={currentPage === totalPages}
                    onClick={() => onPageChange(currentPage + 1)}
                >
                    Next
                    <ChevronRight size={15} />
                </Button>
            </div>
        </div>
    );
}
