<?php

namespace Tests\Unit;

use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Invoices\TransferCashierMoney;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SpecificDescription;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TransferCashierMoneyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * EN: A transfer moves all the money on the cashier: an input invoice on the cashier, with no images, and one line of the amount
     *     under the cash transfer description, when the dinars were changed into what they were sold for.
     * AR: التحويل ينقل كل الفلوس اللي على الكاشير: فاتورة داخل على الكاشير، بدون صور، وبيها بند واحد بالمبلغ تحت وصف تحويل الكاش،
     *     لمن الدينار يتصرّف بنفس قيمة بيعته.
     */
    public function test_transfer_creates_an_input_invoice_with_one_cash_transfer_line(): void
    {
        $actor = $this->superUser();
        $cashier = User::factory()->cashier()->create();
        $this->sale($cashier, OrderPaymentType::Cash, 1000);
        $description = SpecificDescription::query()->where('transfer_type', OrderPaymentType::Cash)->firstOrFail();

        $invoice = (new TransferCashierMoney)->handle($actor, $cashier, 1000, '2026-09-10', 'Evening shift')->fresh();

        $this->assertSame(InvoiceType::Input, $invoice->type);
        $this->assertSame($description->general_description_id, $invoice->general_description_id);
        $this->assertSame($cashier->id, $invoice->cashier_id);
        $this->assertSame($actor->id, $invoice->user_id);
        $this->assertSame('2026-09-10', $invoice->date->toDateString());
        $this->assertSame([], $invoice->images);
        $this->assertSame('Evening shift', $invoice->notes);
        $this->assertEquals(1000, $invoice->amount);

        $this->assertSame(1, $invoice->items()->count());
        $this->assertSame($description->id, $invoice->items()->first()->specific_description_id);
    }

    /**
     * EN: Each user is missing one of the two permissions a transfer needs.
     * AR: كل يوزر ناقصته وحدة من الصلاحيتين اللي يحتاجهن التحويل.
     *
     * @return array<string, array{list<string>}>
     */
    public static function usersMissingOnePermission(): array
    {
        return [
            'without the transfer permission' => [['invoice.create']],
            'without invoice.create' => [['financial_dashboard.transfer_cashier_money']],
        ];
    }

    /**
     * EN: A user needs both the transfer permission and invoice.create; missing one of them rejects the transfer, and nothing is saved.
     * AR: اليوزر يحتاج صلاحية التحويل و invoice.create سوية؛ إذا ناقصته وحدة ينرفض التحويل، وما ينحفظ شي.
     *
     * @param  list<string>  $permissions
     */
    #[DataProvider('usersMissingOnePermission')]
    public function test_user_needs_both_permissions_to_transfer(array $permissions): void
    {
        $actor = User::factory()->create();
        DB::table('user_permissions')->insert(array_map(
            fn (string $permission): array => ['user_id' => $actor->id, 'permission' => $permission],
            $permissions,
        ));
        $cashier = User::factory()->cashier()->create();
        $this->sale($cashier, OrderPaymentType::Cash, 1000);

        try {
            (new TransferCashierMoney)->handle($actor, $cashier, 500, '2026-09-10');
            $this->fail('A user missing a permission must not transfer.');
        } catch (AuthorizationException) {
            //
        }

        $this->assertSame(0, Invoice::query()->revenues()->count());
    }

    /**
     * EN: The transfer card lists every cashier, even one with nothing on them, and anyone else who holds dinars from a cash sale,
     *     such as a manager who sold in cash without the cashier flag. A user who only sold postpaid, or sold nothing, is not listed.
     * AR: بطاقة التحويل تعرض كل كاشير، حتى اللي ما عليه شي، وأي أحد ثاني عليه دينار من بيعة كاش،
     *     مثل مدير باع كاش وهو مو معلَّم كاشير. اليوزر اللي باع آجل بس، أو ما باع شي، ما يطلع.
     */
    public function test_every_cashier_and_anyone_holding_dinars_is_listed(): void
    {
        $cashier = User::factory()->cashier()->create(['name' => 'A cashier with nothing']);
        $manager = User::factory()->create(['name' => 'B manager who sold in cash', 'is_super' => true]);
        $this->sale($manager, OrderPaymentType::Cash, 1000);
        $this->sale(User::factory()->create(['name' => 'C postpaid seller']), OrderPaymentType::Postpaid, 1000);
        User::factory()->create(['name' => 'D sold nothing']);

        $holders = (new TransferCashierMoney)->holders();

        $this->assertSame([$cashier->id, $manager->id], $holders->pluck('id')->all());
    }

    /**
     * EN: The dinars on a seller who is not flagged as a cashier are transferred like a cashier's: 1,000 $ sold at 170 and changed
     *     into 1,000 $ give an invoice of 1,000 $ on that seller, and nothing is left on them.
     * AR: الدينار اللي على بيّاع مو معلَّم كاشير ينتقل مثل دينار الكاشير: 1,000 $ انباعت بسعر 170 وتصرّفت بـ 1,000 $
     *     تعطي فاتورة بـ 1,000 $ على هذا البيّاع، وما يبقى عليه شي.
     */
    public function test_money_on_a_seller_who_is_not_a_cashier_is_transferred(): void
    {
        $seller = User::factory()->create();
        $this->sale($seller, OrderPaymentType::Cash, 1000);

        $invoice = (new TransferCashierMoney)->handle($this->superUser(), $seller, 1000, '2026-11-30')->fresh();

        $this->assertEquals(1000, $invoice->amount);
        $this->assertSame($seller->id, $invoice->cashier_id);
        $this->assertSame(0.0, (new TransferCashierMoney)->dinarsOn($seller));
    }

    /**
     * EN: Creates an order of the payment type sold by the cashier, with one line of the given amount.
     * AR: ينشئ أوردر بطريقة الدفع المحددة باعه الكاشير، بيه بند واحد بالمبلغ المحدد.
     */
    private function sale(User $cashier, OrderPaymentType $paymentType, float $amount): void
    {
        $order = Order::factory()->create(['cashier_id' => $cashier->id, 'payment_type' => $paymentType]);

        OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => 1, 'price' => $amount]);
    }

    /**
     * EN: Creates a super user.
     * AR: ينشئ يوزر is_super.
     */
    private function superUser(): User
    {
        return User::factory()->create(['is_super' => true]);
    }
}
