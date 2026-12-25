<?php

namespace App\Http\Controllers\user;

use App\Exports\EmployeeImportTemplate;
use App\Http\Controllers\Controller;
use App\Imports\UsersImport;
use App\Models\Address;
use App\Models\Department;
use App\Models\Designation;
use App\Models\EmployeeType;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\UserDocuments;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\IOFactory;

class RegistrationController extends Controller
{
    /**
     * Get Form Options
     *
     * Fetches dropdown options required for employee registration forms.
     * `reporting_managers` lists active Admins, employees marked as a reporting manager and department managers; a department's
     * `reporting_manager_id` is its default manager (null when not assigned).
     *
     * @group User Management
     *
     * @response 200 {
     *  "status": true,
     *  "departments": [{"id": 1, "name": "HR", "reporting_manager_id": 1}],
     *  "designations": [{"id": 1, "name": "Manager"}],
     *  "employee_types": [{"id": 1, "name": "Full Time"}],
     *  "reporting_managers": [{"id": 1, "first_name": "John", "last_name": "Doe", "department_id": 1}]
     * }
     */
    public function sendFormOptions()
    {
        try {
            $departments = Department::select('id', 'name', 'reporting_manager_id')->get();
            $designations = Designation::select('id', 'name')->get();
            $employee_types = EmployeeType::select('id', 'name')->get();
            $reporting_managers = User::select('id', 'first_name', 'last_name', 'department_id')
                ->selectableAsManager()
                ->get();

            return response()->json([
                'status' => true,
                'departments' => $departments,
                'designations' => $designations,
                'employee_types' => $employee_types,
                'reporting_managers' => $reporting_managers,
            ]);
        } catch (Exception $e) {
            Log::error('Failed to fetch form options', [
                'message' => $e->getMessage(),
            ]);
            return response()->json([
                'status' => false,
                'message' => 'Error occurred while fetching form options',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Save Personal Information
     *
     * Creates a new employee or updates an existing employee's personal details.
     *
     *Note:
     * - `emp_id` is **nullable when creating a new employee**
     * - `emp_id` is **required when updating an existing employee**
     * @group User Management
     *
     * @bodyParam emp_id integer nullable  Existing employee ID (for update). Example: 1
     * @bodyParam salutation string nullable Example: Mr
     * @bodyParam first_name string required Example: John
     * @bodyParam middle_name string nullable Example: A
     * @bodyParam last_name string required Example: Doe
     * @bodyParam gender string required Example: Male
     * @bodyParam personal_email string required Example: john@example.com
     * @bodyParam phone_no string required Example: 9876543210
     * @bodyParam alt_phone_no string nullable Example: 9123456789
     * @bodyParam date_of_birth date required Example: 1995-05-10
     * @bodyParam marital_status string nullable Example: Single
     * @bodyParam blood_grp string nullable Example: O+
     * @bodyParam specially_abled string nullable Example: No
     *
     * @response 200 {
     *  "status": true,
     *  "message": "personal info saved successfully",
     *  "emp_id": 1
     * }
     *
     * @response 422 {
     *  "status": false,
     *  "message": "Validation failed"
     * }
     */
    public function savePersonalInfo(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'emp_id' => 'nullable|exists:users,id',
            'salutation' => 'nullable|string',
            'first_name' => 'required|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'last_name' => 'required|string|max:255',
            'gender' => 'required|string|max:10',
            'personal_email' => ['required', 'email', 'max:255', Rule::unique('users', 'personal_email')->ignore($request->emp_id)],
            'phone_no' => ['required', 'string', 'regex:/^[0-9]{10,15}$/', Rule::unique('users', 'phone_no')->ignore($request->emp_id)],
            'alt_phone_no' => ['nullable', 'string', 'regex:/^[0-9]{10,15}$/', Rule::unique('users', 'alt_phone_no')->ignore($request->emp_id)],
            'date_of_birth' => 'required|date|before:today',
            'marital_status' => 'nullable|string|max:50',
            'blood_grp' => 'nullable|string|max:5',
            'specially_abled' => 'nullable|string|max:50',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        DB::beginTransaction();
        try {
            $user = User::where('id', $request->emp_id)
                ->where('is_disable', false)
                ->first();

            if ($user) {
                // Update existing user
                User::where('id', $request->emp_id)->update([
                    'salutation' => $request->salutation,
                    'first_name' => $request->first_name,
                    'middle_name' => $request->middle_name ?? null,
                    'last_name' => $request->last_name,
                    'gender' => $request->gender,
                    'personal_email' => $request->personal_email,
                    'phone_no' => $request->phone_no,
                    'alt_phone_no' => $request->alt_phone_no,
                    'date_of_birth' => $request->date_of_birth,
                    'marital_status' => $request->marital_status,
                    'blood_grp' => $request->blood_grp ?? null,
                    'specially_abled' => $request->specially_abled ?? null,
                ]);
            } else {
                // Create new user
                $user = User::create([
                    'uuid' => Str::uuid(),
                    'salutation' => $request->salutation,
                    'first_name' => $request->first_name,
                    'middle_name' => $request->middle_name ?? null,
                    'last_name' => $request->last_name,
                    'gender' => $request->gender,
                    'personal_email' => $request->personal_email,
                    'phone_no' => $request->phone_no,
                    'alt_phone_no' => $request->alt_phone_no,
                    'role_id' => 3,
                    'date_of_birth' => $request->date_of_birth,
                    'marital_status' => $request->marital_status,
                    'blood_grp' => $request->blood_grp ?? null,
                    'specially_abled' => $request->specially_abled ?? null,
                    'is_disable' => false,
                ]);
                // In your controller after creating a user
                // $user = User::create($request->all());
                $this->addLeaveForNewUser($user->id);
            }
            DB::commit();
            return response()->json([
                'status' => true,
                'message' => ' personal info saved successfully',
                'emp_id' => $request->emp_id ?? $user->id,
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
            ], 200);
        } catch (Exception $e) {
            Log::error('Failed to save personal info', [
                'message' => $e->getMessage(),
            ]);
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => 'Error occurred while saving personal info',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Save User Addresses
     *
     * Saves or updates permanent and current addresses for a user.
     *
     * @group User Management
     *
     * @bodyParam emp_id integer required User ID. Example: 1
     * @bodyParam addresses array required List of addresses.
     * @bodyParam addresses[].type string required Allowed: permanent,current. Example: permanent
     * @bodyParam addresses[].address1 string required Example: Street 123
     * @bodyParam addresses[].address2 string nullable Example: Near Mall
     * @bodyParam addresses[].city string required Example: Mumbai
     * @bodyParam addresses[].state string required Example: Maharashtra
     * @bodyParam addresses[].pincode string required Example: 400001
     * @bodyParam addresses[].country string required Example: India
     *
     * @response 200 {
     *  "status": true,
     *  "message": "Addresses saved successfully"
     * }
     */
    public function saveAddress(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'emp_id' => 'required|exists:users,id',
            'addresses' => 'required|array',
            'addresses.*.type' => 'required|in:permanent,current',
            'addresses.*.address1' => 'required|string|max:255',
            'addresses.*.address2' => 'nullable|string|max:255',
            'addresses.*.city' => 'required|string|max:100',
            'addresses.*.state' => 'required|string|max:100',
            'addresses.*.pincode' => 'required|string|max:10',
            'addresses.*.country' => 'required|string|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();
            // Ensure addresses is an array
            $addresses = is_string($request->addresses)
                ? json_decode($request->addresses, true)
                : $request->addresses;

            foreach ($addresses as $address) {
                Address::updateOrCreate(
                    [
                        'user_id' => $request->emp_id,
                        'type'    => $address['type'], // condition: same user + same type
                    ],
                    [
                        'uuid'    => Str::uuid(), // keep generating new uuid if inserted
                        'address1' => $address['address1'],
                        'address2' => $address['address2'] ?? null,
                        'city'     => $address['city'],
                        'state'    => $address['state'],
                        'pincode'  => $address['pincode'],
                        'country'  => $address['country'],
                    ]
                );
            }

            DB::commit();
            return response()->json([
                'status' => true,
                'message' => 'Addresses saved successfully',
            ]);
        } catch (Exception $e) {
            Log::error('Error occurred while saving Address Info', [
                'message' => $e->getMessage(),
            ]);
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => 'Error occurred while saving Address Info',
            ], 500);
        }
    }

    /**
     * Save Employment Details
     *
     * Stores employment-related details for a user.
     * Fields left out of the request keep their saved value; send null to clear one.
     *
     * @group User Management
     *
     * @bodyParam emp_id integer required Example: 1
     * @bodyParam office_id string nullable Example: EMP001
     * @bodyParam office_email string nullable Example: john@company.com
     * @bodyParam department_id integer nullable Example: 1
     * @bodyParam designation_id integer nullable Example: 2
     * @bodyParam date_of_joining date nullable Example: 2024-01-01
     * @bodyParam employee_type_id integer nullable Example: 1
     * @bodyParam reporting_manager_id integer nullable Any employee; defaults to the department's reporting manager when empty. Example: 5
     * @bodyParam is_reporting_manager boolean nullable Whether this employee can be chosen as a reporting manager. Example: true
     * @bodyParam current_location string nullable Example: Mumbai
     * @bodyParam work_mode string nullable Example: remote,onsite,hybrid
     *
     * @response 200 {
     *  "status": true,
     *  "message": "Employment details saved successfully"
     * }
     */
    public function saveEmploymentDetails(Request $request)
    {
        Log::info('Employeement Request Data:', $request->all());
        $validator = Validator::make($request->all(), [
            'emp_id' => 'required|exists:users,id',
            'office_id' => ['nullable', 'string', 'max:255', Rule::unique('users', 'office_id')->ignore($request->emp_id)],
            'office_email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'office_email')->ignore($request->emp_id)],
            'department_id' => 'nullable|exists:departments,id',
            'designation_id' => 'nullable|exists:designations,id',
            'date_of_joining' => 'nullable|date',
            'employee_type_id' => 'nullable|exists:employee_types,id',
            'reporting_manager_id' => 'nullable|integer|exists:users,id|different:emp_id',
            'is_reporting_manager' => 'nullable|boolean',
            'current_location' => 'nullable|string|max:255',
            'work_mode' => 'nullable|string|in:remote,onsite,hybrid',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        try {
            DB::beginTransaction();
            $user = User::findOrFail($request->emp_id);
            $previousJoining = $user->date_of_joining ? Carbon::parse($user->date_of_joining)->toDateString() : null;

            // Only touch the fields that were sent, so a form that omits one (e.g. office_email) does not erase it.
            $user->fill($request->only([
                'office_id', 'office_email', 'department_id', 'designation_id', 'date_of_joining',
                'employee_type_id', 'reporting_manager_id', 'current_location', 'work_mode',
            ]));
            if ($request->has('is_reporting_manager')) {
                $user->is_reporting_manager = $request->boolean('is_reporting_manager');
            }
            // Forms send the joining date on every save; recalculating only on a real change keeps an extended probation.
            $joined = $user->date_of_joining ? Carbon::parse($user->date_of_joining) : null;
            if ($joined?->toDateString() !== $previousJoining) {
                $user->probation_end_date = $joined?->copy()->addMonths(3)->toDateString();
            }
            $user->reporting_manager_id ??= Department::defaultManagerIdFor($user->department_id, $user->id);
            $user->save();
            DB::commit();
            return response()->json([
                'status' => true,
                'message' => 'Employment details saved successfully',
            ]);
        } catch (Exception $e) {
            Log::error('Error occurred while saving Employeement Details', [
                'message' => $e->getMessage(),
            ]);
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => 'Error occurred while saving Employeement Details',
            ], 500);
        }
    }

    /**
     * Upload User Documents
     *
     * Uploads employee documents such as Aadhaar, PAN, certificates, etc.
     *
     * @group User Management
     *
     * @bodyParam emp_id integer required Example: 1
     * @bodyParam adhar_card file nullable Image (jpeg/png). Max: 3MB
     * @bodyParam pan_card file nullable Image (jpeg/png). Max: 3MB
     * @bodyParam certificate file nullable Image (jpeg/png). Max: 3MB
     * @bodyParam experience_letter file nullable Image (jpeg/png). Max: 3MB
     * @bodyParam salary_slip file nullable File (jpeg/png/pdf)
     *
     * @response 200 {
     *  "status": true,
     *  "message": "Documents saved successfully"
     * }
     */
    public function saveDocuments(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'emp_id' => 'required|exists:users,id',
            'adhar_card' => 'nullable|file|mimes:jpeg,png|max:3000',
            'pan_card' => 'nullable|file|mimes:jpeg,png|max:3000',
            'certificate' => 'nullable|file|mimes:jpeg,png|max:3000',
            'experience_letter' => 'nullable|file|mimes:jpeg,png|max:3000',
            'salary_slip' => 'nullable|file|mimes:jpeg,png,pdf',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        try {
            DB::beginTransaction();
            $path = "user/{$request->emp_id}";

            // Handle file uploads if provided
            foreach (['adhar_card', 'pan_card', 'certificate', 'experience_letter', 'salary_slip'] as $field) {
                if ($request->hasFile($field)) {
                    $file = $request->file($field);
                    Storage::disk('public')->putFileAs($path, $file, $file->getClientOriginalName());

                    // Save the storage path for DB
                    $filePaths[$field] = "storage/{$path}/{$file->getClientOriginalName()}";
                } else {
                    $filePaths[$field] = null; // If file not uploaded
                }
            }

            UserDocuments::create(array_merge(
                ['user_id' => $request->emp_id],
                $filePaths
            ));
            DB::commit();
            return response()->json([
                'status' => true,
                'message' => 'Documnets saved successfully',
            ], 200);
        } catch (Exception $e) {
            Log::error('Error occurred while saving documnets', [
                'message' => $e->getMessage(),
            ]);
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => 'Error occurred while saving documnets',
            ], 500);
        }
    }

    /**
     * Disable User
     *
     * Disables an employee account (soft disable).
     *
     * @group User Management
     *
     * @bodyParam user_id integer required Example: 1
     *
     * @response 200 {
     *  "message": "Employee credentials disabled successfully!"
     * }
     *
     * @response 422 {
     *  "status": false,
     *  "message": "Validation failed"
     * }
     */
    public function disableUser(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|exists:users,id',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        try {

            $user = User::findOrFail($request->user_id);
            $user->is_disable = true;
            $user->save();

            return response()->json(['message' => 'Employee credentials disabled successfully!']);
        } catch (\Exception $e) {
            Log::error('Failed to disable user', [
                'message' => $e->getMessage(),
            ]);
            return response()->json([
                'error' => 'Failed to disable user.',
                'details' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Download Employee Import Template
     *
     * Downloads `employee_import_template.xlsx`, the blank Excel file to fill in and upload to
     * **Bulk Import Employees** (`POST /api/user/import`). Admin / Super Admin only. It contains four sheets:
     *
     * - **Employees**: the sheet to fill in. Only headers, one employee per row. Red headers are required, grey are optional.
     * - **Sample**: two filled-in dummy employees to copy the format from. This sheet is never imported.
     * - **Instructions**: the steps, and what to enter in every column.
     * - **Lists**: the choices behind the dropdowns.
     *
     * The department, designation, employee type and reporting manager dropdowns are read from the database on
     * every download, so download a fresh template after changing any of them.
     *
     * The response is a binary file, not JSON. In the browser, read it as a blob:
     * `const blob = await response.blob()`.
     *
     * @group User Management
     * @authenticated
     *
     * @response 200 scenario="Template file (.xlsx)" <<binary>> employee_import_template.xlsx
     * @response 401 scenario="Not logged in" {
     *  "error": "Access token missing"
     * }
     * @response 403 scenario="Not an Admin" {
     *  "status": false,
     *  "message": "Only an Admin can import employees"
     * }
     */
    public function downloadImportTemplate()
    {
        $writer = IOFactory::createWriter((new EmployeeImportTemplate())->build(), IOFactory::WRITER_XLSX);

        return response()->streamDownload(
            fn () => $writer->save('php://output'),
            EmployeeImportTemplate::FILENAME,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * Bulk Import Employees (Excel)
     *
     * Creates employees in bulk from an Excel/CSV file. The first sheet is read and row 1 must be the header row.
     * Admin / Super Admin only.
     *
     * **How to use:** download the blank file from **Download Employee Import Template**
     * (`GET /api/user/import/template`), fill in its "Employees" sheet, then upload it here as `multipart/form-data`
     * in the `file` field. If some rows fail, correct them and upload only those rows again.
     * Do not set the `Content-Type` header yourself: the browser or Postman adds it with the required boundary.
     *
     * Every row is validated and saved independently: **valid rows are imported, invalid rows are skipped**,
     * and the response lists each skipped row with its spreadsheet row number and the reason(s).
     * Imported employees get the Employee role (role_id 3), a current + permanent address and the
     * default leave balances for the current year.
     *
     * **Required columns:** first_name, last_name, gender (Male/Female/Other), personal_email, phone_no (10-15 digits),
     * date_of_birth (YYYY-MM-DD; DD-MM-YYYY and DD/MM/YYYY also accepted), current_address1, current_city,
     * current_state, current_pincode, current_country.
     *
     * **Optional columns:** salutation, middle_name, marital_status, blood_grp, specially_abled, alt_phone_no,
     * office_id, office_email, department_id, designation_id, employee_type_id, reporting_manager_id,
     * date_of_joining (YYYY-MM-DD, probation end = joining + 3 months), work_mode (remote/onsite/hybrid, default onsite),
     * current_location, about, current_address2, same_as_current (yes/no), permanent_address1, permanent_address2,
     * permanent_city, permanent_state, permanent_pincode, permanent_country.
     * When reporting_manager_id is empty the department's default reporting manager is used.
     * department_id, designation_id, employee_type_id and reporting_manager_id accept the ID (`3`) or the
     * template's dropdown value (`3 - Finance`).
     * The permanent_* columns (except permanent_address2) are required unless same_as_current is "yes".
     *
     * personal_email, phone_no, alt_phone_no, office_id and office_email must be unique across existing
     * employees and the other rows in the file. Max 1000 rows per file.
     *
     * Status codes: `200` when at least one row was imported (check `summary.failed` for skipped rows),
     * `422` when no row could be imported, the file is missing required columns, has no data or too many rows.
     *
     * @group User Management
     * @authenticated
     *
     * @bodyParam file file required The .xlsx, .xls or .csv file (max 5 MB).
     *
     * @response 200 scenario="Some rows imported, some skipped" {
     *  "status": true,
     *  "message": "2 of 3 employees imported. 1 row failed.",
     *  "summary": {"total_rows": 3, "imported": 2, "failed": 1},
     *  "imported": [
     *    {"row": 2, "id": 21, "uuid": "9b1c3f0e-4c1d-4e7a-9d55-0b6f6a1f2c11", "name": "Rahul Sharma", "personal_email": "rahul@example.com"},
     *    {"row": 4, "id": 22, "uuid": "1f0d9e2a-7a8b-4d3c-8e1f-2a3b4c5d6e7f", "name": "Priya Iyer", "personal_email": "priya@example.com"}
     *  ],
     *  "failed": [
     *    {"row": 3, "name": "Amit Verma", "errors": {
     *      "personal_email": ["This personal email is already used by another employee (or by an earlier row in this file)."],
     *      "date_of_birth": ["The date of birth must be a valid date in YYYY-MM-DD format (DD-MM-YYYY and DD/MM/YYYY are also accepted)."]
     *    }}
     *  ]
     * }
     * @response 200 scenario="All rows imported" {
     *  "status": true,
     *  "message": "All 2 employees imported successfully.",
     *  "summary": {"total_rows": 2, "imported": 2, "failed": 0},
     *  "imported": [{"row": 2, "id": 21, "uuid": "9b1c3f0e-4c1d-4e7a-9d55-0b6f6a1f2c11", "name": "Rahul Sharma", "personal_email": "rahul@example.com"}],
     *  "failed": []
     * }
     * @response 422 scenario="No row could be imported" {
     *  "status": false,
     *  "message": "No employees were imported. 1 row failed.",
     *  "summary": {"total_rows": 1, "imported": 0, "failed": 1},
     *  "imported": [],
     *  "failed": [{"row": 2, "name": null, "errors": {"first_name": ["The first name field is required."]}}]
     * }
     * @response 422 scenario="Missing required columns" {
     *  "status": false,
     *  "message": "The file is missing required columns: phone_no, current_city",
     *  "missing_columns": ["phone_no", "current_city"]
     * }
     * @response 422 scenario="Empty file" {
     *  "status": false,
     *  "message": "The file does not contain any employee rows."
     * }
     * @response 422 scenario="Too many rows" {
     *  "status": false,
     *  "message": "The file has 1200 rows. A maximum of 1000 rows can be imported at once."
     * }
     * @response 401 scenario="Not logged in" {
     *  "error": "Access token missing"
     * }
     * @response 403 scenario="Not an Admin" {
     *  "status": false,
     *  "message": "Only an Admin can import employees"
     * }
     * @response 422 scenario="Invalid file type" {
     *  "message": "The file field must be a file of type: xlsx, csv, xls.",
     *  "errors": {"file": ["The file field must be a file of type: xlsx, csv, xls."]}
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
        $import = new UsersImport();

        try {
            $missing = $import->missingColumns($file);
            $rows = $missing ? collect() : $import->rows($file);
        } catch (\Throwable $e) {
            Log::error('Excel import: could not read file', ['message' => $e->getMessage()]);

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
            return response()->json(['status' => false, 'message' => 'The file does not contain any employee rows.'], 422);
        }
        if ($rows->count() > UsersImport::MAX_ROWS) {
            return response()->json([
                'status' => false,
                'message' => 'The file has ' . $rows->count() . ' rows. A maximum of ' . UsersImport::MAX_ROWS . ' rows can be imported at once.',
            ], 422);
        }

        ['imported' => $imported, 'failed' => $failed] = $import->process($rows);

        $total = $rows->count();
        $importedCount = count($imported);
        $failedCount = count($failed);
        $rowWord = $failedCount === 1 ? 'row' : 'rows';

        $message = match (true) {
            $failedCount === 0 => "All {$importedCount} employees imported successfully.",
            $importedCount === 0 => "No employees were imported. {$failedCount} {$rowWord} failed.",
            default => "{$importedCount} of {$total} employees imported. {$failedCount} {$rowWord} failed.",
        };

        Log::info('Excel import finished', ['by' => auth()->id(), 'total' => $total, 'imported' => $importedCount, 'failed' => $failedCount]);

        return response()->json([
            'status' => $importedCount > 0,
            'message' => $message,
            'summary' => ['total_rows' => $total, 'imported' => $importedCount, 'failed' => $failedCount],
            'imported' => $imported,
            'failed' => $failed,
        ], $importedCount > 0 ? 200 : 422);
    }

    public function addLeaveForNewUser($userId)
    {
        $year = now()->year;
        $leaveTypes = LeaveType::all();

        foreach ($leaveTypes as $type) {
            // Skip the old half-day leave type
            // if ($type->id === 4) {
            //     continue;
            // }

            // // Set default allocation per leave type
            // $total = match ($type->id) {
            //     1 => 21,    // Paid Leave
            //     2 => 0,   // Comp-off 
            //     3 => 365,    // Unpaid Leave
            //     5 => 182,   // Maternity Leave
            //     default => 0,
            // };

            LeaveBalance::updateOrCreate(
                [
                    'user_id' => $userId,
                    'leave_type_id' => $type->id,
                    'year' => $year,
                ],
                [
                    'total_allocated' => $type->max_allowed_days,
                    'used_days' => 0,
                    'remaining_days' => $type->max_allowed_days,
                    'carry_forward_days' => 0,
                ]
            );
        }
    }
}
