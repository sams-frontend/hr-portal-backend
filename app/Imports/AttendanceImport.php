<?php

namespace App\Imports;

use App\Imports\Concerns\ReadsImportSheet;
use App\Models\Employee;
use App\Models\ProcessedAttendance;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Adds past attendance to processed_attendances, one row per employee per day.
 *
 * Days that already have attendance (from the biometric device or an earlier import)
 * are never changed, so uploading the same file again is harmless.
 */
class AttendanceImport implements WithHeadingRow
{
    use ReadsImportSheet;

    public const REQUIRED_COLUMNS = ['user_id', 'attendance_date', 'checkin_time', 'checkout_time'];

    /** employee_name only helps whoever fills the sheet; the saved name comes from the system. */
    public const COLUMNS = ['user_id', 'employee_name', 'attendance_date', 'checkin_time', 'checkout_time'];

    public const MAX_ROWS = 10000;

    /** Punch times are local to the office, while the app runs in UTC. */
    private const TIMEZONE = 'Asia/Kolkata';

    /** @return array<int|string, string> employee name by user_id, the employee code used on the biometric device */
    public static function employees(): array
    {
        $registered = User::whereNotNull('office_id')->get(['office_id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($user) => [$user->office_id => "{$user->first_name} {$user->last_name}"])->all();

        // "+" keeps the numeric string keys; the employees table wins when a code is in both.
        $employees = Employee::pluck('employee_name', 'user_id')->all() + $registered;
        ksort($employees, SORT_NATURAL);

        return $employees;
    }

    /**
     * @return array{imported: int, skipped: list<array>, failed: list<array>}
     */
    public function process(Collection $rows): array
    {
        $employees = self::employees();
        $today = now(self::TIMEZONE)->toDateString();
        $valid = [];
        $failed = [];

        foreach ($rows as ['row' => $rowNumber, 'data' => $raw]) {
            $data = $this->normalise($raw);
            $key = "{$data['user_id']}|{$data['attendance_date']}";

            $errors = Validator::make($data, [
                'user_id' => 'required',
                'attendance_date' => "bail|required|date_format:Y-m-d|before_or_equal:{$today}",
                'checkin_time' => 'bail|required|date_format:H:i:s',
                'checkout_time' => 'bail|nullable|date_format:H:i:s',
            ], [
                'attendance_date.date_format' => 'The attendance date must be a valid date in YYYY-MM-DD format (DD-MM-YYYY and DD/MM/YYYY are also accepted).',
                'attendance_date.before_or_equal' => 'The attendance date cannot be in the future.',
                'date_format' => 'The :attribute must be a valid time, for example 09:15 or 6:30 PM.',
            ], ['user_id' => 'user_id', 'checkin_time' => 'check-in time', 'checkout_time' => 'check-out time'])->errors()->toArray();

            if ($data['user_id'] !== null && ! isset($employees[$data['user_id']])) {
                $errors['user_id'][] = "No employee has the code {$data['user_id']}.";
            }
            if (! $errors && $data['checkout_time'] !== null && $data['checkout_time'] < $data['checkin_time']) {
                $errors['checkout_time'][] = 'The check-out time cannot be before the check-in time.';
            }
            if (! $errors && isset($valid[$key])) {
                $errors['attendance_date'][] = "This employee and date are already in row {$valid[$key]['row']} of this file.";
            }

            if ($errors) {
                $failed[] = ['row' => $rowNumber, 'user_id' => $data['user_id'], 'attendance_date' => $data['attendance_date'], 'errors' => $errors];
                continue;
            }

            $valid[$key] = ['row' => $rowNumber, 'record' => [...$data, 'employee_name' => $employees[$data['user_id']]]];
        }

        [$imported, $skipped] = $this->save($valid);

        return ['imported' => $imported, 'skipped' => $skipped, 'failed' => $failed];
    }

    /** @return array{0: int, 1: list<array>} number of rows inserted, and the rows whose day already exists */
    private function save(array $valid): array
    {
        $dates = array_column(array_column($valid, 'record'), 'attendance_date');
        $existing = $dates === [] ? [] : ProcessedAttendance::whereBetween('attendance_date', [min($dates), max($dates)])
            ->toBase()->get(['user_id', 'attendance_date'])
            ->mapWithKeys(fn ($a) => ["{$a->user_id}|{$a->attendance_date}" => true])->all();

        $skipped = [];
        foreach (array_intersect_key($valid, $existing) as ['row' => $row, 'record' => $record]) {
            $skipped[] = ['row' => $row, 'user_id' => $record['user_id'], 'attendance_date' => $record['attendance_date']];
        }

        $timestamps = ['created_at' => now(), 'updated_at' => now()];
        $records = array_map(fn ($v) => $v['record'] + $timestamps, array_values(array_diff_key($valid, $existing)));

        // All or nothing; "ignore" covers a punch for the same day arriving during the import.
        $imported = DB::transaction(fn () => array_sum(array_map(
            fn ($chunk) => ProcessedAttendance::insertOrIgnore($chunk),
            array_chunk($records, 1000),
        )));

        return [$imported, $skipped];
    }

    private function normalise(array $raw): array
    {
        $data = [];
        foreach (self::REQUIRED_COLUMNS as $column) {
            $value = $raw[$column] ?? null;
            $value = is_string($value) ? trim($value) : $value;
            $data[$column] = $value === '' ? null : $value;
        }

        $data['user_id'] = $data['user_id'] === null ? null : (string) $data['user_id'];
        if ($data['attendance_date'] !== null) {
            $data['attendance_date'] = $this->normaliseDate($data['attendance_date']);
        }
        foreach (['checkin_time', 'checkout_time'] as $column) {
            if ($data[$column] !== null) {
                $data[$column] = $this->normaliseTime($data[$column]);
            }
        }

        return $data;
    }

    /** Returns H:i:s when the value is a recognisable time, otherwise the raw value (so validation reports it). */
    private function normaliseTime(mixed $value): string
    {
        if ((is_int($value) || is_float($value)) && $value >= 0 && $value < 1) {
            // Excel stores times as a fraction of a day.
            return gmdate('H:i:s', min(86399, (int) round($value * 86400)));
        }
        foreach (['G:i:s', 'G:i', 'g:i:s A', 'g:i A', 'g:iA'] as $format) {
            $time = \DateTime::createFromFormat('!' . $format, (string) $value);
            if ($time && ! \DateTime::getLastErrors()) { // e.g. 25:10 parses, but with a warning
                return $time->format('H:i:s');
            }
        }

        return (string) $value;
    }
}
