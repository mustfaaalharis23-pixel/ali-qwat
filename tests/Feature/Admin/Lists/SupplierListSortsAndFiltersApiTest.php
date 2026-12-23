<?php

namespace Tests\Feature\Admin\Lists;

use App\Enums\OrderPaymentType;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\Sales\SalesTestCase;

/**
 * The suppliers list is sorted by what was bought from each supplier, what is still owed to it, and what its items sold and
 * earned, and filtered by whether something is still owed to it. What was bought is the amount of its purchase invoices inside
 * the chosen period (all the time unless one is chosen); what is owed is the remaining of its purchase invoices (the debts);
 * what its items sold is counted after the orders' discounts. The items' profit is for a user who may see the cost only.
 *
 * Today is 2026-12-20. Every item is stocked from a supplier of its own made by the factory, so the list also has those
 * suppliers; only the three below are read.
 *  - Bright: bought 300 $ on 2026-09-01 and 500 $ on 2026-12-05, none of it paid (800 $ owed). Its items sold 10 dozens of
 *    Square frame at 24 $ (240 $, 120 $ profit) and a dozen of Cat eye at 30 $ (30 $, 18 $ profit): 270 $ and 138 $ profit.
 *  - Clear: bought 1000 $ on 2026-10-01, all of it paid. Its item sold 5 dozens of Round frame at 24 $: 120 $ and 60 $ profit.
 *  - Empty: nothing bought and nothing sold.
 */
class SupplierListSortsAndFiltersApiTest extends SalesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00'));
    }

    /**
     * EN: Sorted by what was bought or by what is owed, each supplier comes in its place with the figure: bought Clear 1000 $,
     *     Bright 800 $, Empty 0; owed Bright 800 $, then Empty and Clear with nothing.
     * AR: بالترتيب حسب شكد اشترينا منه أو شكد باقي إله، كل مورد يجي بمكانه ويا رقمه: الشراء «Clear» ‏1000 $، «Bright» ‏800 $،
     *     «Empty» ‏0؛ الباقي «Bright» ‏800 $، وبعدها «Empty» و«Clear» بلا شي.
     */
    public function test_suppliers_are_sorted_by_what_was_bought_and_what_is_owed(): void
    {
        $this->suppliers();

        $byPurchases = $this->rows('sort=purchases_amount&direction=desc');
        $this->assertSame(['Clear', 'Bright', 'Empty'], array_column($byPurchases, 'name_ar'));
        $this->assertEqualsWithDelta([1000, 800, 0], array_column($byPurchases, 'purchases_amount'), 0.001);

        $byDebt = $this->rows('sort=debt&direction=desc');
        $this->assertSame(['Bright', 'Empty', 'Clear'], array_column($byDebt, 'name_ar'));
        $this->assertEqualsWithDelta([800, 0, 0], array_column($byDebt, 'debt'), 0.001);
    }

    /**
     * EN: Sorted by what its items sold or earned, each supplier comes in its place with the figure: sold Bright 270 $, Clear
     *     120 $, Empty 0; earned Bright 138 $, Clear 60 $, Empty 0.
     * AR: بالترتيب حسب شكد باعت مواده أو ربّحت، كل مورد يجي بمكانه ويا رقمه: المبيعات «Bright» ‏270 $، «Clear» ‏120 $،
     *     «Empty» ‏0؛ الربح «Bright» ‏138 $، «Clear» ‏60 $، «Empty» ‏0.
     */
    public function test_suppliers_are_sorted_by_what_their_items_sold_and_earned(): void
    {
        $this->suppliers();

        $bySales = $this->rows('sort=items_sales_amount&direction=desc');
        $this->assertSame(['Bright', 'Clear', 'Empty'], array_column($bySales, 'name_ar'));
        $this->assertEqualsWithDelta([270, 120, 0], array_column($bySales, 'items_sales_amount'), 0.001);

        $byProfit = $this->rows('sort=items_profit&direction=desc');
        $this->assertSame(['Bright', 'Clear', 'Empty'], array_column($byProfit, 'name_ar'));
        $this->assertEqualsWithDelta([138, 60, 0], array_column($byProfit, 'items_profit'), 0.001);
    }

    /**
     * EN: With a period, only the purchases inside it count: this month 500 $ from Bright and nothing from the others.
     * AR: ويا فترة، بس المشتريات اللي داخلها تنحسب: هالشهر 500 $ من «Bright» وولا شي من الباقين.
     */
    public function test_the_period_counts_only_the_purchases_inside_it(): void
    {
        $this->suppliers();

        $rows = $this->rows('sort=purchases_amount&direction=desc&filter[period]=this_month');

        $this->assertSame(['Bright', 'Empty', 'Clear'], array_column($rows, 'name_ar'));
        $this->assertEqualsWithDelta([500, 0, 0], array_column($rows, 'purchases_amount'), 0.001);
    }

    /**
     * EN: The debt filter keeps the suppliers still owed something (Bright) or the ones owed nothing (Empty, Clear).
     * AR: فلتر الدين يخلي الموردين اللي باقي إلهم شي («Bright») أو اللي ما إلهم شي («Empty»، «Clear»).
     */
    public function test_suppliers_are_filtered_by_what_is_owed_to_them(): void
    {
        $this->suppliers();

        $this->assertSame(['Bright'], array_column($this->rows('filter[debt]=with'), 'name_ar'));
        $this->assertSame(['Empty', 'Clear'], array_column($this->rows('filter[debt]=without'), 'name_ar'));
    }

    /**
     * EN: A user who may not see the cost has what the items sold but not their profit, and cannot sort by it: the list keeps
     *     its newest-first order.
     * AR: المستخدم اللي ما يكدر يشوف الكلفة عنده شكد باعت المواد بس مو ربحها، وما يكدر يرتب بيه: القائمة تبقى بترتيبها من
     *     الأحدث.
     */
    public function test_the_items_profit_needs_the_cost_permission(): void
    {
        $this->suppliers();

        $rows = $this->rows('sort=items_profit&direction=desc', $this->userWith('supplier.view'));

        $this->assertSame(['Empty', 'Clear', 'Bright'], array_column($rows, 'name_ar'));
        $this->assertEqualsWithDelta(120, $rows[1]['items_sales_amount'], 0.001);
        $this->assertNull($rows[1]['items_profit'] ?? null);
    }

    /**
     * EN: Reads the list and keeps only the three suppliers above, in the list's order.
     * AR: يقرا القائمة ويخلي بس الموردين الثلاثة اللي فوك، بترتيب القائمة.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $query, ?User $user = null): array
    {
        $rows = $this->actingAs($user ?? $this->superUser())->getJson("/admin-api/suppliers?per_page=100&{$query}")->assertOk()->json('data');

        return array_values(array_filter($rows, fn (array $row): bool => in_array($row['name_ar'], ['Bright', 'Clear', 'Empty'], true)));
    }

    /**
     * EN: Creates the three suppliers, their purchases, and their items' sales above.
     * AR: ينشئ الموردين الثلاثة ومشترياتهم ومبيعات موادهم اللي فوك.
     */
    private function suppliers(): void
    {
        $bright = Supplier::factory()->create(['name_ar' => 'Bright']);
        $clear = Supplier::factory()->create(['name_ar' => 'Clear']);
        Supplier::factory()->create(['name_ar' => 'Empty']);

        $this->purchase($bright, 300, '2026-09-01');
        $this->purchase($bright, 500, '2026-12-05');
        $paid = $this->purchase($clear, 1000, '2026-10-01');
        DB::table('invoices')->where('id', $paid->id)->update(['paid_amount' => 1000, 'remaining' => 0]);

        $this->sell($this->item($bright, 20), dozens: 10, dozenPrice: 24);
        $this->sell($this->item($bright, 10), dozens: 1, dozenPrice: 30);
        $this->sell($this->item($clear, 10), dozens: 5, dozenPrice: 24);
    }

    /**
     * EN: A purchase invoice of the supplier for the amount, on the date, not paid.
     * AR: فاتورة شراء للمورد بالمبلغ، بالتاريخ، غير مسددة.
     */
    private function purchase(Supplier $supplier, float $amount, string $date): Invoice
    {
        $invoice = Invoice::factory()->purchase()->create(['supplier_id' => $supplier->id, 'date' => $date]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'boxes_count' => 1, 'pieces_per_packet' => 1, 'boxes_per_carton' => 1, 'carton_cbm' => 0.05, 'unit_cost' => $amount, 'price' => $amount]);

        return $invoice->fresh();
    }

    /**
     * EN: An item of the supplier packed a dozen to a packet, with the dozens in stock bought at 12 $ a dozen.
     * AR: مادة للمورد باكيتها درزن، وبالمخزن الدرازن المحددة مشترية بـ 12 $ للدرزن.
     */
    private function item(Supplier $supplier, float $dozens): Item
    {
        return Item::factory()->stocked(dozens: $dozens, dozenCost: 12)->create(['supplier_id' => $supplier->id, 'pieces_per_packet' => 12]);
    }

    /**
     * EN: Sells the dozens of the item at the price of a dozen, in a cash order on 2026-12-01 at a rate of 150, where the prices
     *     are whole dinars, so the line keeps its price in dollars.
     * AR: يبيع الدرازن من المادة بسعر الدرزن، بأوردر كاش بتاريخ 2026-12-01 بسعر صرف 150، والأسعار بيه دنانير كاملة، فالبند
     *     يبقى بسعره بالدولار.
     */
    private function sell(Item $item, float $dozens, float $dozenPrice): void
    {
        $order = Order::factory()->create(['payment_type' => OrderPaymentType::Cash, 'date' => '2026-12-01', 'dinar_rate' => 150]);

        OrderItem::factory()->create(['order_id' => $order->id, 'item_id' => $item->id, 'quantity' => $dozens, 'price' => $dozenPrice]);
    }
}
