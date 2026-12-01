<?php

namespace Tests\Unit;

use App\Enums\OrderPaymentType;
use App\Invoices\TransferCashierMoney;
use App\Metrics\Period;
use App\Metrics\ProfitAndLoss;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Order;
use App\Models\SpecificDescription;
use App\Models\User;
use App\Orders\Checkout\Checkout;
use App\Orders\Checkout\CheckoutCart;
use App\Orders\Checkout\CheckoutData;
use App\Orders\Checkout\CheckoutLine;
use App\Orders\UpdateOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A sale is kept in dollars, and it also keeps the dollar rate in dinars of its day, written the way the market writes it:
 * 170 means 100 $ = 170,000 dinars. The customer of a cash sale pays dinars, so the money on a cashier is in dinars.
 * When it is moved to the accountant, all of it is moved, the dollars it was changed into are typed, and what they are above
 * or below what the sales were worth in dollars is saved on the same invoice as an exchange difference.
 */
class DinarSalesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * EN: A sale keeps its dollar rate and is priced in dinars, and its dollars come from its dinars: one dozen at 2.40 $ at 170
     *     (1 $ = 1,700 dinars) is 4,080 dinars, rounded up to 4,250, which is 2.50 $.
     * AR: البيعة تحفظ سعر صرفها وتتسعّر بالدينار، ودولارها يطلع من دينارها: درزن واحد بـ 2.40 $ بسعر 170
     *     (الدولار = 1,700 دينار) يعني 4,080 دينار، يتقرّب للأعلى 4,250، يعني 2.50 $.
     */
    public function test_sale_keeps_its_rate_and_its_total_in_dinars(): void
    {
        $order = $this->sell($this->seller(), dozenPrice: 2.40, rate: 170);

        $this->assertEqualsWithDelta(170, $order->dinar_rate, 0.0001);
        $this->assertSame(4250.0, $order->totalInDinars());
        $this->assertEqualsWithDelta(2.5, $order->total_amount, 0.0001);
    }

    /**
     * EN: The price in dinars is always rounded up to 250 dinars, from the exact cents: 1.21 $ at 165 is 1,996.5 dinars, so 2,000.
     * AR: السعر بالدينار يتقرّب دائماً للأعلى لأقرب 250 دينار، من السنتات بالضبط: 1.21 $ بسعر 165 يعني 1,996.5 دينار، فيصير 2,000.
     */
    public function test_total_in_dinars_is_rounded_up_to_250(): void
    {
        $order = $this->sell($this->seller(), dozenPrice: 1.21, rate: 165);

        $this->assertSame(2000.0, $order->totalInDinars());
    }

    /**
     * EN: A sale saved without a rate, like one from the orders app, takes the rate of the last sale: 165.
     * AR: البيعة اللي تنحفظ بدون سعر، مثل بيعة تطبيق الطلبات، تاخذ سعر آخر بيعة: 165.
     */
    public function test_sale_without_a_rate_takes_the_rate_of_the_last_sale(): void
    {
        $this->sell($this->seller(), dozenPrice: 10, rate: 165);

        $order = $this->sell($this->seller(), dozenPrice: 10, rate: null);

        $this->assertEqualsWithDelta(165, $order->dinar_rate, 0.0001);
    }

    /**
     * EN: The first sale of the system saved without a rate starts at 170, like a purchase invoice.
     * AR: أول بيعة بالنظام تنحفظ بدون سعر تبدي بـ 170، مثل فاتورة الشراء.
     */
    public function test_first_sale_without_a_rate_starts_at_170(): void
    {
        $order = $this->sell($this->seller(), dozenPrice: 10, rate: null);

        $this->assertEqualsWithDelta(170, $order->dinar_rate, 0.0001);
    }

    /**
     * EN: Rates a sale cannot have, because the market writes the dinars of 100 dollars, between 100 and 300 thousand.
     * AR: أسعار ما تنقبل بالبيعة، لأن السوق يكتب دنانير الـ 100 دولار، بين 100 و300 ألف.
     *
     * @return array<string, array{float}>
     */
    public static function ratesOutOfTheMarket(): array
    {
        return [
            'one dollar instead of a hundred' => [1700],
            'too low' => [50],
            'zero' => [0],
        ];
    }

    /**
     * EN: A sale at a rate out of the market is rejected, and nothing is saved.
     * AR: البيعة بسعر برا السوق تنرفض، وما ينحفظ شي.
     */
    #[DataProvider('ratesOutOfTheMarket')]
    public function test_sale_at_a_rate_out_of_the_market_is_rejected(float $rate): void
    {
        try {
            $this->sell($this->seller(), dozenPrice: 10, rate: $rate);
            $this->fail('A rate out of the market must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('dinar_rate', $exception->errors());
        }

        $this->assertDatabaseCount('orders', 0);
    }

    /**
     * EN: Editing a sale without a rate keeps its own rate, 165, and editing it with a rate of 160 changes it.
     * AR: تعديل البيعة بدون سعر يخليها على سعرها، 165، وتعديلها بسعر 160 يغيّره.
     */
    public function test_editing_a_sale_keeps_its_rate_unless_another_is_given(): void
    {
        $item = $this->item(10);
        $order = $this->sell($this->seller(), dozenPrice: 10, rate: 165, item: $item);

        (new UpdateOrder)->handle($order, $this->editData($order, $item, rate: null));
        $kept = $order->fresh()->dinar_rate;
        (new UpdateOrder)->handle($order->fresh(), $this->editData($order, $item, rate: 160));

        $this->assertEqualsWithDelta(165, $kept, 0.0001);
        $this->assertEqualsWithDelta(160, $order->fresh()->dinar_rate, 0.0001);
    }

    /**
     * EN: The cart shows the same total in dinars the sale saves: 1.21 $ at 165 is 2,000 dinars in both.
     * AR: السلة تعرض نفس المجموع بالدينار اللي تحفظه البيعة: 1.21 $ بسعر 165 يعني 2,000 دينار بالاثنين.
     */
    public function test_cart_shows_the_total_in_dinars_the_sale_saves(): void
    {
        $item = $this->item(1.21);
        $cart = CheckoutCart::from(['lines' => [['item_id' => $item->id, 'packets' => 1]], 'dinar_rate' => 165]);

        $order = $this->sell($this->seller(), dozenPrice: 1.21, rate: 165, item: $item);

        $this->assertSame(2000.0, $cart->cartSummary()['totalDinars']);
        $this->assertSame(2000.0, $order->totalInDinars());
    }

    /**
     * EN: Every line is priced in dinars and rounded up to 250, and the lines add up to the total. At 170: a dozen at 5.91 $
     *     is 10,047 dinars, so 10,250, and 5 dozens are 51,250; a dozen at 2.40 $ is 4,250. The sale is 55,500 dinars,
     *     and its dollars are its lines' dinars at the rate: 30.15 $ + 2.50 $ = 32.65 $.
     * AR: كل بند يتسعّر بالدينار ويتقرّب للأعلى لـ 250، والبنود تنجمع للمجموع بالضبط. بسعر 170: درزن بـ 5.91 $
     *     يعني 10,047 دينار، فيصير 10,250، و5 درازن 51,250؛ ودرزن بـ 2.40 $ يعني 4,250. البيعة 55,500 دينار،
     *     ودولارها دينار بنودها بالسعر: 30.15 $ + 2.50 $ = 32.65 $.
     */
    public function test_every_line_is_rounded_up_to_250_and_the_lines_add_up(): void
    {
        $order = $this->sellLines([[$this->item(5.91), 5], [$this->item(2.40), 1]], rate: 170);

        $this->assertSame([51250.0, 4250.0], $order->items()->orderBy('id')->get()->pluck('total_dinars')->all());
        $this->assertSame(55500.0, $order->totalInDinars());
        $this->assertEqualsWithDelta(32.65, $order->total_amount, 0.0001);
    }

    /**
     * EN: A packet of part of a dozen is rounded up too: a dozen at 1.21 $ at 170 is 2,057 dinars, so 2,250, and a packet of 5 pieces
     *     is 2,250 × 5 ÷ 12 = 937.5 dinars, so 1,000, which is 0.59 $.
     * AR: الباكيت اللي أقل من درزن يتقرّب للأعلى هم: درزن بـ 1.21 $ بسعر 170 يعني 2,057 دينار، فيصير 2,250، وباكيت 5 قطع
     *     يعني 2,250 × 5 ÷ 12 = 937.5 دينار، فيصير 1,000، يعني 0.59 $.
     */
    public function test_a_packet_of_part_of_a_dozen_is_rounded_up(): void
    {
        $order = $this->sellLines([[$this->item(1.21, piecesPerPacket: 5), 1]], rate: 170);

        $this->assertSame(1000.0, $order->totalInDinars());
        $this->assertEqualsWithDelta(0.59, $order->total_amount, 0.0001);
    }

    /**
     * EN: A discount typed in dinars comes off the dinars exactly as typed: 5,000 off 55,500 leaves 50,500 dinars.
     *     In dollars it is 5,000 ÷ 1,700 = 2.94 $, so the sale is 32.65 − 2.94 = 29.71 $.
     * AR: الخصم المكتوب بالدينار ينخصم من الدينار مثل ما انكتب بالضبط: 5,000 من 55,500 يبقى 50,500 دينار.
     *     بالدولار يعني 5,000 ÷ 1,700 = 2.94 $، فالبيعة تصير 32.65 − 2.94 = 29.71 $.
     */
    public function test_a_discount_in_dinars_comes_off_as_typed(): void
    {
        $order = $this->sellLines([[$this->item(5.91), 5], [$this->item(2.40), 1]], rate: 170, discountDinars: 5000);

        $this->assertSame(50500.0, $order->totalInDinars());
        $this->assertEqualsWithDelta(29.71, $order->total_amount, 0.0001);
    }

    /**
     * EN: A percent discount is taken from the dinars and rounded down to 250, so the seller never gives more than the percent:
     *     10% of 55,500 is 5,550, so 5,500 off, and the cart comes to 50,000 dinars.
     * AR: الخصم بالنسبة ينحسب من الدينار ويتقرّب للأقل لـ 250، حتى البيّاع ما ينطي أكثر من النسبة:
     *     10% من 55,500 يعني 5,550، فينخصم 5,500، والسلة تصير 50,000 دينار.
     */
    public function test_a_percent_discount_is_rounded_down_to_250(): void
    {
        $lines = [['item_id' => $this->item(5.91)->id, 'packets' => 5], ['item_id' => $this->item(2.40)->id, 'packets' => 1]];

        $summary = CheckoutCart::from(['lines' => $lines, 'dinar_rate' => 170, 'discount_percent' => 10])->cartSummary();

        $this->assertSame(55500.0, $summary['subtotalDinars']);
        $this->assertSame(5500.0, $summary['discountDinars']);
        $this->assertSame(50000.0, $summary['totalDinars']);
    }

    /**
     * EN: The money on a cashier is the cashier's own cash sales in dinars: 100 $ at 170 (170,000) and 50 $ at 165 (82,500)
     *     are 252,500 dinars. A postpaid sale and another cashier's sale are not on the cashier.
     * AR: الفلوس اللي على الكاشير هي مبيعاته الكاش بالدينار: 100 $ بسعر 170 (170,000) و50 $ بسعر 165 (82,500)
     *     يعني 252,500 دينار. البيعة الآجل وبيعة كاشير ثاني ما تنحسب عليه.
     */
    public function test_money_on_a_cashier_is_their_cash_sales_in_dinars(): void
    {
        $cashier = $this->seller();
        $this->sell($cashier, dozenPrice: 100, rate: 170);
        $this->sell($cashier, dozenPrice: 50, rate: 165);
        $this->sell($cashier, dozenPrice: 30, rate: 170, paymentType: OrderPaymentType::Postpaid);
        $this->sell($this->seller(), dozenPrice: 40, rate: 170);

        $this->assertSame(252500.0, (new TransferCashierMoney)->dinarsOn($cashier));
    }

    /**
     * EN: A transfer moves all the dinars on the cashier, and the dollars they were changed into are typed. 170,000 dinars sold
     *     for 100 $ were changed into 103.03 $: one invoice of 103.03 $, with a cash transfer line of 100 $ and an exchange
     *     difference line of 3.03 $. It keeps the 170,000 dinars and the rate they were changed at, 165.
     *     Nothing is left on the cashier or in the cash sales box, and the accountant's box gets 103.03 $.
     * AR: التحويل ينقل كل الدينار اللي على الكاشير، وينكتب الدولار اللي تصرّف بيه. 170,000 دينار انباعت بـ 100 $
     *     تصرّفت بـ 103.03 $: فاتورة وحدة بـ 103.03 $، بيها بند تحويل كاش بـ 100 $ وبند فرق صرف بـ 3.03 $.
     *     تحفظ الـ 170,000 دينار والسعر اللي تصرّفت بيه، 165. ما يبقى شي على الكاشير ولا بصندوق مبيعات الكاش،
     *     وصندوق المحاسب ياخذ 103.03 $.
     */
    public function test_transfer_moves_all_the_dinars_and_saves_an_exchange_gain(): void
    {
        $cashier = $this->seller();
        $this->sell($cashier, dozenPrice: 100, rate: 170);

        $invoice = $this->transfer($cashier, 103.03);

        $this->assertEqualsWithDelta(103.03, $invoice->amount, 0.0001);
        $this->assertSame([
            [SpecificDescription::forTransfer(OrderPaymentType::Cash)->id, 100.0],
            [SpecificDescription::forExchangeDifference()->id, 3.03],
        ], $this->linesOf($invoice));
        $this->assertEqualsWithDelta(170000, $invoice->amount_iqd, 0.0001);
        $this->assertEqualsWithDelta(165, $invoice->dinar_rate, 0.01);

        $this->assertSame(0.0, (new TransferCashierMoney)->dinarsOn($cashier));
        $this->assertSame(0.0, Order::boxBalance(OrderPaymentType::Cash, $this->allTime(), $cashier));
        $this->assertEqualsWithDelta(103.03, Invoice::accountantBalance($this->allTime()), 0.0001);
    }

    /**
     * EN: Dinars changed into less than they were sold for save the loss as a negative exchange difference:
     *     170,000 dinars sold for 100 $ changed into 97.14 $ are a line of 100 $ and a line of −2.86 $, and the box gets 97.14 $.
     * AR: الدينار اللي تصرّف بأقل من بيعته يحفظ الخسارة كفرق صرف بالسالب:
     *     170,000 دينار انباعت بـ 100 $ وتصرّفت بـ 97.14 $ يعني بند 100 $ وبند −2.86 $، والصندوق ياخذ 97.14 $.
     */
    public function test_transfer_saves_an_exchange_loss_as_a_negative_line(): void
    {
        $cashier = $this->seller();
        $this->sell($cashier, dozenPrice: 100, rate: 170);

        $invoice = $this->transfer($cashier, 97.14);

        $this->assertSame([
            [SpecificDescription::forTransfer(OrderPaymentType::Cash)->id, 100.0],
            [SpecificDescription::forExchangeDifference()->id, -2.86],
        ], $this->linesOf($invoice));
        $this->assertEqualsWithDelta(97.14, Invoice::accountantBalance($this->allTime()), 0.0001);
    }

    /**
     * EN: Dinars changed into exactly what they were sold for have no exchange difference line.
     * AR: الدينار اللي تصرّف بنفس قيمة بيعته ما إله بند فرق صرف.
     */
    public function test_transfer_without_a_difference_has_no_exchange_line(): void
    {
        $cashier = $this->seller();
        $this->sell($cashier, dozenPrice: 100, rate: 170);

        $invoice = $this->transfer($cashier, 100);

        $this->assertSame([[SpecificDescription::forTransfer(OrderPaymentType::Cash)->id, 100.0]], $this->linesOf($invoice));
    }

    /**
     * EN: A cashier without dinars has nothing to transfer: the transfer is rejected, and nothing is saved.
     * AR: الكاشير اللي ما عنده دينار ما عنده شي ينتقل: التحويل ينرفض، وما ينحفظ شي.
     */
    public function test_transfer_from_a_cashier_without_dinars_is_rejected(): void
    {
        $cashier = $this->seller();
        $this->sell($cashier, dozenPrice: 100, rate: 170, paymentType: OrderPaymentType::Postpaid);

        $this->assertTransferIsRejected($cashier, 100);
    }

    /**
     * EN: Dollars that cannot be what 170,000 dinars were changed into: zero, negative, and the dinars typed as dollars,
     *     which would make a rate of 0.1 thousand dinars for 100 dollars.
     * AR: دولارات ما يصير تكون صرف 170,000 دينار: صفر، وبالسالب، والدينار مكتوب بمكان الدولار،
     *     اللي يطلع سعر 0.1 ألف دينار للـ 100 دولار.
     *
     * @return array<string, array{float}>
     */
    public static function dollarsThatCannotBeRight(): array
    {
        return [
            'zero' => [0],
            'negative' => [-5],
            'dinars typed as dollars' => [170000],
        ];
    }

    /**
     * EN: Dollars that make a rate out of the market are rejected, and nothing is saved.
     * AR: الدولارات اللي تطلع سعر برا السوق تنرفض، وما ينحفظ شي.
     */
    #[DataProvider('dollarsThatCannotBeRight')]
    public function test_dollars_that_cannot_be_right_are_rejected(float $dollars): void
    {
        $cashier = $this->seller();
        $this->sell($cashier, dozenPrice: 100, rate: 170);

        $this->assertTransferIsRejected($cashier, $dollars);
    }

    /**
     * EN: Deleting a transfer puts the 170,000 dinars and the 100 $ back on the cashier, and takes all of it, the exchange
     *     difference included, out of the accountant's box.
     * AR: حذف التحويل يرجّع الـ 170,000 دينار والـ 100 $ على الكاشير، ويطلّع كلشي منه، ويّا فرق الصرف، من صندوق المحاسب.
     */
    public function test_deleting_a_transfer_puts_the_dinars_back_and_takes_the_difference_out(): void
    {
        $cashier = $this->seller();
        $this->sell($cashier, dozenPrice: 100, rate: 170);
        $invoice = $this->transfer($cashier, 103.03);

        $invoice->delete();

        $this->assertSame(170000.0, (new TransferCashierMoney)->dinarsOn($cashier));
        $this->assertSame(100.0, Order::boxBalance(OrderPaymentType::Cash, $this->allTime(), $cashier));
        $this->assertSame(0.0, Invoice::accountantBalance($this->allTime()));
    }

    /**
     * EN: The exchange difference is a revenue of its own in the profit and loss, under its description: 3.03 $.
     * AR: فرق الصرف إيراد بحد ذاته بتقرير الأرباح، تحت وصفه: 3.03 $.
     */
    public function test_exchange_difference_is_a_revenue_in_the_profit_and_loss(): void
    {
        $cashier = $this->seller();
        $this->sell($cashier, dozenPrice: 100, rate: 170);
        $this->transfer($cashier, 103.03);

        $revenues = collect(ProfitAndLoss::for($this->allTime())->externalRevenues);

        $this->assertSame(['فرق صرف'], $revenues->pluck('name')->all());
        $this->assertEqualsWithDelta(3.03, $revenues->sole()['amount'], 0.0001);
    }

    /**
     * EN: Asserts that the transfer is rejected and saves no invoice.
     * AR: يتأكد إن التحويل ينرفض وما يحفظ أي فاتورة.
     */
    private function assertTransferIsRejected(User $cashier, float $dollars): void
    {
        try {
            $this->transfer($cashier, $dollars);
            $this->fail('The transfer was not rejected.');
        } catch (ValidationException) {
            $this->assertSame(0, Invoice::query()->revenues()->count());
        }
    }

    /**
     * EN: Sells one dozen (one packet of 12 pieces) of the item, by the seller, at the given rate, in cash by default.
     * AR: يبيع درزن واحد (باكيت 12 قطعة) من المادة، من البيّاع، بالسعر المحدد، كاش افتراضياً.
     */
    private function sell(
        User $seller,
        float $dozenPrice,
        ?float $rate,
        OrderPaymentType $paymentType = OrderPaymentType::Cash,
        ?Item $item = null,
    ): Order {
        $item ??= $this->item($dozenPrice);

        return (new Checkout)->handle($seller, new CheckoutData(
            customerId: Customer::factory()->create()->id,
            paymentType: $paymentType,
            date: '2026-11-29',
            lines: [new CheckoutLine($item->id, packets: 1)],
            dinarRate: $rate,
        ))->fresh();
    }

    /**
     * EN: Sells the lines in cash at the given rate, each line an item with its packets, with a discount in dinars when one is given.
     * AR: يبيع البنود كاش بالسعر المحدد، كل بند مادة وعدد باكيتاتها، وبخصم بالدينار إذا انكتب.
     *
     * @param  list<array{Item, int}>  $lines
     */
    private function sellLines(array $lines, float $rate, ?float $discountDinars = null): Order
    {
        return (new Checkout)->handle($this->seller(), new CheckoutData(
            customerId: Customer::factory()->create()->id,
            paymentType: OrderPaymentType::Cash,
            date: '2026-11-29',
            lines: array_map(fn (array $line): CheckoutLine => new CheckoutLine($line[0]->id, packets: $line[1]), $lines),
            dinarRate: $rate,
            discountDinars: $discountDinars,
        ))->fresh();
    }

    /**
     * EN: The data of an edit of the order that keeps its customer, payment type, date, and line, at the given rate.
     * AR: بيانات تعديل الأوردر اللي يخلي زبونه وطريقة دفعه وتاريخه وبنده، بالسعر المحدد.
     */
    private function editData(Order $order, Item $item, ?float $rate): CheckoutData
    {
        return new CheckoutData(
            customerId: $order->customer_id,
            paymentType: $order->payment_type,
            date: $order->date->toDateString(),
            lines: [new CheckoutLine($item->id, packets: 1)],
            dinarRate: $rate,
        );
    }

    /**
     * EN: Moves all the money on the cashier to the accountant, changed into the given dollars, and returns the invoice fresh.
     * AR: ينقل كل الفلوس اللي على الكاشير للمحاسب، متصرّفة بالدولارات المحددة، ويرجع الفاتورة fresh.
     */
    private function transfer(User $cashier, float $dollars): Invoice
    {
        return (new TransferCashierMoney)->handle(User::factory()->create(['is_super' => true]), $cashier, $dollars, '2026-11-29')->fresh();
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
     * EN: An item in packets of the given pieces (12, one dozen, by default) at the given sale price of a dozen, in stock, whose dozen cost 0.50 $.
     * AR: مادة باكيتها بعدد القطع المحدد (12، يعني درزن، افتراضياً) بسعر بيع الدرزن المحدد، بالمخزون، وكلفة درزنها 0.50 $.
     */
    private function item(float $dozenPrice, int $piecesPerPacket = 12): Item
    {
        return Item::factory()->stocked(100, 0.5)->create(['sale_price' => $dozenPrice, 'pieces_per_packet' => $piecesPerPacket]);
    }

    /**
     * EN: A new cashier who sells.
     * AR: كاشير جديد يبيع.
     */
    private function seller(): User
    {
        return User::factory()->cashier()->create();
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
