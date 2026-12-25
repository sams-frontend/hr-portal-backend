<?php

namespace App\Exports;

use App\Imports\AttendanceImport;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The blank workbook admins fill in and upload to POST /api/attendance/import.
 * "Attendance" must stay the first sheet: it is the only one AttendanceImport reads.
 */
class AttendanceImportTemplate
{
    public const FILENAME = 'attendance_import_template.xlsx';

    public function build(): Spreadsheet
    {
        $employees = AttendanceImport::employees();

        $workbook = new Spreadsheet();
        $this->layoutAttendance($workbook->getActiveSheet()->setTitle('Attendance'));
        $this->fillSample($workbook->createSheet()->setTitle('Sample'), $employees);
        $this->fillInstructions($workbook->createSheet()->setTitle('Instructions'));
        $this->fillEmployees($workbook->createSheet()->setTitle('Employees'), $employees);
        $workbook->setActiveSheetIndex(0);

        return $workbook;
    }

    private function layoutAttendance(Worksheet $sheet): void
    {
        $formats = ['A' => '@', 'B' => '@', 'C' => 'yyyy-mm-dd', 'D' => 'hh:mm:ss', 'E' => 'hh:mm:ss'];
        foreach ($formats as $letter => $format) {
            $sheet->getStyle("{$letter}:{$letter}")->getNumberFormat()->setFormatCode($format);
        }
        $this->header($sheet, AttendanceImport::COLUMNS);
    }

    private function fillSample(Worksheet $sheet, array $employees): void
    {
        $this->layoutAttendance($sheet);

        $codes = array_slice(array_keys($employees), 0, 2) ?: ['101'];
        $row = 2;
        foreach ($codes as $code) {
            foreach (['2025-01-06' => ['09:15', '18:30'], '2025-01-07' => ['09:05', '18:10']] as $date => [$in, $out]) {
                $sheet->setCellValueExplicit("A{$row}", (string) $code, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("B{$row}", $employees[$code] ?? 'Sample Employee', DataType::TYPE_STRING);
                $sheet->setCellValue("C{$row}", ExcelDate::PHPToExcel(new \DateTime($date)));
                $sheet->setCellValue("D{$row}", ExcelDate::PHPToExcel(new \DateTime("1970-01-01 {$in}")) - 25569);
                $sheet->setCellValue("E{$row}", ExcelDate::PHPToExcel(new \DateTime("1970-01-01 {$out}")) - 25569);
                $sheet->getStyle("C{$row}")->getNumberFormat()->setFormatCode('yyyy-mm-dd');
                $sheet->getStyle("D{$row}:E{$row}")->getNumberFormat()->setFormatCode('hh:mm:ss');
                $row++;
            }
        }
    }

    private function fillInstructions(Worksheet $sheet): void
    {
        $lines = [
            'How to import attendance',
            '1. Fill the "Attendance" sheet: one row per employee per day. See the "Sample" sheet for examples.',
            '2. Do not rename the headers, and keep "Attendance" as the first sheet. Only the first sheet is imported.',
            '3. Leave out days when the employee was absent, on leave or on holiday.',
            '4. Up to ' . AttendanceImport::MAX_ROWS . ' rows per file, saved as .xlsx, .xls or .csv, max 5 MB. Use several files for more.',
            '5. Days that already have attendance are skipped and never changed, so uploading a file twice is safe.',
            '',
            'user_id: required. The employee code used on the biometric device. See the "Employees" sheet.',
            'employee_name: optional, only to help you. The name saved is the one in the system.',
            'attendance_date: required. YYYY-MM-DD, not in the future.',
            'checkin_time: required. For example 09:15 or 9:15 AM.',
            'checkout_time: for example 18:30 or 6:30 PM. If left blank, the day is saved but shows as Absent.',
        ];
        foreach ($lines as $i => $line) {
            $sheet->setCellValue('A' . ($i + 1), $line);
        }
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getColumnDimension('A')->setWidth(120);
    }

    private function fillEmployees(Worksheet $sheet, array $employees): void
    {
        $this->header($sheet, ['user_id', 'employee_name']);
        $row = 2;
        foreach ($employees as $code => $name) {
            // Explicit strings: names must never be interpreted as formulas.
            $sheet->setCellValueExplicit("A{$row}", (string) $code, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$row}", (string) $name, DataType::TYPE_STRING);
            $row++;
        }
    }

    private function header(Worksheet $sheet, array $columns): void
    {
        $sheet->fromArray($columns, null, 'A1');
        foreach ($columns as $i => $column) {
            $cell = $sheet->getCell([$i + 1, 1])->getCoordinate();
            $sheet->getColumnDimension($cell[0])->setWidth(24);
            $sheet->getStyle($cell)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $column === 'employee_name' ? '44546A' : 'C00000']],
            ]);
        }
        $sheet->freezePane('A2');
    }
}
