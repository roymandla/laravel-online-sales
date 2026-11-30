<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class CustomerOrderController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = Order::query()
            ->where('user_id', $request->user()->id)
            ->with('items')
            ->latest('ordered_at')
            ->paginate(10);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, Order $order): OrderResource
    {
        abort_unless($order->user_id === $request->user()->id, 404);
        return new OrderResource($order->load('items'));
    }

    public function cancel(Request $request, Order $order): OrderResource|JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);

        if ($order->status !== 'pending') {
            return response()->json([
                'message' => 'Pesanan hanya dapat dibatalkan saat status masih pending.',
            ], 409);
        }

        $updatedOrder = DB::transaction(function () use ($request, $order) {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->status !== 'pending') {
                abort(409, 'Status pesanan sudah berubah dan tidak dapat dibatalkan.');
            }

            $lockedOrder->load('items');

            foreach ($lockedOrder->items as $item) {
                $product = Product::whereKey($item->product_id)->lockForUpdate()->first();

                if ($product) {
                    $product->increment('stock', $item->quantity);

                    StockMovement::create([
                        'product_id'  => $product->id,
                        'user_id'     => $request->user()->id,
                        'type'        => 'IN',
                        'quantity'    => $item->quantity,
                        'reference'   => 'CANCEL-' . $lockedOrder->code,
                        'note'        => 'Pembatalan pesanan oleh pelanggan',
                        'movement_at' => now(),
                    ]);
                }
            }

            $lockedOrder->update([
                'status' => 'cancelled',
            ]);

            return $lockedOrder->fresh('items');
        });

        return new OrderResource($updatedOrder);
    }
}