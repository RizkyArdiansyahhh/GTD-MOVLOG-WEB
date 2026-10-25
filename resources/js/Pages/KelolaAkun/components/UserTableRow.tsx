import { Building2 } from 'lucide-react';
import type { KelolaAkunUser } from '../types';
import UserRoleBadge from './UserRoleBadge';
import UserStatusToggle from './UserStatusToggle';
import UserActionButtons from './UserActionButtons';

interface UserTableRowProps {
    user: KelolaAkunUser;
    onStatusToggleClick: (user: KelolaAkunUser) => void;
    onEditClick?: (user: KelolaAkunUser) => void;
    onDeleteClick?: (user: KelolaAkunUser) => void;
    isUpdatingStatus?: boolean;
}

export default function UserTableRow({
    user,
    onStatusToggleClick,
    onEditClick,
    onDeleteClick,
    isUpdatingStatus = false,
}: UserTableRowProps) {
    return (
        <tr className="border-b border-slate-50 hover:bg-slate-50/60 transition-colors duration-100">
            {/* Pengguna (Avatar + Nama) */}
            <td className="px-5 py-3.5 whitespace-nowrap">
                <div className="flex items-center gap-3">
                    <img
                        src={user.avatarUrl}
                        alt={user.name}
                        className="rounded-full object-cover shrink-0"
                        style={{ width: 36, height: 36 }}
                    />
                    <div className="min-w-0">
                        <p
                            className="text-sm font-semibold truncate"
                            style={{ color: '#06283A' }}
                        >
                            {user.name}
                        </p>
                        {user.phone && (
                            <p className="text-xs text-slate-400 truncate">{user.phone}</p>
                        )}
                    </div>
                </div>
            </td>

            {/* Role */}
            <td className="px-4 py-3.5 whitespace-nowrap">
                <UserRoleBadge role={user.role} />
            </td>

            {/* Perusahaan / PT */}
            <td className="px-4 py-3.5 whitespace-nowrap">
                {user.companyName ? (
                    <div className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-amber-50 border border-amber-200/80 text-amber-900">
                        <Building2 size={14} className="text-amber-600 shrink-0" />
                        <span className="text-xs font-semibold max-w-[200px] truncate" title={user.companyName}>
                            {user.companyName}
                        </span>
                    </div>
                ) : (
                    <span className="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium text-slate-400 bg-slate-100">
                        Internal GTD
                    </span>
                )}
            </td>

            {/* Email */}
            <td className="px-4 py-3.5 whitespace-nowrap">
                <span className="text-xs text-slate-600 font-mono">{user.email}</span>
            </td>

            {/* Status (Toggle Switch) */}
            <td className="px-4 py-3.5 whitespace-nowrap">
                <UserStatusToggle
                    status={user.status}
                    onToggle={() => onStatusToggleClick(user)}
                    disabled={isUpdatingStatus}
                />
            </td>

            {/* Aksi */}
            <td className="px-5 py-3.5 whitespace-nowrap">
                <UserActionButtons
                    userId={user.id}
                    onEdit={onEditClick ? () => onEditClick(user) : undefined}
                    onDelete={() => onDeleteClick?.(user)}
                />
            </td>
        </tr>
    );
}
