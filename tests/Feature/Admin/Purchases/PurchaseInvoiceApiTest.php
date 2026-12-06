<?php

namespace Tests\Feature\Admin\Purchases;

use App\Enums\ExchangeRateSource;
use App\Enums\InvoiceStage;
use App\Enums\InvoiceStatus;
use App\Invoices\FetchDollarRate;
use App\Invoices\FetchMerchantsBankDollarRate;
use App\Invoices\TransferToChina;
use App\Metrics\Period;
use App\Models\Batch;
use App\Models\Color;
use App\Models\Container;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\LensPower;
use App\Models\Payoff;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class PurchaseInvoiceApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);

        foreach ($permissions as $permission) {
            DB::table('user_permissions')->insert(['user_id' => $user->id, 'permission' => $permission]);
        }

        return $user;
    }

    private function bankAnswers(?float $rate): void
    {
        $this->mock(FetchDollarRate::class, fn (MockInterface $mock) => $mock->shouldReceive('handle')->andReturn($rate));
        $this->mock(FetchMerchantsBankDollarRate::class, fn (MockInterface $mock) => $mock->shouldReceive('handle')->andReturn(null));
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    private function payload(array $line = [], array $invoice = []): array
    {
        return [
            'supplier_id' => Supplier::factory()->create()->id,
            'invoice_category_id' => InvoiceCategory::factory()->create()->id,
            'date' => '2026-11-02',
            'exchange_rate' => 7,
            'dinar_rate' => 170,
            'cbm_price' => 120,
            'items' => [[
                'specific_description_id' => Item::factory()->create()->specificDescription->id,
                'entry_unit' => 'packets',
                'boxes_count' => 10,
                'pieces_per_packet' => 24,
                'boxes_per_carton' => 2,
                'carton_cbm' => 0.1,
                'unit_cost' => 2,
                'colors' => [],
                'groups' => [],
                ...$line,
            ]],
            ...$invoice,
        ];
    }

    /**
     * EN: Only the purchase invoices are listed, searched by name or supplier, filtered by status, with the next steps of each row.
     * AR: تنعرض بس فواتير الشراء، تنبحث بالاسم أو المورد، وتتفلتر بالحالة، ويا الخطوات الجاية لكل صف.
     */
    public function test_the_list_shows_only_purchase_invoices_with_their_filters(): void
    {
        $supplier = Supplier::factory()->create(['name_ar' => 'علي']);
        Invoice::factory()->purchase()->create(['supplier_id' => $supplier->id]);
        Invoice::factory()->purchase()->importerConfirmed()->create();
        Invoice::factory()->create();

        $this->actingAs($this->userWith('invoice.view', 'invoice.update'));

        $this->getJson('/admin-api/purchase-invoices')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/admin-api/purchase-invoices?search='.rawurlencode('علي'))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.supplier.name', 'علي')
            ->assertJsonPath('data.0.stage.value', InvoiceStage::InProduction->value)
            ->assertJsonPath('data.0.can.advance_stage', true);
        $this->getJson('/admin-api/purchase-invoices?filter[status]=importer_confirmed')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.awaited_confirmation.value', 'receiver');
    }

    /**
     * EN: The list needs the view permission.
     * AR: القائمة تحتاج صلاحية العرض.
     */
    public function test_the_list_needs_the_permission(): void
    {
        $this->actingAs($this->userWith())->getJson('/admin-api/purchase-invoices')->assertForbidden();
    }

    /**
     * EN: Creating an invoice saves its line with its price, groups by power and colors, confirms it as the importer,
     *     turns the initial payment into its first payoff, and keeps the bank's rate for a user without the rate permission.
     * AR: إنشاء الفاتورة يحفظ بندها بسعره ومجموعاته حسب الدرجة وألوانه، ويأكدها كمستورد،
     *     ويخلي الدفعة الأولى أول تسديد إلها، ويبقي سعر البنك لليوزر اللي ما عنده صلاحية السعر.
     */
    public function test_create_saves_the_lines_groups_colors_and_initial_payment(): void
    {
        $this->fundYuanBox();
        $this->bankAnswers(6.8);
        [$low, $high] = [LensPower::factory()->create(['value' => 1]), LensPower::factory()->create(['value' => 1.5])];
        [$red, $black] = [Color::factory()->create(['name' => 'Red']), Color::factory()->create(['name' => 'Black'])];
        $this->actingAs($user = $this->userWith('invoice.view', 'invoice.create'));

        $this->getJson('/admin-api/purchase-invoices/create')->assertOk()
            ->assertJsonPath('exchange_rate', 6.8)
            ->assertJsonPath('exchange_rate_source.value', 'agricultural_bank_of_china')
            ->assertJsonPath('can_change_exchange_rate', false);

        $id = $this->postJson('/admin-api/purchase-invoices', $this->payload([
            'groups' => [['lens_power_id' => $low->id, 'boxes_count' => 6], ['lens_power_id' => $high->id, 'boxes_count' => 4]],
            'colors' => [['color_id' => $red->id, 'pieces' => 12], ['color_id' => $black->id, 'pieces' => 12]],
        ], ['exchange_rate' => 9, 'initial_payment' => 100]))->assertCreated()->json('data.id');

        $invoice = Invoice::query()->findOrFail($id);
        $this->assertEqualsWithDelta(6.8, $invoice->exchange_rate, 0.0001);
        $this->assertSame(InvoiceStatus::ImporterConfirmed, $invoice->status);
        $this->assertSame($user->id, $invoice->importer_checker_id);
        $this->assertEqualsWithDelta(480, $invoice->amount, 0.001);
        $this->assertEqualsWithDelta(100, $invoice->paid_amount, 0.001);
        $this->assertTrue(Payoff::query()->sole()->is_initial_payment);
        $this->assertEquals([$low->id => 144, $high->id => 96], Batch::query()->pluck('quantity', 'lens_power_id')->all());
        $this->assertSame(2, InvoiceItem::query()->where('invoice_id', $id)->sole()->colors()->count());
    }

    /**
     * EN: A line typed in dozens is saved in packets: 20 dozens of a packet of 24 pieces are 10 packets.
     * AR: البند المكتوب بالدرزن ينحفظ بالباكيتات: 20 درزن من باكيت 24 قطعة هي 10 باكيتات.
     */
    public function test_a_line_typed_in_dozens_is_saved_in_packets(): void
    {
        $this->bankAnswers(7);
        $this->actingAs($this->userWith('invoice.view', 'invoice.create'));
        $this->getJson('/admin-api/purchase-invoices/create');

        $this->postJson('/admin-api/purchase-invoices', $this->payload(['entry_unit' => 'dozens', 'sets' => 20, 'boxes_count' => null]))->assertCreated();

        $this->assertEqualsWithDelta(10, InvoiceItem::query()->sole()->boxes_count, 0.0001);
    }

    /**
     * EN: The rules of the form are kept: groups that do not add up to the packets, colors that do not fill the packet,
     *     dozens that do not make whole packets, a dollar rate out of range, and an initial payment above the amount are refused.
     * AR: قواعد الفورم تنحفظ: المجموعات اللي ما يطلع مجموعها الباكيتات، والألوان اللي ما تملي الباكيت،
     *     والدرازن اللي ما تسوي باكيتات كاملة، وسعر الدولار برا الحدود، والدفعة الأولى الأكثر من المبلغ تنرفض.
     */
    public function test_the_form_rules_are_kept(): void
    {
        $this->bankAnswers(7);
        $power = LensPower::factory()->create(['value' => 1]);
        $color = Color::factory()->create();
        $this->actingAs($this->userWith('invoice.view', 'invoice.create'));
        $this->getJson('/admin-api/purchase-invoices/create');

        $this->postJson('/admin-api/purchase-invoices', $this->payload(['groups' => [['lens_power_id' => $power->id, 'boxes_count' => 8]]]))
            ->assertJsonValidationErrors('items.0.groups');
        $this->postJson('/admin-api/purchase-invoices', $this->payload(['colors' => [['color_id' => $color->id, 'pieces' => 20]]]))
            ->assertJsonValidationErrors('items.0.colors');
        $this->postJson('/admin-api/purchase-invoices', $this->payload(['entry_unit' => 'dozens', 'sets' => 21, 'pieces_per_packet' => 20]))
            ->assertJsonValidationErrors('items.0.sets');
        $this->postJson('/admin-api/purchase-invoices', $this->payload([], ['dinar_rate' => 1800]))
            ->assertJsonValidationErrors('dinar_rate');
        $this->postJson('/admin-api/purchase-invoices', $this->payload([], ['initial_payment' => 5000]))
            ->assertJsonValidationErrors('initial_payment');
        $this->postJson('/admin-api/purchase-invoices', $this->payload([], ['items' => []]))
            ->assertJsonValidationErrors('items');

        $this->assertSame(0, Invoice::query()->count());
    }

    /**
     * EN: Each line chooses its colors freely: the same item with the same two colors on two lines is saved;
     *     only a color written twice inside the same line is refused, on that line alone.
     * AR: كل بند يختار ألوانه بكيفه: نفس المادة بنفس اللونين ببندين تنحفظ؛
     *     بس اللون المكتوب مرتين بنفس البند ينرفض، على هذا البند بس.
     */
    public function test_lines_may_share_colors_but_a_line_may_not_repeat_one(): void
    {
        $this->bankAnswers(7);
        [$red, $black] = [Color::factory()->create(), Color::factory()->create()];
        $this->actingAs($this->userWith('invoice.view', 'invoice.create'));
        $this->getJson('/admin-api/purchase-invoices/create');

        $payload = $this->payload(['colors' => [['color_id' => $red->id, 'pieces' => 12], ['color_id' => $black->id, 'pieces' => 12]]]);
        $line = $payload['items'][0];
        $redTwice = [...$line, 'colors' => [['color_id' => $red->id, 'pieces' => 12], ['color_id' => $red->id, 'pieces' => 12]]];

        $this->postJson('/admin-api/purchase-invoices', [...$payload, 'items' => [$line, $redTwice]])
            ->assertJsonValidationErrors('items.1.colors.1.color_id')
            ->assertJsonMissingValidationErrors(['items.0.colors.0.color_id', 'items.0.colors.1.color_id']);
        $this->assertSame(0, Invoice::query()->count());

        $this->postJson('/admin-api/purchase-invoices', [...$payload, 'items' => [$line, $line]])->assertCreated();

        $lines = InvoiceItem::query()->get();
        $this->assertCount(2, $lines);

        foreach ($lines as $saved) {
            $this->assertEqualsCanonicalizing([$red->id, $black->id], $saved->colors()->pluck('color_id')->all());
        }
    }

    /**
     * EN: The create form reads a supplier's Excel file: it needs the create permission and an xlsx file, and sends back
     *     the file's lines and totals as read, without saving anything.
     * AR: فورم الإنشاء يقرا ملف Excel مال المورد: يحتاج صلاحية الإنشاء وملف xlsx، ويرجّع
     *     بنود الملف ومجاميعه مثل ما انقرت، بدون ما يحفظ أي شي.
     */
    public function test_the_create_form_reads_a_suppliers_excel_file(): void
    {
        $file = fn (): UploadedFile => new UploadedFile(base_path('tests/Fixtures/purchase-excel/synthetic-reading-glasses.xlsx'), 'reading-glasses.xlsx', test: true);

        $this->actingAs($this->userWith('invoice.view'))->postJson('/admin-api/purchase-invoices/excel', ['file' => $file()])->assertForbidden();

        $this->actingAs($this->userWith('invoice.view', 'invoice.create'));
        $this->postJson('/admin-api/purchase-invoices/excel', ['file' => UploadedFile::fake()->create('order.pdf', 10, 'application/pdf')])
            ->assertJsonValidationErrors('file');

        $response = $this->postJson('/admin-api/purchase-invoices/excel', ['file' => $file()])->assertOk()->assertJsonCount(6, 'lines');
        $this->assertEquals(300, $response->json('summary.read.packets'));
        $this->assertEquals(12000, $response->json('summary.written.amount'));
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceItem::query()->count());
    }

    /**
     * EN: The factory template download requires purchase creation permission, and the blank workbook has no items to import.
     * AR: تنزيل قالب المعمل يحتاج صلاحية إنشاء فاتورة شراء، والقالب الفارغ ما بي بنود للاستيراد.
     */
    public function test_the_factory_template_requires_create_permission_and_starts_blank(): void
    {
        $url = '/admin-api/purchase-invoices/excel/template';
        $this->actingAs($this->userWith('invoice.view'))->getJson($url)->assertForbidden();
        $this->actingAs($this->userWith('invoice.create'));

        $template = $this->get($url)->assertDownload('AKA-purchase-invoice-template.xlsx')->streamedContent();

        $this->postJson('/admin-api/purchase-invoices/excel', [
            'file' => UploadedFile::fake()->createWithContent('order.xlsx', $template),
        ])->assertJsonValidationErrors('file');
    }

    /**
     * EN: Uploading either AKA template to the other importer explains which screen accepts the file.
     * AR: رفع أي قالب AKA بمكان القالب الثاني يوضح للمستخدم الشاشة الصحيحة للملف.
     */
    public function test_the_excel_imports_explain_when_the_other_aka_template_is_uploaded(): void
    {
        $this->actingAs($this->userWith('invoice.create', 'item.create'));
        $items = $this->get('/admin-api/items/excel/template?languages[]=ar')->assertOk()->streamedContent();
        $purchases = $this->get('/admin-api/purchase-invoices/excel/template?languages[]=zh_CN')->assertOk()->streamedContent();

        $this->postJson('/admin-api/purchase-invoices/excel', [
            'file' => UploadedFile::fake()->createWithContent('renamed.xlsx', $items),
        ])->assertJsonValidationErrors('file')->assertJsonPath('errors.file.0', __('invoices.excel.items_template'));
        $this->postJson('/admin-api/items/excel', [
            'file' => UploadedFile::fake()->createWithContent('renamed.xlsx', $purchases),
        ])->assertJsonValidationErrors('file')->assertJsonPath('errors.file.0', __('item_excel.purchase_template'));
    }

    /**
     * EN: A filled factory workbook resolves a leading-zero item code, colors and powers, imports carton volume, and checks the declared amount.
     * AR: قالب المعمل بعد تعبئته يطابق الكود اللي يبدي بصفر والألوان والدرجات، يستورد حجم الكارتون ويدقق المبلغ المكتوب.
     */
    public function test_the_factory_template_imports_and_checks_filled_rows(): void
    {
        $item = Item::factory()->create(['name' => '001', 'pieces_per_packet' => 24]);
        $black = Color::factory()->create(['name' => 'Black']);
        $power = LensPower::factory()->create(['value' => 0.5]);
        $this->actingAs($this->userWith('invoice.create'));

        $response = $this->postJson('/admin-api/purchase-invoices/excel', ['file' => $this->filledFactoryTemplate([
            ['001', 25, 24, 20, 1.5, 0.045, 'Black:24', '+0.50:25', 2, 600, 950],
        ])]);

        $response->assertOk()->assertJsonCount(1, 'lines')
            ->assertJsonPath('lines.0.code', '001')
            ->assertJsonPath('lines.0.item.specific_description_id', $item->specificDescription->id)
            ->assertJsonPath('lines.0.carton_cbm', 0.045)
            ->assertJsonPath('lines.0.colors.0.color_id', $black->id)
            ->assertJsonPath('lines.0.groups.0.lens_power_id', $power->id)
            ->assertJsonPath('lines.0.amount', 900)
            ->assertJsonCount(1, 'lines.0.issues')
            ->assertJsonPath('lines.0.issues.0.type', 'amount_differs')
            ->assertJsonPath('lines.0.issues.0.row', 4);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
    }

    /**
     * EN: A row with a blank item code, missing quantity and invalid carton volume is kept and each problem is reported on its original row.
     * AR: السطر اللي ناقصه كود وكمية وحجم الكارتون ماله غلط يبقى بالاستيراد، وكل مشكلة تطلع ويا رقم سطرها الأصلي.
     */
    public function test_the_factory_template_keeps_incomplete_rows_and_reports_the_cells(): void
    {
        Item::factory()->create(['name' => 'A-02', 'pieces_per_packet' => 24]);
        $this->actingAs($this->userWith('invoice.create'));

        $response = $this->postJson('/admin-api/purchase-invoices/excel', ['file' => $this->filledFactoryTemplate([
            ['A-02', 25, 24, 20, 1.5, 0.045],
            [],
            [null, null, 24, 20, 0, 'unknown'],
        ])]);

        $response->assertOk()->assertJsonCount(2, 'lines')
            ->assertJsonPath('lines.1.rows', [6])
            ->assertJsonPath('lines.1.item', null)
            ->assertJsonPath('lines.1.packets', null)
            ->assertJsonPath('lines.1.carton_cbm', null)
            ->assertJsonPath('lines.1.amount', null)
            ->assertJsonPath('summary.read.amount', null);
        $issues = collect($response->json('lines.1.issues'))->keyBy('type');
        $this->assertSame(6, $issues['missing_item_code']['row']);
        $this->assertSame(['packets'], $issues['missing_numbers']['values']['fields']);
        $this->assertSame(['carton_cbm'], $issues['invalid_numbers']['values']['fields']);
    }

    /**
     * EN: The workbook can be read by column heading after a factory moves a column or removes one it could not fill.
     * AR: النظام يقرأ الأعمدة حسب عناوينها إذا المعمل غيّر ترتيبها أو حذف عمود ما گدر يعبّيه.
     */
    public function test_the_factory_template_reads_reordered_columns_and_reports_missing_fields(): void
    {
        $item = Item::factory()->create(['name' => 'A-02', 'pieces_per_packet' => 24]);
        $this->actingAs($this->userWith('invoice.create'));

        $response = $this->postJson('/admin-api/purchase-invoices/excel', ['file' => $this->filledFactoryTemplate(
            [[1.5, 'A-02', 24, 20, 25]],
            ['Piece price (CNY)', 'Item code', 'Pieces per packet', 'Packets per carton', 'Packets ordered'],
        )]);

        $response->assertOk()
            ->assertJsonPath('lines.0.item.specific_description_id', $item->specificDescription->id)
            ->assertJsonPath('lines.0.amount', 900)
            ->assertJsonPath('lines.0.carton_cbm', null)
            ->assertJsonPath('lines.0.issues.0.type', 'missing_numbers')
            ->assertJsonPath('lines.0.issues.0.values.fields', ['carton_cbm']);
    }

    /**
     * A workbook in the previous generated template, which factories may still hold.
     *
     * @param  list<list<string|float|int|null>>  $rows
     * @param  list<string>|null  $headings
     */
    private function filledFactoryTemplate(array $rows, ?array $headings = null): UploadedFile
    {
        $headings ??= ['Item code', 'Packets ordered', 'Pieces per packet', 'Packets per carton', 'Piece price (CNY)', 'Carton volume (m³)', 'Colors', 'Lens powers', 'Cartons (optional)', 'Total pieces (optional)', 'Line amount (CNY, optional)'];
        $path = tempnam(sys_get_temp_dir(), 'purchase-test-');
        $writer = new Writer;
        $writer->openToFile($path);

        try {
            foreach ([['AKA Purchase Order'], $headings, ['Fill from row 4'], ...$rows] as $row) {
                $writer->addRow(Row::fromValues($row));
            }

            $writer->close();

            return UploadedFile::fake()->createWithContent('order.xlsx', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    /**
     * EN: Editing an invoice changes its lines: a kept line is updated, a removed one is deleted, and the amounts follow.
     * AR: تعديل الفاتورة يغيّر بنودها: البند الباقي يتحدث، والمحذوف ينحذف، والمبالغ تتبعها.
     */
    public function test_update_saves_the_lines_and_recalculates(): void
    {
        $invoice = Invoice::factory()->purchase()->create(['exchange_rate' => 7, 'dinar_rate' => 170, 'invoice_category_id' => InvoiceCategory::factory()]);
        $kept = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'boxes_count' => 10, 'pieces_per_packet' => 24, 'boxes_per_carton' => 1, 'carton_cbm' => 0.05, 'unit_cost' => 2, 'price' => 480]);
        $removed = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'boxes_count' => 5, 'pieces_per_packet' => 24, 'boxes_per_carton' => 1, 'carton_cbm' => 0.05, 'unit_cost' => 1, 'price' => 120]);
        $this->actingAs($this->userWith('invoice.view', 'invoice.update'));

        $form = $this->getJson("/admin-api/purchase-invoices/{$invoice->id}")->assertOk()->json('data');
        $this->assertCount(2, $form['items']);

        $line = collect($form['items'])->firstWhere('id', $kept->id);
        $this->putJson("/admin-api/purchase-invoices/{$invoice->id}", [
            ...collect($form)->only(['supplier_id', 'invoice_category_id', 'date', 'exchange_rate', 'dinar_rate', 'cbm_price', 'notes'])->all(),
            'items' => [[...$line, 'boxes_count' => 20]],
        ])->assertOk();

        $this->assertSoftDeleted($removed);
        $this->assertEqualsWithDelta(960, $invoice->fresh()->amount, 0.001);
    }

    /**
     * EN: An invoice the receiver confirmed cannot be edited.
     * AR: الفاتورة اللي أكدها المستلم ما تتعدل.
     */
    public function test_a_confirmed_invoice_cannot_be_edited(): void
    {
        $invoice = Invoice::factory()->purchase()->confirmed()->create();
        $this->actingAs($this->userWith('invoice.view', 'invoice.update'));

        $this->putJson("/admin-api/purchase-invoices/{$invoice->id}", ['items' => []])->assertForbidden();
    }

    /**
     * EN: The stage moves one step forward, and the receiver confirms by writing the invoice amount again; a wrong amount is refused.
     * AR: المرحلة تتقدم خطوة وحدة، والمستلم يأكد بكتابة مبلغ الفاتورة مرة ثانية، والمبلغ الغلط ينرفض.
     */
    public function test_advance_stage_and_confirm_as_the_receiver(): void
    {
        $invoice = Invoice::factory()->purchase()->importerConfirmed()->create();
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'boxes_count' => 10, 'pieces_per_packet' => 24, 'boxes_per_carton' => 1, 'carton_cbm' => 0.05, 'unit_cost' => 2, 'price' => 480]);
        $this->actingAs($this->userWith('invoice.view', 'invoice.update', 'invoice.confirm_as_receiver'));

        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/advance-stage")->assertOk();
        $this->assertSame(InvoiceStage::Manufactured, $invoice->fresh()->stage);

        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/confirm", ['amount' => 100])->assertJsonValidationErrors('amount');
        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/confirm", ['amount' => 480])->assertOk();
        $this->assertSame(InvoiceStatus::Confirmed, $invoice->fresh()->status);
    }

    /**
     * EN: Moving an invoice on the way to "Received in Iraq" fixes the bank's rate of that day (7.30) as the invoice's rate, and keeps
     *     the rate it was bought at (7.10). The line's dollar cost and the payoff's exchange difference follow the fixed rate: a piece
     *     at 7.30 yuan is 1 $, and 1,752 yuan that cost 250.29 $ from the yuan box are worth 240 $ at 7.30, a loss of 10.29 $.
     * AR: نقل فاتورة بالطريق لـ "تم الاستلام في العراق" يثبّت سعر البنك ذاك اليوم (7.30) كسعر الفاتورة، ويبقي سعر الشراء (7.10) محفوظ.
     *     كلفة البند بالدولار وفرق صرف التسديد يمشون على سعر التثبيت: القطعة بـ 7.30 يوان تساوي 1 $، و1,752 يوان كلفت 250.29 $
     *     من صندوق اليوان تسوه 240 $ على 7.30، يعني خسارة 10.29 $.
     */
    public function test_receiving_in_iraq_fixes_the_banks_rate_and_the_costs_follow_it(): void
    {
        $this->bankAnswers(7.3);
        $invoice = $this->invoiceOnTheWay();
        (new TransferToChina)->handle(User::factory()->create(['is_super' => true]), 1000, 7000, '2026-11-05');
        Payoff::create(['invoice_id' => $invoice->id, 'amount' => 1752, 'date' => '2026-11-10']);
        $this->actingAs($this->userWith('invoice.view', 'invoice.update'));

        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/advance-stage")->assertOk();

        $invoice->refresh();
        $this->assertSame(InvoiceStage::Received, $invoice->stage);
        $this->assertEqualsWithDelta(7.3, $invoice->exchange_rate, 0.0001);
        $this->assertEqualsWithDelta(7.1, $invoice->initial_exchange_rate, 0.0001);
        $this->assertSame(ExchangeRateSource::AgriculturalBankOfChina, $invoice->exchange_rate_source);
        $this->assertNotNull($invoice->exchange_rate_fixed_at);
        $this->assertEqualsWithDelta(1.0, $invoice->items()->sole()->unit_cost_usd, 0.0001);
        $this->assertEqualsWithDelta(240, $invoice->amount_usd, 0.01);
        $this->assertEqualsWithDelta(-10.29, Payoff::exchangeDifference(new Period(null, null)), 0.001);
    }

    /**
     * EN: The fixed rate is the bank's, unless a user allowed to change the rate types another one, which is saved as typed by hand.
     *     A rate typed by a user without that permission is ignored, and the bank's is fixed.
     * AR: سعر التثبيت هو سعر البنك، إلا إذا اليوزر اللي عنده صلاحية تعديل السعر كتب غيره، فينحفظ كيدوي.
     *     والسعر اللي يكتبه يوزر ما عنده الصلاحية ينهمل، وينثبت سعر البنك.
     */
    public function test_a_user_allowed_to_change_the_rate_types_the_fixed_rate(): void
    {
        $this->bankAnswers(7.3);
        $typedByHand = $this->invoiceOnTheWay();
        $notAllowed = $this->invoiceOnTheWay();

        $this->actingAs($this->userWith('invoice.view', 'invoice.update', 'invoice.edit_exchange_rate'))
            ->postJson("/admin-api/purchase-invoices/{$typedByHand->id}/advance-stage", ['exchange_rate' => 7.5])->assertOk();
        $this->actingAs($this->userWith('invoice.view', 'invoice.update'))
            ->postJson("/admin-api/purchase-invoices/{$notAllowed->id}/advance-stage", ['exchange_rate' => 7.5])->assertOk();

        $this->assertEqualsWithDelta(7.5, $typedByHand->fresh()->exchange_rate, 0.0001);
        $this->assertSame(ExchangeRateSource::Manual, $typedByHand->fresh()->exchange_rate_source);
        $this->assertEqualsWithDelta(7.3, $notAllowed->fresh()->exchange_rate, 0.0001);
        $this->assertSame(ExchangeRateSource::AgriculturalBankOfChina, $notAllowed->fresh()->exchange_rate_source);
    }

    /**
     * EN: When no bank answers, the invoice is not received without a typed rate: it is refused on the rate, and stays on the way
     *     at the rate it was bought at. A rate typed then, by any user, is fixed as typed by hand.
     * AR: إذا ماكو بنك جاوب، الفاتورة ما تنستلم بلا سعر مكتوب: تنرفض على السعر، وتبقى بالطريق على سعر الشراء.
     *     والسعر اللي ينكتب ساعتها، من أي يوزر، ينثبت كيدوي.
     */
    public function test_with_no_bank_answer_the_fixed_rate_is_typed(): void
    {
        $this->bankAnswers(null);
        $invoice = $this->invoiceOnTheWay();
        $this->actingAs($this->userWith('invoice.view', 'invoice.update'));

        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/advance-stage")->assertJsonValidationErrors('exchange_rate');
        $this->assertSame(InvoiceStage::OnTheWay, $invoice->fresh()->stage);
        $this->assertEqualsWithDelta(7.1, $invoice->fresh()->exchange_rate, 0.0001);
        $this->assertNull($invoice->fresh()->exchange_rate_fixed_at);

        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/advance-stage", ['exchange_rate' => 7.4])->assertOk();
        $this->assertSame(InvoiceStage::Received, $invoice->fresh()->stage);
        $this->assertEqualsWithDelta(7.4, $invoice->fresh()->exchange_rate, 0.0001);
        $this->assertSame(ExchangeRateSource::Manual, $invoice->fresh()->exchange_rate_source);
    }

    /**
     * EN: An invoice received in Iraq without a fixed rate (no bank answered when its label was scanned) is fixed later with
     *     "Fix the exchange rate", at the bank's rate. An invoice already fixed, or not received yet, is refused.
     * AR: فاتورة مستلمة بالعراق بلا سعر تثبيت (ماكو بنك جاوب وقت مسح الليبل) تتثبت بعدين بـ "تثبيت سعر الصرف" على سعر البنك.
     *     والفاتورة المثبتة، أو اللي بعدها ما مستلمة، تنرفض.
     */
    public function test_a_received_invoice_without_a_fixed_rate_is_fixed_later(): void
    {
        $this->bankAnswers(7.3);
        $received = $this->invoiceOnTheWay();
        $received->forceFill(['stage' => InvoiceStage::Received])->save();
        $onTheWay = $this->invoiceOnTheWay();
        $this->actingAs($this->userWith('invoice.view', 'invoice.update'));

        $this->postJson("/admin-api/purchase-invoices/{$received->id}/fix-exchange-rate")->assertOk();
        $this->assertEqualsWithDelta(7.3, $received->fresh()->exchange_rate, 0.0001);
        $this->assertNotNull($received->fresh()->exchange_rate_fixed_at);

        $this->postJson("/admin-api/purchase-invoices/{$received->id}/fix-exchange-rate")->assertJsonValidationErrors('exchange_rate');
        $this->postJson("/admin-api/purchase-invoices/{$onTheWay->id}/fix-exchange-rate")->assertJsonValidationErrors('exchange_rate');
    }

    /**
     * EN: Until the rate is fixed, correcting the invoice's rate corrects the rate it was bought at too. Once it is fixed, a change of
     *     the rate leaves the rate it was bought at as it was.
     * AR: لحد ما يتثبت السعر، تصحيح سعر الفاتورة يصحح سعر الشراء وياه. وبعد التثبيت، تغيير السعر يخلي سعر الشراء مثل ما هو.
     */
    public function test_the_rate_it_was_bought_at_follows_corrections_until_the_rate_is_fixed(): void
    {
        $invoice = $this->invoiceOnTheWay();

        $invoice->update(['exchange_rate' => 7.2]);
        $this->assertEqualsWithDelta(7.2, $invoice->fresh()->initial_exchange_rate, 0.0001);

        $invoice->fixExchangeRate(7.3, ExchangeRateSource::AgriculturalBankOfChina);
        $invoice->update(['exchange_rate' => 7.4]);

        $this->assertEqualsWithDelta(7.4, $invoice->fresh()->exchange_rate, 0.0001);
        $this->assertEqualsWithDelta(7.2, $invoice->fresh()->initial_exchange_rate, 0.0001);
    }

    /**
     * EN: A purchase invoice on the way in a container, bought at 7.10 yuan for a dollar, of one line of 1,752 yuan at 7.30 yuan a piece.
     * AR: فاتورة شراء بالطريق بحاوية، انشترت على 7.10 يوان للدولار، ببند واحد بـ 1,752 يوان، القطعة بـ 7.30 يوان.
     */
    private function invoiceOnTheWay(): Invoice
    {
        $invoice = Invoice::factory()->purchase()->create(['exchange_rate' => 7.1, 'cbm_price' => 0]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'boxes_count' => 10, 'boxes_per_carton' => 1, 'carton_cbm' => 0, 'unit_cost' => 7.3, 'price' => 1752]);
        $invoice->container()->associate(Container::factory()->create());
        $invoice->forceFill(['stage' => InvoiceStage::OnTheWay])->save();

        return $invoice->fresh();
    }

    /**
     * EN: Only a super user takes back the last confirmation.
     * AR: بس السوبر يوزر يرجّع آخر تأكيد.
     */
    public function test_only_a_super_user_reverts_a_confirmation(): void
    {
        $invoice = Invoice::factory()->purchase()->importerConfirmed()->create();

        $this->actingAs($this->userWith('invoice.view', 'invoice.update'))
            ->postJson("/admin-api/purchase-invoices/{$invoice->id}/revert-confirmation")->assertForbidden();

        $this->actingAs(User::factory()->create(['is_active' => true, 'is_super' => true]))
            ->postJson("/admin-api/purchase-invoices/{$invoice->id}/revert-confirmation")->assertOk();
        $this->assertSame(InvoiceStatus::Pending, $invoice->fresh()->status);
    }

    /**
     * EN: The page of an invoice carries its lines, its split facts, its container, and its print links.
     * AR: صفحة الفاتورة بيها بنودها، ومعلومات التقسيم، والكونتينر، وروابط الطباعة.
     */
    public function test_show_carries_the_lines_and_links(): void
    {
        $invoice = Invoice::factory()->purchase()->create(['container_id' => Container::factory()]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'boxes_count' => 2, 'pieces_per_packet' => 12, 'boxes_per_carton' => 1, 'carton_cbm' => 0.05, 'unit_cost' => 1, 'price' => 24]);
        $this->actingAs($this->userWith('invoice.view'));

        $this->getJson("/admin-api/purchase-invoices/{$invoice->id}")->assertOk()
            ->assertJsonPath('data.items.0.quantity', 24)
            ->assertJsonPath('data.container.id', $invoice->container_id)
            ->assertJsonPath('data.cbm_price_locked', true)
            ->assertJsonPath('data.print_url', route('purchase-invoices.print', ['invoice' => $invoice]))
            ->assertJsonPath('data.label_url', route('purchase-invoices.label', $invoice));
    }

    /**
     * EN: A general invoice is not reached through the purchase invoices.
     * AR: الفاتورة العامة ما توصلها من فواتير الشراء.
     */
    public function test_a_general_invoice_is_not_found(): void
    {
        $invoice = Invoice::factory()->create();

        $this->actingAs($this->userWith('invoice.view'))->getJson("/admin-api/purchase-invoices/{$invoice->id}")->assertNotFound();
    }

    /**
     * EN: The two waiting counts and the pie of the suppliers we buy from the most.
     * AR: عددين الانتظار والدائرة مال الموردين اللي نشتري منهم أكثر.
     */
    public function test_the_metrics_and_chart(): void
    {
        Invoice::factory()->purchase()->create();
        Invoice::factory()->purchase()->importerConfirmed()->create();
        $this->actingAs($this->userWith('invoice.view'));

        $this->getJson('/admin-api/purchase-invoices/metrics/pending')->assertOk()->assertJsonPath('value.raw', 1);
        $this->getJson('/admin-api/purchase-invoices/metrics/importer_confirmed')->assertOk()->assertJsonPath('value.raw', 1);
        $this->getJson('/admin-api/purchase-invoices/metrics/other')->assertNotFound();
        $this->getJson('/admin-api/purchase-invoices/chart')->assertOk()->assertJsonStructure(['heading', 'parts']);
    }

    /**
     * EN: An image is uploaded to the invoices folder and sent back as its path; a path outside that folder is refused on save.
     * AR: الصورة تنرفع لمجلد الفواتير وترجع بمسارها، والمسار البرا هذا المجلد ينرفض بالحفظ.
     */
    public function test_images_are_uploaded_then_saved_by_path(): void
    {
        Storage::fake('public');
        $this->bankAnswers(7);
        $this->actingAs($this->userWith('invoice.view', 'invoice.create'));
        $this->getJson('/admin-api/purchase-invoices/create');

        $path = $this->postJson('/admin-api/purchase-invoices/uploads', ['kind' => 'images', 'file' => UploadedFile::fake()->image('a.jpg')])
            ->assertOk()->json('path');
        $this->assertStringStartsWith('invoices/', $path);

        $this->postJson('/admin-api/purchase-invoices', $this->payload([], ['images' => ['../.env']]))->assertJsonValidationErrors('images.0');
        $id = $this->postJson('/admin-api/purchase-invoices', $this->payload([], ['images' => [$path]]))->assertCreated()->json('data.id');
        $this->assertSame([$path], Invoice::query()->findOrFail($id)->images);
    }

    /**
     * EN: The line's item is described as it is chosen: its packet, stock, and sale price; its cost only to whoever may see it.
     * AR: مادة البند تنوصف أول ما تنختار: باكيتها ومخزونها وسعر بيعها، وكلفتها بس للي يگدر يشوفها.
     */
    public function test_the_line_item_facts(): void
    {
        $item = Item::factory()->create(['pieces_per_packet' => 24, 'sale_price' => 50]);
        $this->actingAs($this->userWith('invoice.view', 'invoice.create'));

        $this->getJson("/admin-api/purchase-invoices/line-item/{$item->specificDescription->id}")->assertOk()
            ->assertJsonPath('pieces_per_packet', 24)
            ->assertJsonPath('sale_price', 50)
            ->assertJsonPath('cost_price', null);
    }

    /**
     * EN: The form says whether the user may add a color, an invoice category, or a lens power from inside it, on the new invoice and
     *     on the edit page, so the add buttons show only to who may add them; the server still refuses the others.
     * AR: الفورم يگول إذا اليوزر يگدر يضيف لون أو صنف فاتورة أو درجة من داخله، بالفاتورة الجديدة وبصفحة التعديل،
     *     حتى أزرار الإضافة تطلع بس للي يگدر يضيف؛ والسيرفر يبقى يرفض الباقين.
     */
    public function test_the_form_says_which_choices_may_be_added_inline(): void
    {
        $this->bankAnswers(7.1);
        $invoice = Invoice::factory()->purchase()->create();
        $this->actingAs($this->userWith('invoice.view', 'invoice.create', 'invoice.update', 'color.create'));

        $this->getJson('/admin-api/purchase-invoices/create')->assertOk()
            ->assertJsonPath('can_create_options.colors', true)
            ->assertJsonPath('can_create_options.invoice_categories', false)
            ->assertJsonPath('can_create_options.lens_powers', false);
        $this->getJson("/admin-api/purchase-invoices/{$invoice->id}")->assertOk()
            ->assertJsonPath('can.create_options.colors', true)
            ->assertJsonPath('can.create_options.invoice_categories', false)
            ->assertJsonPath('can.create_options.lens_powers', false);

        $this->postJson('/admin-api/invoice-categories', ['name' => 'Frames'])->assertForbidden();
        $this->postJson('/admin-api/lens-powers', ['value' => 1.25])->assertForbidden();

        $this->actingAs($this->userWith('invoice.view', 'invoice.create', 'invoice_category.create', 'lens_power.create'));
        $this->getJson('/admin-api/purchase-invoices/create')->assertOk()
            ->assertJsonPath('can_create_options.colors', false)
            ->assertJsonPath('can_create_options.invoice_categories', true)
            ->assertJsonPath('can_create_options.lens_powers', true);
        $this->postJson('/admin-api/lens-powers', ['value' => 1.25])->assertCreated();
    }

    /**
     * EN: The list and each row say whether the user may open the containers, so the container shows as a link only to who may.
     * AR: القائمة وكل صف يگولون إذا اليوزر يگدر يفتح الحاويات، حتى الحاوية تطلع رابط بس للي يگدر.
     */
    public function test_the_list_says_whether_containers_may_be_opened(): void
    {
        Invoice::factory()->purchase()->create(['container_id' => Container::factory()]);

        $this->actingAs($this->userWith('invoice.view'))->getJson('/admin-api/purchase-invoices')->assertOk()
            ->assertJsonPath('can.view_containers', false)
            ->assertJsonPath('data.0.container.can_view', false);
        $this->actingAs($this->userWith('invoice.view', 'container.view'))->getJson('/admin-api/purchase-invoices')->assertOk()
            ->assertJsonPath('can.view_containers', true)
            ->assertJsonPath('data.0.container.can_view', true);
    }

    /**
     * EN: The purchase invoices list and a supplier's invoices read the same number of queries for many rows as for a few,
     *     even for a user whose row abilities ask whether each invoice is a purchase invoice.
     * AR: قائمة فواتير الشراء وفواتير المورد تقرا نفس عدد الاستعلامات للصفوف الهواية مثل القليلة،
     *     حتى لليوزر اللي صلاحيات صفوفه تسأل إذا كل فاتورة فاتورة شراء.
     */
    public function test_the_lists_do_not_query_once_per_row(): void
    {
        $supplier = Supplier::factory()->create();
        $this->actingAs($this->userWith('invoice.view', 'invoice.update', 'invoice.delete', 'invoice.confirm_as_importer', 'invoice.confirm_as_receiver', 'supplier.view', 'container.view'));
        $counts = [];

        foreach ([2, 6] as $rows) {
            Invoice::factory()->purchase()->count($rows - ($counts === [] ? 0 : 2))->create(['supplier_id' => $supplier->id, 'container_id' => Container::factory()]);

            foreach (['/admin-api/purchase-invoices', "/admin-api/suppliers/{$supplier->id}/invoices"] as $endpoint) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->getJson($endpoint)->assertOk()->assertJsonCount($rows, 'data');
                $counts[$endpoint][] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
        }

        foreach ($counts as $endpoint => [$few, $many]) {
            $this->assertSame($few, $many, $endpoint);
        }
    }
}
