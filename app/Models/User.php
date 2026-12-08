<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Support\AvatarImage;
use App\Traits\CustomLogOptions;
use Carbon\Carbon;
use Filament\Models\Contracts\HasAvatar;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\HasApiTokens;
use Romininteractive\Transaction\Traits\HasTransactions;
use Spatie\Activitylog\Traits\LogsActivity;

class User extends Authenticatable implements HasAvatar
{
    use HasApiTokens;
    use CustomLogOptions;
    use HasFactory, Notifiable, LogsActivity;

    use HasTransactions;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'avatar_path',

        'work_hours',
        'salary',

        'salary_type',

        'biometric_id',
        'is_probation',
        'is_disabled',
        'mcp_enabled',
        'calendar_token',
        'notes',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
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
            'is_probation' => 'boolean',
            'is_disabled' => 'boolean',
            'mcp_enabled' => 'boolean',
        ];
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->avatar_path ? Storage::disk('public')->url($this->avatar_path) : null;
    }

    /**
     * The stored grayscale twin of the avatar, falling back to the colour one.
     */
    public function getGrayscaleAvatarUrl(): ?string
    {
        if (! $this->avatar_path) {
            return null;
        }

        $grayscale = AvatarImage::grayscalePath($this->avatar_path);

        return Storage::disk('public')->exists($grayscale)
            ? Storage::disk('public')->url($grayscale)
            : $this->getFilamentAvatarUrl();
    }

    /**
     * Turning MCP access off ends every token the account already holds.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user) {
            if ($user->wasChanged('mcp_enabled') && ! $user->mcp_enabled) {
                $user->tokens()->update(['revoked' => true]);
            }
        });

        static::saved(function (User $user) {
            if (! $user->wasChanged('avatar_path')) {
                return;
            }

            if ($previous = $user->getOriginal('avatar_path')) {
                AvatarImage::delete($previous);
            }

            if ($user->avatar_path) {
                AvatarImage::generate($user->avatar_path);
            }
        });
    }

    public function leaves()
    {
        return $this->hasMany(UserLeave::class);
    }

    public function tasks()
    {
        return $this->hasMany(Task::class, 'assignee_id');
    }

    public function timesheet()
    {
        return $this->hasMany(Timesheet::class);
    }

    public function getPerformanceAttribute()
    {
        $tasks = $this->tasks()
            ->where('assignee_id', $this->id)
            ->whereNotNull('estimate')
            ->with('timesheet')
            ->whereNotNull('completed_at')
            ->where('due_date', '<=', now()->endOfDay())
            ->get();

        $performances = [];
        foreach ($tasks as $task) {
            $e = $task->performance;

            if ($e > -1) {
                $performances[] = $e;
            }
        }

        if (count($performances) == 0) {
            return 0;
        }

        // \Log::debug([count($performances)]);
        return sprintf("%.2f", array_sum($performances) / count($performances));
    }

    public function getIsAdminAttribute()
    {
        return $this->id == 1;
    }

    public static function admins()
    {
        return static::all()->filter(fn (User $user) => $user->is_admin);
    }

    // public function getPerformanceAttribute()
    // {
    //     if ($this->utilization <= 100) {
    //         return 10;
    //     }

    //     $performance = ((100 - ($this->utilization - 100)) / 10);

    //     if ($performance < 0) {
    //         $performance = 0;
    //     }

    //     return sprintf("%.2f", $performance);
    // }

    public function adjustStar($star, $remarks)
    {
        if ($star == null) {
            return false;
        }

        if ($star > 0) {
            $transaction = $this->credit($star, now(), $remarks);
            $transaction->changeType('star');
        } else if ($star < 0) {
            $transaction = $this->debit($star, now(), $remarks);
            $transaction->changeType('star');
        }
    }

    public function getStarsAttribute()
    {
        return (int) $this->balance(['star']);
    }

    public function checkIns()
    {
        return $this->hasMany(UserCheckIn::class);
    }

    public function stars($since)
    {
        $stars = $this->transactions(['star'])
            ->where('date', '>=', $since)
            ->sum('amount');

        return (int) $stars;
    }

    public function timeWorkedThisWeek($offset = 0)
    {
        $totalTimeWorked = Timesheet::select('user_id', \DB::raw('SUM(TIMESTAMPDIFF(MINUTE, start_at, end_at)) AS time'))
            ->whereNotNull('start_at')
            ->whereNotNull('end_at')
            ->where('end_at', '>=', now()->addWeeks($offset)->startOfWeek())
            ->where('end_at', '<=', now()->addWeeks($offset)->endOfWeek())
            ->where('user_id', $this->id)
            ->groupBy('user_id')
            ->first();

        if (! $totalTimeWorked) {
            return 0;
        }

        return (int) $totalTimeWorked->time;
    }

    public function completedTasksCountForPeriod(Carbon $startDate, Carbon $endDate): int
    {
        return $this->tasks()
            ->whereBetween('completed_at', [
                $startDate->copy()->startOfDay(),
                $endDate->copy()->endOfDay(),
            ])
            ->count();
    }

    public function workedMinutesForPeriod(Carbon $startDate, Carbon $endDate): int
    {
        return $this->timesheet()
            ->whereNotNull('start_at')
            ->whereNotNull('end_at')
            ->whereBetween('end_at', [
                $startDate->copy()->startOfDay(),
                $endDate->copy()->endOfDay(),
            ])
            ->get()
            ->sum(fn (Timesheet $timesheet) => $timesheet->end_at->diffInMinutes($timesheet->start_at));
    }

    public function sickLeaveDaysForPeriod(Carbon $startDate, Carbon $endDate): float
    {
        return (float) $this->leaves()
            ->where('status', 'APPROVED')
            ->where('code', 'SL')
            ->whereDate('from_date', '>=', $startDate)
            ->whereDate('to_date', '<=', $endDate)
            ->get()
            ->sum(fn (UserLeave $leave) => $leave->leave_days);
    }

    public function paymentDetailsForPeriod(Carbon $startDate, Carbon $endDate): array
    {
        $workedMinutes = $this->workedMinutesForPeriod($startDate, $endDate);
        $sickLeaveDays = $this->sickLeaveDaysForPeriod($startDate, $endDate);
        $workingDays = (float) config('settings.working_days');
        $salary = (float) $this->salary;

        if ($this->salary_type === 'monthly') {
            $payableDays = max(0, $workingDays - $sickLeaveDays);
            $netPayableAmount = $workingDays > 0
                ? ($salary / $workingDays) * $payableDays
                : 0;
        } else {
            $payableDays = null;
            $netPayableAmount = ($workedMinutes / 60) * $salary;
        }

        return [
            'completed_tasks' => $this->completedTasksCountForPeriod($startDate, $endDate),
            'worked_minutes' => $workedMinutes,
            'sick_leave_days' => $sickLeaveDays,
            'payable_days' => $payableDays,
            'working_days' => $workingDays,
            'net_payable_amount' => $netPayableAmount,
            'effective_hourly_rate' => $workedMinutes > 0
                ? $netPayableAmount / ($workedMinutes / 60)
                : null,
        ];
    }

    public function performanceThisWeekTimeBased($offset = 0)
    {
        $timeWorked = $this->timeWorkedThisWeek($offset);
        $expectedWorkingHrs = $this->work_hours * 5 * 60;

        $performance = (float) sprintf("%.2f", (($timeWorked / $expectedWorkingHrs) * 10));

        return $performance;
    }

    public function performanceThisWeekTaskBased($offset = 0)
    {
        if ($this->timeWorkedThisWeek($offset) <= 0) {
            return 0;
        }

        $tasks = $this->tasks()
            ->where('assignee_id', $this->id)
            ->whereNotNull('estimate')
            ->where('completed_at', '>=', now()->addWeeks($offset)->startOfWeek())
            ->where('completed_at', '<=', now()->addWeeks($offset)->endOfWeek())
            ->get();

        $performances = [];
        foreach ($tasks as $task) {
            $e = $task->performance;

            if ($e > -1) {
                $performances[] = $e;
            }
        }

        if (count($performances) == 0) {
            return 0;
        }

        $taskBasedPerformance = array_sum($performances) / count($performances);

        return $taskBasedPerformance;
    }

    public function performanceThisWeek($offset = 0)
    {
        $taskBasedPerformance = $this->performanceThisWeekTaskBased($offset);
        $timeBasedPerformance = $this->performanceThisWeekTimeBased($offset);
        $performance = ($taskBasedPerformance + $timeBasedPerformance) / 2;

        // \Log::debug([count($performances)]);
        return sprintf("%.2f", $performance);
    }

    public function isOnLeave(Carbon $date)
    {
        $leave =  $this->leaves()
            ->where('status', 'APPROVED')
            ->where('half_day', false)
            ->where('from_date', '<=', $date->format('Y-m-d'))
            ->where('to_date', '>=', $date->format('Y-m-d'))
            ->exists();

        return $leave;
    }

    public function hasCreditedCLForMonth(Carbon $date)
    {
        $hasCLCredited = $this->transactions(['cl'])
            ->where('date', '=', $date->format('Y-m-d'))
            ->exists();

        return $hasCLCredited;
    }

    public function creditCLForMonth(Carbon $date)
    {
        if ($this->is_disabled) {
            return false;
        }

        if ($this->hasCreditedCLForMonth($date)) {
            return false;
        }

        $clTxn = $this->credit(1, $date, 'CL');
        $clTxn->changeType('cl');
    }

    public function getCLAttribute()
    {
        return (int) $this->balance(['cl']);
    }

    public function generateCalendarToken(): string
    {
        $this->calendar_token = Str::random(40);
        $this->save();

        return $this->calendar_token;
    }

    public function revokeCalendarToken(): void
    {
        $this->calendar_token = null;
        $this->save();
    }

    public function getCalendarUrlAttribute(): ?string
    {
        if (! $this->calendar_token) {
            return null;
        }

        return url("/calendar/{$this->calendar_token}.ics");
    }
}
