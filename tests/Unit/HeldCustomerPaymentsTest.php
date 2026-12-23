<?php

namespace Tests\Unit;

use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Invoices\TransferCashierMoney;
use App\Metrics\CompanyValue;
use App\Metrics\Period;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\CustomerPaymentOrder;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SpecificDescription;
use App\Models\User;
use App\Orders\Checkout\Checkout;
use App\Orders\Checkout\CheckoutData;
use App\Orders\Checkout\CheckoutLine;
use App\Orders\PayCustomerDebt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HeldCustomerPaymentsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * EN: A payment takes the amount off the customer's debt and out of the postpaid box at once, so the two stay equal, but
     *     the money does not reach the accountant's box: it is held on the user who recorded it, and no invoice is saved yet.
     *     Ahmed owes 1,000 and pays 400 to the cashier: he owes 600, the postpaid box is 600, the accountant's box is 0,
     *     and 400 $ are on the cashier.
     * AR: التسديد ينقص المبلغ من دين الزبون ومن صندوق الآجل بنفس اللحظة، فالثنين يبقون متساويين، بس الفلوس ما توصل
     *     لصندوق المحاسب: تبقى معلقة على اليوزر اللي سجّل التسديد، وما تنحفظ أي فاتورة هسه.
     *     أحمد عليه 1,000 ويسدد 400 للكاشير: يبقى عليه 600، وصندوق الآجل 600، وصندوق المحاسب 0،
     *     و400 $ معلقة على الكاشير.
     */
    public function test_a_payment_is_held_on_who_recorded_it_and_does_not_reach_the_accountant(): void
    {
        $cashier = $this->cashier();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);

        $payment = $this->pay($cashier, $customer, 400);

        $this->assertSame($cashier->id, $payment->fresh()->holder_id);
        $this->assertNull($payment->fresh()->invoice_id);
        $this->assertSame(0, Invoice::query()->revenues()->count());
        $this->assertEquals(600, $customer->debt());
        $this->assertEquals(600, Order::boxBalance(OrderPaymentType::Postpaid, $this->allTime()));
        $this->assertEquals(0, Invoice::accountantBalance($this->allTime()));
        $this->assertEquals(400, (new TransferCashierMoney)->dollarsOn($cashier));
        $this->assertEquals(400, CustomerPayment::heldBalance($this->allTime()));
    }

    /**
     * EN: Each user holds the payments they recorded themselves: 300 $ recorded by one cashier and 200 $ by another
     *     are 300 $ on the first and 200 $ on the second, 500 $ held in all.
     * AR: كل يوزر تتعلق عليه التسديدات اللي سجّلها هو بنفسه: 300 $ سجّلها كاشير و200 $ سجّلها كاشير ثاني
     *     يعني 300 $ على الأول و200 $ على الثاني، و500 $ معلقة بالمجموع.
     */
    public function test_each_user_holds_the_payments_they_recorded(): void
    {
        $first = $this->cashier();
        $second = $this->cashier();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);

        $this->pay($first, $customer, 300);
        $this->pay($second, $customer, 200);

        $transfer = new TransferCashierMoney;
        $this->assertEquals(300, $transfer->dollarsOn($first));
        $this->assertEquals(200, $transfer->dollarsOn($second));
        $this->assertEquals(500, CustomerPayment::heldBalance($this->allTime()));
    }

    /**
     * EN: The down payment taken with a postpaid sale is held on the seller like any payment: a sale of 1,000 with 300 down
     *     leaves 700 owed and 700 in the postpaid box, the accountant's box stays at 0, and 300 $ are on the seller.
     * AR: الدفعة الأولى اللي تنأخذ ويا البيعة الآجلة تتعلق على البيّاع مثل أي تسديد: بيعة بـ 1,000 دفعتها الأولى 300
     *     يبقى عليها 700 وصندوق الآجل 700، وصندوق المحاسب يبقى 0، و300 $ معلقة على البيّاع.
     */
    public function test_a_down_payment_is_held_on_the_seller(): void
    {
        $seller = $this->cashier();
        $customer = Customer::factory()->create();

        $this->postpaidSale($seller, $customer, total: 1000, downPayment: 300);

        $this->assertEquals(700, $customer->debt());
        $this->assertEquals(700, Order::boxBalance(OrderPaymentType::Postpaid, $this->allTime()));
        $this->assertEquals(0, Invoice::accountantBalance($this->allTime()));
        $this->assertEquals(300, (new TransferCashierMoney)->dollarsOn($seller));
    }

    /**
     * EN: A held payment only moves money from the customer's debt to the hand of who took it, so the company is worth the same
     *     before and after it, and the held money is a part of the company value of its own.
     * AR: التسديد المعلق بس ينقل الفلوس من دين الزبون لإيد اللي استلمها، فقيمة الشركة نفسها قبله وبعده،
     *     والفلوس المعلقة جزء من قيمة الشركة بروحها.
     */
    public function test_a_held_payment_keeps_the_company_value(): void
    {
        $cashier = $this->cashier();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $before = CompanyValue::at($this->endOfTheYear());

        $this->pay($cashier, $customer, 400);

        $after = CompanyValue::at($this->endOfTheYear());
        $this->assertEqualsWithDelta($before->total(), $after->total(), 0.005);
        $this->assertEquals(400, $after->heldPaymentsBox);
        $this->assertEquals(600, $after->postpaidSalesBox);
    }

    /**
     * EN: The transfer moves the held dollars to the accountant's box as they are, with no exchange: one input invoice on the holder
     *     with a line of 400 $ under the postpaid transfer description. Nothing is held on the cashier any more, the payment
     *     keeps the transfer that moved it, the postpaid box still equals the debts, and the company value does not move.
     * AR: التحويل ينقل الدولارات المعلقة لصندوق المحاسب مثل ما هي، بلا صرف: فاتورة داخل وحدة على اللي ماسكها
     *     بيها بند 400 $ تحت وصف تحويل الآجل. ما يبقى شي معلق على الكاشير، والتسديد يحفظ التحويل اللي نقله،
     *     وصندوق الآجل يبقى يساوي الديون، وقيمة الشركة ما تتحرك.
     */
    public function test_the_transfer_moves_the_held_dollars_to_the_accountant_as_they_are(): void
    {
        $cashier = $this->cashier();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $payment = $this->pay($cashier, $customer, 400);
        $before = CompanyValue::at($this->endOfTheYear());

        $invoice = $this->transfer($cashier);

        $this->assertSame(InvoiceType::Input, $invoice->type);
        $this->assertSame($cashier->id, $invoice->cashier_id);
        $this->assertEquals(400, $invoice->amount);
        $this->assertSame([[SpecificDescription::forTransfer(OrderPaymentType::Postpaid)->id, 400.0]], $this->linesOf($invoice));
        $this->assertSame($invoice->id, $payment->fresh()->transfer_invoice_id);
        $this->assertEquals(0, (new TransferCashierMoney)->dollarsOn($cashier));
        $this->assertEquals(400, Invoice::accountantBalance($this->allTime()));
        $this->assertEquals(600, Order::boxBalance(OrderPaymentType::Postpaid, $this->allTime()));
        $this->assertEquals(600, $customer->debt());
        $this->assertEqualsWithDelta($before->total(), CompanyValue::at($this->endOfTheYear())->total(), 0.005);
    }

    /**
     * EN: One transfer moves everything on the cashier: the dinars of the cash sales, changed into the dollars typed, and the held
     *     dollars as they are. 170,000 dinars sold for 100 $ and changed into 103.03 $, and 400 $ of a payment, are one invoice
     *     with a cash transfer line of 100 $, an exchange difference line of 3.03 $, and a postpaid transfer line of 400 $.
     *     Nothing is left on the cashier, and the accountant's box gets 503.03 $.
     * AR: تحويل واحد ينقل كلشي على الكاشير: دينار مبيعات الكاش، متصرّف بالدولار اللي ينكتب، والدولارات المعلقة
     *     مثل ما هي. 170,000 دينار انباعت بـ 100 $ وتصرّفت بـ 103.03 $، و400 $ من تسديد، يعني فاتورة وحدة
     *     بيها بند تحويل كاش 100 $، وبند فرق صرف 3.03 $، وبند تحويل آجل 400 $.
     *     ما يبقى شي على الكاشير، وصندوق المحاسب ياخذ 503.03 $.
     */
    public function test_one_transfer_moves_the_dinars_and_the_held_dollars_together(): void
    {
        $cashier = $this->cashier();
        $this->cashSale($cashier, dozenPrice: 100, rate: 170);
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $this->pay($cashier, $customer, 400);

        $invoice = $this->transfer($cashier, dollars: 103.03);

        $this->assertSame([
            [SpecificDescription::forTransfer(OrderPaymentType::Cash)->id, 100.0],
            [SpecificDescription::forExchangeDifference()->id, 3.03],
            [SpecificDescription::forTransfer(OrderPaymentType::Postpaid)->id, 400.0],
        ], $this->linesOf($invoice));
        $this->assertSame(1, Invoice::query()->revenues()->count());

        $transfer = new TransferCashierMoney;
        $this->assertSame(0.0, $transfer->dinarsOn($cashier));
        $this->assertEquals(0, $transfer->dollarsOn($cashier));
        $this->assertEqualsWithDelta(503.03, Invoice::accountantBalance($this->allTime()), 0.0001);
    }

    /**
     * EN: A transfer from someone holding neither dinars nor dollars is rejected, and nothing is saved.
     * AR: التحويل من شخص ما عليه لا دينار ولا دولار ينرفض، وما ينحفظ شي.
     */
    public function test_a_transfer_with_nothing_held_is_rejected(): void
    {
        $cashier = $this->cashier();

        $this->assertTransferIsRejected($cashier, dollars: null);
    }

    /**
     * EN: Dinars are on the cashier, so the dollars they were changed into must be typed: without them the transfer is rejected,
     *     even when dollars are held too, and nothing is saved.
     * AR: إذا على الكاشير دينار، لازم ينكتب الدولار اللي تصرّف بيه: بدونه التحويل ينرفض،
     *     حتى لو عليه دولارات معلقة هم، وما ينحفظ شي.
     */
    public function test_dinars_on_the_cashier_need_the_dollars_they_were_changed_into(): void
    {
        $cashier = $this->cashier();
        $this->cashSale($cashier, dozenPrice: 100, rate: 170);
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $this->pay($cashier, $customer, 400);

        $this->assertTransferIsRejected($cashier, dollars: null);
        $this->assertEquals(400, (new TransferCashierMoney)->dollarsOn($cashier));
    }

    /**
     * EN: Deleting a held payment gives the customer the debt back and takes the money off the one holding it,
     *     and the accountant's box does not move.
     * AR: حذف تسديد معلق يرجّع الدين على الزبون ويشيل الفلوس من اللي ماسكها،
     *     وصندوق المحاسب ما يتحرك.
     */
    public function test_deleting_a_held_payment_gives_the_debt_back(): void
    {
        $cashier = $this->cashier();
        $customer = Customer::factory()->create();
        $order = $this->order($customer, 1000);
        $payment = $this->pay($cashier, $customer, 400);

        $payment->delete();

        $this->assertSoftDeleted($payment);
        $this->assertSame(0, CustomerPaymentOrder::query()->count());
        $this->assertEquals(1000, $order->fresh()->remaining);
        $this->assertEquals(1000, Order::boxBalance(OrderPaymentType::Postpaid, $this->allTime()));
        $this->assertEquals(0, (new TransferCashierMoney)->dollarsOn($cashier));
        $this->assertEquals(0, Invoice::accountantBalance($this->allTime()));
    }

    /**
     * EN: A payment whose money was transferred to the accountant cannot be deleted, so nobody's balance goes below zero:
     *     the deletion is rejected, and the payment and what it paid stay.
     * AR: التسديد اللي انحوّلت فلوسه للمحاسب ما ينحذف، حتى ما يصير حساب أي أحد بالسالب:
     *     الحذف ينرفض، والتسديد واللي سدده يبقون.
     */
    public function test_a_transferred_payment_cannot_be_deleted(): void
    {
        $cashier = $this->cashier();
        $customer = Customer::factory()->create();
        $order = $this->order($customer, 1000);
        $payment = $this->pay($cashier, $customer, 400);
        $this->transfer($cashier);

        try {
            $payment->fresh()->delete();
            $this->fail('A payment whose money was transferred must not be deleted.');
        } catch (ValidationException) {
            //
        }

        $this->assertNotSoftDeleted($payment);
        $this->assertEquals(600, $order->fresh()->remaining);
        $this->assertEquals(400, Invoice::accountantBalance($this->allTime()));
    }

    /**
     * EN: Deleting the transfer puts the dollars back on the one who held them and takes them out of the accountant's box,
     *     and the payment can then be deleted again.
     * AR: حذف التحويل يرجّع الدولارات على اللي چان ماسكها ويطلّعها من صندوق المحاسب،
     *     وبعدها التسديد يرجع ينحذف عادي.
     */
    public function test_deleting_the_transfer_holds_the_dollars_again(): void
    {
        $cashier = $this->cashier();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $payment = $this->pay($cashier, $customer, 400);
        $invoice = $this->transfer($cashier);

        $invoice->delete();

        $this->assertEquals(400, (new TransferCashierMoney)->dollarsOn($cashier));
        $this->assertEquals(0, Invoice::accountantBalance($this->allTime()));
        $this->assertEquals(600, Order::boxBalance(OrderPaymentType::Postpaid, $this->allTime()));

        $payment->fresh()->delete();

        $this->assertSoftDeleted($payment);
        $this->assertEquals(1000, $customer->debt());
    }

    /**
     * EN: Transferring one cashier moves only what is on them: the other cashier's held payments stay on the other cashier.
     * AR: تحويل كاشير ينقل بس اللي عليه هو: التسديدات المعلقة على الكاشير الثاني تبقى عليه.
     */
    public function test_a_transfer_moves_only_what_is_on_its_cashier(): void
    {
        $first = $this->cashier();
        $second = $this->cashier();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $this->pay($first, $customer, 300);
        $this->pay($second, $customer, 200);

        $this->transfer($first);

        $transfer = new TransferCashierMoney;
        $this->assertEquals(0, $transfer->dollarsOn($first));
        $this->assertEquals(200, $transfer->dollarsOn($second));
        $this->assertEquals(300, Invoice::accountantBalance($this->allTime()));
    }

    /**
     * EN: The payments recorded before this change stay as they were: their money already reached the accountant through their own
     *     invoice, so nothing is held for them, their invoice cannot be deleted on its own, and deleting the payment still deletes
     *     its invoice and takes the money out of the accountant's box.
     * AR: التسديدات اللي انسجلت قبل هذا التغيير تبقى مثل ما چانت: فلوسها وصلت للمحاسب أصلاً بفاتورتها الخاصة،
     *     فما معلق عليها شي، وفاتورتها ما تنحذف لوحدها، وحذف التسديد نفسه يبقى يحذف فاتورته ويطلّع فلوسه من صندوق المحاسب.
     */
    public function test_payments_recorded_before_stay_with_the_accountant(): void
    {
        $recorder = $this->cashier();
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $payment = $this->oldPayment($recorder, $customer, 400);

        $this->assertEquals(0, (new TransferCashierMoney)->dollarsOn($recorder));
        $this->assertEquals(0, CustomerPayment::heldBalance($this->allTime()));
        $this->assertEquals(400, Invoice::accountantBalance($this->allTime()));
        $this->assertEquals(600, Order::boxBalance(OrderPaymentType::Postpaid, $this->allTime()));

        try {
            $payment->invoice->delete();
            $this->fail('The invoice of a payment must not be deleted on its own.');
        } catch (ValidationException) {
            //
        }

        $payment->delete();

        $this->assertSoftDeleted($payment->invoice);
        $this->assertEquals(0, Invoice::accountantBalance($this->allTime()));
        $this->assertEquals(1000, Order::boxBalance(OrderPaymentType::Postpaid, $this->allTime()));
    }

    /**
     * EN: The transfer card lists anyone who holds dollars of payments, even a user who is not a cashier and sold nothing in cash.
     * AR: بطاقة التحويل تعرض أي أحد عليه دولارات تسديد، حتى اليوزر اللي مو كاشير وما باع شي كاش.
     */
    public function test_the_transfer_card_lists_anyone_holding_dollars(): void
    {
        $manager = User::factory()->create(['is_super' => true, 'is_cashier' => false]);
        $idle = User::factory()->create(['is_cashier' => false]);
        $customer = Customer::factory()->create();
        $this->order($customer, 1000);
        $this->pay($manager, $customer, 250);

        $holders = (new TransferCashierMoney)->holders()->pluck('id');

        $this->assertContains($manager->id, $holders);
        $this->assertNotContains($idle->id, $holders);
    }

    /**
     * EN: Tries to transfer what is on the cashier and makes sure it is rejected and saves no invoice.
     * AR: يحاول يحوّل اللي على الكاشير ويتأكد إن التحويل ينرفض وما يحفظ أي فاتورة.
     */
    private function assertTransferIsRejected(User $cashier, ?float $dollars): void
    {
        try {
            $this->transfer($cashier, $dollars);
            $this->fail('The transfer must be rejected.');
        } catch (ValidationException) {
            //
        }

        $this->assertSame(0, Invoice::query()->revenues()->count());
    }

    /**
     * EN: Moves everything on the cashier to the accountant on 2026-12-20, the dinars changed into the given dollars, and returns the invoice fresh.
     * AR: ينقل كلشي على الكاشير للمحاسب بتاريخ 2026-12-20، والدينار متصرّف بالدولار المحدد، ويرجع الفاتورة fresh.
     */
    private function transfer(User $cashier, ?float $dollars = null): Invoice
    {
        return (new TransferCashierMoney)->handle(User::factory()->create(['is_super' => true]), $cashier, $dollars, '2026-12-20')->fresh();
    }

    /**
     * EN: Records a payment of the amount for the customer by the given user on 2026-12-10, and returns it.
     * AR: يسجل تسديد بالمبلغ للزبون باليوزر المحدد بتاريخ 2026-12-10، ويرجعه.
     */
    private function pay(User $recorder, Customer $customer, float $amount): CustomerPayment
    {
        return (new PayCustomerDebt)->handle($recorder, $customer, $amount, '2026-12-10');
    }

    /**
     * EN: A payment as the ones recorded before this change were saved: its own input invoice with one line under the postpaid
     *     transfer description, the money already with the accountant, and no one holding it.
     * AR: تسديد مثل ما چانت تنحفظ التسديدات قبل هذا التغيير: فاتورة داخل خاصة بيه ببند واحد تحت وصف تحويل الآجل،
     *     والفلوس عند المحاسب أصلاً، وما أحد ماسكها.
     */
    private function oldPayment(User $recorder, Customer $customer, float $amount): CustomerPayment
    {
        $description = SpecificDescription::forTransfer(OrderPaymentType::Postpaid);
        $invoice = Invoice::create([
            'name' => "{$description->name} - {$customer->name}",
            'type' => $description->generalDescription->type,
            'general_description_id' => $description->general_description_id,
            'user_id' => $recorder->id,
            'date' => '2026-11-10',
            'images' => [],
        ]);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'specific_description_id' => $description->id, 'price' => $amount]);

        $payment = CustomerPayment::create([
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'user_id' => $recorder->id,
            'amount' => $amount,
            'date' => '2026-11-10',
        ]);

        $order = Order::query()->where('customer_id', $customer->id)->firstOrFail();
        CustomerPaymentOrder::create(['customer_payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => $amount]);

        return $payment;
    }

    /**
     * EN: Creates a postpaid order of the customer dated 2026-12-01, with one line of the given amount and nothing paid on it.
     * AR: ينشئ أوردر آجل للزبون بتاريخ 2026-12-01، ببند واحد بالمبلغ المحدد وما مدفوع عليه شي.
     */
    private function order(Customer $customer, float $amount): Order
    {
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_type' => OrderPaymentType::Postpaid,
            'date' => '2026-12-01',
        ]);

        OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => 1, 'price' => $amount]);

        return $order->fresh();
    }

    /**
     * EN: Sells one item of the total to the customer on credit through the checkout, with the given down payment, by the seller.
     * AR: يبيع مادة وحدة بالمجموع للزبون آجل عن طريق الـ checkout، بالدفعة الأولى المحددة، والبيّاع هو اليوزر المحدد.
     */
    private function postpaidSale(User $seller, Customer $customer, float $total, float $downPayment): Order
    {
        $item = Item::factory()->stocked()->create(['sale_price' => $total]);

        return (new Checkout)->handle($seller, new CheckoutData(
            customerId: $customer->id,
            paymentType: OrderPaymentType::Postpaid,
            date: '2026-12-05',
            lines: [new CheckoutLine($item->id, quantity: 1)],
            downPayment: $downPayment,
        ));
    }

    /**
     * EN: Sells one packet of a dozen in cash by the cashier, at the given price of a dozen and dinar rate.
     * AR: يبيع باكيت واحد بيه درزن كاش بالكاشير، بسعر الدرزن وسعر الدينار المحددين.
     */
    private function cashSale(User $cashier, float $dozenPrice, float $rate): Order
    {
        $item = Item::factory()->stocked(100, 0.5)->create(['sale_price' => $dozenPrice, 'pieces_per_packet' => 12]);

        return (new Checkout)->handle($cashier, new CheckoutData(
            customerId: Customer::factory()->create()->id,
            paymentType: OrderPaymentType::Cash,
            date: '2026-12-05',
            lines: [new CheckoutLine($item->id, packets: 1)],
            dinarRate: $rate,
        ));
    }

    /**
     * EN: The invoice's lines in order, each as its description and its price.
     * AR: بنود الفاتورة بالترتيب، كل بند بوصفه وسعره.
     *
     * @return list<array{int, float}>
     */
    private function linesOf(Invoice $invoice): array
    {
        return $invoice->items()->orderBy('id')->get()
            ->map(fn (InvoiceItem $line): array => [$line->specific_description_id, $line->price])
            ->all();
    }

    /**
     * EN: A cashier who may record payments and sell.
     * AR: كاشير يگدر يسجل تسديدات ويبيع.
     */
    private function cashier(): User
    {
        return User::factory()->cashier()->create(['is_super' => true]);
    }

    /**
     * EN: The end of 2026, after every date of these tests.
     * AR: نهاية سنة 2026، بعد كل تواريخ هذه الاختبارات.
     */
    private function endOfTheYear(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-31 23:59:59');
    }

    /**
     * EN: A period of every date.
     * AR: فترة تشمل كل التواريخ.
     */
    private function allTime(): Period
    {
        return new Period(null, null);
    }
}
