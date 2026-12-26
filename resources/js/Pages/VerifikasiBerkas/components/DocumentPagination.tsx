import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/Components/ui/button';

interface DocumentPaginationProps {
    currentPage: number;
    totalPages: number;
    totalItems: number;
    onPageChange: (page: number) => void;
}

export default function DocumentPagination({
    currentPage,
    totalPages,
    totalItems,
    onPageChange,
}: DocumentPaginationProps) {
    if (totalPages <= 1) return null;

    return (
        <div className="flex items-center justify-between pt-3 border-t border-slate-100 text-xs text-slate-500">
            <span>
                Showing page <strong className="text-slate-700">{currentPage}</strong> of{' '}
                <strong className="text-slate-700">{totalPages}</strong> ({totalItems} documents)
            </span>

            <div className="flex items-center gap-1">
                <Button
                    variant="outline"
                    size="icon-sm"
                    onClick={() => onPageChange(currentPage - 1)}
                    disabled={currentPage <= 1}
                    title="Previous page"
                    aria-label="Previous page"
                >
                    <ChevronLeft size={14} />
                </Button>
                <Button
                    variant="outline"
                    size="icon-sm"
                    onClick={() => onPageChange(currentPage + 1)}
                    disabled={currentPage >= totalPages}
                    title="Next page"
                    aria-label="Next page"
                >
                    <ChevronRight size={14} />
                </Button>
            </div>
        </div>
    );
}
