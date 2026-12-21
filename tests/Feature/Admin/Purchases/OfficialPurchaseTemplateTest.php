<?php

namespace Tests\Feature\Admin\Purchases;

use App\Models\Color;
use App\Models\Item;
use App\Models\LensPower;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class OfficialPurchaseTemplateTest extends TestCase
{
    use RefreshDatabase;

    private const string OFFICIAL_FILE = 'tests/Fixtures/purchase-excel/official-template.xlsx';

    private const string UPLOAD_URL = '/admin-api/purchase-invoices/excel';

    private const array CHINESE_HEADINGS = ['型号', '度数', '图片', '颜色', '总盒数', '每盒数量', '一件几盒', '单价格', '总额', '箱子体积'];

    private const array ARABIC_HEADINGS = ['رقم البضاعة', 'درجة', 'صورة', 'لون', "اجمالي\nباكيتات", "عددك في \nالباكيت", "باكيت في \nفي كارتون", 'سعره المفرد', 'مبلغ', 'حجم '];

    private const array EXAMPLE_ROW = ['例如', '0.50:25 / 1.00:25', null, "black：12\nbrown：6\ngrey：6", 50, 24, 25, 1.25, 1500, 0.03];

    private const array FILLED_ROW = ['001', '0.50:40 / 1.00:60', null, 'black:24', 100, 24, 25, 1.25, 3000, 0.03];

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create(['is_active' => true]);
        DB::table('user_permissions')->insert([
            ['user_id' => $user->id, 'permission' => 'invoice.create'],
            ['user_id' => $user->id, 'permission' => 'item.create'],
        ]);
        $this->actingAs($user);
    }

    /**
     * EN: The template download is the official workbook itself, byte for byte, so its sizes, styles, and photo stay the same.
     * AR: تنزيل القالب يطلع نفس ملف الإكسل الرسمي بالضبط، حتى تبقى قياساته وتنسيقه وصورته مثل ما هي.
     */
    public function test_the_download_is_the_official_workbook_unchanged(): void
    {
        $download = $this->get('/admin-api/purchase-invoices/excel/template')
            ->assertDownload('AKA-purchase-invoice-template.xlsx')
            ->streamedContent();

        $this->assertSame(hash_file('sha256', base_path(self::OFFICIAL_FILE)), hash('sha256', $download));
    }

    /**
     * EN: The official workbook as downloaded holds only the example row, so uploading it says there are no items.
     * AR: القالب الرسمي مثل ما ينزل بي بس سطر المثال، فرفعه يگول ماكو مواد.
     */
    public function test_the_untouched_official_workbook_has_no_items(): void
    {
        $file = UploadedFile::fake()->createWithContent('official.xlsx', file_get_contents(base_path(self::OFFICIAL_FILE)));

        $this->postJson(self::UPLOAD_URL, ['file' => $file])
            ->assertJsonValidationErrors('file')
            ->assertJsonPath('errors.file.0', __('invoices.excel.no_items'));
    }

    /**
     * EN: A filled row is read from the official columns: code, powers, colors, packets, pieces a packet, packets a carton, price, and carton volume.
     * AR: السطر المعبّى ينقرا من أعمدة القالب الرسمي: الرقم والدرجات والألوان والباكيتات وقطع الباكيت وباكيتات الكارتون والسعر وحجم الكارتون.
     */
    public function test_a_filled_row_is_read_from_the_official_columns(): void
    {
        $item = $this->catalog();

        $response = $this->postJson(self::UPLOAD_URL, ['file' => $this->officialFile([self::FILLED_ROW])]);

        $response->assertOk()->assertJsonCount(1, 'lines')
            ->assertJsonPath('lines.0.code', '001')
            ->assertJsonPath('lines.0.rows', [4])
            ->assertJsonPath('lines.0.item.id', $item->id)
            ->assertJsonPath('lines.0.packets', 100)
            ->assertJsonPath('lines.0.pieces_per_packet', 24)
            ->assertJsonPath('lines.0.boxes_per_carton', 25)
            ->assertJsonPath('lines.0.cartons', 4)
            ->assertJsonPath('lines.0.carton_cbm', 0.03)
            ->assertJsonPath('lines.0.unit_cost', 1.25)
            ->assertJsonPath('lines.0.amount', 3000)
            ->assertJsonPath('lines.0.colors.0.name', 'black')
            ->assertJsonPath('lines.0.colors.0.pieces', 24)
            ->assertJsonCount(0, 'lines.0.issues');
        $this->assertEquals([[0.5, 40], [1, 60]], $this->powers($response->json('lines.0.groups')));
    }

    /**
     * EN: A supplier who writes over the example row has that row read as a real item.
     * AR: المورد اللي يكتب فوق سطر المثال، سطره ينقرا مادة حقيقية.
     */
    public function test_a_row_written_over_the_example_is_read(): void
    {
        $this->catalog();

        $this->postJson(self::UPLOAD_URL, ['file' => $this->officialFile([self::FILLED_ROW], keepExample: false)])
            ->assertOk()
            ->assertJsonCount(1, 'lines')
            ->assertJsonPath('lines.0.code', '001')
            ->assertJsonPath('lines.0.rows', [3]);
    }

    /**
     * EN: Powers are read with a colon, a Chinese colon, or a dash, over several lines, and colors with a Chinese colon on separate lines.
     * AR: الدرجات تنقرا بالنقطتين أو النقطتين الصينية أو الشارطة وعلى كذا سطر، والألوان بالنقطتين الصينية وكل لون بسطر.
     */
    public function test_powers_and_colors_are_read_as_the_template_writes_them(): void
    {
        $this->catalog();

        $response = $this->postJson(self::UPLOAD_URL, ['file' => $this->officialFile([
            ['001', "\n0.50:10 / 0.75：15 / 3.00-25\n", null, "black：12\nbrown：6\ngrey：6", 50, 24, 25, 1.25, 1500, 0.03],
        ])]);

        $response->assertOk()->assertJsonCount(0, 'lines.0.issues');
        $this->assertEquals([[0.5, 10], [0.75, 15], [3, 25]], $this->powers($response->json('lines.0.groups')));
        $this->assertEquals(
            [['black', 12], ['brown', 6], ['grey', 6]],
            array_map(fn (array $color): array => [$color['name'], $color['pieces']], $response->json('lines.0.colors')),
        );
    }

    /**
     * EN: An empty row that only carries the amount formula's zero is not an item, and the rows after it keep their numbers.
     * AR: السطر الفارغ اللي بي بس صفر من معادلة المبلغ ما يعتبر مادة، والأسطر اللي بعده تبقى بأرقامها.
     */
    public function test_a_row_with_only_the_amount_formula_is_skipped(): void
    {
        $this->catalog();

        $this->postJson(self::UPLOAD_URL, ['file' => $this->officialFile([
            [null, null, null, null, null, null, null, null, 0, null],
            self::FILLED_ROW,
        ])])
            ->assertOk()
            ->assertJsonCount(1, 'lines')
            ->assertJsonPath('lines.0.rows', [5]);
    }

    /**
     * EN: The row's mistakes are reported on its row: powers that do not add up to the packets, colors that do not fill the packet, and a wrong amount.
     * AR: أغلاط السطر تنذكر على سطره: درجات ما تساوي الباكيتات، وألوان ما تملي الباكيت، ومبلغ غلط.
     */
    public function test_the_mistakes_of_a_row_are_reported(): void
    {
        $this->catalog();

        $response = $this->postJson(self::UPLOAD_URL, ['file' => $this->officialFile([
            ['001', '0.50:30 / 1.00:30', null, 'black:20', 50, 24, 25, 1.25, 999, 0.03],
        ])])->assertOk();

        $issues = collect($response->json('lines.0.issues'));
        $this->assertEqualsCanonicalizing(['groups_must_add_up', 'colors_must_fill_the_packet', 'amount_differs'], $issues->pluck('type')->all());
        $this->assertSame([4], $issues->pluck('row')->unique()->values()->all());
    }

    /**
     * EN: Columns are found by their headings, so a supplier who moves a column is still read correctly.
     * AR: الأعمدة تنعرف من عناوينها، فالمورد اللي يبدل مكان عمود ملفه ينقرا صحيح.
     */
    public function test_moved_columns_are_read_by_their_headings(): void
    {
        $this->catalog();

        $this->postJson(self::UPLOAD_URL, ['file' => $this->officialFile([self::FILLED_ROW], swappedColumns: [4, 7])])
            ->assertOk()
            ->assertJsonPath('lines.0.packets', 100)
            ->assertJsonPath('lines.0.unit_cost', 1.25)
            ->assertJsonCount(0, 'lines.0.issues');
    }

    /**
     * EN: A factory that adds the "混装箱" (shared carton) column to the official workbook marks the rows packed in a shared carton with "是":
     *     10 and 15 packets of a carton that holds 25 are read as shared lines of 0.4 and 0.6 of a carton, 1 carton in all.
     * AR: المعمل اللي يضيف عمود "混装箱" (كارتونة مشتركة) للقالب الرسمي يأشّر السطور المعبّاة بكارتونة مشتركة بـ "是":
     *     10 و15 باكيت من كارتونة تشيل 25 ينقرن بنود مشتركة 0.4 و0.6 كارتونة، يعني كارتونة وحدة بالمجموع.
     */
    public function test_the_rows_of_a_shared_carton_are_read_from_the_official_workbook(): void
    {
        $this->catalog();
        Item::factory()->create(['name' => '002', 'pieces_per_packet' => 24]);

        $response = $this->postJson(self::UPLOAD_URL, ['file' => $this->officialFile([
            ['001', null, null, 'black:24', 10, 24, 25, 1.25, 300, 0.03, '是'],
            ['002', null, null, 'black:24', 15, 24, 25, 1.25, 450, 0.03, '是'],
        ], extraHeading: '混装箱')]);

        $response->assertOk()->assertJsonCount(2, 'lines')
            ->assertJsonPath('lines.0.shares_carton', true)
            ->assertJsonPath('lines.1.shares_carton', true)
            ->assertJsonCount(0, 'issues');
        $this->assertEqualsWithDelta(0.4, $response->json('lines.0.cartons'), 0.000001);
        $this->assertEqualsWithDelta(0.6, $response->json('lines.1.cartons'), 0.000001);
        $this->assertEqualsWithDelta(1, $response->json('summary.read.cartons'), 0.000001);
    }

    /**
     * EN: Uploading the official purchase workbook on the items screen explains that it belongs to the purchase invoice screen.
     * AR: رفع قالب الشراء الرسمي بشاشة المواد يوضح إن مكانه شاشة فاتورة الشراء.
     */
    public function test_the_items_screen_explains_the_official_workbook(): void
    {
        $file = UploadedFile::fake()->createWithContent('renamed.xlsx', file_get_contents(base_path(self::OFFICIAL_FILE)));

        $this->postJson('/admin-api/items/excel', ['file' => $file])
            ->assertJsonValidationErrors('file')
            ->assertJsonPath('errors.file.0', __('item_excel.purchase_template'));
    }

    private function catalog(): Item
    {
        $item = Item::factory()->create(['name' => '001', 'pieces_per_packet' => 24]);

        foreach (['black', 'brown', 'grey'] as $name) {
            Color::factory()->create(['name' => $name]);
        }

        foreach ([0.5, 0.75, 1, 3] as $value) {
            LensPower::factory()->create(['value' => $value]);
        }

        return $item;
    }

    /**
     * @param  list<array{power: int|float, packets: int}>  $groups
     * @return list<array{int|float, int}>
     */
    private function powers(array $groups): array
    {
        return array_map(fn (array $group): array => [$group['power'], $group['packets']], $groups);
    }

    /**
     * A workbook with the official headings, then the example row unless it was written over, then the given rows.
     *
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array{int, int}|null  $swappedColumns
     */
    private function officialFile(array $rows, bool $keepExample = true, ?array $swappedColumns = null, ?string $extraHeading = null): UploadedFile
    {
        $headings = $extraHeading === null
            ? [self::CHINESE_HEADINGS, self::ARABIC_HEADINGS]
            : [[...self::CHINESE_HEADINGS, $extraHeading], [...self::ARABIC_HEADINGS, null]];
        $path = tempnam(sys_get_temp_dir(), 'official-purchase-');
        $arrange = function (array $row) use ($swappedColumns): array {
            if ($swappedColumns !== null) {
                [$first, $second] = $swappedColumns;
                [$row[$first], $row[$second]] = [$row[$second], $row[$first]];
            }

            return $row;
        };
        $writer = new Writer;
        $writer->openToFile($path);

        try {
            foreach ([...$headings, ...($keepExample ? [self::EXAMPLE_ROW] : []), ...$rows] as $row) {
                $writer->addRow(Row::fromValues($arrange($row)));
            }

            $writer->close();

            return UploadedFile::fake()->createWithContent('order.xlsx', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
