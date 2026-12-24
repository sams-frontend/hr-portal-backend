<?php

namespace App\Http\Controllers\user;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DepartmentManagerController extends Controller
{
    /**
     * List Department Reporting Managers
     *
     * Every department with its default reporting manager (null when not assigned) and number of active employees.
     * `employees` lists everyone who can be assigned as a department's manager (active, not the Super Admin).
     *
     * @group Department Reporting Managers
     * @authenticated
     *
     * @response 200 {
     *  "status": true,
     *  "data": [
     *    {"id": 1, "name": "IT", "employees_count": 12,
     *     "reporting_manager": {"id": 5, "first_name": "John", "last_name": "Doe", "office_email": "john@company.com"}},
     *    {"id": 2, "name": "Marketing", "employees_count": 4, "reporting_manager": null}
     *  ],
     *  "employees": [{"id": 5, "first_name": "John", "last_name": "Doe", "department_id": 1}]
     * }
     */
    public function index()
    {
        $departments = Department::with('reportingManager')
            ->withCount(['users as employees_count' => fn ($q) => $q->where('is_disable', false)])
            ->orderBy('id')
            ->get();

        return response()->json([
            'status' => true,
            'data' => $departments->map(fn ($department) => $this->format($department)),
            'employees' => User::select('id', 'first_name', 'last_name', 'department_id')
                ->where('role_id', '!=', 1)
                ->where('is_disable', false)
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(),
        ]);
    }

    /**
     * Assign Department Reporting Manager
     *
     * Sets (or clears, with null) the default reporting manager of a department. Admin / Super Admin only.
     * New employees of the department get this manager unless another one is chosen for them.
     * The manager can be any active employee except the Super Admin, from any department.
     *
     * `apply_to` controls the department's existing employees: `none` (default) leaves them unchanged,
     * `unassigned` updates only those without a reporting manager, `all` overwrites everyone's manager.
     * The manager, and anyone the manager reports to, are never changed.
     * Requests already submitted keep their original approver.
     *
     * @group Department Reporting Managers
     * @authenticated
     *
     * @urlParam id integer required Department ID. Example: 1
     * @bodyParam reporting_manager_id integer required Employee ID, or null to clear. Example: 5
     * @bodyParam apply_to string One of none, unassigned, all. Example: unassigned
     *
     * @response 200 {
     *  "status": true,
     *  "message": "Department reporting manager updated successfully",
     *  "employees_updated": 3,
     *  "data": {"id": 1, "name": "IT", "employees_count": 12,
     *    "reporting_manager": {"id": 5, "first_name": "John", "last_name": "Doe", "office_email": "john@company.com"}}
     * }
     * @response 403 {"status": false, "message": "Only an Admin can assign department reporting managers"}
     * @response 404 {"status": false, "message": "Department not found"}
     * @response 422 {
     *  "status": false,
     *  "message": "Validation failed",
     *  "errors": {"reporting_manager_id": ["The reporting manager must be an active employee other than the Super Admin."]}
     * }
     */
    public function update(Request $request, int $id)
    {
        if (! in_array((int) Auth::user()->role_id, [1, 2], true)) { // 1 = Super Admin, 2 = Admin
            return response()->json([
                'status' => false,
                'message' => 'Only an Admin can assign department reporting managers',
            ], 403);
        }

        $department = Department::find($id);
        if (! $department) {
            return response()->json(['status' => false, 'message' => 'Department not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'reporting_manager_id' => [
                'present', 'nullable', 'integer',
                // The Super Admin already approves every leave at level 1, so cannot also be the level 2 approver.
                Rule::exists('users', 'id')->where(fn ($q) => $q->where('is_disable', false)->where('role_id', '!=', 1)),
            ],
            'apply_to' => 'nullable|in:none,unassigned,all',
        ], [
            'reporting_manager_id.exists' => 'The reporting manager must be an active employee other than the Super Admin.',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $managerId = $request->integer('reporting_manager_id') ?: null;
        $applyTo = $request->input('apply_to') ?? 'none';

        $updated = DB::transaction(function () use ($department, $managerId, $applyTo) {
            $department->update(['reporting_manager_id' => $managerId]);

            if (! $managerId || $applyTo === 'none') {
                return 0;
            }

            return $department->users()
                ->where('role_id', '!=', 1)
                ->whereNotIn('id', [$managerId, ...User::find($managerId)->managerChainIds()])
                ->when($applyTo === 'unassigned', fn ($q) => $q->whereNull('reporting_manager_id'))
                ->update(['reporting_manager_id' => $managerId]);
        });

        $department->load('reportingManager')
            ->loadCount(['users as employees_count' => fn ($q) => $q->where('is_disable', false)]);

        return response()->json([
            'status' => true,
            'message' => 'Department reporting manager updated successfully',
            'employees_updated' => $updated,
            'data' => $this->format($department),
        ]);
    }

    private function format(Department $department): array
    {
        return [
            'id' => $department->id,
            'name' => $department->name,
            'employees_count' => $department->employees_count,
            'reporting_manager' => $department->reportingManager?->only(['id', 'first_name', 'last_name', 'office_email']),
        ];
    }
}
