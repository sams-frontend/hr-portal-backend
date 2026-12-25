<?php

namespace App\Http\Controllers\attendance;

use App\Exports\AttendanceImportTemplate;
use App\Http\Controllers\Controller;
use App\Imports\AttendanceImport;
use App\Models\Employee;
use App\Models\ProcessedAttendance;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\IOFactory;

class AttendanceController extends Controller
{
    /**
     * Get attendance records for employees
     *
     * This API fetches attendance data based on:
     * - Yesterday attendance
     * - Date range attendance
     * - Specific employee attendance
     * - Today's attendance (default)
     *
     * @group Attendance Management
     *
     * @authenticated
     *
     * @queryParam yesterday boolean optional Fetch yesterday attendance. Example: true
     * @queryParam employee_id integer optional Employee/User ID. Example: 101
     * @queryParam from_date date optional Start date in Y-m-d format. Example: 2026-05-01
     * @queryParam to_date date optional End date in Y-m-d format. Example: 2026-05-20
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Attendance sent successfully for all employees",
     *   "data": [
     *     {
     *       "id": 1,
     *       "user_id": 101,
     *       "employee_name": "John Doe",
     *       "attendance_date": "2026-05-20",
     *       "checkin_time": "09:15:10",
     *       "checkout_time": "18:30:25",
     *       "status": "Present",
     *       "created_at": "2026-05-20T09:15:10.000000Z",
     *       "updated_at": "2026-05-20T18:30:25.000000Z"
     *     }
     *   ]
     * }
     *
     * @response 500 {
     *   "status": false,
     *   "message": "An error occurred while sending attendance"
     * }
     */
    public function getEmployeeAttendance(Request $request)
    {

        try {
            $query = ProcessedAttendance::query();
            if ($request->filled('yesterday')) {
                $query->whereDate('attendance_date', Carbon::yesterday());
            } else if ($request->filled('from_date') && $request->filled('to_date') || $request->filled('employee_id')) {
               if($request->filled('employee_id')) {
                    $query->where('user_id', $request->employee_id);
                }
                if($request->filled('from_date') && $request->filled('to_date')) {
                    $query->whereBetween('attendance_date', [$request->from_date, $request->to_date]);
                }
            } else {
                $query->whereDate(
                    'attendance_date',
                    Carbon::today()
                );
            }
            $attendanceData = $query->get();
            $attendanceData->transform(function ($attendance) {

                $attendance->status =
                    ($attendance->checkin_time && $attendance->checkout_time)
                    ? 'Present'
                    : 'Absent';

                return $attendance;
            });

            return response()->json([
                'status' => true,
                'message' => 'Attendance sent successfully for all employees',
                'data' => $attendanceData
            ], 200);
        } catch (Exception $e) {
            Log::error('Error in sending attendance: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while sending attendance'
            ], 500);
        }
    }

    /**
     * Get logged-in user's attendance
     *
     * This API fetches attendance records of the authenticated user.
     * Filters supported:
     * - Date range
     * - Month & Year
     * - Current month attendance (default)
     *
     * @group Attendance Management
     *
     * @authenticated
     *
     * @queryParam from_date date optional Start date in Y-m-d format. Example: 2026-05-01
     * @queryParam to_date date optional End date in Y-m-d format. Example: 2026-05-20
     * @queryParam month integer optional Month number. Example: 5
     * @queryParam year integer optional Year number. Example: 2026
     * @queryParam per_page integer optional Pagination size. Example: 20
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Self attendance fetched successfully",
     *   "data": {
     *     "current_page": 1,
     *     "data": [
     *       {
     *         "id": 1,
     *         "user_id": 101,
     *         "employee_name": "John Doe",
     *         "attendance_date": "2026-05-20",
     *         "checkin_time": "09:05:00",
     *         "checkout_time": "18:20:00",
     *         "status": "Present",
     *         "created_at": "2026-05-20T09:05:00.000000Z",
     *         "updated_at": "2026-05-20T18:20:00.000000Z"
     *       }
     *     ]
     *   }
     * }
     *
     * @response 500 {
     *   "status": false,
     *   "message": "Something went wrong"
     * }
     */
    public function getSelfAttendance(Request $request)
    {
        try {

            // Logged in user
            // $user = auth()->user();
             $user = Auth::user();

            // Correct user id
            $userId = $user->office_id;

            $query = ProcessedAttendance::where('user_id', $userId);

            // Date range filter
            if ($request->filled('from_date') && $request->filled('to_date')) {

                $query->whereBetween('attendance_date', [
                    $request->from_date,
                    $request->to_date
                ]);
            }

            // Month + Year filter
            elseif ($request->filled('month') && $request->filled('year')) {

                $query->whereMonth('attendance_date', $request->month)
                    ->whereYear('attendance_date', $request->year);
            }

            // Default current month
            else {

                $query->whereMonth('attendance_date', now()->month)
                    ->whereYear('attendance_date', now()->year);
            }

            $attendanceData = $query
                ->orderBy('attendance_date', 'desc')
                ->paginate($request->per_page ?? 20);

            $attendanceData->getCollection()->transform(function ($attendance) {

                $attendance->status =
                    ($attendance->checkin_time && $attendance->checkout_time)
                    ? 'Present'
                    : 'Absent';

                return $attendance;
            });

            return response()->json([
                'status' => true,
                'message' => 'Self attendance fetched successfully',
                'data' => $attendanceData
            ], 200);
        } catch (\Exception $e) {

            Log::error('Get Self Attendance Error: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong'
            ], 500);
        }
    }

    /**
     * Get Employee List
     *
     * This API fetches the complete list of employees.
     *
     * @group Attendance Management
     *
     * @authenticated
     *
     * @response 200 {
     *   "status": true,
     *   "message": "Employee list fetched successfully",
     *   "data": [
     *     {
     *       "id": 1,
     *       "user_id": 101,
     *       "employee_name": "John Doe",
     *       "created_at": "2026-05-20T10:00:00.000000Z",
     *       "updated_at": "2026-05-20T10:00:00.000000Z"
     *     },
     *     {
     *       "id": 2,
     *       "user_id": 102,
     *       "employee_name": "Jane Smith",
     *       "created_at": "2026-05-20T10:00:00.000000Z",
     *       "updated_at": "2026-05-20T10:00:00.000000Z"
     *     }
     *   ]
     * }
     *
     * @response 500 {
     *   "status": false,
     *   "message": "Something went wrong"
     * }
     */
    public function getEmployeeList(Request $request)
    {
        try {
            $employee = Employee::all();

            return response()->json([
                'status' => true,
                'message' => 'Employee list fetched successfully',
                'data' => $employee
            ], 200);
        } catch (Exception $e) {
            Log::error('Get Employee List Error: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong'
            ], 500);
        }
    }

    /**
     * Download Attendance Import Template
     *
     * Downloads `attendance_import_template.xlsx`, the blank Excel file to fill in and upload to
     * **Import Attendance** (`POST /api/attendance/import`). Admin / Super Admin only. It contains four sheets:
     *
     * - **Attendance**: the sheet to fill in, one row per employee per day.
     * - **Sample**: filled-in example rows. This sheet is never imported.
     * - **Instructions**: the steps, and what to enter in every column.
     * - **Employees**: every employee code (`user_id`) with its name, read from the database on every download.
     *
     * The response is a binary file, not JSON. In the browser, read it as a blob:
     * `const blob = await response.blob()`.
     *
     * @group Attendance Management
     * @authenticated
     *
     * @response 200 scenario="Template file (.xlsx)" <<binary>> attendance_import_template.xlsx
     * @response 401 scenario="Not logged in" {
     *  "error": "Access token missing"
     * }
     * @response 403 scenario="Not an Admin" {
     *  "status": false,
     *  "message": "Only an Admin can import attendance"
     * }
     */
    public function downloadImportTemplate()
    {
        $writer = IOFactory::createWriter((new AttendanceImportTemplate())->build(), IOFactory::WRITER_XLSX);

        return response()->streamDownload(
            fn () => $writer->save('php://output'),
            AttendanceImportTemplate::FILENAME,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * Import Attendance (Excel)
     *
     * Adds past attendance from an Excel/CSV file, one row per employee per day. Admin / Super Admin only.
     *
     * **How to use:** download the blank file from **Download Attendance Import Template**
     * (`GET /api/attendance/import/template`), fill in its "Attendance" sheet, then upload it here as
     * `multipart/form-data` in the `file` field. Do not set the `Content-Type` header yourself: the browser or
     * Postman adds it with the required boundary.
     *
     * Every row ends up in one of three groups:
     * - **imported**: saved.
     * - **skipped**: that employee already has attendance on that date (from the biometric device or an earlier
     *   import). It is left unchanged, so uploading the same file twice is safe.
     * - **failed**: the row has a problem. It is listed with its spreadsheet row number and the reason(s).
     *
     * **Columns** (row 1 of the first sheet must be the header row):
     * - `user_id`: required. The employee code used on the biometric device (the employee's `office_id`).
     * - `employee_name`: optional and ignored. The name in the system is saved.
     * - `attendance_date`: required, not in the future. YYYY-MM-DD; DD-MM-YYYY and DD/MM/YYYY also accepted.
     * - `checkin_time`: required. For example 09:15, 09:15:30 or 9:15 AM.
     * - `checkout_time`: the column is required but a cell may be blank; that day then shows as Absent.
     *
     * Max 10000 rows per file. Weekend days in the current year count towards comp-off, like device punches do.
     *
     * Status codes: `200` when at least one row was imported or skipped (check `summary.failed`), `422` when every
     * row failed, the file is missing columns, has no data or too many rows.
     *
     * @group Attendance Management
     * @authenticated
     *
     * @bodyParam file file required The .xlsx, .xls or .csv file (max 5 MB).
     *
     * @response 200 scenario="Some rows imported" {
     *  "status": true,
     *  "message": "2 attendance records imported, 1 skipped because attendance already exists, 1 failed.",
     *  "summary": {"total_rows": 4, "imported": 2, "skipped": 1, "failed": 1},
     *  "skipped": [{"row": 4, "user_id": "101", "attendance_date": "2025-01-08"}],
     *  "failed": [{"row": 5, "user_id": "999", "attendance_date": "2025-01-08", "errors": {"user_id": ["No employee has the code 999."]}}]
     * }
     * @response 422 scenario="Every row failed" {
     *  "status": false,
     *  "message": "0 attendance records imported, 0 skipped because attendance already exists, 1 failed.",
     *  "summary": {"total_rows": 1, "imported": 0, "skipped": 0, "failed": 1},
     *  "skipped": [],
     *  "failed": [{"row": 2, "user_id": "101", "attendance_date": "2025-01-06", "errors": {"checkin_time": ["The check-in time must be a valid time, for example 09:15 or 6:30 PM."]}}]
     * }
     * @response 422 scenario="Missing required columns" {
     *  "status": false,
     *  "message": "The file is missing required columns: checkin_time",
     *  "missing_columns": ["checkin_time"]
     * }
     * @response 422 scenario="Empty file" {
     *  "status": false,
     *  "message": "The file does not contain any attendance rows."
     * }
     * @response 422 scenario="Invalid file type" {
     *  "message": "The file field must be a file of type: xlsx, csv, xls.",
     *  "errors": {"file": ["The file field must be a file of type: xlsx, csv, xls."]}
     * }
     * @response 401 scenario="Not logged in" {
     *  "error": "Access token missing"
     * }
     * @response 403 scenario="Not an Admin" {
     *  "status": false,
     *  "message": "Only an Admin can import attendance"
     * }
     * @response 500 scenario="Unreadable file" {
     *  "status": false,
     *  "message": "Could not read the uploaded file. Please make sure it is a valid Excel/CSV file."
     * }
     */
    public function importExcel(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv,xls|max:5120',
        ]);

        $file = $request->file('file');
        $import = new AttendanceImport();

        try {
            $missing = $import->missingColumns($file);
            $rows = $missing ? collect() : $import->rows($file);
        } catch (\Throwable $e) {
            Log::error('Attendance import: could not read file', ['message' => $e->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Could not read the uploaded file. Please make sure it is a valid Excel/CSV file.',
            ], 500);
        }

        if ($missing) {
            return response()->json([
                'status' => false,
                'message' => 'The file is missing required columns: ' . implode(', ', $missing),
                'missing_columns' => $missing,
            ], 422);
        }
        if ($rows->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'The file does not contain any attendance rows.'], 422);
        }
        if ($rows->count() > AttendanceImport::MAX_ROWS) {
            return response()->json([
                'status' => false,
                'message' => 'The file has ' . $rows->count() . ' rows. A maximum of ' . AttendanceImport::MAX_ROWS . ' rows can be imported at once.',
            ], 422);
        }

        ['imported' => $imported, 'skipped' => $skipped, 'failed' => $failed] = $import->process($rows);

        $summary = ['total_rows' => $rows->count(), 'imported' => $imported, 'skipped' => count($skipped), 'failed' => count($failed)];
        Log::info('Attendance import finished', ['by' => Auth::id()] + $summary);

        $ok = $summary['failed'] < $summary['total_rows'];

        return response()->json([
            'status' => $ok,
            'message' => "{$imported} attendance records imported, {$summary['skipped']} skipped because attendance already exists, {$summary['failed']} failed.",
            'summary' => $summary,
            'skipped' => $skipped,
            'failed' => $failed,
        ], $ok ? 200 : 422);
    }
}
