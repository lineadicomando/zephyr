<?php

use App\Models\Inventory;
use App\Models\InventoryLocation;
use App\Models\InventoryPosition;
use App\Models\Movement;
use App\Models\MovementType;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductGroup;
use App\Models\ProductModel;
use App\Models\ProductType;
use App\Models\Reorder;
use App\Models\ReorderOrder;
use App\Models\Scope;
use App\Models\Stock;
use App\Models\User;
use App\Services\Reorders\ReorderOrderService;
use App\Services\Reorders\ReorderProposalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function makeRuleForOrderFlow(int $stockQty = 0, int $point = 2, ?int $qty = 3): Reorder
{
    $suffix = (string) str()->uuid();
    $scope = Scope::factory()->create();

    $brand = ProductBrand::query()->create(['name' => "Brand {$suffix}"]);
    $model = ProductModel::query()->create(['name' => "Model {$suffix}", 'product_brand_id' => $brand->id]);
    $type = ProductType::query()->create(['name' => "Type {$suffix}"]);
    $group = ProductGroup::query()->create(['name' => "Group {$suffix}"]);

    $product = Product::query()->create([
        'product_group_id' => $group->id,
        'product_type_id' => $type->id,
        'product_brand_id' => $brand->id,
        'product_model_id' => $model->id,
        'name' => "Product {$suffix}",
    ]);

    $location = InventoryLocation::factory()->create(['scope_id' => $scope->id, 'name' => "L {$suffix}"]);
    $position = InventoryPosition::factory()->create([
        'scope_id' => $scope->id,
        'inventory_location_id' => $location->id,
        'name' => "P {$suffix}",
    ]);

    $inventory = Inventory::factory()->create(['scope_id' => $scope->id, 'product_id' => $product->id]);
    $stock = Stock::factory()->create([
        'scope_id' => $scope->id,
        'inventory_id' => $inventory->id,
        'inventory_position_id' => $position->id,
        'stock' => $stockQty,
    ]);

    return Reorder::factory()->create([
        'scope_id' => $scope->id,
        'stock_id' => $stock->id,
        'reorder_point' => $point,
        'reorder_quantity' => $qty,
        'last_reorder_date' => null,
    ]);
}

it('cancels reorder orders from allowed states', function (string $initialStatus) {
    $rule = makeRuleForOrderFlow();
    $actor = User::factory()->create();

    $order = app(ReorderProposalService::class)->createDraftFromCritical($actor->id);

    if ($initialStatus === ReorderOrder::STATUS_REQUESTED) {
        $order = app(ReorderOrderService::class)->request($order, $actor->id);
    }

    if ($initialStatus === ReorderOrder::STATUS_ORDERED) {
        $service = app(ReorderOrderService::class);
        $order = $service->request($order, $actor->id);
        $order = $service->markOrdered($order, $actor->id);
    }

    $cancelled = app(ReorderOrderService::class)->cancel($order, $actor->id);

    expect($cancelled->status)->toBe(ReorderOrder::STATUS_CANCELLED)
        ->and($cancelled->cancelled_at)->not->toBeNull()
        ->and($cancelled->updated_by)->toBe($actor->id);

    $rule->refresh();
    expect($rule->last_reorder_date)->toBeNull();
})->with([
    ReorderOrder::STATUS_DRAFT,
    ReorderOrder::STATUS_REQUESTED,
    ReorderOrder::STATUS_ORDERED,
]);

it('rejects invalid state transitions', function () {
    makeRuleForOrderFlow();

    $service = app(ReorderOrderService::class);
    $order = app(ReorderProposalService::class)->createDraftFromCritical();

    expect(fn () => $service->markOrdered($order))->toThrow(ValidationException::class);
    expect(fn () => $service->markReceived($order))->toThrow(ValidationException::class);

    $order = $service->request($order);
    expect(fn () => $service->request($order))->toThrow(ValidationException::class);

    $order = $service->markOrdered($order);
    $order = $service->markReceived($order);

    expect(fn () => $service->cancel($order))->toThrow(ValidationException::class)
        ->and(fn () => $service->request($order))->toThrow(ValidationException::class);
});

it('checks the stored status instead of a stale copy of the order', function () {
    makeRuleForOrderFlow();

    $service = app(ReorderOrderService::class);
    $order = app(ReorderProposalService::class)->createDraftFromCritical();
    $order = $service->markOrdered($service->request($order));

    $staleCopy = ReorderOrder::query()->findOrFail($order->id);
    $service->cancel($order);

    expect(fn () => $service->markReceived($staleCopy))->toThrow(ValidationException::class);
    expect($order->fresh())
        ->status->toBe(ReorderOrder::STATUS_CANCELLED)
        ->received_at->toBeNull();
});

it('rolls back the received status when a reorder rule cannot be updated', function () {
    $rule = makeRuleForOrderFlow();

    $service = app(ReorderOrderService::class);
    $order = app(ReorderProposalService::class)->createDraftFromCritical();
    $order = $service->markOrdered($service->request($order));

    Reorder::saving(fn () => throw new RuntimeException('Rule update failed'));

    expect(fn () => $service->markReceived($order))->toThrow(RuntimeException::class);
    expect($order->fresh()->status)->toBe(ReorderOrder::STATUS_ORDERED)
        ->and($rule->fresh()->last_reorder_date)->toBeNull()
        ->and(Movement::query()->count())->toBe(0)
        ->and($rule->stock->fresh()->stock)->toBe(0);
});

it('does not propose again stocks already in an open order', function () {
    makeRuleForOrderFlow();
    $proposals = app(ReorderProposalService::class);

    $order = $proposals->createDraftFromCritical();

    expect($proposals->createDraftFromCritical())->toBeNull();

    app(ReorderOrderService::class)->cancel($order);

    expect($proposals->createDraftFromCritical())->not->toBeNull();
});

it('creates proposals only in the given scope', function () {
    $ruleA = makeRuleForOrderFlow();
    $ruleB = makeRuleForOrderFlow();
    $proposals = app(ReorderProposalService::class);

    expect(fn () => $proposals->createDraftFromCritical())->toThrow(InvalidArgumentException::class);

    $order = $proposals->createDraftFromCritical(scopeId: $ruleB->scope_id);

    expect($order->scope_id)->toBe($ruleB->scope_id)
        ->and($order->items->pluck('reorder_id')->all())->toBe([$ruleB->id])
        ->and($ruleA->scope_id)->not->toBe($ruleB->scope_id);
});

/**
 * Ordered order of the scope for the given stocks, with a suggested quantity of 3.
 */
function orderedReorderOrder(Scope $scope, Stock ...$stocks): ReorderOrder
{
    $order = ReorderOrder::query()->create(['scope_id' => $scope->id, 'status' => ReorderOrder::STATUS_ORDERED]);

    foreach ($stocks as $stock) {
        $order->items()->create([
            'scope_id' => $scope->id,
            'stock_id' => $stock->id,
            'current_stock' => 0,
            'reorder_point' => 2,
            'suggested_qty' => 3,
        ]);
    }

    return $order;
}

it('loads the received order in the stocks with a movement for each position', function () {
    $scope = Scope::factory()->create();
    $position = InventoryPosition::factory()->create(['scope_id' => $scope->id]);
    $suggested = Stock::factory()->create(['scope_id' => $scope->id, 'inventory_position_id' => $position->id, 'stock' => 0]);
    $ordered = Stock::factory()->create(['scope_id' => $scope->id, 'inventory_position_id' => $position->id, 'stock' => 0]);
    $elsewhere = Stock::factory()->create(['scope_id' => $scope->id, 'stock' => 0]);
    $order = orderedReorderOrder($scope, $suggested, $ordered, $elsewhere);
    $order->items()->where('stock_id', $ordered->id)->update(['ordered_qty' => 5]);

    app(ReorderOrderService::class)->markReceived($order);

    expect($suggested->fresh()->stock)->toBe(3)
        ->and($ordered->fresh()->stock)->toBe(5)
        ->and($elsewhere->fresh()->stock)->toBe(3)
        ->and($order->items()->orderBy('id')->pluck('received_qty')->all())->toBe([3, 5, 3])
        ->and($order->movements()->pluck('to_inventory_position_id')->all())->toEqualCanonicalizing([$position->id, $elsewhere->inventory_position_id])
        ->and(Stock::query()->count())->toBe(3);
});

it('adds to the stocks only the quantities actually received', function () {
    $scope = Scope::factory()->create();
    $partial = Stock::factory()->create(['scope_id' => $scope->id, 'stock' => 0]);
    $missing = Stock::factory()->create(['scope_id' => $scope->id, 'stock' => 0]);
    $order = orderedReorderOrder($scope, $partial, $missing);
    [$partialItem, $missingItem] = $order->items()->orderBy('id')->get()->all();

    app(ReorderOrderService::class)->markReceived($order, receivedQuantities: [$partialItem->id => 2, $missingItem->id => 0]);

    expect($partial->fresh()->stock)->toBe(2)
        ->and($missing->fresh()->stock)->toBe(0)
        ->and($missingItem->fresh()->received_qty)->toBe(0)
        ->and($order->movements()->count())->toBe(1);
});

it('rejects negative received quantities', function () {
    $scope = Scope::factory()->create();
    $stock = Stock::factory()->create(['scope_id' => $scope->id, 'stock' => 0]);
    $order = orderedReorderOrder($scope, $stock);

    expect(fn () => app(ReorderOrderService::class)->markReceived($order, receivedQuantities: [$order->items()->sole()->id => -1]))
        ->toThrow(ValidationException::class);

    expect($order->fresh()->status)->toBe(ReorderOrder::STATUS_ORDERED);
});

it('reuses the movement type of the previous receipt of the scope', function (Closure $changeType, int $expectedTypes) {
    $scope = Scope::factory()->create();
    $stock = Stock::factory()->create(['scope_id' => $scope->id, 'stock' => 0]);
    $service = app(ReorderOrderService::class);
    $service->markReceived(orderedReorderOrder($scope, $stock));
    $changeType(MovementType::query()->sole());

    $service->markReceived(orderedReorderOrder($scope, $stock));

    expect($stock->fresh()->stock)->toBe(6)
        ->and(MovementType::query()->count())->toBe($expectedTypes);
})->with([
    'unchanged' => [fn (MovementType $type) => null, 1],
    'renamed' => [fn (MovementType $type) => $type->update(['name' => 'Supplies']), 1],
    'in the trash' => [fn (MovementType $type) => $type->newQuery()->whereKey($type->id)->update(['deleted_at' => now()]), 1],
]);
