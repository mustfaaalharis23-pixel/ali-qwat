<?php

namespace Tests\Feature\Admin\Sales;

use App\Enums\OrderPaymentType;
use App\Enums\OrderSaleType;
use App\Metrics\Period;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Order;
use App\Models\User;
use App\Orders\Checkout\Checkout;
use App\Orders\Checkout\CheckoutData;
use App\Orders\Checkout\CheckoutLine;
use App\Reports\ItemDetailsReport;
use Carbon\CarbonImmutable;

/**
 * The discount in the item details report: every sale line with its share of its order's discount and what it came to after it,
 * the summary of each sale type with its discount and what it came to, and the Excel file's totals.
 *
 * The items are packed 20 pieces to a packet, a dozen sold at 24 $ and bought at 12 $ (one piece costs 1 $), and a piece sold at
 * 2.5 $, at a rate of 150. An order's discount is spread over its lines by their amounts, and a line's share comes off its profit.
 */
class ItemDetailsDiscountApiTest extends SalesTestCase
{
    /**
     * EN: Every sale line has its amount before the discount, its share of its order's discount, and what it came to after it,
     *     newest first: the packet of the 15th had no discount (40 $, 0, 40 $, 20 $ profit); the 7 pieces of the 10th had the
     *     whole 1.5 $ of their order (17.5 $, 1.5 $, 16 $, 9 $ profit); the 2 packets of the 5th took 4 $ of their order's 6 $,
     *     the other item took the other 2 $ (80 $, 4 $, 76 $, 36 $ profit). The discount and what the line came to sit right
     *     after the amount, before the profit.
     * AR: كل بند بيع بيه مبلغه قبل الخصم، وحصته من خصم أوردره، وشكد صار بعد الخصم، من الأحدث: باكيت يوم 15 بلا خصم
     *     (40 $، 0، 40 $، ربح 20 $)؛ والـ 7 قطع يوم 10 خذت كل خصم أوردرها 1.5 $ (17.5 $، 1.5 $، 16 $، ربح 9 $)؛ والباكيتين
     *     يوم 5 خذن 4 $ من خصم أوردرهن 6 $، والمادة الثانية خذت الـ 2 $ الباقية (80 $، 4 $، 76 $، ربح 36 $). الخصم والصافي
     *     يجون بعد المبلغ مباشرة، قبل الربح.
     */
    public function test_each_sale_line_shows_its_share_of_the_order_discount_and_what_it_came_to(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson("/admin-api/reports/item-details?item_id={$sales['item']->id}&from=2026-12-01&to=2026-12-31")
            ->assertOk()
            ->assertJsonCount(3, 'rows');

        $this->assertSame(
            ['order', 'date', 'customer', 'sale_type', 'quantity', 'unit_price', 'amount', 'discount', 'net', 'profit'],
            array_column($response->json('columns'), 'name'),
        );
        $this->assertSame([$sales['wholesale_plain']->id, $sales['retail']->id, $sales['wholesale']->id], array_column($response->json('rows'), 'order'));

        $this->assertLine(['amount' => 40, 'discount' => 0, 'net' => 40, 'profit' => 20], $response->json('rows.0'));
        $this->assertLine(['amount' => 17.5, 'discount' => 1.5, 'net' => 16, 'profit' => 9], $response->json('rows.1'));
        $this->assertLine(['amount' => 80, 'discount' => 4, 'net' => 76, 'profit' => 36], $response->json('rows.2'));
    }

    /**
     * EN: The summary of each sale type has its discount and what it came to after it: the wholesale sold 120 $ with 4 $ of
     *     discount, so 116 $, and earned 56 $; the retail sold 17.5 $ with 1.5 $, so 16 $, and earned 9 $.
     * AR: ملخص كل نوع بيع بيه خصمه وشكد صار بعد الخصم: الجملة باعت 120 $ بخصم 4 $، يعني 116 $، وربحت 56 $؛ والمفرد باع
     *     17.5 $ بخصم 1.5 $، يعني 16 $، وربح 9 $.
     */
    public function test_the_summary_has_the_discount_and_what_each_sale_type_came_to(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson("/admin-api/reports/item-details?item_id={$sales['item']->id}&from=2026-12-01&to=2026-12-31")
            ->assertOk();

        $this->assertEquals(['packets' => 3, 'pieces' => 60, 'dozens' => 5, 'amount' => 120, 'discount' => 4, 'net' => 116, 'orders' => 2, 'profit' => 56], $response->json('summary.wholesale'));
        $this->assertEquals(['pieces' => 7, 'dozens' => 0.58, 'amount' => 17.5, 'discount' => 1.5, 'net' => 16, 'orders' => 1, 'profit' => 9], $response->json('summary.retail'));
    }

    /**
     * EN: The discount and what the lines came to are not a cost, so a user who may not see the cost still sees them; only the
     *     profit is hidden.
     * AR: الخصم وصافي البنود مو كلفة، فاليوزر اللي ما يگدر يشوف الكلفة يشوفهن عادي؛ بس الربح ينخفي.
     */
    public function test_the_discount_shows_without_the_cost_permission(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith())
            ->getJson("/admin-api/reports/item-details?item_id={$sales['item']->id}&from=2026-12-01&to=2026-12-31")
            ->assertOk();

        $this->assertSame(
            ['order', 'date', 'customer', 'sale_type', 'quantity', 'unit_price', 'amount', 'discount', 'net'],
            array_column($response->json('columns'), 'name'),
        );
        $this->assertEquals(4, $response->json('rows.2.discount'));
        $this->assertEquals(76, $response->json('rows.2.net'));
        $this->assertArrayNotHasKey('profit', $response->json('rows.2'));
        $this->assertEquals(4, $response->json('summary.wholesale.discount'));
        $this->assertEquals(116, $response->json('summary.wholesale.net'));
    }

    /**
     * EN: The Excel file's totals have the discount and what the sales came to after it, right after the sales: 137.5 $ of sales,
     *     5.5 $ of discount, so 132 $.
     * AR: مجاميع ملف الإكسل بيها الخصم وصافي المبيعات بعد المبيعات مباشرة: مبيعات 137.5 $، وخصم 5.5 $، يعني 132 $.
     */
    public function test_the_excel_totals_have_the_discount_and_the_net_sales(): void
    {
        $sales = $this->sales();
        $this->actingAs($this->userWith('item.view_cost_price'));

        $report = ItemDetailsReport::open('2026-12-01', '2026-12-31', ['item_id' => $sales['item']->id]);
        $rows = $report->rows(new Period(CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31 23:59:59')));
        $totals = array_column($report->totals($rows), 'value', 'label');
        $labels = array_keys($totals);

        $this->assertEquals(137.5, $totals[__('filament/reports/item_details.totals.sales')]);
        $this->assertEquals(5.5, $totals[__('filament/reports/item_details.totals.discount')]);
        $this->assertEquals(132, $totals[__('filament/reports/item_details.totals.net_sales')]);
        $this->assertSame(
            [__('filament/reports/item_details.totals.sales'), __('filament/reports/item_details.totals.discount'), __('filament/reports/item_details.totals.net_sales')],
            array_slice($labels, array_search(__('filament/reports/item_details.totals.sales'), $labels, true), 3),
        );
    }

    /**
     * EN: Checks the money of one sale line: its amount, its discount, what it came to, and its profit.
     * AR: يتأكد من فلوس بند بيع واحد: مبلغه، وخصمه، وصافيه، وربحه.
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
     *     and 1 packet of another item (40 $) with a 6 $ discount; on the 10th a retail order of 7 pieces (17.5 $) with a 1.5 $
     *     discount; on the 15th a wholesale order of 1 packet (40 $) with no discount.
     * AR: المبيعات اللي تقراها كل التستات، كلها بكانون الأول 2026: يوم 5 أوردر جملة بيه باكيتين من الإطار المربع (80 $) وباكيت
     *     من مادة ثانية (40 $) بخصم 6 $؛ ويوم 10 أوردر مفرد بـ 7 قطع (17.5 $) بخصم 1.5 $؛ ويوم 15 أوردر جملة بباكيت (40 $) بلا خصم.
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
