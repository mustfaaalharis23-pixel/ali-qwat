<?php

namespace Tests\Feature\Admin\Sales;

use App\Enums\InvoiceStage;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use PHPUnit\Framework\Attributes\TestWith;

class CheckoutCartApiTest extends SalesTestCase
{
    /**
     * EN: The items of the cart are searched by name: only active items sold by the packet, those in stock first, each with its price,
     *     its packets left, and the packets of it already in the cart.
     * AR: مواد السلة تنبحث بالاسم: بس المواد الفعّالة اللي تنباع بالباكيت، اللي بالمخزون أول، وكل وحدة بسعرها
     *     وباكيتاتها الباقية والباكيتات اللي منها بالسلة.
     */
    public function test_item_cards_are_searched_with_their_stock_and_cart(): void
    {
        $inStock = $this->stockedItem('Glasses A', dozens: 10);
        Item::factory()->create(['name' => 'Glasses B', 'sale_price' => 1000, 'pieces_per_packet' => 12]);
        Item::factory()->inactive()->stocked(5)->create(['name' => 'Glasses C', 'pieces_per_packet' => 12]);
        $this->stockedItem('Frame');

        $response = $this->actingAs($this->superUser())->postJson('/admin-api/orders/checkout', [
            'search' => 'glasses',
            'cart' => [['item_id' => $inStock->id, 'lens_power_id' => null, 'colors' => [], 'packets' => 2]],
        ])->assertOk();

        $this->assertSame(['Glasses A', 'Glasses B'], array_column($response->json('items'), 'name'));
        $this->assertSame(10, $response->json('items.0.packetsLeft'));
        $this->assertSame(2, $response->json('items.0.inCart'));
        $this->assertTrue($response->json('items.1.isOutOfStock'));
    }

    /**
     * EN: The cart summary prices each line at its item's price of a dozen, and a percent discount follows the total, to a whole dinar;
     *     each line says how many packets are left of its type.
     * AR: ملخص السلة يسعّر كل بند بسعر درزن مادته، وخصم النسبة يمشي ويا المجموع، لأقرب دينار؛
     *     وكل بند يگول شگد باقي باكيتات من نوعه.
     */
    public function test_the_cart_summary_with_a_percent_discount(): void
    {
        $item = $this->stockedItem(salePrice: 1500, dozens: 10);

        $this->actingAs($this->superUser())->postJson('/admin-api/orders/checkout', [
            'cart' => [['item_id' => $item->id, 'lens_power_id' => null, 'colors' => [], 'packets' => 3]],
            'discount_percent' => 10,
        ])
            ->assertOk()
            ->assertJsonPath('summary.subtotal', 4500)
            ->assertJsonPath('summary.discount', 450)
            ->assertJsonPath('summary.total', 4050)
            ->assertJsonPath('summary.lines.0.packets', 3)
            ->assertJsonPath('summary.lines.0.packetsLeft', 10);
    }

    /**
     * EN: A discount that takes a line below its cost names that line's item in the summary, even though the whole order still
     *     profits: 10 dozens at 105 that cost 100 take 105 of a 135 discount and lose 55, while the line at 300 that cost 100 keeps 170.
     * AR: الخصم اللي ينزّل بند تحت كلفته يطلع اسم مادته بالملخص، حتى لو الطلب كله بعده رابح: 10 درزن بـ 105 كلفتها 100 ياخذن
     *     105 من خصم 135 ويخسرن 55، والبند اللي بـ 300 وكلفته 100 يبقى رابح 170.
     */
    public function test_a_discount_that_makes_a_line_lose_names_its_item(): void
    {
        $thin = Item::factory()->stocked(20, 100)->create(['name' => 'Thin margin', 'sale_price' => 105, 'pieces_per_packet' => 12]);
        $wide = Item::factory()->stocked(20, 100)->create(['name' => 'Wide margin', 'sale_price' => 300, 'pieces_per_packet' => 12]);

        $this->actingAs($this->superUser())->postJson('/admin-api/orders/checkout', [
            'cart' => [
                ['item_id' => $thin->id, 'lens_power_id' => null, 'colors' => [], 'packets' => 10],
                ['item_id' => $wide->id, 'lens_power_id' => null, 'colors' => [], 'packets' => 1],
            ],
            'discount_percent' => 10,
        ])
            ->assertOk()
            ->assertJsonPath('summary.losingItems', ['Thin margin']);
    }

    /**
     * EN: No item is named without a discount, or with a discount every line can bear: 2% takes 21 of the thin line's 50 profit.
     * AR: ما تطلع أي مادة بدون خصم، أو بخصم كل البنود تتحمله: 2% ياخذ 21 من ربح البند الضعيف اللي هو 50.
     */
    #[TestWith([null])]
    #[TestWith([2])]
    public function test_no_item_is_named_when_every_line_still_profits(?int $discountPercent): void
    {
        $thin = Item::factory()->stocked(20, 100)->create(['name' => 'Thin margin', 'sale_price' => 105, 'pieces_per_packet' => 12]);

        $this->actingAs($this->superUser())->postJson('/admin-api/orders/checkout', [
            'cart' => [['item_id' => $thin->id, 'lens_power_id' => null, 'colors' => [], 'packets' => 10]],
            'discount_percent' => $discountPercent,
        ])
            ->assertOk()
            ->assertJsonPath('summary.losingItems', []);
    }

    /**
     * EN: On an edit, a saved line is checked against the cost it was sold at, not its item's cost of now: the item now costs 200,
     *     but the line sold at a cost of 100 still profits after a 2% discount, so it is not named.
     * AR: بالتعديل، البند المحفوظ ينفحص على الكلفة اللي انباع بيها، مو كلفة مادته هسه: المادة هسه كلفتها 200، بس البند انباع
     *     بكلفة 100 ويبقى رابح بعد خصم 2%، فما يطلع اسمه.
     */
    public function test_a_saved_line_is_checked_against_the_cost_it_was_sold_at(): void
    {
        $thin = Item::factory()->stocked(20, 100)->create(['name' => 'Thin margin', 'sale_price' => 105, 'pieces_per_packet' => 12]);
        $this->actingAs($this->superUser());
        $id = $this->postJson('/admin-api/orders', [
            'customer_id' => Customer::factory()->create()->id,
            'payment_type' => 'cash',
            'date' => '2026-09-10',
            'lines' => [['item_id' => $thin->id, 'packets' => 10]],
        ])->assertCreated()->json('data.id');
        $thin->forceFill(['cost_price' => 200])->save();

        $this->postJson('/admin-api/orders/checkout', [
            'order_id' => $id,
            'cart' => [['item_id' => $thin->id, 'lens_power_id' => null, 'colors' => [], 'packets' => 10]],
            'discount_percent' => 2,
        ])
            ->assertOk()
            ->assertJsonPath('summary.losingItems', []);
    }

    /**
     * EN: On the edit of an order, its own packets count as available to it, and its lines keep the price they were sold at.
     * AR: بتعديل الأوردر، باكيتاته نفسها تنحسب متوفرة إله، وبنوده تبقى بالسعر اللي انباعت بيه.
     */
    public function test_the_edit_counts_its_own_packets_and_keeps_its_prices(): void
    {
        $item = $this->stockedItem(salePrice: 1000, dozens: 10);
        $this->actingAs($this->superUser());
        $id = $this->postJson('/admin-api/orders', [
            'customer_id' => Customer::factory()->create()->id,
            'payment_type' => 'cash',
            'date' => '2026-09-10',
            'lines' => [['item_id' => $item->id, 'packets' => 4]],
        ])->assertCreated()->json('data.id');
        $item->update(['sale_price' => 2000]);

        $this->postJson('/admin-api/orders/checkout', [
            'order_id' => $id,
            'cart' => [['item_id' => $item->id, 'lens_power_id' => null, 'colors' => [], 'packets' => 4]],
        ])
            ->assertOk()
            ->assertJsonPath('items.0.packetsLeft', 10)
            ->assertJsonPath('summary.subtotal', 4000);
    }

    /**
     * EN: The cart needs the permission to add or edit an order.
     * AR: السلة تحتاج صلاحية إضافة أو تعديل أوردر.
     */
    public function test_the_cart_needs_a_permission(): void
    {
        $this->actingAs($this->userWith('order.view'))->postJson('/admin-api/orders/checkout', ['cart' => []])->assertForbidden();
    }

    /**
     * EN: An item with no stock tells how much of it is on the way, split by the stage of its purchase invoices, in the stages' order:
     *     3 + 2 dozens in production and 4 dozens on the way. A purchase the importer did not confirm yet is not counted.
     * AR: المادة اللي ماكو منها مخزون تگول شگد منها قادم، مقسم حسب مرحلة فواتير شرائها، وبترتيب المراحل:
     *     3 + 2 درزن قيد التصنيع و4 درزن بالطريق. الشراء اللي المستورد بعده ما أكده ما ينحسب.
     */
    public function test_an_item_with_no_stock_shows_its_incoming_dozens_by_stage(): void
    {
        $item = Item::factory()->create(['name' => 'Glasses', 'sale_price' => 1000, 'pieces_per_packet' => 12]);
        $this->incomingPurchase($item, dozens: 4, stage: InvoiceStage::OnTheWay);
        $this->incomingPurchase($item, dozens: 3, stage: InvoiceStage::InProduction);
        $this->incomingPurchase($item, dozens: 2, stage: InvoiceStage::InProduction);
        $this->incomingPurchase($item, dozens: 7, stage: InvoiceStage::InProduction, confirmedByImporter: false);

        $response = $this->actingAs($this->superUser())->postJson('/admin-api/orders/checkout', ['cart' => []])->assertOk();

        $this->assertTrue($response->json('items.0.isOutOfStock'));
        $this->assertSame('9', $response->json('items.0.incomingDozens'));
        $this->assertSame(
            [['stage' => InvoiceStage::InProduction->value, 'dozens' => '5'], ['stage' => InvoiceStage::OnTheWay->value, 'dozens' => '4']],
            array_map(fn (array $incoming): array => ['stage' => $incoming['stage']['value'], 'dozens' => $incoming['dozens']], $response->json('items.0.incoming')),
        );
    }

    /**
     * EN: Puts a purchase of the item, of the given dozens, at the given stage of its invoice.
     * AR: يضيف شراء للمادة، بالدرازن المعطاة، بالمرحلة المعطاة لفاتورته.
     */
    private function incomingPurchase(Item $item, float $dozens, InvoiceStage $stage, bool $confirmedByImporter = true): void
    {
        $invoice = $confirmedByImporter ? Invoice::factory()->purchase()->importerConfirmed()->create() : Invoice::factory()->purchase()->create();

        InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'specific_description_id' => $item->specificDescription->id,
            'boxes_count' => $dozens,
            'pieces_per_packet' => 12,
            'price' => $dozens * 100,
        ]);

        $invoice->forceFill(['stage' => $stage])->save();
    }
}
