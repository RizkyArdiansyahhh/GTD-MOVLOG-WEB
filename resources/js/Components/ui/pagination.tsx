import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight } from 'lucide-react';
import { Button } from '@/Components/ui/button';

export interface DataPaginationProps {
    currentPage: number;
    totalPages: number;
    totalItems: number;
    itemsPerPage: number;
    onPageChange: (page: number) => void;
    itemLabel?: string;
}

function getPageItems(currentPage: number, totalPages: number): (number | 'ellipsis')[] {
    if (totalPages <= 5) {
        return Array.from({ length: totalPages }, (_, i) => i + 1);
    }

    if (currentPage <= 3) {
        return [1, 2, 3, 'ellipsis', totalPages];
    }

    if (currentPage >= totalPages - 2) {
        return [1, 'ellipsis', totalPages - 2, totalPages - 1, totalPages];
    }

    return [1, 'ellipsis', currentPage - 1, currentPage, currentPage + 1, 'ellipsis', totalPages];
}

export function DataPagination({
    currentPage,
    totalPages,
    totalItems,
    itemsPerPage,
    onPageChange,
    itemLabel = 'data',
}: DataPaginationProps) {
    if (totalItems === 0) return null;

    const startItem = (currentPage - 1) * itemsPerPage + 1;
    const endItem = Math.min(currentPage * itemsPerPage, totalItems);
    const pageItems = getPageItems(currentPage, totalPages);

    return (
        <div className="flex flex-col sm:flex-row items-center justify-between gap-3 px-1 pt-1">
            <span className="text-[11px] text-zinc-500">
                Menampilkan {startItem} sampai {endItem} dari {totalItems} {itemLabel}
            </span>

            <div className="flex items-center gap-1">
                <Button
                    variant="secondary"
                    size="icon-sm"
                    onClick={() => onPageChange(1)}
                    disabled={currentPage === 1}
                    aria-label="Halaman pertama"
                    title="Halaman pertama"
                >
                    <ChevronsLeft size={13} />
                </Button>

                <Button
                    variant="secondary"
                    size="icon-sm"
                    onClick={() => onPageChange(currentPage - 1)}
                    disabled={currentPage === 1}
                    aria-label="Halaman sebelumnya"
                    title="Halaman sebelumnya"
                >
                    <ChevronLeft size={13} />
                </Button>

                {pageItems.map((item, idx) =>
                    item === 'ellipsis' ? (
                        <span
                            key={`ellipsis-${idx}`}
                            className="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-zinc-100/70 text-[11px] text-zinc-400 select-none"
                        >
                            &hellip;
                        </span>
                    ) : (
                        <Button
                            key={item}
                            variant={item === currentPage ? 'primary' : 'secondary'}
                            size="icon-sm"
                            onClick={() => onPageChange(item)}
                            aria-current={item === currentPage ? 'page' : undefined}
                            className="text-[11px]"
                        >
                            {item}
                        </Button>
                    )
                )}

                <Button
                    variant="secondary"
                    size="icon-sm"
                    onClick={() => onPageChange(currentPage + 1)}
                    disabled={currentPage === totalPages}
                    aria-label="Halaman berikutnya"
                    title="Halaman berikutnya"
                >
                    <ChevronRight size={13} />
                </Button>

                <Button
                    variant="secondary"
                    size="icon-sm"
                    onClick={() => onPageChange(totalPages)}
                    disabled={currentPage === totalPages}
                    aria-label="Halaman terakhir"
                    title="Halaman terakhir"
                >
                    <ChevronsRight size={13} />
                </Button>
            </div>
        </div>
    );
}

