<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;


    // Tell Laravel which column to use for sending mails
    public function routeNotificationForMail($notification)
    {
        return $this->office_email;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'salutation',
        'first_name',
        'middle_name',
        'last_name',
        'gender',
        'office_id',
        'personal_email',
        'office_email',
        'phone_no',
        'alt_phone_no',
        'role_id',
        'department_id',
        'designation_id',
        'date_of_joining',
        'probation_end_date',
        'date_of_birth',
        'marital_status',
        'about',
        'current_location',
        'blood_grp',
        'specially_abled',
        'employee_type_id',
        'reporting_manager_id',
        'is_reporting_manager',
        'reporting_TL_id',
        'is_disable',
        'profile_picture',
        'sepration_date',
        'sepration_status',
        'work_mode',


    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_reporting_manager' => 'boolean',
        ];
    }

    public function getJWTIdentifier()
    {
        return $this->getKey(); //returns the primary key (usually id) of the user.
    }

    public function getJWTCustomClaims()
    {
        return []; //This method lets you add custom data (claims) to the JWT payload.
    }

    public function designation()
    {
        return $this->belongsTo(Designation::class, 'designation_id');
    }
    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }
    public function employeeType()
    {
        return $this->belongsTo(EmployeeType::class, 'employee_type_id');
    }

    public function employeeOfMonth()
    {
        return $this->hasMany(Reward::class, 'user_id')->where('reward_category_id', 1);
    }
    public function address()
    {
        return $this->hasMany(Address::class, 'user_id');
    }
    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
    public function reportingManager()
    {
        return $this->belongsTo(User::class, 'reporting_manager_id');
    }
    public function teamMembers()
    {
        return $this->hasMany(User::class, 'reporting_manager_id');
    }

    /** The people offered in reporting manager dropdowns: active Admins, employees marked as managers and department managers. */
    public function scopeSelectableAsManager($query)
    {
        return $query->where('role_id', '!=', 1) // role_id 1 is Super Admin, who already approves every leave
            ->where('is_disable', false)
            ->where(fn ($q) => $q->where('role_id', 2) // role_id 2 is Admin
                ->orWhere('is_reporting_manager', true)
                ->orWhereIn('id', Department::whereNotNull('reporting_manager_id')->select('reporting_manager_id')))
            ->orderBy('first_name')
            ->orderBy('last_name');
    }

    /** IDs of everyone above this user: their manager, the manager's manager, and so on. */
    public function managerChainIds(): array
    {
        $ids = [];
        $next = $this->reporting_manager_id;
        while ($next && ! in_array($next, $ids, true)) {
            $ids[] = $next;
            $next = self::whereKey($next)->value('reporting_manager_id');
        }

        return $ids;
    }

    public function resignationRequests()
    {
        return $this->hasOne(ResignationRequest::class, 'user_id');
    }

    public function requestedResignations()
    {
        return $this->hasMany(ResignationRequest::class, 'requested_by_id');
    }

    public function leaveBalances()
    {
        return $this->hasOne(LeaveBalance::class, 'user_id');
    }

    public function document()
    {
        return $this->hasOne(UserDocuments::class, 'user_id');
    }
}
