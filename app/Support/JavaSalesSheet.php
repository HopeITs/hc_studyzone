<?php

declare(strict_types=1);

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Layout of the "old system sales" Excel file: the Java desktop POS
 * (TBL_Mouvment / TBL_MouvmentLineHistory) converted to one row per
 * (old invoice, item, unit price), amounts in the NEW currency.
 *
 * Same conventions as financial_templates/*.xlsx: row 1 legend, row 2
 * headers, data from row 3; a row holding "مثال فقط" is skipped.
 */
final class JavaSalesSheet
{
    public const SHEET_TITLE = 'مبيعات النظام القديم';

    public const HEADERS = [
        'رقم الفاتورة القديمة',
        'التاريخ',
        'القسم',
        'اسم المادة',
        'الكمية',
        'سعر الوحدة',
        'الإجمالي',
    ];

    public const LEGEND = 'مبيعات النظام القديم (جافا) — سطر لكل مادة في كل فاتورة. المبالغ بالليرة الجديدة. '
        .'الأسطر التي تحمل نفس رقم الفاتورة القديمة تصبح فاتورة واحدة.';

    public const EXAMPLE_MARKER = 'مثال فقط';

    public const TEMPLATE_PATH = 'financial_templates/04_مبيعات_النظام_القديم.xlsx';

    /**
     * @param  iterable<array{0: int|string, 1: string, 2: ?string, 3: string, 4: int|float, 5: int|float, 6: int|float}>  $rows
     */
    public static function write(string $path, iterable $rows, bool $withExample = false): int
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::SHEET_TITLE);
        $sheet->setRightToLeft(true);

        $sheet->setCellValue('A1', self::LEGEND);
        $sheet->mergeCells('A1:G1');
        $sheet->fromArray(self::HEADERS, null, 'A2');
        $sheet->getStyle('A2:G2')->getFont()->setBold(true);
        $sheet->getStyle('A2:G2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E1F2');

        $rowIndex = 3;

        if ($withExample) {
            $sheet->fromArray([30699, '2026-12-09', 'مشروبات ساخنة', 'شاي ('.self::EXAMPLE_MARKER.')', 3, 30, 90], null, 'A3');
            $sheet->getStyle('A3:G3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF2CC');
            $rowIndex++;
        }

        $count = 0;

        foreach ($rows as $row) {
            $sheet->fromArray(array_values($row), null, 'A'.$rowIndex, true);
            $rowIndex++;
            $count++;
        }

        foreach (['A' => 20, 'B' => 18, 'C' => 18, 'D' => 30, 'E' => 10, 'F' => 12, 'G' => 14] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $count;
    }
}
