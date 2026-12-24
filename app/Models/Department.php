<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    protected $fillable = [
        'uuid',
        'name',
        'reporting_manager_id',
    ];

    public function users()
    {
        return $this->hasMany(User::class, 'department_id');
    }

    /** Default reporting manager for employees of this department. */
    public function reportingManager()
    {
        return $this->belongsTo(User::class, 'reporting_manager_id');
    }

    /**
     * The department's default manager for an employee who was not given one explicitly.
     *
     * Null when the department has no active manager, or when the employee is that
     * manager or is above them (nobody may end up reporting to their own subordinate).
     */
    public static function defaultManagerIdFor(?int $departmentId, ?int $employeeId = null): ?int
    {
        $manager = $departmentId ? self::find($departmentId)?->reportingManager : null;

        if (! $manager || $manager->is_disable) {
            return null;
        }
        if ($employeeId && in_array($employeeId, [$manager->id, ...$manager->managerChainIds()], true)) {
            return null;
        }

        return $manager->id;
    }
}
