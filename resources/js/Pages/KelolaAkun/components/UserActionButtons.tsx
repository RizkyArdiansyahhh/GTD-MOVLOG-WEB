import { Pencil, Trash2 } from 'lucide-react';
import { router } from '@inertiajs/react';
import { Button } from '@/Components/ui/button';

interface UserActionButtonsProps {
    userId: string;
    onEdit?: (id: string) => void;
    onDelete?: (id: string) => void;
}

export default function UserActionButtons({
    userId,
    onEdit,
    onDelete,
}: UserActionButtonsProps) {
    const handleEdit = () => {
        if (onEdit) {
            onEdit(userId);
        } else {
            router.get(`/users/${userId}/edit`);
        }
    };

    return (
        <div className="flex items-center gap-1">
            {/* Edit */}
            <Button
                variant="icon"
                size="icon"
                onClick={handleEdit}
                className="text-gray-400 hover:bg-amber-50 hover:text-amber-600"
                title="Edit user"
                aria-label="Edit user"
            >
                <Pencil size={15} />
            </Button>

            {/* Hapus */}
            <Button
                variant="icon"
                size="icon"
                onClick={() => onDelete?.(userId)}
                className="text-gray-400 hover:bg-red-50 hover:text-red-600"
                title="Delete user"
                aria-label="Delete user"
            >
                <Trash2 size={15} />
            </Button>
        </div>
    );
}
