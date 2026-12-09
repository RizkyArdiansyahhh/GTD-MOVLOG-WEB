import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight } from 'lucide-react';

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

    const navBtnClass =
        'inline-flex items-center justify-center w-7 h-7 rounded-lg bg-zinc-100/90 text-zinc-700 hover:bg-zinc-200/80 disabled:opacity-40 disabled:hover:bg-zinc-100/90 disabled:cursor-not-allowed transition-colors cursor-pointer';

    return (
        <div className="flex flex-col sm:flex-row items-center justify-between gap-3 px-1 pt-1">
            <span className="text-[11px] text-zinc-500">
                Menampilkan {startItem} sampai {endItem} dari {totalItems} {itemLabel}
            </span>

            <div className="flex items-center gap-1">
                <button
                    type="button"
                    onClick={() => onPageChange(1)}
                    disabled={currentPage === 1}
                    className={navBtnClass}
                    aria-label="Halaman pertama"
                >
                    <ChevronsLeft size={13} />
                </button>

                <button
                    type="button"
                    onClick={() => onPageChange(currentPage - 1)}
                    disabled={currentPage === 1}
                    className={navBtnClass}
                    aria-label="Halaman sebelumnya"
                >
                    <ChevronLeft size={13} />
                </button>

                {pageItems.map((item, idx) =>
                    item === 'ellipsis' ? (
                        <span
                            key={`ellipsis-${idx}`}
                            className="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-zinc-100/70 text-[11px] text-zinc-400 select-none"
                        >
                            &hellip;
                        </span>
                    ) : (
                        <button
                            key={item}
                            type="button"
                            onClick={() => onPageChange(item)}
                            className={`inline-flex items-center justify-center w-7 h-7 rounded-lg text-[11px] font-medium transition-colors cursor-pointer ${
                                item === currentPage
                                    ? 'bg-[#06283A] text-white'
                                    : 'bg-zinc-100/90 text-zinc-700 hover:bg-zinc-200/80'
                            }`}
                        >
                            {item}
                        </button>
                    )
                )}

                <button
                    type="button"
                    onClick={() => onPageChange(currentPage + 1)}
                    disabled={currentPage === totalPages}
                    className={navBtnClass}
                    aria-label="Halaman berikutnya"
                >
                    <ChevronRight size={13} />
                </button>

                <button
                    type="button"
                    onClick={() => onPageChange(totalPages)}
                    disabled={currentPage === totalPages}
                    className={navBtnClass}
                    aria-label="Halaman terakhir"
                >
                    <ChevronsRight size={13} />
                </button>
            </div>
        </div>
    );
}

