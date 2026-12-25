<?php

use App\Models\Employee;
use App\Models\ProcessedAttendance;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(DatabaseTruncation::class);

beforeEach(function () {
    $this->seed();
    $this->admin = User::where('role_id', 2)->firstOrFail();
    $this->withHeader('Authorization', 'Bearer ' . JWTAuth::fromUser($this->admin));
});

function attendanceUpload(Spreadsheet $workbook): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'att') . '.xlsx';
    (new Xlsx($workbook))->save($path);

    return new UploadedFile($path, 'attendance.xlsx', null, null, true);
}

/** Uploads rows of [user_id, attendance_date, checkin_time, checkout_time]. */
function importAttendance(array $rows, array $headers = ['user_id', 'attendance_date', 'checkin_time', 'checkout_time'])
{
    $workbook = new Spreadsheet();
    $workbook->getActiveSheet()->fromArray([$headers, ...$rows], null, 'A1', true);

    return test()->post('/api/attendance/import', ['file' => attendanceUpload($workbook)], ['Accept' => 'application/json']);
}

it('imports attendance with text, 12-hour and Excel date and time cells', function () {
    importAttendance([
        ['101', '2025-01-06', '09:15', '18:30:10'],
        [101, '07/01/2025', '9:05 AM', '6:10 PM'],
        ['101', 45665, 0.385416666666667, 0.75],   // 2025-01-08, 09:15, 18:00
        ['101', '2025-01-09', '09:00', null],
    ])->assertOk()->assertJson(['status' => true, 'summary' => ['total_rows' => 4, 'imported' => 4, 'skipped' => 0, 'failed' => 0]]);

    $saved = ProcessedAttendance::orderBy('attendance_date')->get();
    expect($saved->map(fn ($a) => [$a->user_id, $a->attendance_date, $a->checkin_time, $a->checkout_time])->all())->toBe([
        ['101', '2025-01-06', '09:15:00', '18:30:10'],
        ['101', '2025-01-07', '09:05:00', '18:10:00'],
        ['101', '2025-01-08', '09:15:00', '18:00:00'],
        ['101', '2025-01-09', '09:00:00', null],
    ])->and($saved[0]->employee_name)->toBe(Employee::where('user_id', '101')->value('employee_name'));
});

it('never changes attendance that already exists', function () {
    ProcessedAttendance::create(['user_id' => '101', 'employee_name' => 'Device', 'attendance_date' => '2025-01-06',
        'checkin_time' => '08:00:00', 'checkout_time' => '17:00:00']);
    $rows = [['101', '2025-01-06', '09:15', '18:30'], ['101', '2025-01-07', '09:15', '18:30']];

    importAttendance($rows)->assertOk()
        ->assertJsonPath('summary', ['total_rows' => 2, 'imported' => 1, 'skipped' => 1, 'failed' => 0])
        ->assertJsonPath('skipped', [['row' => 2, 'user_id' => '101', 'attendance_date' => '2025-01-06']]);
    importAttendance($rows)->assertOk()->assertJsonPath('summary.imported', 0)->assertJsonPath('summary.skipped', 2);

    expect(ProcessedAttendance::count())->toBe(2)
        ->and(ProcessedAttendance::where('attendance_date', '2025-01-06')->value('checkin_time'))->toBe('08:00:00');
});

it('reports every kind of bad row and still imports the good one', function () {
    $response = importAttendance([
        ['101', '2025-01-06', '09:15', '18:30'],                          // 2 ok
        ['999', '2025-01-06', '09:15', '18:30'],                          // 3 unknown employee
        ['101', '2025-02-30', '09:15', '18:30'],                          // 4 impossible date
        ['101', now()->addDays(3)->toDateString(), '09:15', '18:30'],     // 5 future
        ['101', '2025-01-07', '25:10', '18:30'],                          // 6 bad time
        ['101', '2025-01-07', null, '18:30'],                             // 7 no check-in
        ['101', '2025-01-07', '18:30', '09:15'],                          // 8 out before in
        ['101', '2025-01-06', '10:00', '19:00'],                          // 9 repeated in file
        [null, '2025-01-07', '09:15', '18:30'],                           // 10 no employee
    ])->assertOk()->assertJsonPath('summary', ['total_rows' => 9, 'imported' => 1, 'skipped' => 0, 'failed' => 8]);

    expect(collect($response->json('failed'))->map(fn ($f) => [$f['row'], ...array_keys($f['errors'])])->all())->toBe([
        [3, 'user_id'], [4, 'attendance_date'], [5, 'attendance_date'], [6, 'checkin_time'],
        [7, 'checkin_time'], [8, 'checkout_time'], [9, 'attendance_date'], [10, 'user_id'],
    ]);
    expect(ProcessedAttendance::count())->toBe(1);
});

it('returns 422 when nothing is usable', function () {
    importAttendance([['999', '2025-01-06', '09:15', '18:30']])->assertStatus(422)->assertJsonPath('status', false);
    importAttendance([])->assertStatus(422)->assertJsonPath('message', 'The file does not contain any attendance rows.');
    importAttendance([['101', '2025-01-06']], ['user_id', 'attendance_date'])->assertStatus(422)
        ->assertJsonPath('missing_columns', ['checkin_time', 'checkout_time']);
});

it('shows imported attendance to the employee and accepts people who are only in users', function () {
    $this->admin->forceFill(['office_id' => 'NEW7'])->save();

    importAttendance([['NEW7', '2025-01-06', '09:15', '18:30']])->assertOk();

    $this->getJson('/api/attendance/self?from_date=2025-01-01&to_date=2025-01-31')
        ->assertJsonPath('data.data.0.attendance_date', '2025-01-06')
        ->assertJsonPath('data.data.0.status', 'Present')
        ->assertJsonPath('data.data.0.employee_name', "{$this->admin->first_name} {$this->admin->last_name}");
});

it('offers a template whose sample rows can be imported', function () {
    $response = $this->get('/api/attendance/import/template')->assertOk()->assertDownload('attendance_import_template.xlsx');
    $path = tempnam(sys_get_temp_dir(), 'att') . '.xlsx';
    file_put_contents($path, $response->streamedContent());
    $workbook = IOFactory::load($path);
    expect($workbook->getSheetNames())->toBe(['Attendance', 'Sample', 'Instructions', 'Employees']);

    $upload = fn () => $this->post('/api/attendance/import', ['file' => attendanceUpload($workbook)], ['Accept' => 'application/json']);
    $upload()->assertStatus(422)->assertJsonPath('message', 'The file does not contain any attendance rows.');

    $workbook->getSheet(0)->fromArray($workbook->getSheetByName('Sample')->rangeToArray('A2:E5', null, true, false), null, 'A2', true);
    $upload()->assertOk()->assertJsonPath('summary', ['total_rows' => 4, 'imported' => 4, 'skipped' => 0, 'failed' => 0]);
    expect(ProcessedAttendance::orderBy('id')->first()->only(['attendance_date', 'checkin_time', 'checkout_time']))
        ->toBe(['attendance_date' => '2025-01-06', 'checkin_time' => '09:15:00', 'checkout_time' => '18:30:00']);
});

it('allows only admins', function () {
    $this->admin->forceFill(['role_id' => 3])->save();

    $this->get('/api/attendance/import/template')->assertStatus(403);
    importAttendance([['101', '2025-01-06', '09:15', '18:30']])->assertStatus(403)
        ->assertExactJson(['status' => false, 'message' => 'Only an Admin can import attendance']);
    expect(ProcessedAttendance::count())->toBe(0);
});
