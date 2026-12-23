<?php

namespace Tests\Feature\Admin\Sales;

use App\Enums\OrderPaymentType;
use App\Enums\OrderSaleType;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Order;
use App\Models\User;
use App\Orders\Checkout\Checkout;
use App\Orders\Checkout\CheckoutData;
use App\Orders\Checkout\CheckoutLine;

/**
 * The profit margin with its percentage, and the discount with its percentage, wherever an order's or a report's profit and
 * discount show. The margin percentage is the profit ÷ what the sale came to after its discount; the discount percentage is
 * the discount ÷ the amount before it. Both are rounded to one decimal, and the margin shows only to a user who may see the cost.
 *
 * The items are packed 20 pieces to a packet, a dozen sold at 24 $ and bought at 12 $ (one piece costs 1 $), and a piece sold at
 * 2.5 $, at a rate of 150. An order's discount is spread over its lines by their amounts, and a line's share comes off its profit.
 */
class MarginAndDiscountPercentageApiTest extends SalesTestCase
{
    /**
     * EN: The order's page has the order's discount percentage and margin percentage, and every line its share of the discount,
     *     what it came to after it, and its own margin: the order of 120 $ had 6 $ off (5%), came to 114 $, and earned 54 $
     *     (47.4%); the 2 packets took 4 $ of the discount (80 $ → 76 $, 36 $ profit, 47.4%) and the other packet 2 $
     *     (40 $ → 38 $, 18 $ profit, 47.4%).
     * AR: صفحة الأوردر بيها نسبة خصم الأوردر ونسبة هامش ربحه، وكل بند بيه حصته من الخصم، وشكد صار بعده، وهامش ربحه: الأوردر
     *     بـ 120 $ انخصم منه 6 $ (5%)، فصار 114 $، وربح 54 $ (47.4%)؛ الباكيتين خذن 4 $ من الخصم (80 $ ← 76 $، ربح 36 $،
     *     47.4%) والباكيت الثاني 2 $ (40 $ ← 38 $، ربح 18 $، 47.4%).
     */
    public function test_the_order_page_has_the_margin_and_the_discount_percentage(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('order.view', 'item.view_cost_price'))
            ->getJson("/admin-api/orders/{$sales['wholesale']->id}")
            ->assertOk();

        $this->assertEquals(6, $response->json('data.discount'));
        $this->assertEquals(5, $response->json('data.discount_percentage'));
        $this->assertEquals(54, $response->json('data.profit'));
        $this->assertEquals(47.4, $response->json('data.profit_margin_percentage'));

        $this->assertLine(['total_price' => 80, 'discount' => 4, 'net' => 76, 'profit' => 36, 'profit_margin_percentage' => 47.4], $response->json('data.lines.0'));
        $this->assertLine(['total_price' => 40, 'discount' => 2, 'net' => 38, 'profit' => 18, 'profit_margin_percentage' => 47.4], $response->json('data.lines.1'));
    }

    /**
     * EN: The orders list has every order's discount percentage and margin percentage: the wholesale order 5% and 47.4%, the
     *     retail order of 17.5 $ with 1.5 $ off 8.6% and 56.3% (9 $ of 16 $), and the order with no discount 0% and 50%.
     * AR: قائمة الأوردرات بيها نسبة خصم كل أوردر ونسبة هامش ربحه: أوردر الجملة 5% و47.4%، وأوردر المفرد بـ 17.5 $ بخصم 1.5 $
     *     8.6% و56.3% (9 $ من 16 $)، والأوردر اللي بلا خصم 0% و50%.
     */
    public function test_the_orders_list_has_the_margin_and_the_discount_percentage(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('order.view', 'item.view_cost_price'))->getJson('/admin-api/orders')->assertOk();
        $orders = collect($response->json('data'))->keyBy('id');

        $this->assertEquals([5, 47.4], [$orders[$sales['wholesale']->id]['discount_percentage'], $orders[$sales['wholesale']->id]['profit_margin_percentage']]);
        $this->assertEquals([8.6, 56.3], [$orders[$sales['retail']->id]['discount_percentage'], $orders[$sales['retail']->id]['profit_margin_percentage']]);
        $this->assertEquals([0, 50], [$orders[$sales['wholesale_plain']->id]['discount_percentage'], $orders[$sales['wholesale_plain']->id]['profit_margin_percentage']]);
    }

    /**
     * EN: A user who may not see the cost sees the discount and its percentage on the order and its lines, but no profit and no
     *     margin.
     * AR: اليوزر اللي ما يگدر يشوف الكلفة يشوف الخصم ونسبته بالأوردر وبنوده، بس بلا ربح ولا هامش.
     */
    public function test_without_the_cost_permission_only_the_discount_and_its_percentage_show(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('order.view'))->getJson("/admin-api/orders/{$sales['wholesale']->id}")->assertOk();

        $this->assertEquals(5, $response->json('data.discount_percentage'));
        $this->assertNull($response->json('data.profit_margin_percentage'));
        $this->assertEquals(4, $response->json('data.lines.0.discount'));
        $this->assertEquals(76, $response->json('data.lines.0.net'));
        $this->assertNull($response->json('data.lines.0.profit'));
        $this->assertNull($response->json('data.lines.0.profit_margin_percentage'));
    }

    /**
     * EN: The sales report has, for a user who may see the cost, a profit column after the total, and every day its profit and
     *     margin: the 5th 54 $ of 114 $ (47.4%), the 10th 9 $ of 16 $ (56.3%), the 15th 20 $ of 40 $ (50%). Each sale type has
     *     its margin too: the wholesale 74 $ of 154 $ (48.1%), the retail 9 $ of 16 $ (56.3%).
     * AR: تقرير المبيعات بيه، لليوزر اللي يگدر يشوف الكلفة، عمود ربح بعد المجموع، وكل يوم بيه ربحه وهامشه: يوم 5 ربح 54 $ من
     *     114 $ (47.4%)، يوم 10 ربح 9 $ من 16 $ (56.3%)، يوم 15 ربح 20 $ من 40 $ (50%). وكل نوع بيع بيه هامشه هم: الجملة
     *     74 $ من 154 $ (48.1%)، والمفرد 9 $ من 16 $ (56.3%).
     */
    public function test_the_sales_report_has_the_profit_and_margin_of_every_day(): void
    {
        $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson('/admin-api/reports/sales?from=2026-12-01&to=2026-12-31')
            ->assertOk();

        $this->assertSame(['day', 'cash', 'postpaid', 'total', 'profit'], array_column($response->json('columns'), 'name'));
        $this->assertEquals(
            [[114, 54, 47.4], [16, 9, 56.3], [40, 20, 50]],
            array_map(fn (array $row): array => [$row['total'], $row['profit'], $row['profit_margin_percentage']], $response->json('rows')),
        );
        $this->assertEquals(48.1, $response->json('by_sale_type.0.profit_margin_percentage'));
        $this->assertEquals(56.3, $response->json('by_sale_type.1.profit_margin_percentage'));
    }

    /**
     * EN: A user who may not see the cost gets the sales report without the profit column, the profit of the days, and the
     *     margins.
     * AR: اليوزر اللي ما يگدر يشوف الكلفة ياخذ تقرير المبيعات بدون عمود الربح وربح الأيام والهوامش.
     */
    public function test_the_sales_report_hides_the_profit_and_margin_without_the_cost_permission(): void
    {
        $this->sales();

        $response = $this->actingAs($this->userWith())->getJson('/admin-api/reports/sales?from=2026-12-01&to=2026-12-31')->assertOk();

        $this->assertSame(['day', 'cash', 'postpaid', 'total'], array_column($response->json('columns'), 'name'));
        $this->assertArrayNotHasKey('profit', $response->json('rows.0'));
        $this->assertArrayNotHasKey('profit_margin_percentage', $response->json('rows.0'));
        $this->assertArrayNotHasKey('profit_margin_percentage', $response->json('by_sale_type.0'));
    }

    /**
     * EN: The item sales report has, for a user who may see the cost, a profit column after the amount, and every item its
     *     profit and margin of what it came to after the discounts: the square frame sold 137.5 $ with 5.5 $ off, so 132 $, and
     *     earned 65 $ (49.2%); the other item sold 40 $ with 2 $ off, so 38 $, and earned 18 $ (47.4%).
     * AR: تقرير مبيعات المواد بيه، لليوزر اللي يگدر يشوف الكلفة، عمود ربح بعد المبلغ، وكل مادة بيها ربحها وهامشها من صافي
     *     مبيعاتها بعد الخصم: الإطار المربع باع 137.5 $ بخصم 5.5 $، يعني 132 $، وربح 65 $ (49.2%)؛ والمادة الثانية باعت 40 $
     *     بخصم 2 $، يعني 38 $، وربحت 18 $ (47.4%).
     */
    public function test_the_item_sales_report_has_the_profit_and_margin_of_every_item(): void
    {
        $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson('/admin-api/reports/item-sales?from=2026-12-01&to=2026-12-31')
            ->assertOk();

        $this->assertSame(['rank', 'item', 'quantity', 'packets', 'amount', 'profit'], array_column($response->json('columns'), 'name'));
        $rows = collect($response->json('rows'))->keyBy('item');
        $this->assertEquals([137.5, 65, 49.2], [$rows['Square frame']['amount'], $rows['Square frame']['profit'], $rows['Square frame']['profit_margin_percentage']]);
        $this->assertEquals([40, 18, 47.4], [$rows['Round frame']['amount'], $rows['Round frame']['profit'], $rows['Round frame']['profit_margin_percentage']]);
    }

    /**
     * EN: A user who may not see the cost gets the item sales report without the profit column and the margins.
     * AR: اليوزر اللي ما يگدر يشوف الكلفة ياخذ تقرير مبيعات المواد بدون عمود الربح والهوامش.
     */
    public function test_the_item_sales_report_hides_the_profit_without_the_cost_permission(): void
    {
        $this->sales();

        $response = $this->actingAs($this->userWith())->getJson('/admin-api/reports/item-sales?from=2026-12-01&to=2026-12-31')->assertOk();

        $this->assertSame(['rank', 'item', 'quantity', 'packets', 'amount'], array_column($response->json('columns'), 'name'));
        $this->assertArrayNotHasKey('profit', $response->json('rows.0'));
        $this->assertArrayNotHasKey('profit_margin_percentage', $response->json('rows.0'));
    }

    /**
     * EN: The golden report's margin is the item's profit ÷ what it came to after the discounts, as everywhere: the square frame
     *     earned 65 $ of 132 $, so 49.2%, not 65 ÷ 137.5.
     * AR: هامش التقرير الذهبي هو ربح المادة ÷ صافي مبيعاتها بعد الخصم، مثل كل مكان: الإطار المربع ربح 65 $ من 132 $، يعني 49.2%،
     *     مو 65 ÷ 137.5.
     */
    public function test_the_golden_report_margin_is_of_the_sales_after_the_discount(): void
    {
        $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson('/admin-api/reports/golden?from=2026-12-01&to=2026-12-31')
            ->assertOk();

        $rows = collect($response->json('rows'))->keyBy('item');
        $this->assertEqualsWithDelta(49.2, $rows['Square frame']['margin'], 0.05);
    }

    /**
     * EN: Every line of the item details report has its discount percentage and its margin percentage, next to the discount and
     *     the profit it already has: the 2 packets 5% and 47.4%, the 7 pieces 8.6% and 56.3%, the packet with no discount 0% and 50%.
     * AR: كل بند بتقرير تفاصيل المادة بيه نسبة خصمه ونسبة هامش ربحه، بجنب الخصم والربح اللي بيه أصلاً: الباكيتين 5% و47.4%،
     *     والـ 7 قطع 8.6% و56.3%، والباكيت اللي بلا خصم 0% و50%.
     */
    public function test_the_item_details_report_lines_have_the_discount_and_margin_percentages(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson("/admin-api/reports/item-details?item_id={$sales['item']->id}&from=2026-12-01&to=2026-12-31")
            ->assertOk();

        $this->assertEquals(
            [[0, 50], [8.6, 56.3], [5, 47.4]],
            array_map(fn (array $row): array => [$row['discount_percentage'], $row['profit_margin_percentage']], $response->json('rows')),
        );
    }

    /**
     * EN: Checks the money of one order line.
     * AR: يتأكد من فلوس بند أوردر واحد.
     *
     * @param  array<string, float|int>  $expected
     * @param  array<string, mixed>  $line
     */
    private function assertLine(array $expected, array $line): void
    {
        $this->assertEquals($expected, array_intersect_key($line, $expected));
    }

    /**
     * EN: The sales every test reads, all in December 2026: on the 5th a wholesale order of 2 packets of the square frame (80 $)
     *     and 1 packet of another item (40 $) with a 6 $ discount; on the 10th a retail order of 7 pieces of the square frame
     *     (17.5 $) with a 1.5 $ discount; on the 15th a wholesale order of 1 packet of it (40 $) with no discount.
     * AR: المبيعات اللي تقراها كل التستات، كلها بكانون الأول 2026: يوم 5 أوردر جملة بيه باكيتين من الإطار المربع (80 $) وباكيت من
     *     مادة ثانية (40 $) بخصم 6 $؛ ويوم 10 أوردر مفرد بـ 7 قطع من الإطار المربع (17.5 $) بخصم 1.5 $؛ ويوم 15 أوردر جملة
     *     بباكيت منه (40 $) بلا خصم.
     *
     * @return array{item: Item, wholesale: Order, retail: Order, wholesale_plain: Order}
     */
    private function sales(): array
    {
        $item = $this->item('Square frame');
        $other = $this->item('Round frame');

        return [
            'item' => $item,
            'wholesale' => $this->sell(OrderSaleType::Wholesale, [new CheckoutLine($item->id, packets: 2), new CheckoutLine($other->id, packets: 1)], '2026-12-05', 6),
            'retail' => $this->sell(OrderSaleType::Retail, [new CheckoutLine($item->id, pieces: 7)], '2026-12-10', 1.5),
            'wholesale_plain' => $this->sell(OrderSaleType::Wholesale, [new CheckoutLine($item->id, packets: 1)], '2026-12-15', 0),
        ];
    }

    /**
     * EN: Creates an item packed 20 pieces to a packet, a dozen sold at 24 $ and bought at 12 $, a piece sold at 2.5 $, with
     *     10 dozens in stock.
     * AR: ينشئ مادة باكيتها 20 قطعة، الدرزن ينباع بـ 24 $ وانشرى بـ 12 $، والقطعة تنباع بـ 2.5 $، وبالمخزن 10 درزن.
     */
    private function item(string $name): Item
    {
        return Item::factory()->stocked(dozens: 10, dozenCost: 12)->create([
            'name' => $name,
            'pieces_per_packet' => 20,
            'sale_price' => 24,
            'piece_sale_price' => 2.5,
        ]);
    }

    /**
     * EN: Sells the lines in one cash order of its own customer through the checkout, with the order's discount in dollars.
     * AR: يبيع البنود بأوردر كاش واحد لزبون خاص بيه عن طريق الجيك اوت، ويا خصم الأوردر بالدولار.
     *
     * @param  list<CheckoutLine>  $lines
     */
    private function sell(OrderSaleType $saleType, array $lines, string $date, float $discount): Order
    {
        return (new Checkout)->handle(User::factory()->create(), new CheckoutData(
            customerId: Customer::factory()->create()->id,
            paymentType: OrderPaymentType::Cash,
            date: $date,
            lines: $lines,
            discount: $discount,
            dinarRate: 150,
            saleType: $saleType,
        ));
    }
}
