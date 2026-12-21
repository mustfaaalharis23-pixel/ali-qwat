<?php

namespace App\Invoices;

use App\Admin\ExcelTemplate;

/**
 * The official purchase order workbook, handed to factories exactly as designed, with its sizes and example photo.
 * The headings of the previous generated template stay here so the copies factories still hold can be read.
 */
class PurchaseExcelTemplate
{
    public const string FILENAME = 'AKA-purchase-invoice-template.xlsx';

    public const string MARKER = 'AKA PURCHASE ORDER v1';

    public const int FIRST_DATA_ROW = ExcelTemplate::FIRST_DATA_ROW;

    public const int FIRST_OFFICIAL_ROW = 3;

    public const string EXAMPLE_CODE = '例如';

    /**
     * The official workbook's first-row headings, by the field letter the reader uses for each.
     *
     * @var array<string, string>
     */
    public const array OFFICIAL_HEADINGS = [
        'A' => '型号',
        'B' => '总盒数',
        'C' => '每盒数量',
        'D' => '一件几盒',
        'E' => '单价格',
        'F' => '箱子体积',
        'G' => '颜色',
        'H' => '度数',
        'K' => '总额',
        'L' => '混装箱',
    ];

    /** @return array{order_tab: string, order_title: string, start_row: string, guide_tab: string, guide_title: string, columns: array<string, string>, instructions: list<string>} */
    public static function translations(string $language): array
    {
        return __('purchase_excel', [], $language);
    }

    public static function path(): string
    {
        return resource_path('excel/purchase-invoice-template.xlsx');
    }

    /** @param array<int|string, mixed> $headingRow */
    public static function isOfficial(array $headingRow): bool
    {
        $headings = array_map(fn (mixed $heading): string => is_string($heading) ? trim($heading) : '', $headingRow);

        return count(array_intersect(self::OFFICIAL_HEADINGS, $headings)) >= 2;
    }
}
