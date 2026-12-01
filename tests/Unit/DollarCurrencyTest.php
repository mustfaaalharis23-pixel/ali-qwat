<?php

namespace Tests\Unit;

use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Invoices\AmountInWords;
use App\Metrics\CompanyValue;
use App\Metrics\Period;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payoff;
use App\Models\User;
use App\Orders\Checkout\Checkout;
use App\Orders\Checkout\CheckoutData;
use App\Orders\Checkout\CheckoutLine;
use App\Orders\PayCustomerDebt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The US dollar is the official currency of the system. A purchase invoice stays in yuan, and whatever leaves it for the
 * rest of the system is in dollars through the invoice's own exchange rate. The dinar columns stay and keep working, hidden.
 */
class DollarCurrencyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * EN: A purchase line saves the final cost of one piece in dollars: with 1 $ = 7 yuan and $120 per CBM, 240 pieces at
     *     3.5 yuan in 10 cartons of 0.05 CBM cost 0.50 $ a piece + 0.25 $ transport a piece = 0.75 $.
     * AR: بند الشراء يحفظ الكلفة النهائية للقطعة بالدولار: إذا 1 $ = 7 يوان والمتر بـ 120 $، 240 قطعة بـ 3.5 يوان
     *     بـ 10 كراتين حجم الكارتونة 0.05 CBM، القطعة كلفتها 0.50 $ + نقل 0.25 $ = 0.75 $.
     */
    public function test_purchase_line_saves_its_final_piece_cost_in_dollars(): void
    {
        $line = $this->purchaseLine(exchangeRate: 7, cbmPrice: 120, unitCost: 3.5);

        $this->assertSame(0.75, $line->final_unit_cost_usd);
    }

    /**
     * EN: The item's cost comes from the final dollar cost: the batch keeps 0.75 $ a piece, and a dozen of the item costs 9 $.
     * AR: كلفة المادة تجي من الكلفة النهائية بالدولار: الدفعة تحفظ 0.75 $ للقطعة، ودرزن المادة كلفته 9 $.
     */
    public function test_item_cost_is_the_final_dollar_cost_of_a_dozen(): void
    {
        $line = $this->purchaseLine(exchangeRate: 7, cbmPrice: 120, unitCost: 3.5);

        $this->assertSame(0.75, $line->batches()->sole()->purchase_price);
        $this->assertSame(9.0, $line->item->fresh()->cost_price);
    }

    /**
     * EN: The hidden dinar rate no longer moves the item's cost: from 170 to 160 the item stays 9 $ a dozen,
     *     and the line's hidden dinar cost still follows the rate, from 1,275 to 1,200 dinars a piece.
     * AR: سعر الدينار المخفي ما يغيّر كلفة المادة بعد: من 170 لـ 160 المادة تبقى 9 $ للدرزن،
     *     وكلفة البند بالدينار المخفية تبقى تتبع السعر، من 1,275 لـ 1,200 دينار للقطعة.
     */
    public function test_hidden_dinar_rate_does_not_change_the_item_cost(): void
    {
        $line = $this->purchaseLine(exchangeRate: 7, cbmPrice: 120, unitCost: 3.5);

        $line->invoice->fresh()->update(['dinar_rate' => 160]);

        $this->assertSame(9.0, $line->item->fresh()->cost_price);
        $this->assertEqualsWithDelta(1200, $line->fresh()->final_unit_cost_iqd, 0.0001);
    }

    /**
     * EN: The cost of a piece is kept to four decimals and the cost of a dozen to the cent:
     *     1 yuan at 6.68115 yuan to the dollar is 0.1497 $ a piece, and 0.1497 × 12 = 1.7964, so 1.80 $ a dozen.
     * AR: كلفة القطعة تنحفظ بأربع مراتب وكلفة الدرزن لأقرب سنت:
     *     1 يوان بسعر 6.68115 يوان للدولار يعني 0.1497 $ للقطعة، و0.1497 × 12 = 1.7964، يعني 1.80 $ للدرزن.
     */
    public function test_piece_cost_keeps_four_decimals_and_dozen_cost_keeps_two(): void
    {
        $line = $this->purchaseLine(exchangeRate: 6.68115, cbmPrice: 0, unitCost: 1);

        $this->assertSame(0.1497, $line->final_unit_cost_usd);
        $this->assertSame(0.1497, $line->batches()->sole()->purchase_price);
        $this->assertSame(1.8, $line->item->fresh()->cost_price);
    }

    /**
     * EN: The value of the company counts the purchases in dollars: an unconfirmed invoice of 700 yuan at 7 with 350 yuan paid
     *     holds 100 $ of goods, owes 50 $, and the 350 yuan took 50 $ from the box when they were sent to China,
     *     so the company's value does not move.
     * AR: قيمة الشركة تحسب المشتريات بالدولار: فاتورة غير مؤكدة 700 يوان بسعر 7 ومدفوع منها 350 يوان
     *     يعني بضاعة 100 $، ودين 50 $، ونقص الصندوق 50 $، فقيمة الشركة ما تتغير.
     */
    public function test_company_value_counts_purchases_and_supplier_debt_in_dollars(): void
    {
        $this->fundYuanBox(350, '2026-11-01');
        $this->purchase(exchangeRate: 7, yuan: 700, paid: 350, confirmed: false);

        $value = CompanyValue::at(CarbonImmutable::parse('2026-11-30'));

        $this->assertEqualsWithDelta(100, $value->unconfirmedPurchases, 0.001);
        $this->assertEqualsWithDelta(50, $value->supplierBalance, 0.001);
        $this->assertEqualsWithDelta(-50, $value->accountantBox, 0.001);
        $this->assertEqualsWithDelta(0, $value->total(), 0.001);
    }

    /**
     * EN: The purchases of a period in the profit and loss report are in dollars: 700 yuan at 7 and 600 yuan at 6 are 200 $.
     * AR: مشتريات الفترة بتقرير الأرباح تكون بالدولار: 700 يوان بسعر 7 و600 يوان بسعر 6 يعني 200 $.
     */
    public function test_purchases_of_a_period_are_in_dollars(): void
    {
        $this->purchase(exchangeRate: 7, yuan: 700);
        $this->purchase(exchangeRate: 6, yuan: 600);

        $purchases = Invoice::purchasesAmount($this->allTime());

        $this->assertEqualsWithDelta(200, $purchases, 0.001);
    }

    /**
     * EN: The discount's shares are cents that add up to it: 10 $ over three lines of 15 $ is 3.33 + 3.33 + 3.34, and the order is 35 $.
     * AR: حصص الخصم بالسنت ومجموعها نفس الخصم: 10 $ على ثلاث بنود كل واحد 15 $ يعني 3.33 + 3.33 + 3.34، والأوردر 35 $.
     */
    public function test_discount_shares_are_cents_that_add_up_to_the_discount(): void
    {
        $lines = [
            new CheckoutLine($this->saleItem(15, 12)->id, packets: 1),
            new CheckoutLine($this->saleItem(15, 12)->id, packets: 1),
            new CheckoutLine($this->saleItem(15, 12)->id, packets: 1),
        ];

        $order = $this->sell($lines, discount: 10);

        $this->assertSame([3.33, 3.33, 3.34], $order->items()->orderBy('id')->get()->pluck('discount')->all());
        $this->assertSame(35.0, $order->total_amount);
    }

    /**
     * EN: Ten payments of 0.10 $ close a debt of 1 $ exactly: nothing is left on the order or on the customer, not even a tiny fraction.
     * AR: عشر دفعات كل وحدة 0.10 $ تسكّر دين 1 $ بالضبط: ما يبقى شي على الأوردر ولا على الزبون، ولا حتى كسر صغير.
     */
    public function test_ten_payments_of_ten_cents_close_a_debt_of_one_dollar_exactly(): void
    {
        $actor = User::factory()->create(['is_super' => true]);
        $customer = Customer::factory()->create();
        $order = Order::factory()->create(['customer_id' => $customer->id, 'payment_type' => OrderPaymentType::Postpaid, 'date' => '2026-11-01', 'dinar_rate' => null]);
        OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => 1, 'price' => 1]);

        foreach (range(1, 10) as $payment) {
            (new PayCustomerDebt)->handle($actor, $customer, 0.10, '2026-11-02');
        }

        $this->assertSame(0.0, $order->fresh()->remaining);
        $this->assertSame(0.0, $customer->debt());
        $this->assertSame(0, Order::query()->debts()->count());
    }

    /**
     * EN: Every money column of the system and the exact type it is stored in: amounts to the cent, and the cost of one piece to four decimals.
     * AR: كل عمود فلوس بالنظام ونوعه الدقيق: المبالغ لأقرب سنت، وكلفة القطعة الوحدة بأربع مراتب.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function moneyColumns(): array
    {
        $cents = 'numeric(16,2)';
        $pieceCost = 'numeric(16,4)';

        return [
            'items.sale_price' => ['items', 'sale_price', $cents],
            'items.cost_price' => ['items', 'cost_price', $cents],
            'items.last_cost_price' => ['items', 'last_cost_price', $cents],
            'batches.purchase_price' => ['batches', 'purchase_price', $pieceCost],
            'invoice_items.final_unit_cost_usd' => ['invoice_items', 'final_unit_cost_usd', $pieceCost],
            'invoice_items.price' => ['invoice_items', 'price', $cents],
            'invoices.amount' => ['invoices', 'amount', $cents],
            'invoices.paid_amount' => ['invoices', 'paid_amount', $cents],
            'invoices.remaining' => ['invoices', 'remaining', $cents],
            'payoffs.amount' => ['payoffs', 'amount', $cents],
            'orders.amount' => ['orders', 'amount', $cents],
            'orders.total_amount' => ['orders', 'total_amount', $cents],
            'orders.paid_amount' => ['orders', 'paid_amount', $cents],
            'orders.remaining' => ['orders', 'remaining', $cents],
            'orders.down_payment' => ['orders', 'down_payment', $cents],
            'orders.weekly_payment' => ['orders', 'weekly_payment', $cents],
            'orders.total_cost' => ['orders', 'total_cost', $cents],
            'orders.profit' => ['orders', 'profit', $cents],
            'order_items.price' => ['order_items', 'price', $cents],
            'order_items.total_price' => ['order_items', 'total_price', $cents],
            'order_items.discount' => ['order_items', 'discount', $cents],
            'order_items.cost_price' => ['order_items', 'cost_price', $cents],
            'order_items.total_cost' => ['order_items', 'total_cost', $cents],
            'order_items.profit' => ['order_items', 'profit', $cents],
            'customer_payments.amount' => ['customer_payments', 'amount', $cents],
            'customer_payment_orders.amount' => ['customer_payment_orders', 'amount', $cents],
        ];
    }

    /**
     * EN: A money column is stored as an exact decimal, so sums of cents never leave a tiny difference.
     * AR: عمود الفلوس ينحفظ كرقم عشري دقيق، حتى جمع السنتات ما يخلي فرق صغير.
     */
    #[DataProvider('moneyColumns')]
    public function test_money_column_is_stored_as_an_exact_decimal(string $table, string $name, string $type): void
    {
        $column = collect(Schema::getColumns($table))->firstWhere('name', $name);

        $this->assertSame($type, $column['type'] ?? null);
    }

    /**
     * EN: Amounts in dollars and cents with how a receipt writes them in each language. Cents round to the nearest cent,
     *     a whole amount has no cents, and an amount under a dollar has no dollars.
     * AR: مبالغ بالدولار والسنت وشلون ينكتبن بسند القبض بكل لغة. السنتات تنقرب لأقرب سنت،
     *     والمبلغ الكامل بدون سنتات، والمبلغ الأقل من دولار بدون دولارات.
     *
     * @return array<string, array{string, float, string}>
     */
    public static function dollarAmounts(): array
    {
        return [
            'arabic dollars and cents' => ['ar', 1250.50, 'ألف ومائتان وخمسون دولار وخمسون سنت'],
            'arabic whole' => ['ar', 100, 'مائة دولار'],
            'arabic cents only' => ['ar', 0.75, 'خمسة وسبعون سنت'],
            'arabic zero' => ['ar', 0, 'صفر دولار'],
            'arabic cents carry to a dollar' => ['ar', 10.999, 'أحد عشر دولار'],
            'english dollars and cents' => ['en', 1250.50, 'one thousand two hundred fifty dollars and fifty cents'],
            'english singular' => ['en', 1.01, 'one dollar and one cent'],
            'english cents only' => ['en', 0.75, 'seventy-five cents'],
            'chinese dollars and cents' => ['zh_CN', 1250.50, '一千二百五十美元五十美分'],
            'chinese whole' => ['zh_CN', 100, '一百美元'],
        ];
    }

    /**
     * EN: An amount in dollars and cents is written in words in the given language.
     * AR: المبلغ بالدولار والسنت ينكتب بالحروف باللغة المطلوبة.
     */
    #[DataProvider('dollarAmounts')]
    public function test_dollar_amount_is_written_in_words(string $locale, float $amount, string $words): void
    {
        $this->assertSame($words, AmountInWords::spellDollars($amount, $locale));
    }

    /**
     * EN: A confirmed purchase line of 240 pieces in 10 cartons of 0.05 CBM, at the given rate, price of one CBM, and yuan cost of a piece.
     * AR: بند شراء مؤكد 240 قطعة بـ 10 كراتين حجم الكارتونة 0.05 CBM، بسعر الصرف وسعر المتر وكلفة القطعة باليوان المحددين.
     */
    private function purchaseLine(float $exchangeRate, float $cbmPrice, float $unitCost): InvoiceItem
    {
        $invoice = Invoice::factory()->purchase()->confirmed()->create([
            'exchange_rate' => $exchangeRate,
            'cbm_price' => $cbmPrice,
            'dinar_rate' => 170,
        ]);

        return InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'specific_description_id' => Item::factory()->create()->specificDescription->id,
            'boxes_count' => 10,
            'pieces_per_packet' => 24,
            'boxes_per_carton' => 1,
            'carton_cbm' => 0.05,
            'unit_cost' => $unitCost,
            'price' => 240 * $unitCost,
        ])->fresh();
    }

    /**
     * EN: A purchase invoice of one line of the given yuan, at the given rate, with the given yuan paid on it.
     * AR: فاتورة شراء ببند واحد بمبلغ اليوان المحدد، بسعر الصرف المحدد، والمدفوع منها باليوان.
     */
    private function purchase(?float $exchangeRate, float $yuan, float $paid = 0, bool $confirmed = true): Invoice
    {
        $factory = Invoice::factory()->purchase();
        $invoice = ($confirmed ? $factory->confirmed() : $factory)->create([
            'exchange_rate' => $exchangeRate,
            'cbm_price' => 0,
            'date' => '2026-11-01',
        ]);

        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'price' => $yuan]);

        if ($paid > 0) {
            Payoff::factory()->create(['invoice_id' => $invoice->id, 'amount' => $paid, 'date' => '2026-11-01']);
        }

        return $invoice->fresh();
    }

    /**
     * EN: A general invoice of one line of the given dollars.
     * AR: فاتورة عامة ببند واحد بالمبلغ المحدد بالدولار.
     */
    private function generalInvoice(InvoiceType $type, float $amount): Invoice
    {
        $invoice = Invoice::factory()->create(['type' => $type, 'date' => '2026-11-01']);

        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'price' => $amount]);

        return $invoice->fresh();
    }

    /**
     * EN: An item in stock at the given sale price of a dozen and pieces in a packet, whose dozen cost 0.50 $.
     * AR: مادة بالمخزون بسعر بيع الدرزن وعدد قطع الباكيت المحددين، وكلفة درزنها 0.50 $.
     */
    private function saleItem(float $salePrice, int $piecesPerPacket): Item
    {
        return Item::factory()->stocked(100, 0.5)->create(['sale_price' => $salePrice, 'pieces_per_packet' => $piecesPerPacket]);
    }

    /**
     * EN: Sells the lines in cash to a new customer by a new seller, and returns the order fresh.
     * AR: يبيع البنود كاش لزبون جديد من بيّاع جديد، ويرجع الأوردر fresh.
     *
     * @param  list<CheckoutLine>  $lines
     */
    private function sell(array $lines, float $discount = 0): Order
    {
        return (new Checkout)->handle(User::factory()->create(), new CheckoutData(
            customerId: Customer::factory()->create()->id,
            paymentType: OrderPaymentType::Cash,
            date: '2026-11-01',
            lines: $lines,
            discount: $discount,
        ))->fresh();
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
