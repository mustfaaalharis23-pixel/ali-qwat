<?php

namespace Tests\Feature\Admin\Lists;

use App\Enums\OrderPaymentType;
use App\Enums\OrderSaleType;
use App\Models\Customer;
use App\Models\Item;
use App\Models\User;
use App\Orders\Checkout\Checkout;
use App\Orders\Checkout\CheckoutData;
use App\Orders\Checkout\CheckoutLine;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\Sales\SalesTestCase;

/**
 * The items list is sorted by what each item sold, earned, and holds in stock, and filtered by its stock and by whether it sold.
 * What an item sold is counted after its orders' discounts, on orders that are not deleted, inside the chosen period (all the
 * time unless one is chosen). The profit, the margin (profit ÷ sales after discount), and the stock value (what is left × its
 * cost) are for a user who may see the cost only.
 *
 * Today is 2026-12-20. Square frame, Round frame, and Cat eye are packed 20 pieces to a packet with 10 dozens (120 pieces) in
 * stock bought at 12 $ a dozen; a dozen of the first two sells at 24 $ and of Cat eye at 60 $. Low has one packet of 12 pieces
 * and never sold; Empty has nothing in stock and never sold.
 *  - 2026-12-05, wholesale: 2 packets of Square frame (80 $ − 4 $ discount = 76 $, 36 $ profit) and one of Round frame
 *    (40 $ − 2 $ = 38 $, 18 $ profit).
 *  - 2026-11-10, retail: 7 pieces of Square frame (17.5 $ − 1.5 $ = 16 $, 9 $ profit).
 *  - 2026-11-20, wholesale: one packet of Cat eye (100 $, 80 $ profit).
 *  - 2026-12-15, wholesale: 3 packets of Round frame (120 $, 60 $ profit).
 * So all the time: Square frame sold 47 pieces (3.92 dozens) for 92 $ with 45 $ profit (48.9%), Round frame 80 pieces
 * (6.67 dozens) for 158 $ with 78 $ (49.4%), and Cat eye 20 pieces (1.67 dozens) for 100 $ with 80 $ (80%).
 */
class ItemListSortsAndFiltersApiTest extends SalesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00'));
    }

    /**
     * EN: Sorted by the quantity sold, the item that sold the most comes first, with what it sold in dozens: Round frame 6.67,
     *     Square frame 3.92, Cat eye 1.67, then the items that sold nothing.
     * AR: بالترتيب حسب الكمية المباعة، المادة الأكثر مبيعاً تجي أول ويا شكد باعت بالدرزن: الدائرية 6.67، المربعة 3.92، عين
     *     القطة 1.67، وبعدها المواد اللي ما باعت شي.
     */
    public function test_items_are_sorted_by_the_quantity_they_sold(): void
    {
        $this->sales();

        $rows = $this->list($this->superUser(), 'sort=sold_quantity&direction=desc')->json('data');

        $this->assertSame(['Round frame', 'Square frame', 'Cat eye', 'Empty', 'Low'], array_column($rows, 'name'));
        $this->assertEqualsWithDelta([6.67, 3.92, 1.67, 0, 0], array_column($rows, 'sold_quantity'), 0.001);
    }

    /**
     * EN: Sorted by sales, profit, or margin, each item comes in its place with its sales after discount, its profit, and its
     *     margin: by sales Round frame 158 $, Cat eye 100 $, Square frame 92 $; by profit Cat eye 80 $, Round frame 78 $,
     *     Square frame 45 $; by margin Cat eye 80%, Round frame 49.4%, Square frame 48.9%.
     * AR: بالترتيب حسب المبيعات أو الربح أو الهامش، كل مادة تجي بمكانها ويا مبيعاتها بعد الخصم وربحها وهامشها: بالمبيعات
     *     الدائرية 158 $، عين القطة 100 $، المربعة 92 $؛ بالربح عين القطة 80 $، الدائرية 78 $، المربعة 45 $؛ بالهامش عين القطة
     *     80%، الدائرية 49.4%، المربعة 48.9%.
     */
    public function test_items_are_sorted_by_their_sales_profit_and_margin(): void
    {
        $this->sales();
        $user = $this->superUser();

        $bySales = $this->list($user, 'sort=sales_amount&direction=desc')->json('data');
        $this->assertSame(['Round frame', 'Cat eye', 'Square frame', 'Empty', 'Low'], array_column($bySales, 'name'));
        $this->assertEqualsWithDelta([158, 100, 92, 0, 0], array_column($bySales, 'sales_amount'), 0.001);

        $byProfit = $this->list($user, 'sort=sales_profit&direction=desc')->json('data');
        $this->assertSame(['Cat eye', 'Round frame', 'Square frame', 'Empty', 'Low'], array_column($byProfit, 'name'));
        $this->assertEqualsWithDelta([80, 78, 45, 0, 0], array_column($byProfit, 'sales_profit'), 0.001);

        $byMargin = $this->list($user, 'sort=sales_margin&direction=desc')->json('data');
        $this->assertSame(['Cat eye', 'Round frame', 'Square frame', 'Empty', 'Low'], array_column($byMargin, 'name'));
        $this->assertEquals([80, 49.4, 48.9, 0, 0], array_column($byMargin, 'sales_margin'));
    }

    /**
     * EN: With a period, only the sales inside it count: this month Round frame sold 6.67 dozens for 158 $ and Square frame
     *     3.33 dozens (its 2 packets) for 76 $ with 36 $ profit (47.4%), and Cat eye, sold last month, sold nothing.
     * AR: ويا فترة، بس المبيعات اللي داخلها تنحسب: هالشهر الدائرية باعت 6.67 درزن بـ 158 $ والمربعة 3.33 درزن (باكيتينها)
     *     بـ 76 $ وربح 36 $ (47.4%)، وعين القطة اللي انباعت الشهر الماضي ما باعت شي.
     */
    public function test_the_period_counts_only_the_sales_inside_it(): void
    {
        $this->sales();

        $rows = collect($this->list($this->superUser(), 'sort=sold_quantity&direction=desc&filter[period]=this_month')->json('data'))->keyBy('name');

        $this->assertSame(['Round frame', 'Square frame'], $rows->keys()->take(2)->all());
        $this->assertEqualsWithDelta(6.67, $rows['Round frame']['sold_quantity'], 0.001);
        $this->assertEqualsWithDelta(158, $rows['Round frame']['sales_amount'], 0.001);
        $this->assertEqualsWithDelta(3.33, $rows['Square frame']['sold_quantity'], 0.001);
        $this->assertEqualsWithDelta(76, $rows['Square frame']['sales_amount'], 0.001);
        $this->assertEqualsWithDelta(36, $rows['Square frame']['sales_profit'], 0.001);
        $this->assertEquals(47.4, $rows['Square frame']['sales_margin']);
        $this->assertEqualsWithDelta(0, $rows['Cat eye']['sold_quantity'], 0.001);
    }

    /**
     * EN: The unsold filter keeps the items that sold nothing in the period: all the time Low and Empty; this month Cat eye too.
     * AR: فلتر الراكدة يخلي المواد اللي ما باعت شي بالفترة: بكل الوقت «Low» و«Empty»، وهالشهر عين القطة وياهن.
     */
    public function test_the_items_that_sold_nothing_in_the_period_are_found(): void
    {
        $this->sales();
        $user = $this->superUser();

        $this->assertSame(['Empty', 'Low'], array_column($this->list($user, 'filter[unsold]=1')->json('data'), 'name'));
        $this->assertSame(['Empty', 'Low', 'Cat eye'], array_column($this->list($user, 'filter[unsold]=1&filter[period]=this_month')->json('data'), 'name'));
    }

    /**
     * EN: The stock filter keeps the items out of stock (Empty), the items low on stock, under two packets left (Low, with one
     *     packet; Round frame has exactly two left, so it is not low), or the items in stock (all but Empty).
     * AR: فلتر المخزون يخلي المواد اللي خلصت («Empty»)، أو اللي مخزونها قليل، أقل من باكيتين («Low» بباكيت واحد؛ الدائرية
     *     باقي منها باكيتين بالضبط فمو قليلة)، أو المتوفرة (كلهن إلا «Empty»).
     */
    public function test_items_are_filtered_by_their_stock(): void
    {
        $this->sales();
        $user = $this->superUser();

        $this->assertSame(['Empty'], array_column($this->list($user, 'filter[stock]=out')->json('data'), 'name'));
        $this->assertSame(['Low'], array_column($this->list($user, 'filter[stock]=low')->json('data'), 'name'));
        $this->assertSame(['Low', 'Cat eye', 'Round frame', 'Square frame'], array_column($this->list($user, 'filter[stock]=available')->json('data'), 'name'));
    }

    /**
     * EN: Sorted by stock value, the item whose stock is worth the most at its cost comes first: Cat eye 100 $ (100 pieces left),
     *     Square frame 73 $, Round frame 40 $, Low 12 $, Empty 0 $.
     * AR: بالترتيب حسب قيمة المخزون، المادة اللي مخزونها يسوى أكثر بكلفته تجي أول: عين القطة 100 $ (باقي 100 قطعة)، المربعة
     *     73 $، الدائرية 40 $، «Low» ‏12 $، «Empty» ‏0 $.
     */
    public function test_items_are_sorted_by_their_stock_value(): void
    {
        $this->sales();

        $rows = $this->list($this->superUser(), 'sort=stock_value&direction=desc')->json('data');

        $this->assertSame(['Cat eye', 'Square frame', 'Round frame', 'Low', 'Empty'], array_column($rows, 'name'));
        $this->assertEqualsWithDelta([100, 73, 40, 12, 0], array_column($rows, 'stock_value'), 0.001);
    }

    /**
     * EN: A user who may not see the cost has the sold quantity and the sales, but no profit, margin, or stock value, and cannot
     *     sort by them: the list keeps its newest-first order.
     * AR: المستخدم اللي ما يكدر يشوف الكلفة عنده الكمية المباعة والمبيعات، بس بلا ربح ولا هامش ولا قيمة مخزون، وما يكدر يرتب
     *     بيهن: القائمة تبقى بترتيبها من الأحدث.
     */
    public function test_the_profit_and_the_stock_value_need_the_cost_permission(): void
    {
        $this->sales();

        $rows = $this->list($this->userWith('item.view'), 'sort=sales_profit&direction=desc')->json('data');

        $this->assertSame(['Empty', 'Low', 'Cat eye', 'Round frame', 'Square frame'], array_column($rows, 'name'));
        $this->assertEqualsWithDelta(158, $rows[3]['sales_amount'], 0.001);
        $this->assertNull($rows[3]['sales_profit'] ?? null);
        $this->assertNull($rows[3]['sales_margin'] ?? null);
        $this->assertNull($rows[3]['stock_value'] ?? null);
    }

    private function list(User $user, string $query): TestResponse
    {
        return $this->actingAs($user)->getJson("/admin-api/items?{$query}")->assertOk();
    }

    /**
     * EN: Creates the five items and sells them on the four orders above.
     * AR: ينشئ المواد الخمسة ويبيعها بالأوردرات الأربعة اللي فوك.
     */
    private function sales(): void
    {
        $square = $this->item('Square frame', 24);
        $round = $this->item('Round frame', 24);
        $catEye = $this->item('Cat eye', 60);
        Item::factory()->stocked(dozens: 1, dozenCost: 12)->create(['name' => 'Low', 'pieces_per_packet' => 12, 'sale_price' => 24, 'piece_sale_price' => 2.5]);
        Item::factory()->create(['name' => 'Empty', 'pieces_per_packet' => 12, 'sale_price' => 24, 'piece_sale_price' => 2.5]);

        $this->sell(OrderSaleType::Wholesale, [new CheckoutLine($square->id, packets: 2), new CheckoutLine($round->id, packets: 1)], '2026-12-05', 6);
        $this->sell(OrderSaleType::Retail, [new CheckoutLine($square->id, pieces: 7)], '2026-11-10', 1.5);
        $this->sell(OrderSaleType::Wholesale, [new CheckoutLine($catEye->id, packets: 1)], '2026-11-20', 0);
        $this->sell(OrderSaleType::Wholesale, [new CheckoutLine($round->id, packets: 3)], '2026-12-15', 0);
    }

    /**
     * EN: Creates an item packed 20 pieces to a packet, sold at the given price a dozen and 2.5 $ a piece, with 10 dozens in
     *     stock bought at 12 $ a dozen.
     * AR: ينشئ مادة باكيتها 20 قطعة، الدرزن ينباع بالسعر المحدد والقطعة بـ 2.5 $، وبالمخزن 10 درزن مشترية بـ 12 $ للدرزن.
     */
    private function item(string $name, float $dozenPrice): Item
    {
        return Item::factory()->stocked(dozens: 10, dozenCost: 12)->create([
            'name' => $name,
            'pieces_per_packet' => 20,
            'sale_price' => $dozenPrice,
            'piece_sale_price' => 2.5,
        ]);
    }

    /**
     * EN: Sells the lines in one cash order of its own customer through the checkout, with the order's discount in dollars.
     * AR: يبيع البنود بأوردر كاش واحد لزبون خاص بيه عن طريق الجيك اوت، ويا خصم الأوردر بالدولار.
     *
     * @param  list<CheckoutLine>  $lines
     */
    private function sell(OrderSaleType $saleType, array $lines, string $date, float $discount): void
    {
        (new Checkout)->handle(User::factory()->create(), new CheckoutData(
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
