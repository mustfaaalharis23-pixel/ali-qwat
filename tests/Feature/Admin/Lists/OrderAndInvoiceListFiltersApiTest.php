<?php

namespace Tests\Feature\Admin\Lists;

use App\Enums\OrderPaymentType;
use App\Models\Customer;
use App\Models\GeneralDescription;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Supplier;
use App\Models\User;
use App\Orders\PayCustomerDebt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\Sales\SalesTestCase;

/**
 * The new sorts and filters of the orders, the purchase invoices, the customer payments, and the general invoices.
 *
 * Today is 2026-12-20. The orders each have one dozen of an item bought at 100 $ a dozen:
 *  - the first, on 2026-12-05 by Zaid, on credit, 1000 $ with 100 $ off: 900 $, all still owed, 800 $ profit (88.9%);
 *  - the second, on 2026-12-12 by Sara, cash, 500 $ with no discount: 400 $ profit (80%);
 *  - the third, on 2026-12-10 by Zaid, cash, 2000 $ with 50 $ off: 1950 $, 1850 $ profit (94.9%).
 */
class OrderAndInvoiceListFiltersApiTest extends SalesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00'));
    }

    /**
     * EN: The orders are sorted by their discount (100 $, 50 $, 0) or by their margin (94.9%, 88.9%, 80%).
     * AR: الأوردرات تترتب حسب خصمها (100 $، 50 $، 0) أو حسب هامش ربحها (94.9%، 88.9%، 80%).
     */
    public function test_orders_are_sorted_by_their_discount_and_their_margin(): void
    {
        [$first, $second, $third] = $this->orders();
        $user = $this->superUser();

        $this->assertSame([$first->id, $third->id, $second->id], $this->ids($user, '/orders?sort=discount&direction=desc'));
        $this->assertSame([$third->id, $first->id, $second->id], $this->ids($user, '/orders?sort=profit_margin_percentage&direction=desc'));
    }

    /**
     * EN: The orders are filtered by their dates (from 2026-12-06 to 2026-12-31: the second and the third), by their cashier
     *     (Zaid: the third and the first), by having a discount (the third and the first), and by still being owed (the first).
     * AR: الأوردرات تتفلتر حسب تاريخها (من 2026-12-06 لـ 2026-12-31: الثاني والثالث)، وحسب كاشيرها (زيد: الثالث والأول)،
     *     وحسب إذا بيها خصم (الثالث والأول)، وإذا باقي عليها فلوس (الأول).
     */
    public function test_orders_are_filtered_by_their_dates_cashier_discount_and_what_is_owed(): void
    {
        [$first, $second, $third, $zaid] = $this->orders();
        $user = $this->superUser();

        $this->assertSame([$second->id, $third->id], $this->ids($user, '/orders?from=2026-12-06&until=2026-12-31'));
        $this->assertSame([$third->id, $first->id], $this->ids($user, "/orders?cashier_id={$zaid->id}"));
        $this->assertSame([$third->id, $first->id], $this->ids($user, '/orders?filter[discounted]=1'));
        $this->assertSame([$first->id], $this->ids($user, '/orders?filter[unpaid]=1'));
    }

    /**
     * EN: A user who may not see the cost cannot sort the orders by their margin: they keep their newest-first order.
     * AR: المستخدم اللي ما يكدر يشوف الكلفة ما يكدر يرتب الأوردرات بهامش ربحها: تبقى بترتيبها من الأحدث.
     */
    public function test_the_margin_sort_needs_the_cost_permission(): void
    {
        [$first, $second, $third] = $this->orders();

        $this->assertSame([$second->id, $third->id, $first->id], $this->ids($this->userWith('order.view'), '/orders?sort=profit_margin_percentage&direction=desc'));
    }

    /**
     * EN: The purchase invoices are filtered by a period (this month: the one of 2026-12-05) and by what is still owed on them
     *     (owed: the one of 2026-12-05; paid: the one of 2026-10-01).
     * AR: فواتير الشراء تتفلتر حسب الفترة (هالشهر: فاتورة 2026-12-05) وحسب الباقي عليها (عليها باقي: فاتورة 2026-12-05؛
     *     مسددة: فاتورة 2026-10-01).
     */
    public function test_purchase_invoices_are_filtered_by_a_period_and_what_is_owed(): void
    {
        $supplier = Supplier::factory()->create();
        $owed = $this->purchase($supplier, 500, '2026-12-05');
        $paid = $this->purchase($supplier, 300, '2026-10-01');
        DB::table('invoices')->where('id', $paid->id)->update(['paid_amount' => 300, 'remaining' => 0]);
        $user = $this->superUser();

        $this->assertSame([$owed->id], $this->ids($user, "/purchase-invoices?filter[supplier_id]={$supplier->id}&filter[period]=this_month"));
        $this->assertSame([$owed->id], $this->ids($user, "/purchase-invoices?filter[supplier_id]={$supplier->id}&filter[debt]=with"));
        $this->assertSame([$paid->id], $this->ids($user, "/purchase-invoices?filter[supplier_id]={$supplier->id}&filter[debt]=without"));
    }

    /**
     * EN: The customer payments are filtered by who holds them and by whether their money is still held or was transferred:
     *     Zaid's 400 $ is still on him, and Sara's 300 $ was transferred to the accountant.
     * AR: تسديدات الزبائن تتفلتر حسب منو ماسكها وحسب إذا فلوسها بعدها معلّقة لو انحوّلت: 400 $ مال زيد بعدها عليه، و300 $
     *     مال سارة انحوّلت للمحاسب.
     */
    public function test_customer_payments_are_filtered_by_their_holder_and_whether_they_were_transferred(): void
    {
        $zaid = User::factory()->cashier()->create(['name' => 'Zaid', 'is_super' => true, 'is_active' => true]);
        $sara = User::factory()->cashier()->create(['name' => 'Sara', 'is_super' => true, 'is_active' => true]);
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $held = (new PayCustomerDebt)->handle($zaid, $customer, 400, '2026-12-10');
        $transferred = (new PayCustomerDebt)->handle($sara, $customer, 300, '2026-12-11');
        $user = $this->superUser();
        $this->actingAs($user)->postJson('/admin-api/dashboard/cashiers/transfer', ['cashier_id' => $sara->id])->assertOk();

        $this->assertSame([$held->id], $this->ids($user, "/customer-payments?filter[holder_id]={$zaid->id}"));
        $this->assertSame([$held->id], $this->ids($user, '/customer-payments?filter[held]=held'));
        $this->assertSame([$transferred->id], $this->ids($user, '/customer-payments?filter[held]=transferred'));
    }

    /**
     * EN: The general invoices are filtered by a period: this month keeps the one of 2026-12-05, not the one of 2026-11-05.
     * AR: الفواتير العامة تتفلتر حسب الفترة: هالشهر يخلي فاتورة 2026-12-05، مو فاتورة 2026-11-05.
     */
    public function test_general_invoices_are_filtered_by_a_period(): void
    {
        $description = GeneralDescription::factory()->create();
        $inside = Invoice::factory()->create(['general_description_id' => $description->id, 'type' => $description->type, 'date' => '2026-12-05']);
        Invoice::factory()->create(['general_description_id' => $description->id, 'type' => $description->type, 'date' => '2026-11-05']);

        $this->assertSame([$inside->id], $this->ids($this->superUser(), "/general-invoices?filter[general_description_id]={$description->id}&filter[period]=this_month"));
    }

    /**
     * @return list<int>
     */
    private function ids(User $user, string $path): array
    {
        return array_column($this->actingAs($user)->getJson("/admin-api{$path}")->assertOk()->json('data'), 'id');
    }

    /**
     * EN: Creates the three orders above, and returns them with Zaid.
     * AR: ينشئ الأوردرات الثلاثة اللي فوك، ويرجعها ويا زيد.
     *
     * @return array{0: Order, 1: Order, 2: Order, 3: User}
     */
    private function orders(): array
    {
        $zaid = User::factory()->cashier()->create(['name' => 'Zaid']);
        $sara = User::factory()->cashier()->create(['name' => 'Sara']);
        $item = Item::factory()->stocked(dozens: 10, dozenCost: 100)->create(['pieces_per_packet' => 12]);

        return [
            $this->orderOf($item, $zaid, OrderPaymentType::Postpaid, '2026-12-05', price: 1000, discount: 100),
            $this->orderOf($item, $sara, OrderPaymentType::Cash, '2026-12-12', price: 500, discount: 0),
            $this->orderOf($item, $zaid, OrderPaymentType::Cash, '2026-12-10', price: 2000, discount: 50),
            $zaid,
        ];
    }

    /**
     * EN: An order of a dozen of the item at the price, by the cashier, on the date, with the discount on its line.
     * AR: أوردر بدرزن من المادة بالسعر، بالكاشير، بالتاريخ، ويا الخصم على بنده.
     */
    private function orderOf(Item $item, User $cashier, OrderPaymentType $paymentType, string $date, float $price, float $discount): Order
    {
        $order = Order::factory()->create(['cashier_id' => $cashier->id, 'payment_type' => $paymentType, 'date' => $date]);
        OrderItem::factory()->create(['order_id' => $order->id, 'item_id' => $item->id, 'quantity' => 1, 'price' => $price, 'discount' => $discount]);

        return $order->fresh();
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
}
