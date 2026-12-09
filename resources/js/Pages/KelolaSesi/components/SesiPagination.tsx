import { DataPagination } from '@/Components/ui/pagination';

interface SesiPaginationProps {
    currentPage: number;
    totalPages: number;
    totalItems: number;
    itemsPerPage: number;
    onPageChange: (page: number) => void;
}

export default function SesiPagination(props: SesiPaginationProps) {
    return <DataPagination {...props} itemLabel="sesi" />;
}
