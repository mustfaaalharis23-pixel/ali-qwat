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
 * The wholesale and the retail sales told apart: the orders and the items lists filtered by the sale type, the item's page with
 * what each sale type sold and what is left of its packets, the sales report with each sale type's sales and profit, and the
 * item details report.
 *
 * Every test sells items packed 20 pieces to a packet, a dozen sold at 24 $ and bought at 12 $ (one piece costs 1 $), and a piece
 * sold at 2.5 $, at a rate of 150, so every amount comes out whole:
 * a whole packet sells for 40 $ (20 pieces = 1.67 dozens × 24 $) and earns 20 $; a piece sells for 2.5 $ and earns 1.5 $.
 */
class SaleTypeSplitApiTest extends SalesTestCase
{
    /**
     * EN: The orders list is filtered by the sale type: the retail filter shows only the retail orders, and the wholesale filter
     *     only the wholesale orders.
     * AR: قائمة الأوردرات تتفلتر حسب نوع البيع: فلتر المفرد يعرض أوردرات المفرد بس، وفلتر الجملة يعرض أوردرات الجملة بس.
     */
    public function test_the_orders_list_is_filtered_by_the_sale_type(): void
    {
        $sales = $this->sales();
        $this->actingAs($this->userWith('order.view'));

        $retail = $this->getJson('/admin-api/orders?filter[sale_type]=retail')->assertOk();
        $this->assertEqualsCanonicalizing([$sales['retail_early']->id, $sales['retail_late']->id], array_column($retail->json('data'), 'id'));

        $wholesale = $this->getJson('/admin-api/orders?filter[sale_type]=wholesale')->assertOk();
        $this->assertEqualsCanonicalizing(
            [$sales['wholesale_early']->id, $sales['wholesale_late']->id, $sales['other_item']->id],
            array_column($wholesale->json('data'), 'id'),
        );
    }

    /**
     * EN: The items list is filtered by the sale type: the retail filter shows the items sold by the piece at least once, at any
     *     time, and the wholesale filter the items sold by the packet at least once. An item whose only retail order was deleted
     *     is not a retail item, and an item never sold is in neither.
     * AR: قائمة المواد تتفلتر حسب نوع البيع: فلتر المفرد يعرض المواد اللي انباعت بالقطعة ولو مرة وحدة، بأي وقت، وفلتر الجملة
     *     يعرض المواد اللي انباعت بالباكيت ولو مرة وحدة. المادة اللي أوردر المفرد الوحيد مالها انحذف ما تنحسب مادة مفرد،
     *     والمادة اللي ما انباعت أبداً ما تطلع بأي فلتر.
     */
    public function test_the_items_list_is_filtered_by_the_sale_type(): void
    {
        $sales = $this->sales();
        $retailOnly = $this->item('Retail only');
        $this->sell($retailOnly, OrderSaleType::Retail, pieces: 4);
        $deletedRetail = $this->item('Deleted retail');
        $this->sell($deletedRetail, OrderSaleType::Retail, pieces: 4)->delete();
        $this->item('Never sold');
        $this->actingAs($this->userWith('item.view'));

        $retail = $this->getJson('/admin-api/items?filter[sale_type]=retail')->assertOk();
        $this->assertEqualsCanonicalizing([$sales['item']->id, $retailOnly->id], array_column($retail->json('data'), 'id'));

        $wholesale = $this->getJson('/admin-api/items?filter[sale_type]=wholesale')->assertOk();
        $this->assertEqualsCanonicalizing([$sales['item']->id, $sales['other']->id], array_column($wholesale->json('data'), 'id'));
    }

    /**
     * EN: The item's page has what each sale type sold of it since the beginning, a deleted order not counted: the wholesale in
     *     packets (3 packets, 60 pieces, 5 dozens, 120 $, no discount so 120 $ net, 2 orders, 60 $ profit) and the retail in
     *     pieces (12 pieces, 1 dozen, 30 $, no discount so 30 $ net, 2 orders, 18 $ profit).
     * AR: صفحة المادة بيها شكد باع منها كل نوع بيع من البداية، بدون الأوردر المحذوف: الجملة بالباكيت (3 باكيت، 60 قطعة، 5 درزن،
     *     120 $، بلا خصم فالصافي 120 $، 2 أوردر، ربح 60 $) والمفرد بالقطعة (12 قطعة، 1 درزن، 30 $، بلا خصم فالصافي 30 $،
     *     2 أوردر، ربح 18 $).
     */
    public function test_the_item_page_has_the_sales_of_each_sale_type(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('item.view', 'item.view_cost_price'))
            ->getJson("/admin-api/items/{$sales['item']->id}")
            ->assertOk();

        $this->assertEquals(['packets' => 3, 'pieces' => 60, 'dozens' => 5, 'amount' => 120, 'discount' => 0, 'net' => 120, 'orders' => 2, 'profit' => 60], $response->json('data.sales_by_type.wholesale'));
        $this->assertEquals(['pieces' => 12, 'dozens' => 1, 'amount' => 30, 'discount' => 0, 'net' => 30, 'orders' => 2, 'profit' => 18], $response->json('data.sales_by_type.retail'));
    }

    /**
     * EN: The profit of each sale type is sent only to a user who may see what the items cost.
     * AR: ربح كل نوع بيع ينبعث بس لليوزر اللي يگدر يشوف كلفة المواد.
     */
    public function test_the_profit_of_each_sale_type_follows_the_cost_permission(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('item.view'))->getJson("/admin-api/items/{$sales['item']->id}")->assertOk();

        $this->assertArrayNotHasKey('profit', $response->json('data.sales_by_type.wholesale'));
        $this->assertArrayNotHasKey('profit', $response->json('data.sales_by_type.retail'));
        $this->assertEquals(120, $response->json('data.sales_by_type.wholesale.amount'));
    }

    /**
     * EN: The item's page says what is left of its packets: 6 packets came in (120 pieces), 3 whole packets and 12 pieces were sold,
     *     so 48 pieces are left: 2 whole packets and one opened packet with 8 pieces left in it.
     * AR: صفحة المادة تگول شكد باقي من باكيتاتها: وصل 6 باكيت (120 قطعة)، وانباع 3 باكيت كاملة و12 قطعة، فالباقي 48 قطعة:
     *     باكيتين كاملات وباكيت مفتوح باقي بيه 8 قطع.
     */
    public function test_the_item_page_has_its_whole_and_opened_packets(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('item.view'))->getJson("/admin-api/items/{$sales['item']->id}")->assertOk();

        $this->assertEquals(
            ['pieces' => 48, 'whole_packets' => 2, 'loose_pieces' => 8, 'open_packets' => [['power' => null, 'colors' => [], 'pieces_left' => 8]]],
            $response->json('data.stock'),
        );
    }

    /**
     * EN: Under its table the sales report has the sales of each sale type in the period, a deleted order not counted
     *     (wholesale 160 $, retail 30 $), with the profit of each (80 $ and 18 $) for a user who may see the cost;
     *     its three totals stay as they were.
     * AR: تحت جدول تقرير المبيعات تطلع مبيعات كل نوع بيع بالفترة، بدون الأوردر المحذوف (الجملة 160 $، المفرد 30 $)، ويا ربح
     *     كل واحد (80 $ و18 $) لليوزر اللي يگدر يشوف الكلفة؛ ومجاميعه الثلاثة تبقى مثل ما هي.
     */
    public function test_the_sales_report_has_the_sales_and_profit_of_each_sale_type(): void
    {
        $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson('/admin-api/reports/sales?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonCount(3, 'totals')
            ->assertJsonCount(2, 'by_sale_type');

        $wholesale = $response->json('by_sale_type.0');
        $retail = $response->json('by_sale_type.1');

        $this->assertSame('wholesale', $wholesale['type']);
        $this->assertSame(OrderSaleType::Wholesale->getLabel(), $wholesale['label']);
        $this->assertSame(OrderSaleType::Wholesale->getColor(), $wholesale['color']);
        $this->assertEquals(160, $wholesale['sales']);
        $this->assertEquals(80, $wholesale['profit']);

        $this->assertSame('retail', $retail['type']);
        $this->assertEquals(30, $retail['sales']);
        $this->assertEquals(18, $retail['profit']);
    }

    /**
     * EN: A user who may not see the cost gets the sales of each sale type in the sales report without their profit.
     * AR: اليوزر اللي ما يگدر يشوف الكلفة ياخذ مبيعات كل نوع بيع بتقرير المبيعات بدون ربحها.
     */
    public function test_the_sales_report_hides_the_profit_of_each_sale_type_without_the_cost_permission(): void
    {
        $this->sales();

        $response = $this->actingAs($this->userWith())->getJson('/admin-api/reports/sales?from=2026-12-01&to=2026-12-31')->assertOk();

        $this->assertEquals(160, $response->json('by_sale_type.0.sales'));
        $this->assertArrayNotHasKey('profit', $response->json('by_sale_type.0'));
        $this->assertArrayNotHasKey('profit', $response->json('by_sale_type.1'));
    }

    /**
     * EN: The item details report opens one item in the period, here 1 to 15 December: its sale lines, newest first (the
     *     wholesale packet of the 15th, the 7 retail pieces of the 10th, the 2 wholesale packets of the 5th), each with its
     *     order, date, customer, sale type, quantity in its own unit, unit price (24 $ a dozen, 2.5 $ a piece), amount, discount,
     *     what it came to after the discount, and profit.
     *     A line after the period, a deleted order, and another item's order are not in it.
     * AR: تقرير تفاصيل المادة يفتح مادة وحدة بالفترة، هنا من 1 لـ 15 كانون الأول: بنود بيعها من الأحدث (باكيت الجملة يوم 15،
     *     و7 قطع المفرد يوم 10، وباكيتين الجملة يوم 5)، كل بند بأوردره وتاريخه وزبونه ونوع بيعه وكميته بوحدتها وسعر الوحدة
     *     (24 $ للدرزن، 2.5 $ للقطعة) ومبلغه وخصمه وصافيه بعد الخصم وربحه. البند اللي بعد الفترة والأوردر المحذوف وأوردر المادة
     *     الثانية ما يدخلون.
     */
    public function test_the_item_details_report_has_the_sale_lines_of_the_item_in_the_period(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson("/admin-api/reports/item-details?item_id={$sales['item']->id}&from=2026-12-01&to=2026-12-15")
            ->assertOk()
            ->assertJsonPath('key', 'item-details')
            ->assertJsonPath('filters.item_id', $sales['item']->id)
            ->assertJsonCount(3, 'rows');

        $this->assertSame(
            [$sales['wholesale_late']->id, $sales['retail_early']->id, $sales['wholesale_early']->id],
            array_column($response->json('rows'), 'order'),
        );
        $this->assertSame(
            ['order', 'date', 'customer', 'sale_type', 'quantity', 'unit_price', 'amount', 'discount', 'net', 'profit'],
            array_column($response->json('columns'), 'name'),
        );

        $retail = $response->json('rows.1');
        $this->assertSame('2026-12-10', $retail['date']);
        $this->assertSame($sales['retail_early']->customer->name, $retail['customer']);
        $this->assertSame(OrderSaleType::Retail->getLabel(), $retail['sale_type']);
        $this->assertSame('retail', $retail['sale_type_value']);
        $this->assertSame(__('orders.package_counts.piece', ['count' => 7]), $retail['quantity']);
        $this->assertSame(7, $retail['pieces']);
        $this->assertEquals(2.5, $retail['unit_price']);
        $this->assertEquals(17.5, $retail['amount']);
        $this->assertEquals(10.5, $retail['profit']);

        $wholesale = $response->json('rows.2');
        $this->assertSame(__('orders.package_counts.packet', ['count' => 2]), $wholesale['quantity']);
        $this->assertSame('wholesale', $wholesale['sale_type_value']);
        $this->assertEquals(24, $wholesale['unit_price']);
        $this->assertEquals(80, $wholesale['amount']);
        $this->assertEquals(40, $wholesale['profit']);

        $this->assertStringContainsString("item_id={$sales['item']->id}", $response->json('excel_url'));
    }

    /**
     * EN: Above the lines the item details report sums each sale type in the period: the wholesale 3 packets (60 pieces, 5 dozens,
     *     120 $, no discount so 120 $ net, 2 orders, 60 $ profit) and the retail 7 pieces (0.58 dozen, 17.5 $, no discount so
     *     17.5 $ net, 1 order, 10.5 $ profit).
     * AR: فوق البنود تقرير تفاصيل المادة يجمع كل نوع بيع بالفترة: الجملة 3 باكيت (60 قطعة، 5 درزن، 120 $، بلا خصم فالصافي
     *     120 $، 2 أوردر، ربح 60 $) والمفرد 7 قطع (0.58 درزن، 17.5 $، بلا خصم فالصافي 17.5 $، 1 أوردر، ربح 10.5 $).
     */
    public function test_the_item_details_report_sums_each_sale_type_in_the_period(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson("/admin-api/reports/item-details?item_id={$sales['item']->id}&from=2026-12-01&to=2026-12-15")
            ->assertOk();

        $this->assertEquals(['packets' => 3, 'pieces' => 60, 'dozens' => 5, 'amount' => 120, 'discount' => 0, 'net' => 120, 'orders' => 2, 'profit' => 60], $response->json('summary.wholesale'));
        $this->assertEquals(['pieces' => 7, 'dozens' => 0.58, 'amount' => 17.5, 'discount' => 0, 'net' => 17.5, 'orders' => 1, 'profit' => 10.5], $response->json('summary.retail'));
    }

    /**
     * EN: The item details report shows the item itself: its name, its packet, its sale prices (24 $ a dozen, 2.5 $ a piece), what
     *     is left of it now, and, for a user who may see the cost, its cost (12 $ a dozen, 1 $ a piece) and its purchase prices.
     * AR: تقرير تفاصيل المادة يعرض المادة نفسها: اسمها، وباكيتها، وأسعار بيعها (24 $ للدرزن، 2.5 $ للقطعة)، وشكد باقي منها هسه،
     *     ولليوزر اللي يگدر يشوف الكلفة: كلفتها (12 $ للدرزن، 1 $ للقطعة) وأسعار شرائها.
     */
    public function test_the_item_details_report_shows_the_item(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith('item.view_cost_price'))
            ->getJson("/admin-api/reports/item-details?item_id={$sales['item']->id}&from=2026-12-01&to=2026-12-31")
            ->assertOk()
            ->assertJsonPath('item.id', $sales['item']->id)
            ->assertJsonPath('item.name', 'Square frame')
            ->assertJsonPath('item.pieces_per_packet', 20);

        $this->assertEquals(24, $response->json('item.sale_price'));
        $this->assertEquals(2.5, $response->json('item.retail_piece_price'));
        $this->assertEquals(4, $response->json('item.available_quantity'));
        $this->assertEquals(2, $response->json('item.stock.whole_packets'));
        $this->assertEquals(8, $response->json('item.stock.loose_pieces'));
        $this->assertEquals(12, $response->json('item.cost_price'));
        $this->assertEquals(1, $response->json('item.piece_cost_price'));
        $this->assertEquals(['last' => 12, 'average' => 12, 'highest' => 12, 'lowest' => 12], $response->json('item.purchase_prices'));
    }

    /**
     * EN: A user who may not see the cost gets the item details report without the profit column, the profit of the lines and
     *     of each sale type, the cost of the item, and its purchase prices.
     * AR: اليوزر اللي ما يگدر يشوف الكلفة ياخذ تقرير تفاصيل المادة بدون عمود الربح، وربح البنود وكل نوع بيع، وكلفة المادة،
     *     وأسعار شرائها.
     */
    public function test_the_item_details_report_hides_the_cost_without_the_permission(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith())
            ->getJson("/admin-api/reports/item-details?item_id={$sales['item']->id}&from=2026-12-01&to=2026-12-31")
            ->assertOk();

        $this->assertNotContains('profit', array_column($response->json('columns'), 'name'));
        $this->assertArrayNotHasKey('profit', $response->json('rows.0'));
        $this->assertArrayNotHasKey('profit', $response->json('summary.wholesale'));
        $this->assertArrayNotHasKey('profit', $response->json('summary.retail'));
        $this->assertArrayNotHasKey('cost_price', $response->json('item'));
        $this->assertArrayNotHasKey('purchase_prices', $response->json('item'));
    }

    /**
     * EN: Without a chosen item the item details report is empty: no rows, no summary, and no item. An item that does not
     *     exist is refused.
     * AR: بدون مادة مختارة تقرير تفاصيل المادة فارغ: بلا صفوف ولا ملخص ولا مادة. والمادة اللي ما موجودة تنرفض.
     */
    public function test_the_item_details_report_needs_an_item(): void
    {
        $this->sales();
        $this->actingAs($this->userWith());

        $this->getJson('/admin-api/reports/item-details?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonCount(0, 'rows')
            ->assertJsonPath('summary', null)
            ->assertJsonPath('item', null);

        $this->getJson('/admin-api/reports/item-details?item_id=999999')->assertJsonValidationErrors('item_id');
    }

    /**
     * EN: The item details report downloads its lines as an Excel file.
     * AR: تقرير تفاصيل المادة ينزّل بنوده كملف إكسل.
     */
    public function test_the_item_details_report_downloads_an_excel_file(): void
    {
        $sales = $this->sales();

        $response = $this->actingAs($this->userWith())
            ->get("/admin-api/reports/item-details/excel?item_id={$sales['item']->id}&from=2026-12-01&to=2026-12-31")
            ->assertOk();

        $this->assertStringContainsString('item-details_2026-12-01_2026-12-31.xlsx', (string) $response->headers->get('Content-Disposition'));
    }

    /**
     * EN: The reports that list items, the item sales report and the golden report, have the sold quantity in packets right after
     *     the dozens: the sold pieces ÷ the pieces in the item's packet. In December the square frame sold 3 packets and 12 pieces,
     *     72 pieces, so 3.6 packets; the other item sold 1 packet.
     * AR: التقارير اللي تعرض المواد، تقرير مبيعات المواد والتقرير الذهبي، بيها الكمية المباعة بالباكيت بعد الدرزن مباشرة:
     *     القطع المباعة ÷ قطع باكيت المادة. بكانون الأول الإطار المربع باع 3 باكيت و12 قطعة، يعني 72 قطعة، فـ 3.6 باكيت؛
     *     والمادة الثانية باعت باكيت واحد.
     */
    public function test_the_reports_that_list_items_have_the_sold_packets(): void
    {
        $sales = $this->sales();
        $this->actingAs($this->userWith());

        foreach (['item-sales', 'golden'] as $report) {
            $response = $this->getJson("/admin-api/reports/{$report}?from=2026-12-01&to=2026-12-31")->assertOk();

            $names = array_column($response->json('columns'), 'name');
            $this->assertSame(array_search('quantity', $names, true) + 1, array_search('packets', $names, true), $report);

            $rows = collect($response->json('rows'))->keyBy('item');
            $this->assertEquals(3.6, $rows[$sales['item']->name]['packets'], $report);
            $this->assertEquals(1, $rows[$sales['other']->name]['packets'], $report);
        }
    }

    /**
     * EN: The sales every test reads, all in December 2026. The square frame (6 packets in stock) is sold by the packet on the 5th
     *     (2 packets: 80 $, 40 $ profit) and the 15th (1 packet: 40 $, 20 $ profit), and by the piece on the 10th (7 pieces:
     *     17.5 $, 10.5 $ profit) and the 20th (5 pieces: 12.5 $, 7.5 $ profit); a retail order of 3 pieces on the 12th is deleted.
     *     Another item is sold by the packet on the 8th (1 packet: 40 $, 20 $ profit).
     * AR: المبيعات اللي تقراها كل التستات، كلها بكانون الأول 2026. الإطار المربع (6 باكيت بالمخزن) ينباع بالباكيت يوم 5
     *     (باكيتين: 80 $، ربح 40 $) ويوم 15 (باكيت: 40 $، ربح 20 $)، وبالقطعة يوم 10 (7 قطع: 17.5 $، ربح 10.5 $) ويوم 20
     *     (5 قطع: 12.5 $، ربح 7.5 $)؛ وأوردر مفرد بـ 3 قطع يوم 12 ينحذف. ومادة ثانية تنباع بالباكيت يوم 8 (باكيت: 40 $، ربح 20 $).
     *
     * @return array{item: Item, other: Item, wholesale_early: Order, wholesale_late: Order, retail_early: Order, retail_late: Order, other_item: Order}
     */
    private function sales(): array
    {
        $item = $this->item('Square frame');
        $other = $this->item('Round frame');

        $sales = [
            'item' => $item,
            'other' => $other,
            'wholesale_early' => $this->sell($item, OrderSaleType::Wholesale, packets: 2, date: '2026-12-05'),
            'other_item' => $this->sell($other, OrderSaleType::Wholesale, packets: 1, date: '2026-12-08'),
            'retail_early' => $this->sell($item, OrderSaleType::Retail, pieces: 7, date: '2026-12-10'),
            'wholesale_late' => $this->sell($item, OrderSaleType::Wholesale, packets: 1, date: '2026-12-15'),
            'retail_late' => $this->sell($item, OrderSaleType::Retail, pieces: 5, date: '2026-12-20'),
        ];

        $this->sell($item, OrderSaleType::Retail, pieces: 3, date: '2026-12-12')->delete();

        return $sales;
    }

    /**
     * EN: Creates an item packed 20 pieces to a packet, a dozen sold at 24 $ and bought at 12 $, a piece sold at 2.5 $,
     *     with 6 packets (120 pieces) in stock.
     * AR: ينشئ مادة باكيتها 20 قطعة، الدرزن ينباع بـ 24 $ وانشرى بـ 12 $، والقطعة تنباع بـ 2.5 $، وبالمخزن 6 باكيت (120 قطعة).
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
     * EN: Sells the item in one cash order of its own customer through the checkout: whole packets on a wholesale order, pieces
     *     on a retail order.
     * AR: يبيع المادة بأوردر كاش واحد لزبون خاص بيه عن طريق الجيك اوت: باكيتات كاملة بأوردر الجملة، وقطع بأوردر المفرد.
     */
    private function sell(Item $item, OrderSaleType $saleType, ?int $packets = null, ?int $pieces = null, string $date = '2026-12-09'): Order
    {
        $data = new CheckoutData(
            customerId: Customer::factory()->create()->id,
            paymentType: OrderPaymentType::Cash,
            date: $date,
            lines: [new CheckoutLine($item->id, packets: $packets, pieces: $pieces)],
            dinarRate: 150,
            saleType: $saleType,
        );

        return (new Checkout)->handle(User::factory()->create(), $data);
    }
}
