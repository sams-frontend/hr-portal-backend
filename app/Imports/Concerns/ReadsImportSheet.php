<?php

namespace App\Imports\Concerns;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\HeadingRowImport;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Reads the first sheet of an uploaded Excel / CSV file with its header in row 1.
 * The using class must implement WithHeadingRow and define REQUIRED_COLUMNS.
 */
trait ReadsImportSheet
{
    /** Header names (normalised the same way WithHeadingRow does) found in the file. */
    public function headings(UploadedFile $file): array
    {
        $headings = (new HeadingRowImport())->toArray($file)[0][0] ?? [];

        return array_values(array_filter($headings, fn ($h) => $h !== null && $h !== ''));
    }

    public function missingColumns(UploadedFile $file): array
    {
        return array_values(array_diff(self::REQUIRED_COLUMNS, $this->headings($file)));
    }

    /** @return Collection<int, array{row: int, data: array}> non-empty rows with their spreadsheet row number */
    public function rows(UploadedFile $file): Collection
    {
        $sheet = Excel::toCollection($this, $file)->first() ?? collect();

        return $sheet
            ->map(fn ($row, $i) => ['row' => $i + 2, 'data' => $row->toArray()]) // +2: 0-based index + header row
            ->filter(fn ($r) => collect($r['data'])->contains(fn ($v) => $v !== null && trim((string) $v) !== ''))
            ->values();
    }

    /** Returns Y-m-d when the value is a recognisable date, otherwise the raw value (so validation reports it). */
    private function normaliseDate(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_int($value) || is_float($value)) {
            // Excel stores dates as serial day numbers.
            return $value > 0 && $value < 2958466
                ? ExcelDate::excelToDateTimeObject($value)->format('Y-m-d')
                : (string) $value;
        }
        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'Y/m/d', 'd.m.Y'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, (string) $value);
            if ($date && $date->format($format) === (string) $value) {
                return $date->format('Y-m-d');
            }
        }

        return (string) $value;
    }
}
