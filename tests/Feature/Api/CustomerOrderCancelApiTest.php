<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ShippingService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerOrderCancelApiTest extends TestCase
{
    use RefreshDatabase;

    private function createOrderForCustomer(User $customer, string $status = 'pending'): array
    {
        $category = Category::create([
            'name' => 'Elektronik',
            'slug' => 'elektronik',
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'sku'         => 'SKU-TEST-001',
            'name'        => 'Mouse Wireless',
            'slug'        => 'mouse-wireless',
            'price'       => 150000,
            'stock'       => 8,
            'is_active'   => true,
        ]);

        $shipping = ShippingService::create([
            'courier'   => 'JNE',
            'service'   => 'REG',
            'eta'       => '2-3 Hari',
            'cost'      => 15000,
            'is_active' => true,
        ]);

        $order = Order::create([
            'code'                => 'ORD-' . now()->format('Ymd') . '-' . strtoupper(uniqid()),
            'user_id'             => $customer->id,
            'shipping_service_id' => $shipping->id,
            'recipient_name'      => 'Budi Santoso',
            'phone'               => '081234567890',
            'address'             => 'Jl. Telekomunikasi No. 1',
            'shipping_courier'    => 'JNE',
            'shipping_service'    => 'REG',
            'shipping_eta'        => '2-3 Hari',
            'subtotal'            => 300000,
            'shipping_cost'       => 15000,
            'grand_total'         => 315000,
            'status'              => $status,
            'ordered_at'          => now(),
        ]);

        OrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $product->id,
            'product_name' => $product->name,
            'price'        => $product->price,
            'quantity'     => 2,
            'subtotal'     => 300000,
        ]);

        return [$order, $product];
    }

    public function test_customer_can_cancel_own_pending_order_and_restore_stock(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        [$order, $product] = $this->createOrderForCustomer($customer, 'pending');

        Sanctum::actingAs($customer, ['customer']);

        $response = $this->patchJson("/api/v1/orders/{$order->id}/cancel");

        $response->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('orders', [
            'id'     => $order->id,
            'status' => 'cancelled',
        ]);

        $this->assertSame(10, $product->fresh()->stock);

        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'type'       => 'IN',
            'quantity'   => 2,
            'reference'  => 'CANCEL-' . $order->code,
        ]);
    }

    public function test_customer_cannot_cancel_confirmed_order(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        [$order, $product] = $this->createOrderForCustomer($customer, 'confirmed');

        Sanctum::actingAs($customer, ['customer']);

        $response = $this->patchJson("/api/v1/orders/{$order->id}/cancel");

        $response->assertStatus(409);
        $this->assertSame(8, $product->fresh()->stock);
    }

    public function test_customer_cannot_cancel_other_customers_order(): void
    {
        $owner = User::factory()->create(['role' => 'customer']);
        $intruder = User::factory()->create(['role' => 'customer']);
        [$order] = $this->createOrderForCustomer($owner, 'pending');

        Sanctum::actingAs($intruder, ['customer']);

        $response = $this->patchJson("/api/v1/orders/{$order->id}/cancel");

        $response->assertNotFound();
    }
}