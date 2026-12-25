<?php

use App\Imports\UsersImport;
use App\Models\Department;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(DatabaseTruncation::class);

beforeEach(function () {
    $this->seed();
    Notification::fake();
    $this->superAdmin = User::where('role_id', 1)->firstOrFail();
    $this->admin = User::where('role_id', 2)->firstOrFail();
    $this->n = 0;
    $this->lead = staff();
});

function staff(array $overrides = []): User
{
    $n = test()->n = test()->n + 1;

    return User::create(array_merge([
        'uuid' => Str::uuid(), 'first_name' => "Staff{$n}", 'last_name' => 'Member', 'role_id' => 3,
        'personal_email' => "staff{$n}@example.com", 'office_email' => "staff{$n}@company.com",
        'phone_no' => (string) (9300000000 + $n), 'department_id' => 2, 'is_disable' => false,
    ], $overrides));
}

function api(User $user, string $method, string $uri, array $data = [])
{
    return test()->withHeader('Authorization', 'Bearer ' . JWTAuth::fromUser($user))->json($method, "/api{$uri}", $data);
}

function assignManager(?int $managerId, ?string $applyTo = null, int $department = 2)
{
    return api(test()->admin, 'PUT', "/departments/{$department}/reporting-manager", array_merge(
        ['reporting_manager_id' => $managerId], $applyTo ? ['apply_to' => $applyTo] : []));
}

function saveEmployment(User $employee, array $data = [])
{
    return api(test()->admin, 'POST', '/user/employment-details', array_merge([
        'emp_id' => $employee->id, 'office_email' => $employee->office_email, 'department_id' => 2,
        'date_of_joining' => '2026-01-15',
    ], $data));
}

it('assigns, lists and clears a department manager', function () {
    assignManager($this->lead->id)->assertOk()
        ->assertJsonPath('data.reporting_manager.id', $this->lead->id)
        ->assertJsonPath('employees_updated', 0);

    $list = collect(api($this->admin, 'GET', '/departments/reporting-managers')->assertOk()->json('data'))->keyBy('id');
    expect($list[2]['reporting_manager']['id'])->toBe($this->lead->id)
        ->and($list[2]['employees_count'])->toBe(User::where('department_id', 2)->count())
        ->and($list[1]['reporting_manager'])->toBeNull();

    assignManager(null)->assertOk()->assertJsonPath('data.reporting_manager', null);
});

it('only lets admins assign and rejects invalid managers', function () {
    api($this->lead, 'PUT', '/departments/2/reporting-manager', ['reporting_manager_id' => $this->lead->id])->assertForbidden();
    assignManager($this->superAdmin->id)->assertStatus(422);
    assignManager(staff(['is_disable' => true])->id)->assertStatus(422);
    assignManager(999)->assertStatus(422);
    assignManager($this->lead->id, 'everyone')->assertStatus(422);
    assignManager($this->lead->id, null, 999)->assertNotFound();
    expect(Department::find(2)->reporting_manager_id)->toBeNull();
});

it('applies the manager to existing employees only as asked', function () {
    $boss = staff();
    $this->lead->update(['reporting_manager_id' => $boss->id]);
    $unassigned = staff();
    $assigned = staff(['reporting_manager_id' => $this->admin->id]);
    $otherDepartment = staff(['department_id' => 3]);

    assignManager($this->lead->id, 'unassigned')->assertOk();
    expect($unassigned->refresh()->reporting_manager_id)->toBe($this->lead->id)
        ->and($assigned->refresh()->reporting_manager_id)->toBe($this->admin->id);

    assignManager($this->lead->id, 'all')->assertOk();
    expect($assigned->refresh()->reporting_manager_id)->toBe($this->lead->id)
        ->and($otherDepartment->refresh()->reporting_manager_id)->toBeNull()
        ->and($this->lead->refresh()->reporting_manager_id)->toBe($boss->id)
        ->and($boss->refresh()->reporting_manager_id)->toBeNull();
});

it('offers only admins and department managers in the form options', function () {
    $employee = staff();
    $managerIds = fn () => collect(api($this->admin, 'GET', '/user/form-options')->assertOk()->json('reporting_managers'))->pluck('id')->all();

    expect($managerIds())->toBe([$this->admin->id]);

    assignManager($this->lead->id)->assertOk();
    expect($managerIds())->toEqualCanonicalizing([$this->admin->id, $this->lead->id])->not->toContain($employee->id);
    $departments = collect(api($this->admin, 'GET', '/user/form-options')->json('departments'));
    expect($departments->firstWhere('id', 2)['reporting_manager_id'])->toBe($this->lead->id);

    $this->lead->update(['is_disable' => true]);
    expect($managerIds())->toBe([$this->admin->id]);
});

it('lets HR mark an employee as a reporting manager from the employee form', function () {
    $listed = fn (User $u) => collect(api($this->admin, 'GET', '/user/form-options')->assertOk()->json('reporting_managers'))->contains('id', $u->id);
    $flag = fn (User $u) => api($this->admin, 'GET', "/employees/{$u->uuid}")->assertOk()->json('data.is_reporting_manager');
    $employee = staff();
    $member = staff();
    expect($listed($employee))->toBeFalse()->and($flag($employee))->toBeFalse();

    saveEmployment($employee, ['is_reporting_manager' => true])->assertOk();
    expect($listed($employee))->toBeTrue()->and($flag($employee))->toBeTrue()
        ->and($employee->refresh()->role_id)->toBe(3);
    saveEmployment($member, ['reporting_manager_id' => $employee->id])->assertOk();

    saveEmployment($employee)->assertOk(); // left out: unchanged
    expect($listed($employee))->toBeTrue();

    saveEmployment($employee, ['is_reporting_manager' => false])->assertOk();
    expect($listed($employee))->toBeFalse()->and($flag($employee))->toBeFalse()
        ->and($member->refresh()->reporting_manager_id)->toBe($employee->id);

    saveEmployment($employee, ['is_reporting_manager' => 'maybe'])->assertStatus(422);
});

it('lists every active employee as a candidate for department manager', function () {
    $disabled = staff(['is_disable' => true]);

    $ids = collect(api($this->admin, 'GET', '/departments/reporting-managers')->assertOk()->json('employees'))->pluck('id')->all();
    expect($ids)->toContain($this->lead->id, $this->admin->id)
        ->not->toContain($disabled->id)
        ->not->toContain($this->superAdmin->id);
});

it('uses the department manager unless another one is chosen', function () {
    assignManager($this->lead->id);
    $a = staff();
    $b = staff();

    saveEmployment($a)->assertOk();
    saveEmployment($b, ['reporting_manager_id' => $a->id])->assertOk();
    saveEmployment($this->lead)->assertOk();
    expect($a->refresh()->reporting_manager_id)->toBe($this->lead->id)
        ->and($b->refresh()->reporting_manager_id)->toBe($a->id)
        ->and($this->lead->refresh()->reporting_manager_id)->toBeNull();

    saveEmployment($a, ['reporting_manager_id' => $a->id])->assertStatus(422);

    $this->lead->update(['is_disable' => true]);
    saveEmployment($a, ['reporting_manager_id' => null])->assertOk();
    expect($a->refresh()->reporting_manager_id)->toBeNull();
});

it('uses the department manager for imported rows without one', function () {
    assignManager($this->lead->id);
    $row = fn ($n, $manager) => ['row' => $n, 'data' => [
        'first_name' => 'Imp', 'last_name' => 'Row', 'gender' => 'Male', 'personal_email' => "imp{$n}@example.com",
        'phone_no' => (string) (9400000000 + $n), 'date_of_birth' => '1995-05-10', 'department_id' => 2,
        'reporting_manager_id' => $manager, 'current_address1' => 'x', 'current_city' => 'x', 'current_state' => 'x',
        'current_pincode' => '400001', 'current_country' => 'India', 'same_as_current' => 'yes',
    ]];

    $result = (new UsersImport())->process(collect([$row(2, null), $row(3, $this->admin->id)]));

    expect($result['failed'])->toBe([])
        ->and(User::where('personal_email', 'imp2@example.com')->value('reporting_manager_id'))->toBe($this->lead->id)
        ->and(User::where('personal_email', 'imp3@example.com')->value('reporting_manager_id'))->toBe($this->admin->id);
});

it('lets a manager with the Employee role see and approve only their own team\'s leave', function () {
    $type = LeaveType::firstOrFail();
    $request = function (User $employee) use ($type) {
        $day = now()->addMonth()->startOfWeek()->addDay();
        // Applying checks this year's balance, approving checks the balance of the leave's year.
        foreach (array_unique([now()->year, $day->year]) as $year) {
            LeaveBalance::create(['user_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year,
                'total_allocated' => 20, 'used_days' => 0, 'remaining_days' => 20]);
        }
        $day = $day->toDateString();
        api($employee, 'POST', '/leaves', ['leave_type_id' => $type->id, 'start_date' => $day, 'end_date' => $day, 'reason' => 'x'])
            ->assertCreated();

        return App\Models\LeaveRequest::where('user_id', $employee->id)->value('id');
    };
    $member = staff(['reporting_manager_id' => $this->lead->id]);
    $mine = $request($member);
    $other = $request(staff(['reporting_manager_id' => $this->admin->id]));

    $response = api($this->lead, 'GET', '/leave-requests')->assertOk();
    expect($response->json('data.*.id'))->toBe([$mine]);

    api($this->lead, 'POST', "/leave/{$mine}/approve")->assertOk();
    api($this->lead, 'POST', "/leave/{$other}/approve")->assertForbidden();
    api($member, 'GET', '/leave-requests')->assertForbidden();
});

it('keeps saved employment details that are left out of the request', function () {
    $employee = staff(['work_mode' => 'remote', 'date_of_joining' => '2026-01-15', 'probation_end_date' => '2026-04-15',
        'reporting_manager_id' => $this->admin->id]);
    $email = $employee->office_email;

    api($this->admin, 'POST', '/user/employment-details', ['emp_id' => $employee->id, 'current_location' => 'Pune'])->assertOk();
    $employee->refresh();
    expect($employee->office_email)->toBe($email)
        ->and($employee->work_mode)->toBe('remote')
        ->and($employee->probation_end_date)->toBe('2026-04-15')
        ->and($employee->reporting_manager_id)->toBe($this->admin->id)
        ->and($employee->current_location)->toBe('Pune');

    api($this->admin, 'POST', '/user/employment-details', [
        'emp_id' => $employee->id, 'office_email' => null, 'date_of_joining' => '2026-02-01',
    ])->assertOk();
    $employee->refresh();
    expect($employee->office_email)->toBeNull()
        ->and($employee->probation_end_date)->toBe('2026-05-01');
});

it('recalculates probation only when the joining date changes', function () {
    $employee = staff(['date_of_joining' => '2026-01-15', 'probation_end_date' => '2026-07-15']); // extended probation

    saveEmployment($employee, ['reporting_manager_id' => $this->admin->id])->assertOk(); // re-sends the same joining date
    expect($employee->refresh()->probation_end_date)->toBe('2026-07-15')
        ->and($employee->reporting_manager_id)->toBe($this->admin->id);

    saveEmployment($employee, ['date_of_joining' => '2026-02-01'])->assertOk();
    expect($employee->refresh()->probation_end_date)->toBe('2026-05-01');

    $new = staff(); // first save of a new employee
    saveEmployment($new)->assertOk();
    expect($new->refresh()->probation_end_date)->toBe('2026-04-15');

    saveEmployment($new, ['date_of_joining' => null])->assertOk();
    expect($new->refresh()->probation_end_date)->toBeNull();
});
