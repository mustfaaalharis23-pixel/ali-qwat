<?php

namespace Tests\Feature\Admin\Lists;

use App\Enums\OrderPaymentType;
use App\Models\Customer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\Sales\SalesTestCase;

/**
 * The customers list is sorted by what each customer bought, how many orders it made, the profit it brought, its debt, and its
 * last purchase, and filtered by its debt, by its late weekly payments, and by how long it has not bought. What a customer
 * bought is what its orders that are not deleted came to after their discounts, inside the chosen period (all the time unless
 * one is chosen). The profit is for a user who may see the cost only.
 *
 * Today is 2026-12-20. Each order has one line of a dozen that cost 100 $, so its profit is its amount less 100 $.
 *  - Ali: 1000 $ on credit on 2026-11-10 with a weekly payment of 100 $ that was never paid (late, and 1000 $ of debt), and
 *    500 $ cash on 2026-10-01: 1500 $, 2 orders, 1300 $ profit, last bought on 2026-11-10.
 *  - Hasan: 3000 $ cash on 2026-08-01: 3000 $, 1 order, 2900 $ profit.
 *  - Zainab: 200 $ cash on each of 2026-12-10, 11, and 12: 600 $, 3 orders, 300 $ profit.
 *  - Noor: bought nothing.
 */
class CustomerListSortsAndFiltersApiTest extends SalesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00'));
    }

    /**
     * EN: Sorted by what they bought, by their orders, or by their profit, each customer comes in its place with the figure:
     *     bought Hasan 3000 $, Ali 1500 $, Zainab 600 $, Noor 0; orders Zainab 3, Ali 2, Hasan 1, Noor 0; profit Hasan 2900 $,
     *     Ali 1300 $, Zainab 300 $, Noor 0.
     * AR: بالترتيب حسب شكد اشتروا، أو عدد أوردراتهم، أو ربحهم، كل زبون يجي بمكانه ويا رقمه: الشراء حسن 3000 $، علي 1500 $،
     *     زينب 600 $، نور 0؛ الأوردرات زينب 3، علي 2، حسن 1، نور 0؛ الربح حسن 2900 $، علي 1300 $، زينب 300 $، نور 0.
     */
    public function test_customers_are_sorted_by_what_they_bought_their_orders_and_their_profit(): void
    {
        $this->customers();
        $user = $this->superUser();

        $byAmount = $this->list($user, 'sort=purchases_amount&direction=desc')->json('data');
        $this->assertSame(['Hasan', 'Ali', 'Zainab', 'Noor'], array_column($byAmount, 'name'));
        $this->assertEqualsWithDelta([3000, 1500, 600, 0], array_column($byAmount, 'purchases_amount'), 0.001);

        $byOrders = $this->list($user, 'sort=orders_count&direction=desc')->json('data');
        $this->assertSame(['Zainab', 'Ali', 'Hasan', 'Noor'], array_column($byOrders, 'name'));
        $this->assertSame([3, 2, 1, 0], array_column($byOrders, 'orders_count'));

        $byProfit = $this->list($user, 'sort=purchases_profit&direction=desc')->json('data');
        $this->assertSame(['Hasan', 'Ali', 'Zainab', 'Noor'], array_column($byProfit, 'name'));
        $this->assertEqualsWithDelta([2900, 1300, 300, 0], array_column($byProfit, 'purchases_profit'), 0.001);
    }

    /**
     * EN: Sorted by the last purchase, the customer who bought most recently comes first and the one who never bought last:
     *     Zainab (2026-12-12), Ali (2026-11-10), Hasan (2026-08-01), Noor.
     * AR: بالترتيب حسب آخر شراء، الزبون اللي اشترى أقرب وكت يجي أول، واللي ما اشترى أبد يجي آخر: زينب (2026-12-12)، علي
     *     (2026-11-10)، حسن (2026-08-01)، نور.
     */
    public function test_customers_are_sorted_by_their_last_purchase(): void
    {
        $this->customers();

        $rows = $this->list($this->superUser(), 'sort=last_order_date&direction=desc')->json('data');

        $this->assertSame(['Zainab', 'Ali', 'Hasan', 'Noor'], array_column($rows, 'name'));
        $this->assertSame(['2026-12-12', '2026-11-10', '2026-08-01', null], array_column($rows, 'last_order_date'));
    }

    /**
     * EN: With a period, only the orders inside it count: this month Zainab bought 600 $ on 3 orders and the others nothing.
     * AR: ويا فترة، بس الأوردرات اللي داخلها تنحسب: هالشهر زينب اشترت بـ 600 $ بـ 3 أوردرات والباقين ولا شي.
     */
    public function test_the_period_counts_only_the_orders_inside_it(): void
    {
        $this->customers();

        $rows = collect($this->list($this->superUser(), 'sort=purchases_amount&direction=desc&filter[period]=this_month')->json('data'))->keyBy('name');

        $this->assertSame('Zainab', $rows->keys()->first());
        $this->assertEqualsWithDelta(600, $rows['Zainab']['purchases_amount'], 0.001);
        $this->assertSame(3, $rows['Zainab']['orders_count']);
        $this->assertEqualsWithDelta(0, $rows['Hasan']['purchases_amount'], 0.001);
        $this->assertSame(0, $rows['Ali']['orders_count']);
    }

    /**
     * EN: The debt filter keeps the customers who owe (Ali) or the ones who owe nothing (Hasan, Zainab, Noor), and the late
     *     filter the customers whose weekly payments are late (Ali).
     * AR: فلتر الدين يخلي الزبائن اللي عليهم دين (علي) أو اللي ما عليهم شي (حسن، زينب، نور)، وفلتر المتأخرين يخلي الزبائن
     *     اللي أقساطهم الأسبوعية متأخرة (علي).
     */
    public function test_customers_are_filtered_by_their_debt_and_their_late_weekly_payments(): void
    {
        $this->customers();
        $user = $this->superUser();

        $this->assertSame(['Ali'], array_column($this->list($user, 'filter[debt]=with')->json('data'), 'name'));
        $this->assertSame(['Hasan', 'Zainab', 'Noor'], array_column($this->list($user, 'filter[debt]=without')->json('data'), 'name'));
        $this->assertSame(['Ali'], array_column($this->list($user, 'filter[late]=1')->json('data'), 'name'));
    }

    /**
     * EN: The inactive filter keeps the customers who bought before but not in the last 30, 60, or 90 days: 30 days Ali (last
     *     bought 40 days ago) and Hasan; 60 and 90 days Hasan only. Noor, who never bought, is not one of them.
     * AR: فلتر «ما اشترى من» يخلي الزبائن اللي اشتروا قبل بس ما اشتروا آخر 30 أو 60 أو 90 يوم: 30 يوم علي (آخر شراء قبل 40
     *     يوم) وحسن؛ 60 و90 يوم حسن بس. نور اللي ما اشترى أبد مو منهم.
     */
    public function test_customers_who_have_not_bought_for_a_while_are_found(): void
    {
        $this->customers();
        $user = $this->superUser();

        $this->assertSame(['Ali', 'Hasan'], array_column($this->list($user, 'filter[inactive]=30')->json('data'), 'name'));
        $this->assertSame(['Hasan'], array_column($this->list($user, 'filter[inactive]=60')->json('data'), 'name'));
        $this->assertSame(['Hasan'], array_column($this->list($user, 'filter[inactive]=90')->json('data'), 'name'));
    }

    /**
     * EN: A user who may not see the cost has what the customers bought but not their profit, and cannot sort by it: the list
     *     keeps its order by number, newest first as asked.
     * AR: المستخدم اللي ما يكدر يشوف الكلفة عنده شكد اشتروا الزبائن بس مو ربحهم، وما يكدر يرتب بيه: القائمة تبقى بترتيبها
     *     بالرقم، من الأحدث مثل ما انطلب.
     */
    public function test_the_profit_needs_the_cost_permission(): void
    {
        $this->customers();

        $rows = $this->list($this->userWith('customer.view'), 'sort=purchases_profit&direction=desc')->json('data');

        $this->assertSame(['Noor', 'Zainab', 'Hasan', 'Ali'], array_column($rows, 'name'));
        $this->assertEqualsWithDelta(1500, $rows[3]['purchases_amount'], 0.001);
        $this->assertNull($rows[3]['purchases_profit'] ?? null);
    }

    private function list(User $user, string $query): TestResponse
    {
        return $this->actingAs($user)->getJson("/admin-api/customers?{$query}")->assertOk();
    }

    /**
     * EN: Creates the four customers and their orders above.
     * AR: ينشئ الزبائن الأربعة وأوردراتهم اللي فوك.
     */
    private function customers(): void
    {
        $ali = Customer::factory()->create(['name' => 'Ali']);
        $hasan = Customer::factory()->create(['name' => 'Hasan']);
        $zainab = Customer::factory()->create(['name' => 'Zainab']);
        Customer::factory()->create(['name' => 'Noor']);

        $this->order($ali, 1000, OrderPaymentType::Postpaid, '2026-11-10', ['weekly_payment' => 100]);
        $this->order($ali, 500, OrderPaymentType::Cash, '2026-10-01');
        $this->order($hasan, 3000, OrderPaymentType::Cash, '2026-08-01');

        foreach (['2026-12-10', '2026-12-11', '2026-12-12'] as $date) {
            $this->order($zainab, 200, OrderPaymentType::Cash, $date);
        }
    }
}
