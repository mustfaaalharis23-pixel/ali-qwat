<?php

namespace Tests\Feature\Admin\Sales;

use App\Enums\OrderPaymentType;
use App\Invoices\TransferCashierMoney;
use App\Metrics\Period;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\User;
use App\Orders\Checkout\Checkout;
use App\Orders\Checkout\CheckoutData;
use App\Orders\Checkout\CheckoutLine;
use App\Orders\PayCustomerDebt;

class HeldPaymentsApiTest extends SalesTestCase
{
    /**
     * EN: The transfer card shows, for each holder, the dollars held on them and what they are: 400 $ of one payment
     *     and 300 $ of one down payment are 700 $ held, beside the dinars of their cash sales.
     * AR: بطاقة التحويل تعرض لكل واحد الدولارات المعلقة عليه وشنو هي: 400 $ من تسديد واحد
     *     و300 $ من دفعة أولى وحدة يعني 700 $ معلقة، جنب دينار مبيعات الكاش مالته.
     */
    public function test_the_transfer_card_shows_the_dollars_held_on_each_holder(): void
    {
        $cashier = $this->cashierWhoPays();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        (new PayCustomerDebt)->handle($cashier, $customer, 400, '2026-12-10');
        $this->postpaidSale($cashier, total: 1000, downPayment: 300);

        $holder = collect($this->actingAs($this->superUser())->getJson('/admin-api/dashboard/cashiers')->assertOk()->json('cashiers'))
            ->firstWhere('id', $cashier->id);

        $this->assertEquals(700, $holder['dollars']);
        $this->assertEquals(['amount' => 400, 'count' => 1], $holder['payments']);
        $this->assertEquals(['amount' => 300, 'count' => 1], $holder['down_payments']);
        $this->assertEquals(0, $holder['dinars']);
    }

    /**
     * EN: Someone holding only dollars is transferred without typing any dollars, since there are no dinars to change:
     *     the 400 $ reach the accountant's box and nothing is held on them any more.
     * AR: اللي عليه دولارات بس ينحوّل بدون ما ينكتب أي دولار، لأن ماكو دينار ينصرف:
     *     الـ 400 $ توصل لصندوق المحاسب وما يبقى شي معلق عليه.
     */
    public function test_dollars_only_are_transferred_without_typing_dollars(): void
    {
        $cashier = $this->cashierWhoPays();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        (new PayCustomerDebt)->handle($cashier, $customer, 400, '2026-12-10');

        $this->actingAs($this->superUser())->postJson('/admin-api/dashboard/cashiers/transfer', ['cashier_id' => $cashier->id])->assertOk();

        $this->assertEquals(400, Invoice::accountantBalance(new Period(null, null)));
        $this->assertEquals(0, (new TransferCashierMoney)->dollarsOn($cashier));
    }

    /**
     * EN: Someone holding dinars needs the dollars they were changed into: without them the transfer is refused on the dollars field.
     * AR: اللي عليه دينار يحتاج الدولار اللي تصرّف بيه: بدونه التحويل ينرفض على حقل الدولار.
     */
    public function test_dinars_need_the_dollars_typed(): void
    {
        $cashier = $this->cashierWhoPays();
        $item = Item::factory()->stocked(100, 0.5)->create(['sale_price' => 100, 'pieces_per_packet' => 12]);
        (new Checkout)->handle($cashier, new CheckoutData(
            customerId: Customer::factory()->create()->id,
            paymentType: OrderPaymentType::Cash,
            date: '2026-12-05',
            lines: [new CheckoutLine($item->id, packets: 1)],
            dinarRate: 170,
        ));

        $this->actingAs($this->superUser())->postJson('/admin-api/dashboard/cashiers/transfer', ['cashier_id' => $cashier->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('dollars');

        $this->assertSame(0, Invoice::query()->revenues()->count());
    }

    /**
     * EN: The payments list says who holds each payment's money while it is held, and nobody once it was transferred.
     * AR: قائمة التسديدات تبين منو ماسك فلوس كل تسديد طول ما هي معلقة، وما أحد بعد ما تنحوّل.
     */
    public function test_the_payments_list_says_who_holds_the_money(): void
    {
        $cashier = $this->cashierWhoPays(['name' => 'Zaid']);
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $payment = (new PayCustomerDebt)->handle($cashier, $customer, 400, '2026-12-10');
        $this->actingAs($this->superUser());

        $this->getJson('/admin-api/customer-payments')->assertOk()->assertJsonPath('data.0.held_by', 'Zaid');

        (new TransferCashierMoney)->handle($this->superUser(), $cashier, null, '2026-12-20');

        $this->getJson('/admin-api/customer-payments')->assertOk()->assertJsonPath('data.0.held_by', null);
        $this->assertNotNull($payment->fresh()->transfer_invoice_id);
    }

    /**
     * EN: Deleting a payment through the API works while its money is held, and is refused once its money was transferred.
     * AR: حذف التسديد من الـ API يصير طول ما فلوسه معلقة، وينرفض بعد ما تنحوّل فلوسه.
     */
    public function test_a_payment_is_deleted_only_while_its_money_is_held(): void
    {
        $cashier = $this->cashierWhoPays();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $held = (new PayCustomerDebt)->handle($cashier, $customer, 100, '2026-12-10');
        $transferred = (new PayCustomerDebt)->handle($cashier, $customer, 200, '2026-12-11');
        $this->actingAs($this->superUser());

        $this->deleteJson("/admin-api/customer-payments/{$held->id}")->assertNoContent();

        (new TransferCashierMoney)->handle($this->superUser(), $cashier, null, '2026-12-20');

        $this->deleteJson("/admin-api/customer-payments/{$transferred->id}")->assertUnprocessable();
        $this->assertNotSoftDeleted($transferred);
    }

    /**
     * EN: The financial dashboard has a card of the payments held on the people who took them, 400 $ here.
     * AR: اللوحة المالية بيها بطاقة للتسديدات المعلقة على اللي استلموها، هنا 400 $.
     */
    public function test_the_financial_dashboard_shows_the_held_payments(): void
    {
        $cashier = $this->cashierWhoPays();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        (new PayCustomerDebt)->handle($cashier, $customer, 400, '2026-12-10');
        $this->actingAs($this->superUser());

        $this->assertContains('held_payments_box', $this->getJson('/admin-api/dashboard/financial')->assertOk()->json('cards'));
        $this->getJson('/admin-api/dashboard/metrics/held_payments_box')->assertOk()->assertJsonPath('value.raw', 400);
        $this->assertEquals(400, CustomerPayment::heldBalance(new Period(null, null)));
    }

    /**
     * EN: A cashier who may record payments and sell.
     * AR: كاشير يگدر يسجل تسديدات ويبيع.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function cashierWhoPays(array $attributes = []): User
    {
        return User::factory()->cashier()->create(['is_super' => true, 'is_active' => true, ...$attributes]);
    }

    /**
     * EN: Sells one item of the total on credit through the checkout by the seller, with the given down payment.
     * AR: يبيع مادة وحدة بالمجموع آجل عن طريق الـ checkout بالبيّاع، بالدفعة الأولى المحددة.
     */
    private function postpaidSale(User $seller, float $total, float $downPayment): void
    {
        $item = Item::factory()->stocked()->create(['sale_price' => $total]);

        (new Checkout)->handle($seller, new CheckoutData(
            customerId: Customer::factory()->create()->id,
            paymentType: OrderPaymentType::Postpaid,
            date: '2026-12-05',
            lines: [new CheckoutLine($item->id, quantity: 1)],
            downPayment: $downPayment,
        ));
    }
}
