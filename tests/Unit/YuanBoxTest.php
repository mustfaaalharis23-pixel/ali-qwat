<?php

namespace Tests\Unit;

use App\Enums\InvoiceType;
use App\Invoices\DistributeSupplierPayoff;
use App\Invoices\SplitPurchaseInvoice;
use App\Invoices\TransferToChina;
use App\Invoices\YuanBox;
use App\Metrics\Calculations\GeneralExpensesTotal;
use App\Metrics\CompanyValue;
use App\Metrics\Period;
use App\Metrics\ProfitAndLoss;
use App\Models\Container;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Payoff;
use App\Models\SpecificDescription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The yuan box is the yuan held in China for paying the suppliers. Dollars are sent from the accountant's box and changed into
 * yuan (a transfer to China), and every payoff of a purchase invoice comes out of the yuan box. The box knows what its yuan
 * cost in dollars, at the average of everything in it, so a payoff knows what it cost, and what that is above or below
 * the debt it paid at the invoice's own rate is an exchange difference. In the examples 1 $ = 7 yuan on the invoices.
 */
class YuanBoxTest extends TestCase
{
    use RefreshDatabase;

    /**
     * EN: A transfer to China moves dollars out of the accountant's box into the yuan box: 1,000 $ changed into 7,100 yuan is an output
     *     invoice of 1,000 $ with one line under the transfer to China description, that keeps the 7,100 yuan and the rate 7.10.
     *     From 5,000 $ the accountant's box goes to 4,000 $, and the yuan box holds 7,100 yuan that cost 1,000 $.
     * AR: التحويل للصين ينقل دولار من صندوق المحاسب لصندوق اليوان: 1,000 $ تصرّفت 7,100 يوان يعني فاتورة خارج بـ 1,000 $
     *     بيها بند واحد تحت وصف التحويل للصين، وتحفظ الـ 7,100 يوان والسعر 7.10.
     *     من 5,000 $ صندوق المحاسب يصير 4,000 $، وصندوق اليوان بيه 7,100 يوان كلفتها 1,000 $.
     */
    public function test_transfer_moves_dollars_from_the_accountant_box_into_the_yuan_box(): void
    {
        $this->generalInvoice(InvoiceType::Input, 5000);

        $invoice = $this->transfer(1000, 7100);

        $this->assertSame(InvoiceType::Output, $invoice->type);
        $this->assertSame([[SpecificDescription::forYuanTransfer()->id, 1000.0]], $this->linesOf($invoice));
        $this->assertEqualsWithDelta(7100, $invoice->amount_cny, 0.001);
        $this->assertEqualsWithDelta(7.1, $invoice->exchange_rate, 0.0001);

        $this->assertEqualsWithDelta(4000, Invoice::accountantBalance($this->allTime()), 0.001);
        $this->assertSame(7100.0, (new YuanBox)->yuan());
        $this->assertSame(1000.0, (new YuanBox)->cost());
    }

    /**
     * EN: The box's rate is the average of everything in it: 1,000 $ for 7,100 yuan and 1,000 $ for 6,900 yuan are 14,000 yuan
     *     that cost 2,000 $, so 7.00 yuan for a dollar.
     * AR: سعر الصندوق هو معدل كل اللي بيه: 1,000 $ بـ 7,100 يوان و1,000 $ بـ 6,900 يوان يعني 14,000 يوان
     *     كلفتها 2,000 $، فالمعدل 7.00 يوان للدولار.
     */
    public function test_box_rate_is_the_average_of_everything_in_it(): void
    {
        $this->transfer(1000, 7100);
        $this->transfer(1000, 6900);

        $box = new YuanBox;

        $this->assertSame(14000.0, $box->yuan());
        $this->assertSame(2000.0, $box->cost());
        $this->assertEqualsWithDelta(7.0, $box->averageRate(), 0.0001);
    }

    /**
     * EN: Transfers that cannot be right: nothing sent, nothing received, and amounts that make a rate out of the market
     *     (between 5 and 10 yuan for a dollar), such as a zero too many or the two amounts typed in each other's place.
     * AR: تحويلات ما تصير: ما انرسل شي، ما انستلم شي، ومبالغ تطلّع سعر برا السوق
     *     (بين 5 و10 يوان للدولار)، مثل صفر زايد أو المبلغين مكتوبين كل واحد بمكان الثاني.
     *
     * @return array<string, array{float, float}>
     */
    public static function transfersThatCannotBeRight(): array
    {
        return [
            'no dollars' => [0, 7100],
            'negative dollars' => [-1000, 7100],
            'no yuan' => [1000, 0],
            'a zero too many in the yuan' => [1000, 71000],
            'dollars and yuan in each other\'s place' => [7100, 1000],
        ];
    }

    /**
     * EN: A transfer that cannot be right is rejected, and nothing is saved.
     * AR: التحويل اللي ما يصير ينرفض، وما ينحفظ شي.
     */
    #[DataProvider('transfersThatCannotBeRight')]
    public function test_transfer_that_cannot_be_right_is_rejected(float $dollars, float $yuan): void
    {
        try {
            $this->transfer($dollars, $yuan);
            $this->fail('The transfer was not rejected.');
        } catch (ValidationException) {
            $this->assertSame(0, Invoice::query()->yuanTransfers()->count());
        }
    }

    /**
     * EN: Each user is missing one of the two permissions a transfer to China needs.
     * AR: كل يوزر ناقصته وحدة من الصلاحيتين اللي يحتاجهن التحويل للصين.
     *
     * @return array<string, array{list<string>}>
     */
    public static function usersMissingOnePermission(): array
    {
        return [
            'without the transfer permission' => [['invoice.create']],
            'without invoice.create' => [['financial_dashboard.transfer_to_china']],
        ];
    }

    /**
     * EN: A user needs both the transfer to China permission and invoice.create; missing one rejects the transfer, and nothing is saved.
     * AR: اليوزر يحتاج صلاحية التحويل للصين و invoice.create سوية؛ إذا ناقصته وحدة ينرفض التحويل، وما ينحفظ شي.
     *
     * @param  list<string>  $permissions
     */
    #[DataProvider('usersMissingOnePermission')]
    public function test_user_needs_both_permissions_to_transfer_to_china(array $permissions): void
    {
        $actor = User::factory()->create();
        DB::table('user_permissions')->insert(array_map(
            fn (string $permission): array => ['user_id' => $actor->id, 'permission' => $permission],
            $permissions,
        ));

        try {
            (new TransferToChina)->handle($actor, 1000, 7100, '2026-11-05');
            $this->fail('A user missing a permission must not transfer.');
        } catch (AuthorizationException) {
            $this->assertSame(0, Invoice::query()->yuanTransfers()->count());
        }
    }

    /**
     * EN: A transfer to China only changes the shape of the money: the company is worth the same before and after it, with the
     *     1,000 $ now in the yuan box, and it is not an expense, neither in the general expenses nor in the profit and loss.
     * AR: التحويل للصين بس يغيّر شكل الفلوس: قيمة الشركة نفسها قبله وبعده، والـ 1,000 $ صارت بصندوق اليوان،
     *     وهو مو مصروف، لا بالمصاريف العامة ولا بتقرير الأرباح.
     */
    public function test_transfer_is_not_an_expense_and_does_not_change_the_company_value(): void
    {
        $this->generalInvoice(InvoiceType::Input, 5000);
        $before = CompanyValue::at($this->endOf('2026-11-30'));

        $this->transfer(1000, 7100);

        $after = CompanyValue::at($this->endOf('2026-11-30'));
        $this->assertEqualsWithDelta($before->total(), $after->total(), 0.005);
        $this->assertEqualsWithDelta(1000, $after->yuanBox, 0.005);
        $this->assertSame(0.0, (new GeneralExpensesTotal)->calculate($this->allTime()));
        $this->assertSame([], ProfitAndLoss::for($this->november())->expenseLines);
    }

    /**
     * EN: A payoff comes out of the yuan box, not the accountant's box, and keeps what its yuan cost at the box's average:
     *     from 7,100 yuan that cost 1,000 $, a payoff of 7,000 yuan cost 985.92 $ and leaves 100 yuan that cost 14.08 $.
     *     The accountant's box stays at the 4,000 $ the transfer left in it.
     * AR: الدفعة تطلع من صندوق اليوان، مو من صندوق المحاسب، وتحفظ كلفة يوانها بمعدل الصندوق:
     *     من 7,100 يوان كلفتها 1,000 $، دفعة 7,000 يوان كلّفت 985.92 $ ويبقى 100 يوان كلفتها 14.08 $.
     *     وصندوق المحاسب يبقى على الـ 4,000 $ اللي خلّاها التحويل.
     */
    public function test_payoff_comes_out_of_the_yuan_box_at_its_average_cost(): void
    {
        $this->generalInvoice(InvoiceType::Input, 5000);
        $this->transfer(1000, 7100);
        $invoice = $this->purchase(yuan: 14000);

        $payoff = $this->pay($invoice, 7000);

        $this->assertEqualsWithDelta(985.92, $payoff->cost_usd, 0.001);
        $this->assertSame(100.0, (new YuanBox)->yuan());
        $this->assertSame(14.08, (new YuanBox)->cost());
        $this->assertEqualsWithDelta(4000, Invoice::accountantBalance($this->allTime()), 0.001);
        $this->assertEqualsWithDelta(7000, $invoice->fresh()->remaining, 0.001);
    }

    /**
     * EN: The yuan received for 1,000 $, the yuan paid on an invoice at 7 yuan for a dollar, and the exchange difference:
     *     7,000 yuan clear a debt of 1,000 $ and cost 985.92 $, a gain of 14.08 $; 6,900 yuan clear a debt of 985.71 $
     *     and cost the whole 1,000 $, a loss of 14.29 $.
     * AR: اليوان المستلم مقابل 1,000 $، واليوان المدفوع على فاتورة سعرها 7 يوان للدولار، وفرق الصرف:
     *     7,000 يوان تسد دين 1,000 $ وكلّفت 985.92 $، يعني ربح 14.08 $؛ و6,900 يوان تسد دين 985.71 $
     *     وكلّفت كل الـ 1,000 $، يعني خسارة 14.29 $.
     *
     * @return array<string, array{float, float, float}>
     */
    public static function exchangeDifferences(): array
    {
        return [
            'yuan bought cheaper than the invoice rate is a gain' => [7100, 7000, 14.08],
            'yuan bought dearer than the invoice rate is a loss' => [6900, 6900, -14.29],
        ];
    }

    /**
     * EN: What a payoff's yuan cost above or below the debt it paid is an exchange difference in the profit and loss,
     *     under the same description as the cashier's.
     * AR: فرق كلفة يوان الدفعة عن الدين اللي سدّته ينسجل فرق صرف بتقرير الأرباح، تحت نفس وصف فرق صرف الكاشير.
     */
    #[DataProvider('exchangeDifferences')]
    public function test_payoff_exchange_difference_is_a_revenue_in_the_profit_and_loss(float $yuanReceived, float $yuanPaid, float $difference): void
    {
        $this->transfer(1000, $yuanReceived);

        $this->pay($this->purchase(yuan: 14000), $yuanPaid);

        $revenues = collect(ProfitAndLoss::for($this->november())->externalRevenues);
        $this->assertSame(['فرق صرف'], $revenues->pluck('name')->all());
        $this->assertEqualsWithDelta($difference, $revenues->sole()['amount'], 0.005);
    }

    /**
     * EN: The profit and loss still explains every dollar after a transfer and a payoff: the difference between the real value
     *     of the company and the computed one stays zero.
     * AR: تقرير الأرباح يبقى يفسّر كل دولار بعد تحويل ودفعة: الفرق بين قيمة الشركة الحقيقية والمحسوبة يبقى صفر.
     */
    public function test_profit_and_loss_still_matches_after_a_transfer_and_a_payoff(): void
    {
        $this->generalInvoice(InvoiceType::Input, 5000);
        $this->transfer(1000, 7100);
        $this->pay($this->purchase(yuan: 14000), 7000);

        $statement = ProfitAndLoss::for($this->november());

        $this->assertEqualsWithDelta(0, $statement->difference(), 0.005);
    }

    /**
     * EN: A box paid out to its last yuan has no cost left: 700 yuan that cost 100 $, paid as 233.33 + 233.33 + 233.34,
     *     cost 33.33 + 33.33 + 33.34, because the payoff that empties the box takes all the cost left in it.
     * AR: الصندوق اللي ينصرف لآخر يوان ما تبقى بيه كلفة: 700 يوان كلفتها 100 $، انصرفت 233.33 + 233.33 + 233.34،
     *     كلّفت 33.33 + 33.33 + 33.34، لأن الدفعة اللي تفرّغ الصندوق تاخذ كل الكلفة الباقية بيه.
     */
    public function test_box_paid_out_to_its_last_yuan_has_no_cost_left(): void
    {
        $this->transfer(100, 700);
        $invoice = $this->purchase(yuan: 700);

        $costs = array_map(fn (float $yuan): float => $this->pay($invoice, $yuan)->cost_usd, [233.33, 233.33, 233.34]);

        $this->assertSame([33.33, 33.33, 33.34], $costs);
        $this->assertSame(0.0, (new YuanBox)->yuan());
        $this->assertSame(0.0, (new YuanBox)->cost());
    }

    /**
     * EN: Deleting a payoff puts its yuan and what they cost back in the box.
     * AR: حذف الدفعة يرجّع يوانها وكلفته للصندوق.
     */
    public function test_deleting_a_payoff_puts_its_yuan_and_cost_back(): void
    {
        $this->transfer(1000, 7100);
        $payoff = $this->pay($this->purchase(yuan: 14000), 7000);

        $payoff->delete();

        $this->assertSame(7100.0, (new YuanBox)->yuan());
        $this->assertSame(1000.0, (new YuanBox)->cost());
    }

    /**
     * EN: Restoring a deleted payoff takes its yuan out of the box again, at the box's average.
     * AR: استرجاع دفعة محذوفة يطلّع يوانها من الصندوق من جديد، بمعدل الصندوق.
     */
    public function test_restoring_a_payoff_takes_its_yuan_again(): void
    {
        $this->transfer(1000, 7100);
        $payoff = $this->pay($this->purchase(yuan: 14000), 7000);
        $payoff->delete();

        $payoff->restore();

        $this->assertEqualsWithDelta(985.92, $payoff->fresh()->cost_usd, 0.001);
        $this->assertSame(100.0, (new YuanBox)->yuan());
        $this->assertSame(14.08, (new YuanBox)->cost());
    }

    /**
     * EN: Changing a payoff's amount costs it again: from 7,000 yuan to 3,550 yuan it cost 500 $, and the box holds 3,550 yuan that cost 500 $.
     * AR: تغيير مبلغ الدفعة يحسب كلفتها من جديد: من 7,000 يوان لـ 3,550 يوان تصير كلفتها 500 $، والصندوق بيه 3,550 يوان كلفتها 500 $.
     */
    public function test_changing_a_payoff_amount_costs_it_again(): void
    {
        $this->transfer(1000, 7100);
        $payoff = $this->pay($this->purchase(yuan: 14000), 7000);

        $payoff->update(['amount' => 3550]);

        $this->assertEqualsWithDelta(500, $payoff->fresh()->cost_usd, 0.001);
        $this->assertSame(3550.0, (new YuanBox)->yuan());
        $this->assertSame(500.0, (new YuanBox)->cost());
    }

    /**
     * EN: Paying a supplier more yuan than the box holds is rejected, and nothing is saved: 711 yuan from a box of 710.
     * AR: تسديد مورد بيوان أكثر من الموجود بالصندوق ينرفض، وما ينحفظ شي: 711 يوان من صندوق بيه 710.
     */
    public function test_paying_a_supplier_more_than_the_yuan_box_is_rejected(): void
    {
        $this->transfer(100, 710);
        $invoice = $this->purchase(yuan: 14000);

        try {
            (new DistributeSupplierPayoff)->handle($this->superUser(), $invoice->supplier, 711, '2026-11-10');
            $this->fail('A payoff above the yuan box must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }

        $this->assertSame(0, Payoff::query()->count());
        $this->assertSame(710.0, (new YuanBox)->yuan());
    }

    /**
     * EN: Splitting an invoice moves a payoff's cost with its yuan, and the box does not move: a payoff of 200 yuan that cost
     *     28.17 $ becomes 144 yuan on the original and 56 yuan on the part, and the two still cost 28.17 $ together.
     * AR: تقسيم الفاتورة ينقل كلفة الدفعة ويّا يوانها، والصندوق ما يتحرك: دفعة 200 يوان كلفتها 28.17 $
     *     تصير 144 يوان على الأصلية و56 يوان على الجزء، والثنتين سوا بعدهم كلفتهم 28.17 $.
     */
    public function test_splitting_an_invoice_moves_the_cost_with_the_payoff(): void
    {
        $this->transfer(100, 710);
        $invoice = Invoice::factory()->purchase()->create(['exchange_rate' => 7, 'cbm_price' => 0, 'date' => '2026-11-02']);
        $line = InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'specific_description_id' => Item::factory()->create()->specificDescription->id,
            'boxes_count' => 10,
            'pieces_per_packet' => 24,
            'boxes_per_carton' => 1,
            'carton_cbm' => 0.05,
            'unit_cost' => 1,
            'price' => 240,
        ]);
        $this->pay($invoice, 200);

        $part = (new SplitPurchaseInvoice)->handle($invoice->fresh(), Container::factory()->create(), [$line->id => 4]);

        $this->assertEqualsWithDelta(144, $invoice->payoffs()->sum('amount'), 0.001);
        $this->assertEqualsWithDelta(56, $part->payoffs()->sum('amount'), 0.001);
        $this->assertEqualsWithDelta(28.17, Payoff::query()->sum('cost_usd'), 0.001);
        $this->assertSame(510.0, (new YuanBox)->yuan());
        $this->assertSame(71.83, (new YuanBox)->cost());
    }

    /**
     * EN: A payoff counts on its own date, so a closed month never changes: an invoice of October paid in November still owes
     *     its whole 2,000 $ at the end of October, with nothing in the yuan box and no exchange difference in October.
     *     At the end of November it owes 1,000 $, the box holds 14.08 $ of yuan, and November has the 14.08 $ gain.
     * AR: الدفعة تنحسب بتاريخها هي، فالشهر المسكّر ما يتغير: فاتورة بتشرين الأول اندفعت بتشرين الثاني يبقى دينها كله 2,000 $
     *     بنهاية تشرين الأول، وصندوق اليوان فارغ، وماكو فرق صرف بتشرين الأول.
     *     وبنهاية تشرين الثاني دينها 1,000 $، والصندوق بيه يوان بـ 14.08 $، وتشرين الثاني بيه ربح الـ 14.08 $.
     */
    public function test_payoff_counts_on_its_own_date(): void
    {
        $invoice = $this->purchase(yuan: 14000, date: '2026-10-10');
        $this->transfer(1000, 7100, '2026-11-05');
        $this->pay($invoice, 7000, '2026-11-10');

        $october = CompanyValue::at($this->endOf('2026-10-31'));
        $november = CompanyValue::at($this->endOf('2026-11-30'));

        $this->assertEqualsWithDelta(2000, $october->supplierBalance, 0.005);
        $this->assertEqualsWithDelta(0, $october->yuanBox, 0.005);
        $this->assertSame([], ProfitAndLoss::for($this->month('2026-10-01', '2026-10-31'))->externalRevenues);

        $this->assertEqualsWithDelta(1000, $november->supplierBalance, 0.005);
        $this->assertEqualsWithDelta(14.08, $november->yuanBox, 0.005);
        $this->assertEqualsWithDelta(14.08, collect(ProfitAndLoss::for($this->november())->externalRevenues)->sole()['amount'], 0.005);
    }

    /**
     * EN: A transfer whose yuan are still in the box can be deleted: its yuan leave the box and its dollars go back to the accountant's box.
     * AR: التحويل اللي يوانه بعده بالصندوق ينحذف: يوانه يطلع من الصندوق ودولاره يرجع لصندوق المحاسب.
     */
    public function test_transfer_still_in_the_box_can_be_deleted(): void
    {
        $this->generalInvoice(InvoiceType::Input, 5000);
        $transfer = $this->transfer(1000, 7100);

        $transfer->delete();

        $this->assertSame(0.0, (new YuanBox)->yuan());
        $this->assertSame(0.0, (new YuanBox)->cost());
        $this->assertEqualsWithDelta(5000, Invoice::accountantBalance($this->allTime()), 0.001);
    }

    /**
     * EN: A transfer whose yuan were paid out cannot be deleted, because the box would go below zero; the payoffs are deleted first.
     * AR: التحويل اللي يوانه انصرف ما ينحذف، لأن الصندوق يصير بالسالب؛ تنحذف الدفعات أول.
     */
    public function test_transfer_whose_yuan_were_paid_out_cannot_be_deleted(): void
    {
        $transfer = $this->transfer(1000, 7100);
        $this->pay($this->purchase(yuan: 14000), 7000);

        try {
            $transfer->delete();
            $this->fail('A transfer whose yuan were paid out must not be deleted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }

        $this->assertModelExists($transfer);
        $this->assertSame(100.0, (new YuanBox)->yuan());
    }

    /**
     * EN: Sends the dollars to China, changed into the given yuan, by a super user, and returns the invoice fresh.
     * AR: يحوّل الدولار للصين، متصرّف باليوان المحدد، من يوزر is_super، ويرجع الفاتورة fresh.
     */
    private function transfer(float $dollars, float $yuan, string $date = '2026-11-05'): Invoice
    {
        return (new TransferToChina)->handle($this->superUser(), $dollars, $yuan, $date)->fresh();
    }

    /**
     * EN: A purchase invoice of one line of the given yuan at 7 yuan for a dollar, not confirmed, on the given date.
     * AR: فاتورة شراء ببند واحد بمبلغ اليوان المحدد بسعر 7 يوان للدولار، غير مؤكدة، بالتاريخ المحدد.
     */
    private function purchase(float $yuan, string $date = '2026-11-02'): Invoice
    {
        $invoice = Invoice::factory()->purchase()->create(['exchange_rate' => 7, 'cbm_price' => 0, 'date' => $date]);

        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'price' => $yuan]);

        return $invoice->fresh();
    }

    /**
     * EN: Pays the yuan on the invoice, and returns the payoff fresh.
     * AR: يدفع اليوان على الفاتورة، ويرجع الدفعة fresh.
     */
    private function pay(Invoice $invoice, float $yuan, string $date = '2026-11-10'): Payoff
    {
        return Payoff::create(['invoice_id' => $invoice->id, 'amount' => $yuan, 'date' => $date])->fresh();
    }

    /**
     * EN: A general invoice of one line of the given dollars, in November.
     * AR: فاتورة عامة ببند واحد بالمبلغ المحدد بالدولار، بتشرين الثاني.
     */
    private function generalInvoice(InvoiceType $type, float $amount): Invoice
    {
        $invoice = Invoice::factory()->create(['type' => $type, 'date' => '2026-11-01']);

        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'price' => $amount]);

        return $invoice->fresh();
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
     * EN: Creates a super user.
     * AR: ينشئ يوزر is_super.
     */
    private function superUser(): User
    {
        return User::factory()->create(['is_super' => true]);
    }

    /**
     * EN: The last second of the day.
     * AR: آخر ثانية باليوم.
     */
    private function endOf(string $day): CarbonImmutable
    {
        return CarbonImmutable::parse("{$day} 23:59:59");
    }

    /**
     * EN: The period from the first day to the last, whole.
     * AR: الفترة من أول يوم لآخر يوم، كاملة.
     */
    private function month(string $first, string $last): Period
    {
        return new Period(CarbonImmutable::parse("{$first} 00:00:00"), $this->endOf($last));
    }

    /**
     * EN: The whole of November 2026.
     * AR: كل تشرين الثاني 2026.
     */
    private function november(): Period
    {
        return $this->month('2026-11-01', '2026-11-30');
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
