<?php

namespace App\Exports;

use App\Imports\UsersImport;
use App\Models\Department;
use App\Models\Designation;
use App\Models\EmployeeType;
use App\Models\User;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The blank workbook admins fill in and upload to POST /api/user/import.
 *
 * "Employees" must stay the first sheet: it is the only one UsersImport reads. The sample
 * rows live on their own sheet so they are never imported by accident.
 */
class EmployeeImportTemplate
{
    public const FILENAME = 'employee_import_template.xlsx';

    private const REQUIRED_COLOUR = 'C00000';

    private const OPTIONAL_COLOUR = '44546A';

    /** Column help for the Instructions sheet; columns not listed are free text. */
    private const HELP = [
        'gender' => 'Pick from the dropdown: Male, Female or Other.',
        'date_of_birth' => 'Date, YYYY-MM-DD. Must be in the past.',
        'blood_grp' => 'For example O+ (max 5 characters).',
        'specially_abled' => 'Yes or No.',
        'personal_email' => 'Valid email. Must not belong to another employee.',
        'phone_no' => '10 to 15 digits, no spaces or +. Must not belong to another employee.',
        'alt_phone_no' => '10 to 15 digits, different from phone_no. Must not belong to another employee.',
        'office_id' => 'Employee code. Must not belong to another employee.',
        'office_email' => 'Valid email. Must not belong to another employee.',
        'department_id' => 'Pick from the dropdown (or type the ID from the Lists sheet).',
        'designation_id' => 'Pick from the dropdown (or type the ID from the Lists sheet).',
        'employee_type_id' => 'Pick from the dropdown (or type the ID from the Lists sheet).',
        'reporting_manager_id' => 'Pick from the dropdown, or type the user ID of any active employee. Blank means the department\'s reporting manager.',
        'date_of_joining' => 'Date, YYYY-MM-DD. Probation ends 3 months later.',
        'work_mode' => 'Pick from the dropdown: remote, onsite or hybrid. Blank means onsite.',
        'current_pincode' => 'Max 10 characters.',
        'same_as_current' => 'yes = copy the current address to the permanent address. Otherwise fill the permanent_* columns.',
        'permanent_address1' => 'Required unless same_as_current is yes.',
        'permanent_city' => 'Required unless same_as_current is yes.',
        'permanent_state' => 'Required unless same_as_current is yes.',
        'permanent_pincode' => 'Required unless same_as_current is yes. Max 10 characters.',
        'permanent_country' => 'Required unless same_as_current is yes.',
    ];

    public function build(): Spreadsheet
    {
        $options = $this->options();
        $samples = $this->samples($options);

        $workbook = new Spreadsheet();
        $employees = $workbook->getActiveSheet()->setTitle('Employees');
        $sample = $workbook->createSheet()->setTitle('Sample');
        $instructions = $workbook->createSheet()->setTitle('Instructions');
        $lists = $workbook->createSheet()->setTitle('Lists');

        $this->fillLists($lists, $options);
        $this->layoutEmployeeSheet($employees);
        $this->addDropdowns($employees, $options);
        $this->layoutEmployeeSheet($sample);
        $this->fillSamples($sample, $samples);
        $this->fillInstructions($instructions, $samples[0]);

        $workbook->setActiveSheetIndex(0);

        return $workbook;
    }

    /** @return array<string, list<string>> dropdown choices per column */
    private function options(): array
    {
        $label = fn (Collection $items) => $items->map(fn ($item) => "{$item->id} - {$item->name}")->all();

        return [
            ...UsersImport::ALLOWED_VALUES,
            'department_id' => $label(Department::orderBy('id')->get(['id', 'name'])),
            'designation_id' => $label(Designation::orderBy('id')->get(['id', 'name'])),
            'employee_type_id' => $label(EmployeeType::orderBy('id')->get(['id', 'name'])),
            // Same people as the reporting manager dropdown in the registration form.
            'reporting_manager_id' => User::selectableAsManager()
                ->get(['id', 'first_name', 'last_name'])
                ->map(fn ($user) => "{$user->id} - {$user->first_name} {$user->last_name}")->all(),
        ];
    }

    /** @return list<array<string, string>> */
    private function samples(array $options): array
    {
        $placement = array_map(
            fn ($choices) => $choices[0] ?? '',
            array_intersect_key($options, array_flip(UsersImport::ID_COLUMNS)),
        );

        return [
            [
                'salutation' => 'Mr', 'first_name' => 'Rahul', 'middle_name' => 'Kumar', 'last_name' => 'Sharma',
                'gender' => 'Male', 'date_of_birth' => '1995-05-10', 'marital_status' => 'Single', 'blood_grp' => 'O+',
                'specially_abled' => 'No', 'personal_email' => 'rahul.sample@example.com', 'phone_no' => '9000000001',
                'alt_phone_no' => '9000000002', 'office_id' => 'SAMPLE001', 'office_email' => 'rahul.office@example.com',
                ...$placement,
                'date_of_joining' => '2026-01-15', 'work_mode' => 'onsite', 'current_location' => 'Mumbai',
                'about' => 'Sample employee', 'current_address1' => '12 MG Road', 'current_address2' => 'Near City Mall',
                'current_city' => 'Mumbai', 'current_state' => 'Maharashtra', 'current_pincode' => '400001',
                'current_country' => 'India', 'same_as_current' => 'yes',
            ],
            [
                'salutation' => 'Ms', 'first_name' => 'Priya', 'last_name' => 'Iyer', 'gender' => 'Female',
                'date_of_birth' => '1998-11-23', 'personal_email' => 'priya.sample@example.com', 'phone_no' => '9000000003',
                ...$placement,
                'date_of_joining' => '2026-02-02', 'work_mode' => 'hybrid', 'current_address1' => '45 Station Road',
                'current_city' => 'Pune', 'current_state' => 'Maharashtra', 'current_pincode' => '411001',
                'current_country' => 'India', 'same_as_current' => 'no', 'permanent_address1' => '8 Temple Street',
                'permanent_city' => 'Chennai', 'permanent_state' => 'Tamil Nadu', 'permanent_pincode' => '600001',
                'permanent_country' => 'India',
            ],
        ];
    }

    private function layoutEmployeeSheet(Worksheet $sheet): void
    {
        foreach (UsersImport::COLUMNS as $i => $column) {
            $letter = Coordinate::stringFromColumnIndex($i + 1);
            $required = in_array($column, UsersImport::REQUIRED_COLUMNS, true);

            // Text format stops Excel from dropping leading zeros or showing phone numbers as 9.1E+9.
            $format = in_array($column, UsersImport::DATE_COLUMNS, true) ? 'yyyy-mm-dd' : '@';
            $sheet->getStyle("{$letter}:{$letter}")->getNumberFormat()->setFormatCode($format);
            $sheet->getColumnDimension($letter)->setWidth(max(16, strlen($column) + 4));

            $sheet->setCellValue("{$letter}1", $column);
            $this->styleHeader($sheet, "{$letter}1", $required ? self::REQUIRED_COLOUR : self::OPTIONAL_COLOUR);
        }

        $sheet->freezePane('A2');
    }

    private function addDropdowns(Worksheet $sheet, array $options): void
    {
        foreach (array_keys($options) as $i => $column) {
            if ($options[$column] === []) {
                continue;
            }

            $list = Coordinate::stringFromColumnIndex($i + 1);
            $target = Coordinate::stringFromColumnIndex(array_search($column, UsersImport::COLUMNS, true) + 1);
            // A bare ID is also valid, so ID columns only warn; the fixed choices are strict.
            $isId = in_array($column, UsersImport::ID_COLUMNS, true);

            $validation = (new DataValidation())
                ->setType(DataValidation::TYPE_LIST)
                ->setErrorStyle($isId ? DataValidation::STYLE_WARNING : DataValidation::STYLE_STOP)
                ->setAllowBlank(true)
                ->setShowDropDown(true)
                ->setShowErrorMessage(true)
                ->setErrorTitle($column)
                ->setError($isId ? 'This value is not in the list. Only continue if it is a valid ID.' : 'Please pick a value from the list.')
                ->setFormula1("Lists!\${$list}\$2:\${$list}\$" . (count($options[$column]) + 1));

            $sheet->setDataValidation("{$target}2:{$target}" . (UsersImport::MAX_ROWS + 1), $validation);
        }
    }

    private function fillLists(Worksheet $sheet, array $options): void
    {
        foreach (array_keys($options) as $i => $column) {
            $letter = Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue("{$letter}1", $column);
            $this->styleHeader($sheet, "{$letter}1", self::OPTIONAL_COLOUR);
            $sheet->getColumnDimension($letter)->setWidth(28);

            foreach ($options[$column] as $row => $choice) {
                $this->setText($sheet, $letter . ($row + 2), $choice);
            }
        }

        $sheet->freezePane('A2');
    }

    private function fillSamples(Worksheet $sheet, array $samples): void
    {
        foreach ($samples as $row => $sample) {
            foreach (UsersImport::COLUMNS as $i => $column) {
                if (! isset($sample[$column])) {
                    continue;
                }
                $cell = Coordinate::stringFromColumnIndex($i + 1) . ($row + 2);
                if (in_array($column, UsersImport::DATE_COLUMNS, true)) {
                    $sheet->setCellValue($cell, ExcelDate::PHPToExcel(new \DateTime($sample[$column])));
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('yyyy-mm-dd');
                } else {
                    $this->setText($sheet, $cell, $sample[$column]);
                }
            }
        }
    }

    private function fillInstructions(Worksheet $sheet, array $sample): void
    {
        $steps = [
            'How to import employees',
            '1. Fill the "Employees" sheet, one employee per row. See the "Sample" sheet for filled examples.',
            '2. Red headers are required, grey headers are optional. Do not rename the headers.',
            '3. Keep "Employees" as the first sheet: only the first sheet is imported.',
            '4. Up to ' . UsersImport::MAX_ROWS . ' employees per file, saved as .xlsx, .xls or .csv, max 5 MB.',
            '5. Upload the file. Valid rows are imported; rows with problems are skipped and listed with the reason. Upload only the corrected rows again.',
        ];
        foreach ($steps as $i => $step) {
            $sheet->setCellValue('A' . ($i + 1), $step);
        }
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $row = count($steps) + 2;
        $sheet->fromArray(['Column', 'Required', 'What to enter', 'Example'], null, "A{$row}");
        $this->styleHeader($sheet, "A{$row}:D{$row}", self::OPTIONAL_COLOUR);

        foreach (UsersImport::COLUMNS as $column) {
            $row++;
            $sheet->setCellValue("A{$row}", $column);
            $sheet->setCellValue("B{$row}", in_array($column, UsersImport::REQUIRED_COLUMNS, true) ? 'Yes' : 'No');
            $sheet->setCellValue("C{$row}", self::HELP[$column] ?? 'Text.');
            $this->setText($sheet, "D{$row}", $sample[$column] ?? '');
        }

        foreach (['A' => 24, 'B' => 10, 'C' => 95, 'D' => 30] as $letter => $width) {
            $sheet->getColumnDimension($letter)->setWidth($width);
        }
    }

    private function styleHeader(Worksheet $sheet, string $range, string $colour): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colour]],
        ]);
    }

    /** Explicit strings: names from the database must never be interpreted as formulas. */
    private function setText(Worksheet $sheet, string $cell, string $value): void
    {
        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
    }
}
