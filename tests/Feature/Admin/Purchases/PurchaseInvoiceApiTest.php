<?php

namespace Tests\Feature\Admin\Purchases;

use App\Enums\ExchangeRateSource;
use App\Enums\InvoiceStage;
use App\Enums\InvoiceStatus;
use App\Invoices\FetchDollarRate;
use App\Invoices\FetchMerchantsBankDollarRate;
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
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class PurchaseInvoiceApiTest extends TestCase
{
    use RefreshDatabase;

    private const array FACTORY_HEADINGS_WITH_SHARED_CARTON = ['Item code', 'Packets ordered', 'Pieces per packet', 'Packets per carton', 'Piece price (CNY)', 'Carton volume (m³)', 'Colors', 'Lens powers', 'Cartons (optional)', 'Total pieces (optional)', 'Line amount (CNY, optional)', 'Shared carton (optional)'];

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
     * EN: The shared cartons are written once on the invoice and the lines choose one by its number, without a packing of their own:
     *     carton 1 (0.1 CBM, holds 20) has 8 and 12 packets, carton 2 (0.08 CBM, holds 25) has 15, and a fourth line of 5 packets is
     *     in its own carton of 0.1 CBM. The lines are 0.4, 0.6, 1, and 1 cartons, the invoice is 0.28 CBM, and its page says what is in each
     *     shared carton and what is left of it: carton 1 is full, and carton 2 has room for 10 packets.
     * AR: الكراتين المشتركة تنكتب مرة وحدة بالفاتورة والبنود تختار وحدة برقمها، بلا تعبئة خاصة بيها: كارتونة 1 (0.1 CBM، تشيل 20)
     *     بيها 8 و12 باكيت، وكارتونة 2 (0.08 CBM، تشيل 25) بيها 15، وبند رابع 5 باكيتات بكارتونته هو حجمها 0.1 CBM.
     *     البنود تطلع 0.4 و0.6 و1 و1 كارتونة، والفاتورة 0.28 CBM، وصفحتها تگول شنو بكل كارتونة مشتركة وشگد باقي بيها:
     *     كارتونة 1 مليانة، وكارتونة 2 بعدها تشيل 10 باكيتات.
     */
    public function test_the_shared_cartons_are_saved_and_the_lines_choose_one(): void
    {
        $this->bankAnswers(7);
        $this->actingAs($this->userWith('invoice.view', 'invoice.create'));
        $this->getJson('/admin-api/purchase-invoices/create');

        $id = $this->postJson('/admin-api/purchase-invoices', $this->payload(invoice: [
            'shared_cartons' => [
                ['number' => 1, 'boxes_per_carton' => 20, 'carton_cbm' => 0.1],
                ['number' => 2, 'boxes_per_carton' => 25, 'carton_cbm' => 0.08],
            ],
            'items' => [
                $this->lineInSharedCarton(1, packets: 8),
                $this->lineInSharedCarton(1, packets: 12),
                $this->lineInSharedCarton(2, packets: 15),
                $this->lineInItsOwnCarton(packets: 5),
            ],
        ]))->assertCreated()->json('data.id');

        $lines = InvoiceItem::query()->where('invoice_id', $id)->orderBy('id')->get();
        $this->assertEqualsWithDelta([0.4, 0.6, 1, 1], $lines->pluck('cartons_count')->all(), 0.000001);
        $this->assertEqualsWithDelta(0.28, Invoice::query()->findOrFail($id)->cbm, 0.000001);

        $page = $this->getJson("/admin-api/purchase-invoices/{$id}")->assertOk()->json('data');
        $this->assertSame([1, 1, 2, null], collect($page['items'])->sortBy('id')->pluck('shared_carton_number')->all());
        $this->assertEquals([
            ['number' => 1, 'boxes_per_carton' => 20, 'carton_cbm' => 0.1, 'packets' => 20, 'packets_left' => 0, 'lines_count' => 2],
            ['number' => 2, 'boxes_per_carton' => 25, 'carton_cbm' => 0.08, 'packets' => 15, 'packets_left' => 10, 'lines_count' => 1],
        ], $page['shared_cartons']);
    }

    /**
     * EN: What is wrong with the shared cartons is refused on its own field, and nothing is saved: a line that chooses a carton the
     *     invoice does not have, a shared carton with no line in it, one without its capacity or its space, and a number written twice.
     * AR: الغلط بالكراتين المشتركة ينرفض على خانته، وما ينحفظ شي: بند يختار كارتونة ما موجودة بالفاتورة، وكارتونة مشتركة ما بيها ولا بند،
     *     ووحدة بلا تعبئة أو بلا حجم، ورقم مكتوب مرتين.
     */
    public function test_wrong_shared_cartons_are_refused(): void
    {
        $this->bankAnswers(7);
        $this->actingAs($this->userWith('invoice.view', 'invoice.create'));
        $this->getJson('/admin-api/purchase-invoices/create');
        $good = ['number' => 1, 'boxes_per_carton' => 20, 'carton_cbm' => 0.1];
        $send = fn (array $cartons, int $chosen = 1) => $this->postJson('/admin-api/purchase-invoices', $this->payload(invoice: [
            'shared_cartons' => $cartons,
            'items' => [$this->lineInSharedCarton($chosen, packets: 8)],
        ]));

        $send([$good], chosen: 3)->assertJsonValidationErrors('items.0.shared_carton_number');
        $send([$good, [...$good, 'number' => 2]])->assertJsonValidationErrors('shared_cartons.1.number');
        $send([[...$good, 'boxes_per_carton' => null]])->assertJsonValidationErrors('shared_cartons.0.boxes_per_carton');
        $send([[...$good, 'carton_cbm' => 0]])->assertJsonValidationErrors('shared_cartons.0.carton_cbm');
        $send([$good, $good])->assertJsonValidationErrors('shared_cartons.1.number');

        $this->assertSame(0, Invoice::query()->count());
    }

    /**
     * EN: A shared carton cannot have more packets than it holds: 12 and 13 packets in carton 1, which holds 20, are refused with a message
     *     that says it holds 20, has 25, and the 5 extra need another shared carton. With those 5 in a new carton 2, the invoice is saved.
     * AR: الكارتونة المشتركة ما يصير بيها باكيتات أكثر من اللي تشيله: 12 و13 باكيت بكارتونة 1 اللي تشيل 20 ينرفضن برسالة
     *     تگول إنها تشيل 20 وبيها 25، والـ 5 الزايدة تحتاج كارتونة مشتركة ثانية. وإذا انحطت الـ 5 بكارتونة 2 جديدة، تنحفظ الفاتورة.
     */
    public function test_packets_over_what_a_shared_carton_holds_need_another_carton(): void
    {
        $this->bankAnswers(7);
        $this->actingAs($this->userWith('invoice.view', 'invoice.create'));
        $this->getJson('/admin-api/purchase-invoices/create');
        $one = ['number' => 1, 'boxes_per_carton' => 20, 'carton_cbm' => 0.1];

        $this->postJson('/admin-api/purchase-invoices', $this->payload(invoice: [
            'shared_cartons' => [$one],
            'items' => [$this->lineInSharedCarton(1, packets: 12), $this->lineInSharedCarton(1, packets: 13)],
        ]))->assertJsonValidationErrors(['shared_cartons.0.boxes_per_carton' => __('invoices.validation.shared_carton_overfilled', [
            'number' => 1, 'holds' => 20, 'packets' => 25, 'extra' => 5,
        ])]);
        $this->assertSame(0, Invoice::query()->count());

        $this->postJson('/admin-api/purchase-invoices', $this->payload(invoice: [
            'shared_cartons' => [$one, [...$one, 'number' => 2]],
            'items' => [$this->lineInSharedCarton(1, packets: 12), $this->lineInSharedCarton(1, packets: 8), $this->lineInSharedCarton(2, packets: 5)],
        ]))->assertCreated();
        $this->assertEqualsWithDelta(0.2, Invoice::query()->sole()->cbm, 0.000001);
    }

    /**
     * EN: Editing changes the shared cartons with the lines: given two lines of 10 and 15 packets in carton 1 (0.1 CBM, holds 25), the
     *     edit makes carton 1 0.2 CBM, adds carton 2 (0.08 CBM, holds 20), and moves the second line to it. Each line then carries
     *     a whole carton, 0.28 CBM in all. A second edit takes the shared cartons away, with the lines in their own cartons of 0.1 CBM.
     * AR: التعديل يغيّر الكراتين المشتركة ويا البنود: بندين 10 و15 باكيت بكارتونة 1 (0.1 CBM، تشيل 25)، التعديل يسوي حجم كارتونة 1
     *     0.2 CBM، ويضيف كارتونة 2 (0.08 CBM، تشيل 20)، وينقل البند الثاني إلها. فكل بند يتحمل كارتونة كاملة، والمجموع 0.28 CBM.
     *     وتعديل ثاني يشيل الكراتين المشتركة، والبنود تصير بكراتينها هي حجم الوحدة 0.1 CBM.
     */
    public function test_editing_changes_the_shared_cartons_and_their_lines(): void
    {
        $invoice = Invoice::factory()->purchase()->create(['exchange_rate' => 7, 'dinar_rate' => 170, 'invoice_category_id' => InvoiceCategory::factory()]);
        $carton = $invoice->sharedCartons()->create(['number' => 1, 'boxes_per_carton' => 25, 'carton_cbm' => 0.1]);
        foreach ([10, 15] as $packets) {
            InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'boxes_count' => $packets, 'pieces_per_packet' => 24, 'unit_cost' => 2, 'price' => $packets * 48, 'shared_carton_id' => $carton->id]);
        }
        $this->actingAs($this->userWith('invoice.view', 'invoice.update'));

        $form = $this->getJson("/admin-api/purchase-invoices/{$invoice->id}")->assertOk()->json('data');
        [$first, $second] = collect($form['items'])->sortBy('id')->values()->all();
        $save = fn (array $cartons, array $lines) => $this->putJson("/admin-api/purchase-invoices/{$invoice->id}", [
            ...collect($form)->only(['supplier_id', 'invoice_category_id', 'date', 'exchange_rate', 'dinar_rate', 'cbm_price', 'notes'])->all(),
            'shared_cartons' => $cartons,
            'items' => $lines,
        ])->assertOk();

        $save([
            ['number' => 1, 'boxes_per_carton' => 25, 'carton_cbm' => 0.2],
            ['number' => 2, 'boxes_per_carton' => 20, 'carton_cbm' => 0.08],
        ], [$first, [...$second, 'shared_carton_number' => 2]]);

        $this->assertSame([1, 2], $invoice->sharedCartons()->orderBy('number')->pluck('number')->all());
        $this->assertEqualsWithDelta([1, 1], $invoice->items()->orderBy('id')->pluck('cartons_count')->all(), 0.000001);
        $this->assertEqualsWithDelta(0.28, $invoice->fresh()->cbm, 0.000001);

        $own = ['shared_carton_number' => null, 'boxes_per_carton' => 25, 'carton_cbm' => 0.1];
        $save([], [[...$first, ...$own], [...$second, ...$own]]);

        $this->assertSame(0, $invoice->sharedCartons()->count());
        $this->assertSame([null, null], $invoice->items()->pluck('shared_carton_id')->all());
        $this->assertEqualsWithDelta(0.2, $invoice->fresh()->cbm, 0.000001);
    }

    /**
     * EN: A line of a new item in the shared carton of the given number: packets of 24 pieces at 2 yuan a piece, with no packing of its own.
     * AR: بند لمادة جديدة بالكارتونة المشتركة بالرقم المحدد: باكيتات 24 قطعة بـ 2 يوان للقطعة، بلا تعبئة خاصة بيه.
     *
     * @return array<string, mixed>
     */
    private function lineInSharedCarton(int $number, int $packets): array
    {
        return [
            'specific_description_id' => Item::factory()->create()->specificDescription->id,
            'entry_unit' => 'packets',
            'boxes_count' => $packets,
            'pieces_per_packet' => 24,
            'unit_cost' => 2,
            'shared_carton_number' => $number,
            'colors' => [],
            'groups' => [],
        ];
    }

    /**
     * EN: The same line in its own cartons of 0.1 CBM that hold 25 packets.
     * AR: نفس البند بكراتينه هو، حجم الوحدة 0.1 CBM وتشيل 25 باكيت.
     *
     * @return array<string, mixed>
     */
    private function lineInItsOwnCarton(int $packets): array
    {
        return [...$this->lineInSharedCarton(1, $packets), 'shared_carton_number' => null, 'boxes_per_carton' => 25, 'carton_cbm' => 0.1];
    }

    /**
     * EN: The factory writes the number of the shared carton on each of its rows, and its capacity and space on one of them is enough,
     *     as when their cells are merged: rows of 10 and 15 packets in carton 1 (0.1 CBM, holds 25) and of 10 in carton 2 (0.08 CBM,
     *     holds 20), and a row without a number. They are read as 0.4, 0.6, 1, and 2 cartons, with the two shared cartons and no error,
     *     and the cartons the factory wrote for its rows (0.4 and 0.6) are accepted.
     * AR: المعمل يكتب رقم الكارتونة المشتركة على كل سطر من سطورها، ويكفي تعبئتها وحجمها على سطر واحد، مثل لما الخانات مدموجة:
     *     سطور 10 و15 باكيت بكارتونة 1 (0.1 CBM، تشيل 25) و10 بكارتونة 2 (0.08 CBM، تشيل 20)، وسطر بلا رقم.
     *     ينقرن 0.4 و0.6 و1 و2 كارتونة، ووياهن الكارتونتين المشتركات وبلا خطأ، والكراتين اللي كتبها المعمل لسطوره (0.4 و0.6) تنقبل.
     */
    public function test_the_factory_template_reads_the_shared_cartons_by_their_numbers(): void
    {
        $response = $this->uploadFactoryRows([
            ['001', 10, 24, 25, 1.5, 0.1, null, null, 0.4, null, null, 1],
            ['002', 15, 24, null, 1.5, null, null, null, 0.6, null, null, 1],
            ['003', 10, 24, 20, 1.5, 0.08, null, null, null, null, null, '2'],
            ['004', 50, 24, 25, 1.5, 0.1],
        ]);

        $lines = collect($response->assertJsonCount(0, 'issues')->json('lines'));
        $this->assertSame([1, 1, 2, null], $lines->pluck('shared_carton_number')->all());
        $this->assertEqualsWithDelta([0.4, 0.6, 1, 2], $lines->pluck('cartons')->all(), 0.000001);
        $this->assertEqualsWithDelta(4, $response->json('summary.read.cartons'), 0.000001);
        $this->assertEquals([
            ['number' => 1, 'boxes_per_carton' => 25, 'carton_cbm' => 0.1],
            ['number' => 2, 'boxes_per_carton' => 20, 'carton_cbm' => 0.08],
        ], $response->json('shared_cartons'));
        $this->assertSame([], array_intersect(['missing_numbers', 'invalid_numbers', 'cartons_differ'], $lines->flatMap(fn (array $line): array => array_column($line['issues'], 'type'))->all()));
    }

    /**
     * EN: The marks of the first version of the column are still read: "是" and "yes" are carton 1, and "否" is no shared carton.
     * AR: تأشيرات النسخة الأولى من العمود تبقى تنقرا: "是" و"yes" يعني كارتونة 1، و"否" يعني مو مشتركة.
     */
    public function test_the_factory_template_reads_a_yes_as_shared_carton_one(): void
    {
        $response = $this->uploadFactoryRows([
            ['001', 10, 24, 25, 1.5, 0.1, null, null, null, null, null, '是'],
            ['002', 15, 24, 25, 1.5, 0.1, null, null, null, null, null, 'yes'],
            ['003', 50, 24, 25, 1.5, 0.1, null, null, null, null, null, '否'],
        ]);

        $this->assertSame([1, 1, null], collect($response->json('lines'))->pluck('shared_carton_number')->all());
    }

    /**
     * EN: Rows of one shared carton that write a different capacity or space for it are read with the first one written, and the row that
     *     differs has a warning: row 5 says carton 1 holds 30, after row 4 said 25.
     * AR: سطور الكارتونة المشتركة الوحدة اللي تكتب إلها تعبئة أو حجم مختلف تنقرا بأول واحد مكتوب، والسطر المختلف عليه تحذير:
     *     سطر 5 يگول كارتونة 1 تشيل 30، بعد ما سطر 4 گال 25.
     */
    public function test_the_factory_template_warns_when_the_rows_of_a_shared_carton_differ(): void
    {
        $response = $this->uploadFactoryRows([
            ['001', 10, 24, 25, 1.5, 0.1, null, null, null, null, null, 1],
            ['002', 15, 24, 30, 1.5, 0.1, null, null, null, null, null, 1],
        ]);

        $this->assertEquals([['number' => 1, 'boxes_per_carton' => 25, 'carton_cbm' => 0.1]], $response->json('shared_cartons'));
        $this->assertEqualsWithDelta([0.4, 0.6], array_column($response->json('lines'), 'cartons'), 0.000001);
        $this->assertNotContains('shared_carton_differs', array_column($response->json('lines.0.issues'), 'type'));
        $differs = collect($response->json('lines.1.issues'))->firstWhere('type', 'shared_carton_differs');
        $this->assertSame(['warning', 5], [$differs['level'] ?? null, $differs['row'] ?? null]);
    }

    /**
     * EN: A file whose shared carton has more packets than it holds is read with a warning that names the carton, so the extra packets are
     *     put in another carton in the form before saving: 12 and 13 packets in carton 1, which holds 20, are 5 too many.
     * AR: الملف اللي كارتونته المشتركة بيها باكيتات أكثر من اللي تشيله ينقرا ويا تحذير يذكر الكارتونة، حتى الزايد ينحط بكارتونة ثانية
     *     بالفورم قبل الحفظ: 12 و13 باكيت بكارتونة 1 اللي تشيل 20، يعني 5 زايدة.
     */
    public function test_the_factory_template_warns_of_an_overfilled_shared_carton(): void
    {
        $response = $this->uploadFactoryRows([
            ['001', 12, 24, 20, 1.5, 0.1, null, null, null, null, null, 1],
            ['002', 13, 24, 20, 1.5, 0.1, null, null, null, null, null, 1],
        ]);

        $response->assertJsonCount(1, 'issues')
            ->assertJsonPath('issues.0.type', 'shared_carton_overfilled')
            ->assertJsonPath('issues.0.level', 'warning');
        $this->assertEquals(['number' => 1, 'holds' => 20, 'packets' => 25, 'extra' => 5], $response->json('issues.0.values'));
    }

    /**
     * EN: Shared rows that leave empty space in their carton are read with it divided on them, each carton alone, and the file has no error:
     *     10 and 10 packets in carton 1, which holds 25, are half a carton each, and 5 in carton 2 are a whole one.
     * AR: السطور المشتركة اللي تخلي فراغ بكارتونتها تنقرا والفراغ موزع عليها، كل كارتونة وحدها، والملف ما بيه خطأ:
     *     10 و10 باكيتات بكارتونة 1 اللي تشيل 25 يطلعن نص كارتونة لكل سطر، و5 بكارتونة 2 كارتونة كاملة.
     */
    public function test_the_factory_template_divides_the_empty_space_of_each_shared_carton(): void
    {
        $response = $this->uploadFactoryRows([
            ['001', 10, 24, 25, 1.5, 0.1, null, null, null, null, null, 1],
            ['002', 10, 24, 25, 1.5, 0.1, null, null, null, null, null, 1],
            ['003', 5, 24, 25, 1.5, 0.1, null, null, null, null, null, 2],
        ]);

        $response->assertJsonCount(0, 'issues');
        $this->assertEqualsWithDelta([0.5, 0.5, 1], array_column($response->json('lines'), 'cartons'), 0.000001);
        $this->assertEqualsWithDelta(2, $response->json('summary.read.cartons'), 0.000001);
    }

    /**
     * EN: A mark in the "Shared carton" column that is not a carton number, such as "maybe" or 1.5, is an error on its row.
     * AR: التأشير اللي مو رقم كارتونة بعمود "كارتونة مشتركة"، مثل "maybe" أو 1.5، خطأ على سطره.
     */
    public function test_the_factory_template_reports_a_shared_carton_mark_that_is_not_understood(): void
    {
        $response = $this->uploadFactoryRows([
            ['001', 50, 24, 25, 1.5, 0.1, null, null, null, null, null, 'maybe'],
            ['002', 50, 24, 25, 1.5, 0.1, null, null, null, null, null, 1.5],
        ]);

        foreach ([0 => 4, 1 => 5] as $line => $row) {
            $unknownMark = collect($response->json("lines.{$line}.issues"))->firstWhere('type', 'shared_carton_not_understood');
            $this->assertSame(['error', $row], [$unknownMark['level'] ?? null, $unknownMark['row'] ?? null]);
        }
    }

    /**
     * EN: Uploads the rows in the factory template with its shared carton column, after adding an item of 24 pieces a packet for each code.
     * AR: يرفع السطور بقالب المعمل وبيه عمود الكارتونة المشتركة، بعد ما يضيف مادة باكيتها 24 قطعة لكل رقم.
     *
     * @param  list<list<string|float|int|null>>  $rows
     */
    private function uploadFactoryRows(array $rows): TestResponse
    {
        foreach (array_column($rows, 0) as $code) {
            Item::factory()->create(['name' => $code, 'pieces_per_packet' => 24]);
        }

        $this->actingAs($this->userWith('invoice.create'));

        return $this->postJson('/admin-api/purchase-invoices/excel', ['file' => $this->filledFactoryTemplate($rows, self::FACTORY_HEADINGS_WITH_SHARED_CARTON)])->assertOk();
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
     * EN: Moving an invoice on the way to "Received in Iraq" keeps its rate (7.10) and asks for no other one, even when the bank's
     *     rate that day is 7.30.
     * AR: نقل فاتورة بالطريق لـ "تم الاستلام في العراق" يخلي سعرها مثل ما هو (7.10) وما يطلب سعر ثاني، حتى لو سعر البنك ذاك اليوم 7.30.
     */
    public function test_receiving_in_iraq_keeps_the_invoices_rate(): void
    {
        $this->bankAnswers(7.3);
        $invoice = $this->invoiceOnTheWay();
        $this->actingAs($this->userWith('invoice.view', 'invoice.update'));

        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/advance-stage")->assertOk();

        $this->assertSame(InvoiceStage::Received, $invoice->fresh()->stage);
        $this->assertEqualsWithDelta(7.1, $invoice->fresh()->exchange_rate, 0.0001);
    }

    /**
     * EN: A user allowed to change the rate changes it at any time, even on an invoice both sides confirmed, received in Iraq and made
     *     days ago. The supplier's 1,728 yuan stay as they are, and everything in dollars follows the new rate: from 7.20 to 6, a piece
     *     at 7.20 yuan is 1.20 $ instead of 1 $, the invoice 288 $ instead of 240 $, and the item's dozen 14.40 $. The rate is saved
     *     as typed by hand.
     * AR: اليوزر اللي عنده صلاحية تعديل سعر الصرف يغيره بأي وقت، حتى لفاتورة مؤكدة من الطرفين ومستلمة بالعراق ومسوية من أيام.
     *     يوان المورد (1,728) يبقى مثل ما هو، وكل شي بالدولار يمشي على السعر الجديد: من 7.20 لـ 6، القطعة بـ 7.20 يوان تصير 1.20 $
     *     بدل 1 $، والفاتورة 288 $ بدل 240 $، ودرزن المادة 14.40 $. والسعر ينحفظ كمكتوب باليد.
     */
    public function test_the_rate_is_changed_at_any_time_and_the_item_cost_follows_it(): void
    {
        $invoice = Invoice::factory()->purchase()->confirmed()->create([
            'exchange_rate' => 7.2,
            'exchange_rate_source' => ExchangeRateSource::AgriculturalBankOfChina,
            'cbm_price' => 0,
            'stage' => InvoiceStage::Received,
            'created_at' => now()->subDays(5),
        ]);
        $line = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'boxes_count' => 10, 'pieces_per_packet' => 24, 'boxes_per_carton' => 1, 'carton_cbm' => 0, 'unit_cost' => 7.2, 'price' => 1728]);
        $this->actingAs($this->userWith('invoice.view', 'invoice.edit_exchange_rate'));

        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/exchange-rate", ['exchange_rate' => 6])->assertOk();

        $invoice->refresh();
        $this->assertEqualsWithDelta(6, $invoice->exchange_rate, 0.0001);
        $this->assertSame(ExchangeRateSource::Manual, $invoice->exchange_rate_source);
        $this->assertEqualsWithDelta(1728, $invoice->amount, 0.001);
        $this->assertEqualsWithDelta(288, $invoice->amount_usd, 0.001);
        $this->assertEqualsWithDelta(1.2, $line->fresh()->unit_cost_usd, 0.0001);
        $this->assertEqualsWithDelta(14.4, $line->item->fresh()->cost_price, 0.0001);
    }

    /**
     * EN: A user without the permission to change the rate cannot change it, even one allowed to edit the invoice.
     * AR: اليوزر اللي ما عنده صلاحية تعديل سعر الصرف ما يكدر يغيره، حتى لو عنده صلاحية تعديل الفاتورة.
     */
    public function test_only_a_user_allowed_to_change_the_rate_changes_it(): void
    {
        $invoice = Invoice::factory()->purchase()->create(['exchange_rate' => 7.2]);
        $this->actingAs($this->userWith('invoice.view', 'invoice.update'));

        $this->postJson("/admin-api/purchase-invoices/{$invoice->id}/exchange-rate", ['exchange_rate' => 6])->assertForbidden();

        $this->assertEqualsWithDelta(7.2, $invoice->fresh()->exchange_rate, 0.0001);
    }

    /**
     * EN: The invoice's page shows every change of its rate, from the rate it was made at, with who changed it and how many times it went
     *     up and down: made at 7.10 by its maker, then 7.30 (up), 7.20 (down) and 7.25 (up), so 2 ups and 1 down. Saving the invoice
     *     without changing its rate, such as its notes, is not a change.
     * AR: صفحة الفاتورة تبين كل تغيير بسعرها، من السعر اللي انسوت عليه، ويا منو غيره، وكم مرة صعد ونزل: انسوت على 7.10 من اللي سواها،
     *     وبعدين 7.30 (صعود)، 7.20 (نزول)، 7.25 (صعود)، يعني صعودين ونزول واحد. وحفظ الفاتورة بدون تغيير سعرها، مثل ملاحظاتها، ما ينحسب تغيير.
     */
    public function test_the_page_shows_every_change_of_the_rate_with_its_ups_and_downs(): void
    {
        $maker = $this->userWith('invoice.view');
        $invoice = Invoice::factory()->purchase()->create(['exchange_rate' => 7.1, 'user_id' => $maker->id])->fresh();
        $changer = $this->userWith('invoice.view', 'invoice.edit_exchange_rate');
        $this->actingAs($changer);

        $invoice->update(['exchange_rate' => 7.3]);
        $invoice->update(['notes' => 'checked']);
        $invoice->update(['exchange_rate' => 7.2]);
        $invoice->update(['exchange_rate' => 7.25]);

        $history = $this->getJson("/admin-api/purchase-invoices/{$invoice->id}")->assertOk()->json('data.exchange_rate_history');

        $this->assertSame([7.1, 7.3, 7.2, 7.25], array_column($history['changes'], 'rate'));
        $this->assertSame([null, 7.1, 7.3, 7.2], array_column($history['changes'], 'previous'));
        $this->assertSame([$maker->name, $changer->name, $changer->name, $changer->name], array_column($history['changes'], 'user'));
        $this->assertSame(2, $history['ups']);
        $this->assertSame(1, $history['downs']);
    }

    /**
     * EN: A purchase invoice on the way in a container, at 7.10 yuan for a dollar, of one line of 1,752 yuan at 7.30 yuan a piece.
     * AR: فاتورة شراء بالطريق بحاوية، على 7.10 يوان للدولار، ببند واحد بـ 1,752 يوان، القطعة بـ 7.30 يوان.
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
