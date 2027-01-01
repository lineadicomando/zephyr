<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const PERMISSIONS = ['ViewAny:MovementItem', 'View:MovementItem', 'Create:MovementItem', 'Update:MovementItem'];

    /**
     * Let the preset user role, which already creates and edits the
     * movements, add and edit their items too. Deleting them is left to the
     * admins. The other permissions of the role are left as they are.
     */
    public function up(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->userRole()?->givePermissionTo(self::PERMISSIONS);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $this->userRole()?->revokePermissionTo(self::PERMISSIONS);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function userRole(): ?Role
    {
        return Role::query()->where('name', 'user')->where('guard_name', 'web')->first();
    }
};
