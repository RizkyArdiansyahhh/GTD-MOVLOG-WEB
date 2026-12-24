<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * User Role Enum
 *
 * Defines all available roles in the Logistics Management System.
 * Used with Spatie Laravel Permission.
 */
enum UserRole: string
{
    case SuperAdmin = 'super-admin';
    case Supervisor = 'supervisor';
    case Staff = 'staff';
    case FieldWorker = 'field-worker';
    case Customer = 'customer';

    /**
     * Get a human-readable label for the role.
     */
    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin',
            self::Supervisor => 'Supervisor',
            self::Staff => 'Staff',
            self::FieldWorker => 'Field Worker',
            self::Customer => 'Customer',
        };
    }

    /**
     * Get all role values as an array.
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Canonical list of role names authorized to assign PICs (shared with authorizeSuperAdmin).
     *
     * @return list<string>
     */
    public static function picAssignerRoles(): array
    {
        return [
            self::SuperAdmin->value,
            'super-admin',
            'Super Admin',
            'Super-Admin',
            self::Staff->value,
            'staff',
            'Staff',
        ];
    }

    /**
     * Canonical list of admin/supervisor role names (shared across notification resolvers).
     *
     * @return list<string>
     */
    public static function adminRoles(): array
    {
        return [
            self::SuperAdmin->value,
            'super-admin',
            'Super Admin',
            'Super-Admin',
            self::Supervisor->value,
        ];
    }

    /**
     * Canonical list of operational monitor roles (supervisor + staff + super-admin),
     * matching InternalNotificationService::monitors().
     *
     * @return list<string>
     */
    public static function monitorRoles(): array
    {
        return array_values(array_unique(array_merge(
            self::adminRoles(),
            self::picAssignerRoles(),
        )));
    }
}
