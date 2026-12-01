<?php

namespace Tests\Feature\Admin\Purchases;

use App\Invoices\FetchDollarRate;
use App\Invoices\FetchMerchantsBankDollarRate;
use App\Invoices\TransferToChina;
use App\Invoices\YuanBox;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The yuan box through the admin API: the transfer to China and the card of the financial dashboard, and the two screens
 * that pay a supplier, which never take more yuan than the box holds.
 */
class YuanBoxApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * EN: A transfer to China without its permission returns 403, and nothing is saved.
     * AR: التحويل للصين بدون صلاحيته يرجع 403، وما ينحفظ شي.
     */
    public function test_returns_403_when_the_user_may_not_transfer_to_china(): void
    {
        $this->actingAs($this->userWith('financial_dashboard.view', 'invoice.create'));

        $this->postJson('/admin-api/dashboard/yuan-box/transfer', ['dollars' => 1000, 'yuan' => 7100])->assertForbidden();

        $this->assertSame(0, Invoice::query()->yuanTransfers()->count());
    }

    /**
     * EN: A transfer to China is saved and returns 201, and the card then shows the box: 7,100 yuan that cost 1,000 $, at 7.10.
     * AR: التحويل للصين ينحفظ ويرجع 201، والبطاقة بعدها تعرض الصندوق: 7,100 يوان كلفتها 1,000 $، بسعر 7.10.
     */
    public function test_transfer_to_china_returns_201_and_the_card_shows_the_box(): void
    {
        $this->actingAs($this->userWith('financial_dashboard.view', 'financial_dashboard.transfer_to_china', 'invoice.create'));

        $this->postJson('/admin-api/dashboard/yuan-box/transfer', ['dollars' => 1000, 'yuan' => 7100])->assertCreated();

        $this->getJson('/admin-api/dashboard/yuan-box')
            ->assertOk()
            ->assertJsonPath('yuan', fn (mixed $yuan): bool => abs($yuan - 7100) < 0.001)
            ->assertJsonPath('cost', fn (mixed $cost): bool => abs($cost - 1000) < 0.001)
            ->assertJsonPath('average_rate', fn (mixed $rate): bool => abs($rate - 7.1) < 0.0001)
            ->assertJsonPath('can_transfer', true);
    }

    /**
     * EN: Yuan that make a rate out of the market return 422 on the yuan, and nothing is saved: 71,000 yuan for 1,000 $.
     * AR: اليوان اللي يطلّع سعر برا السوق يرجع 422 على اليوان، وما ينحفظ شي: 71,000 يوان مقابل 1,000 $.
     */
    public function test_returns_422_when_the_transfer_rate_is_out_of_the_market(): void
    {
        $this->actingAs($this->userWith('financial_dashboard.view', 'financial_dashboard.transfer_to_china', 'invoice.create'));

        $this->postJson('/admin-api/dashboard/yuan-box/transfer', ['dollars' => 1000, 'yuan' => 71000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('yuan');

        $this->assertSame(0, Invoice::query()->yuanTransfers()->count());
    }

    /**
     * EN: A payoff above the yuan box returns 422 on the amount, and one the box covers is saved: 701 then 700 yuan from a box of 700.
     * AR: الدفعة الأكثر من صندوق اليوان ترجع 422 على المبلغ، واللي يغطيها الصندوق تنحفظ: 701 وبعدها 700 يوان من صندوق بيه 700.
     */
    public function test_returns_422_when_a_payoff_is_above_the_yuan_box(): void
    {
        (new TransferToChina)->handle(User::factory()->create(['is_super' => true]), 100, 700, '2026-11-05');
        $invoice = Invoice::factory()->purchase()->create(['exchange_rate' => 7]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'price' => 1000]);
        $this->actingAs($this->userWith('payoff.view', 'payoff.create'));

        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/payoffs", ['amount' => 701, 'date' => '2026-11-10'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');
        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/payoffs", ['amount' => 700, 'date' => '2026-11-10'])->assertCreated();

        $this->assertSame(0.0, (new YuanBox)->yuan());
    }

    /**
     * EN: An initial payment above the yuan box returns 422 on the initial payment, and the invoice is not saved.
     * AR: الدفعة الأولية الأكثر من صندوق اليوان ترجع 422 على الدفعة الأولية، والفاتورة ما تنحفظ.
     */
    public function test_returns_422_when_the_initial_payment_is_above_the_yuan_box(): void
    {
        Storage::fake('public');
        // The new invoice asks the banks for the exchange rate when it opens; the test never goes out to them.
        $this->mock(FetchDollarRate::class, fn (MockInterface $mock) => $mock->shouldReceive('handle')->andReturn(6.7));
        $this->mock(FetchMerchantsBankDollarRate::class, fn (MockInterface $mock) => $mock->shouldReceive('handle')->andReturn(null));
        $this->actingAs(User::factory()->create(['is_active' => true, 'is_super' => true]));
        $this->getJson('/admin-api/purchase-invoices/create')->assertOk();

        $this->postJson('/admin-api/purchase-invoices', [
            'name' => 'Sunglasses order',
            'supplier_id' => Supplier::factory()->create()->id,
            'invoice_category_id' => InvoiceCategory::factory()->create()->id,
            'date' => '2026-11-10',
            'exchange_rate' => 6.7,
            'dinar_rate' => 170,
            'cbm_price' => 120,
            'initial_payment' => 500,
            'items' => [[
                'specific_description_id' => Item::factory()->create()->specificDescription->id,
                'entry_unit' => 'packets',
                'boxes_count' => 12,
                'pieces_per_packet' => 24,
                'boxes_per_carton' => 1,
                'carton_cbm' => 0.12,
                'unit_cost' => 3.5,
                'groups' => [],
                'colors' => [],
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('initial_payment');

        $this->assertSame(0, Invoice::query()->purchases()->count());
    }

    /**
     * EN: An active user with the given permissions.
     * AR: يوزر فعّال بالصلاحيات المحددة.
     */
    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);

        foreach ($permissions as $permission) {
            DB::table('user_permissions')->insert(['user_id' => $user->id, 'permission' => $permission]);
        }

        return $user;
    }
}
