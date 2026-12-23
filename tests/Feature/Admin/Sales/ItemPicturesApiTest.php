<?php

namespace Tests\Feature\Admin\Sales;

use App\Enums\OrderPaymentType;
use App\Enums\OrderSaleType;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Order;
use App\Models\User;
use App\Orders\Checkout\Checkout;
use App\Orders\Checkout\CheckoutData;
use App\Orders\Checkout\CheckoutLine;
use Illuminate\Support\Facades\Storage;

/**
 * The item's picture beside its name wherever an item is shown by name and its picture was not sent yet: the item pickers,
 * the order's lines, the stock batches, the item reports (item sales, golden, and the items bought from a supplier), the
 * purchase line picker, and the specific descriptions. The picture is the public url of the item's image, and nothing for
 * an item without one.
 */
class ItemPicturesApiTest extends SalesTestCase
{
    /**
     * EN: The item pickers (all items, and the active items) give every item its picture, and nothing for an item without one.
     * AR: قوائم اختيار المادة (كل المواد، والمواد الفعالة) تعطي كل مادة صورتها، ولا شي للمادة اللي ما إلها صورة.
     */
    public function test_the_item_pickers_have_the_item_picture(): void
    {
        $item = $this->item('Square frame', 'items/square.jpg');
        $plain = $this->item('Round frame', null);
        $this->actingAs($this->superUser());

        foreach (['all-items', 'items'] as $type) {
            $options = collect($this->getJson("/admin-api/options/{$type}")->assertOk()->json('data'))->keyBy('value');

            $this->assertSame(Storage::disk('public')->url('items/square.jpg'), $options[$item->id]['image_url'], $type);
            $this->assertNull($options[$plain->id]['image_url'], $type);
        }
    }

    /**
     * EN: Every line of the order's page has its item's picture.
     * AR: كل بند بصفحة الأوردر بيه صورة مادته.
     */
    public function test_the_order_lines_have_the_item_picture(): void
    {
        $item = $this->item('Square frame', 'items/square.jpg');
        $order = $this->sell($item);

        $this->actingAs($this->superUser())
            ->getJson("/admin-api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.lines.0.item.name', 'Square frame')
            ->assertJsonPath('data.lines.0.item.image_url', Storage::disk('public')->url('items/square.jpg'));
    }

    /**
     * EN: The item sales report, the golden report, and the items bought from a supplier give every item its picture beside its
     *     name.
     * AR: تقرير مبيعات المواد والتقرير الذهبي والمواد المشتراة من مورّد يعطون كل مادة صورتها بجنب اسمها.
     */
    public function test_the_item_reports_have_the_item_picture(): void
    {
        $item = $this->item('Square frame', 'items/square.jpg');
        $this->sell($item);
        $this->actingAs($this->superUser());

        foreach (['item-sales', 'golden'] as $report) {
            $rows = collect($this->getJson("/admin-api/reports/{$report}?from=2026-12-01&to=2026-12-31")->assertOk()->json('rows'))->keyBy('item');

            $this->assertSame(Storage::disk('public')->url('items/square.jpg'), $rows['Square frame']['image_url'], $report);
        }

        $purchase = Invoice::query()->purchases()->whereHas('items.specificDescription', fn ($query) => $query->where('item_id', $item->id))->firstOrFail();
        $items = $this->getJson("/admin-api/reports/purchases/suppliers/{$purchase->supplier_id}/items?from=2000-01-01&to=2030-12-31")->assertOk();

        $this->assertSame(Storage::disk('public')->url('items/square.jpg'), collect($items->json('items'))->firstWhere('name', 'Square frame')['image_url']);
    }

    /**
     * EN: The stock batches list gives every batch's item its picture.
     * AR: قائمة دفعات المخزن تعطي مادة كل دفعة صورتها.
     */
    public function test_the_batches_have_the_item_picture(): void
    {
        $item = $this->item('Square frame', 'items/square.jpg');

        $batches = $this->actingAs($this->superUser())->getJson("/admin-api/batches?item_id={$item->id}")->assertOk();

        $this->assertSame(Storage::disk('public')->url('items/square.jpg'), $batches->json('data.0.item.image_url'));
    }

    /**
     * EN: The purchase line picker gives every item's description its item's picture.
     * AR: قائمة اختيار بند الشراء تعطي وصف كل مادة صورة مادته.
     */
    public function test_the_purchase_line_picker_has_the_item_picture(): void
    {
        $item = $this->item('Square frame', 'items/square.jpg');

        $options = collect($this->actingAs($this->superUser())->getJson('/admin-api/purchase-invoices/line-options')->assertOk()->json('data'))
            ->keyBy('value');

        $this->assertSame(Storage::disk('public')->url('items/square.jpg'), $options[$item->specificDescription->id]['image_url']);
    }

    /**
     * EN: The specific descriptions list gives an item's description its item's picture.
     * AR: قائمة الأوصاف الخاصة تعطي وصف المادة صورة مادته.
     */
    public function test_the_specific_descriptions_have_the_item_picture(): void
    {
        $item = $this->item('Square frame', 'items/square.jpg');

        $descriptions = collect($this->actingAs($this->superUser())->getJson('/admin-api/specific-descriptions?filter[item_descriptions]=only&per_page=100')->assertOk()->json('data'))
            ->keyBy('id');

        $this->assertSame(Storage::disk('public')->url('items/square.jpg'), $descriptions[$item->specificDescription->id]['item']['image_url']);
    }

    /**
     * EN: Creates an item with its picture (or none), packed 20 pieces to a packet, a dozen sold at 24 $, with 10 dozens in stock.
     * AR: ينشئ مادة بصورتها (أو بلا صورة)، باكيتها 20 قطعة، الدرزن ينباع بـ 24 $، وبالمخزن 10 درزن.
     */
    private function item(string $name, ?string $image): Item
    {
        return Item::factory()->stocked(dozens: 10, dozenCost: 12)->create([
            'name' => $name,
            'image' => $image,
            'pieces_per_packet' => 20,
            'sale_price' => 24,
        ]);
    }

    /**
     * EN: Sells one packet of the item in a cash wholesale order on 10 December 2026.
     * AR: يبيع باكيت من المادة بأوردر جملة كاش يوم 10 كانون الأول 2026.
     */
    private function sell(Item $item): Order
    {
        return (new Checkout)->handle(User::factory()->create(), new CheckoutData(
            customerId: Customer::factory()->create()->id,
            paymentType: OrderPaymentType::Cash,
            date: '2026-12-10',
            lines: [new CheckoutLine($item->id, packets: 1)],
            dinarRate: 150,
            saleType: OrderSaleType::Wholesale,
        ));
    }
}
