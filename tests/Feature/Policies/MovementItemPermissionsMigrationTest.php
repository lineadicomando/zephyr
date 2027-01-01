<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function movementItemPermissionsMigration(): object
{
    return require database_path('migrations/2027_01_01_171612_grant_the_movement_item_permissions_to_the_users.php');
}

it('lets the user role add and edit the movement items keeping its other permissions', function () {
    $user = Role::findOrCreate('user', 'web')->givePermissionTo(Permission::findOrCreate('View:Movement', 'web'));
    $customRole = Role::findOrCreate('warehouse', 'web');

    movementItemPermissionsMigration()->up();

    expect($user->fresh()->permissions->pluck('name')->sort()->values()->all())->toBe([
        'Create:MovementItem',
        'Update:MovementItem',
        'View:Movement',
        'View:MovementItem',
        'ViewAny:MovementItem',
    ])
        ->and($customRole->fresh()->permissions)->toBeEmpty();
});

it('takes only the movement item permissions from the user role when rolled back', function () {
    $user = Role::findOrCreate('user', 'web')->givePermissionTo(Permission::findOrCreate('View:Movement', 'web'));
    movementItemPermissionsMigration()->up();

    movementItemPermissionsMigration()->down();

    expect($user->fresh()->permissions->pluck('name')->all())->toBe(['View:Movement']);
});
