<?php

use App\Enums\ChecklistOutcome;
use App\Enums\ChecklistResponseType;
use App\Filament\Resources\ChecklistTemplateResource\Pages\CreateChecklistTemplate;
use App\Filament\Resources\InventoryResource;
use App\Filament\Resources\InventoryResource\Pages\EditInventory;
use App\Filament\Resources\InventoryResource\Pages\ListInventories;
use App\Filament\Resources\InventoryResource\RelationManagers\ChecklistsRelationManager;
use App\Filament\Resources\InventoryResource\RelationManagers\TasksRelationManager;
use App\Filament\Resources\TaskResource;
use App\Filament\Resources\TaskResource\Pages\EditTask;
use App\Filament\Resources\TaskResource\RelationManagers\InventoriesRelationManager;
use App\Filament\Resources\TaskResource\Widgets\TaskCalendarWidget;
use App\Models\ChecklistTemplate;
use App\Models\ChecklistTemplateItem;
use App\Models\Inventory;
use App\Models\Scope;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskInventory;
use App\Models\TaskStatus;
use App\Models\User;
use App\Services\Checklists\ChecklistService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    (new RolesAndPermissionsSeeder)->run();

    $this->scope = Scope::factory()->create(['is_active' => true]);
});

function checklistTechnician(object $test): User
{
    $user = User::factory()->create();
    $user->givePermissionTo('ViewAny:Task', 'View:Task', 'Update:Task', 'ViewAny:Inventory', 'View:Inventory');
    $user->scopes()->attach($test->scope);

    return $user;
}

/**
 * Task of the technician with a projector checklist: a required outcome
 * and an optional reading of the lamp hours.
 */
function projectorChecklistTask(object $test, User $technician): Task
{
    $template = ChecklistTemplate::factory()->create();
    ChecklistTemplateItem::factory()->for($template, 'checklist_template')->create(['label' => 'Remote control', 'sort' => 1]);
    ChecklistTemplateItem::factory()->for($template, 'checklist_template')->number(max: 3000, unit: 'h')->optional()->create(['label' => 'Lamp hours', 'sort' => 2]);

    $task = Task::factory()->create([
        'scope_id' => $test->scope->id,
        'user_id' => $technician->id,
        'checklist_template_id' => $template->id,
    ]);
    $task->inventories()->attach(Inventory::factory()->create([
        'scope_id' => $test->scope->id,
        'inventory_number' => 'PRJ-001',
    ]));

    return $task;
}

function checklistAdmin(object $test): User
{
    $admin = User::factory()->create();
    $admin->scopes()->attach($test->scope);
    $admin->syncRolesInScope($test->scope->id, [Role::findByName('admin', 'web')->id]);

    return $admin;
}

/**
 * Fill the checklist of the inventory of the task, with an anomaly.
 *
 * @param  list<string>  $photos
 */
function fillProjectorChecklist(Task $task, array $photos = []): TaskInventory
{
    return app(ChecklistService::class)->save($task->task_inventories()->sole(), [
        $task->checklist_template->items()->where('label', 'Remote control')->value('id') => ['value' => ChecklistOutcome::Ko->value, 'photos' => $photos],
    ], userId: $task->user_id);
}

function checklistItemKey(Task $task, string $label): string
{
    return 'item_'.$task->checklist_template->items()->where('label', $label)->value('id');
}

it('lets the assigned technician fill the checklist of an inventory', function () {
    $technician = checklistTechnician($this);
    $task = projectorChecklistTask($this, $technician);
    $inventory = $task->inventories()->sole();
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(InventoriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => EditTask::class])
        ->callAction(TestAction::make('fillChecklist')->table($inventory), [
            'items' => [
                checklistItemKey($task, 'Remote control') => ['value' => ChecklistOutcome::Ok->value],
                checklistItemKey($task, 'Lamp hours') => ['value' => '3200'],
            ],
            'note' => 'Filters cleaned',
        ])
        ->assertHasNoFormErrors()
        ->assertNotified(__('Checklist saved with anomalies'));

    $taskInventory = TaskInventory::query()->with('results')->sole();

    expect($taskInventory->isCompleted())->toBeTrue()
        ->and($taskInventory->completed_by)->toBe($technician->id)
        ->and($taskInventory->has_anomalies)->toBeTrue()
        ->and($taskInventory->note)->toBe('Filters cleaned')
        ->and($taskInventory->results->pluck('value', 'label')->all())->toBe(['Remote control' => 'ok', 'Lamp hours' => '3200']);
});

it('requires the answers of the required items', function () {
    $technician = checklistTechnician($this);
    $task = projectorChecklistTask($this, $technician);
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(InventoriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => EditTask::class])
        ->callAction(TestAction::make('fillChecklist')->table($task->inventories()->sole()), [
            'items' => [checklistItemKey($task, 'Lamp hours') => ['value' => '1200']],
        ])
        ->assertHasFormErrors(['items.'.checklistItemKey($task, 'Remote control').'.value' => 'required']);

    expect(TaskInventory::query()->sole()->isCompleted())->toBeFalse();
});

it('hides the checklist actions from the technicians not assigned to the task', function () {
    $task = projectorChecklistTask($this, checklistTechnician($this));
    $colleague = checklistTechnician($this);
    $this->actingAs($colleague);
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(InventoriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => EditTask::class])
        ->assertActionHidden(TestAction::make('fillChecklist')->table($task->inventories()->sole()))
        ->assertActionHidden(TestAction::make('scanChecklist')->table());
});

it('opens the checklist of the scanned inventory', function () {
    $technician = checklistTechnician($this);
    $task = projectorChecklistTask($this, $technician);
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(InventoriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => EditTask::class])
        ->callAction(TestAction::make('scanChecklist')->table(), ['code' => 'PRJ-001'])
        ->assertActionMounted(TestAction::make('fillChecklist')->table($task->inventories()->sole()));
});

it('notifies when the scanned code does not match an inventory of the task', function () {
    $technician = checklistTechnician($this);
    $task = projectorChecklistTask($this, $technician);
    Inventory::factory()->create(['scope_id' => $this->scope->id, 'inventory_number' => 'PRJ-002']);
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(InventoriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => EditTask::class])
        ->callAction(TestAction::make('scanChecklist')->table(), ['code' => 'PRJ-002'])
        ->assertNotified(__('No inventory of the task matches the code.'))
        ->assertActionNotMounted(TestAction::make('fillChecklist')->table($task->inventories()->sole()));
});

it('rejects the completed status in the task form while a checklist is to do', function () {
    $technician = checklistTechnician($this);
    $task = projectorChecklistTask($this, $technician);
    $completedStatus = TaskStatus::factory()->asCompleted()->create();
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(EditTask::class, ['record' => $task->getRouteKey()])
        ->fillForm(['task_status_id' => $completedStatus->id])
        ->call('save')
        ->assertHasFormErrors(['task_status_id']);

    expect($task->fresh()->task_status_id)->not->toBe($completedStatus->id);
});

it('lets the assigned technician change the status of the task', function () {
    $technician = checklistTechnician($this);
    $task = Task::factory()->create(['scope_id' => $this->scope->id, 'user_id' => $technician->id]);
    $status = TaskStatus::factory()->create();
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(EditTask::class, ['record' => $task->getRouteKey()])
        ->fillForm(['task_status_id' => $status->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($task->fresh()->task_status_id)->toBe($status->id);
});

it('creates a checklist template with its items', function () {
    $superAdmin = User::factory()->create()->assignRole('super_admin');
    $superAdmin->scopes()->attach($this->scope);
    $lamp = Tag::factory()->create();
    $this->actingAs($superAdmin);
    activateFilamentTenant($this->scope);
    Repeater::fake();

    Livewire::test(CreateChecklistTemplate::class)
        ->fillForm([
            'name' => 'Projector maintenance',
            'items' => [
                ['label' => 'Visual check', 'response_type' => ChecklistResponseType::Outcome->value, 'is_required' => true, 'tags' => []],
                ['label' => 'Lamp hours', 'response_type' => ChecklistResponseType::Number->value, 'unit' => 'h', 'max' => 3000, 'is_required' => false, 'tags' => [$lamp->id]],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $items = ChecklistTemplate::query()->where('name', 'Projector maintenance')->sole()->items()->with('tags')->get();

    expect($items->pluck('label')->all())->toBe(['Visual check', 'Lamp hours'])
        ->and($items->last()->max)->toBe(3000.0)
        ->and($items->last()->tags->modelKeys())->toBe([$lamp->id]);
});

it('filters the inventories by their own tags and by the tags of their product', function () {
    $superAdmin = User::factory()->create()->assignRole('super_admin');
    $superAdmin->scopes()->attach($this->scope);
    $lamp = Tag::factory()->create();
    $tagged = Inventory::factory()->create(['scope_id' => $this->scope->id]);
    $tagged->tags()->attach($lamp);
    $inheriting = Inventory::factory()->create(['scope_id' => $this->scope->id]);
    $inheriting->product->tags()->attach($lamp);
    $untagged = Inventory::factory()->create(['scope_id' => $this->scope->id]);
    $this->actingAs($superAdmin);
    activateFilamentTenant($this->scope, [InventoryResource::class]);

    Livewire::test(ListInventories::class)
        ->filterTable('tags', [$lamp->id])
        ->assertCanSeeTableRecords([$tagged, $inheriting])
        ->assertCanNotSeeTableRecords([$untagged]);
});

it('lists to the technicians only the checklists of their own tasks', function () {
    $technician = checklistTechnician($this);
    $ownTask = projectorChecklistTask($this, $technician);
    $inventory = $ownTask->inventories()->sole();
    $colleagueTask = Task::factory()->create([
        'scope_id' => $this->scope->id,
        'user_id' => checklistTechnician($this)->id,
        'checklist_template_id' => $ownTask->checklist_template_id,
    ]);
    $colleagueTask->inventories()->attach($inventory);
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [InventoryResource::class]);

    Livewire::test(ChecklistsRelationManager::class, ['ownerRecord' => $inventory, 'pageClass' => EditInventory::class])
        ->assertCanSeeTableRecords(TaskInventory::query()->where('task_id', $ownTask->id)->get())
        ->assertCanNotSeeTableRecords(TaskInventory::query()->where('task_id', $colleagueTask->id)->get());
});

it('lets a technician detach from the task only the inventories with the checklist to do', function () {
    $technician = checklistTechnician($this);
    $task = projectorChecklistTask($this, $technician);
    $filled = $task->inventories()->sole();
    fillProjectorChecklist($task);
    $toDo = Inventory::factory()->create(['scope_id' => $this->scope->id]);
    $task->inventories()->attach($toDo);
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(InventoriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => EditTask::class])
        ->assertActionHidden(TestAction::make('detach')->table($filled))
        ->assertActionVisible(TestAction::make('detach')->table($toDo))
        ->selectTableRecords([$filled->id, $toDo->id])
        ->callAction(TestAction::make(DetachBulkAction::class)->table()->bulk());

    expect($task->inventories()->pluck('inventories.id')->all())->toBe([$filled->id]);
});

it('does not let a technician detach a task with the checklist filled from the inventory', function () {
    $technician = checklistTechnician($this);
    $task = projectorChecklistTask($this, $technician);
    $inventory = $task->inventories()->sole();
    fillProjectorChecklist($task);
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [InventoryResource::class, TaskResource::class]);

    Livewire::test(TasksRelationManager::class, ['ownerRecord' => $inventory, 'pageClass' => EditInventory::class])
        ->assertActionHidden(TestAction::make('detach')->table($task))
        ->selectTableRecords([$task->id])
        ->callAction(TestAction::make(DetachBulkAction::class)->table()->bulk());

    expect($inventory->tasks()->count())->toBe(1);
});

it('lets an admin detach an inventory with the checklist filled', function () {
    $task = projectorChecklistTask($this, checklistTechnician($this));
    fillProjectorChecklist($task);
    $this->actingAs(checklistAdmin($this));
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(InventoriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => EditTask::class])
        ->callAction(TestAction::make('detach')->table($task->inventories()->sole()));

    expect($task->inventories()->count())->toBe(0);
});

it('does not let a technician remove an inventory with the checklist filled from the calendar', function (?array $inventories) {
    $technician = checklistTechnician($this);
    $task = projectorChecklistTask($this, $technician);
    fillProjectorChecklist($task);
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(TaskCalendarWidget::class)
        ->call('onEventClick', ['id' => $task->id])
        ->fillForm(['inventories' => $inventories])
        ->callMountedAction()
        ->assertHasFormErrors(['inventories']);

    expect($task->inventories()->count())->toBe(1);
})->with([
    'empty selection' => [[]],
    'missing selection' => [null],
]);

it('lets an admin remove an inventory with the checklist filled from the calendar', function () {
    $task = projectorChecklistTask($this, checklistTechnician($this));
    fillProjectorChecklist($task);
    $this->actingAs(checklistAdmin($this));
    activateFilamentTenant($this->scope, [TaskResource::class]);

    Livewire::test(TaskCalendarWidget::class)
        ->call('onEventClick', ['id' => $task->id])
        ->fillForm(['inventories' => []])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($task->inventories()->count())->toBe(0);
});

it('accepts in the checklist only the photos already saved for it', function () {
    Storage::fake('local');
    foreach (['checklists/saved.jpg', 'checklists/other.jpg', 'Zephyr/backup.zip'] as $path) {
        Storage::disk('local')->put($path, 'file');
    }
    $technician = checklistTechnician($this);
    $task = projectorChecklistTask($this, $technician);
    $taskInventory = fillProjectorChecklist($task, ['checklists/saved.jpg']);
    $this->actingAs($technician);
    activateFilamentTenant($this->scope, [TaskResource::class]);
    $photos = 'items.'.checklistItemKey($task, 'Remote control').'.photos';
    $fillChecklist = TestAction::make('fillChecklist')->table($task->inventories()->sole());

    foreach (['checklists/other.jpg', 'Zephyr/backup.zip'] as $path) {
        Livewire::test(InventoriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => EditTask::class])
            ->callAction($fillChecklist, [$photos => ['file' => $path]])
            ->assertHasFormErrors([$photos]);
    }

    Livewire::test(InventoriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => EditTask::class])
        ->callAction($fillChecklist, ['note' => 'Ordered a new one'])
        ->assertHasNoFormErrors();

    expect($taskInventory->results()->where('label', 'Remote control')->sole()->photos)->toBe(['checklists/saved.jpg'])
        ->and($taskInventory->fresh()->note)->toBe('Ordered a new one');
    Storage::disk('local')->assertExists('checklists/saved.jpg');
});
