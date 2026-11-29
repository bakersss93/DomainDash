<?php

namespace App\Support;

use App\Models\User;
use App\Support\Security\StaffPermissions;

/** Staff (holds Administrator or Technician) or Client (everyone else). One definition for tabs, forms and rules. */
final class AccountType
{
    public const STAFF = 'staff';
    public const CLIENT = 'client';

    public static function of(User $user): string
    {
        return $user->hasAnyRole(StaffPermissions::STAFF_ROLES) ? self::STAFF : self::CLIENT;
    }
}
