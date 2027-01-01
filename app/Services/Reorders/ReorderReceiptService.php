<?php

namespace App\Services\Reorders;

use App\Models\Movement;
use App\Models\MovementType;
use App\Models\ReorderOrder;
use App\Models\ReorderOrderItem;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ReorderReceiptService
{
    /**
     * Save the received quantities of the order and load them in the stocks,
     * with a movement for each destination position. The items without a
     * given quantity are received in full.
     *
     * @param  array<int, int>  $receivedQuantities  quantities by order item id
     *
     * @throws ValidationException
     */
    public function receive(ReorderOrder $order, array $receivedQuantities = []): void
    {
        $order->load('items.stock');

        foreach ($order->items as $item) {
            $quantity = $receivedQuantities[$item->id] ?? $item->expectedQuantity();

            if ($quantity < 0) {
                throw ValidationException::withMessages([
                    'received_qty' => __('The received quantity cannot be negative.'),
                ]);
            }

            $item->update(['received_qty' => $quantity]);
        }

        // In stock order, so that two receipts cannot deadlock on the stocks.
        $order->items
            ->where('received_qty', '>', 0)
            ->sortBy('stock_id')
            ->groupBy('stock.inventory_position_id')
            ->each(fn (Collection $items, int $positionId) => $this->createMovement($order, $items, $positionId));
    }

    /**
     * @param  Collection<int, ReorderOrderItem>  $items
     */
    private function createMovement(ReorderOrder $order, Collection $items, int $positionId): void
    {
        $movement = Movement::query()->create([
            'scope_id' => $order->scope_id,
            'date' => $order->received_at,
            'movement_type_id' => $this->movementType($order->scope_id)->getKey(),
            'reorder_order_id' => $order->getKey(),
            'to_inventory_position_id' => $positionId,
            'description' => __('Receipt of the reorder order #:id', ['id' => $order->getKey()]),
        ]);

        foreach ($items as $item) {
            $movement->movement_items()->create([
                'scope_id' => $order->scope_id,
                'inventory_id' => $item->stock->inventory_id,
                'stock' => $item->received_qty,
            ]);
        }
    }

    /**
     * Type of the latest receipt of the scope, so that it can be renamed or
     * replaced by the users, or a new type for the first receipt.
     */
    private function movementType(int $scopeId): MovementType
    {
        $latestType = MovementType::query()
            ->find(Movement::query()
                ->where('scope_id', $scopeId)
                ->whereNotNull('reorder_order_id')
                ->latest('id')
                ->value('movement_type_id'));

        if ($latestType !== null) {
            return $latestType;
        }

        $type = MovementType::withTrashed()->firstOrCreate(['scope_id' => $scopeId, 'name' => __('Reorder receipt')]);

        if ($type->trashed()) {
            $type->restore();
        }

        return $type;
    }
}
