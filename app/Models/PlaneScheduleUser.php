<?php

namespace App\Models;

use App\Models\Concerns\UsesTimestamptz;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Тонкая Eloquent-модель записи ученика на учебный план
 * (plane_schedules_users).
 *
 * completion/grade — производные агрегаты в [0..1], их пишет только
 * Application-слой при пересчёте прогресса плана.
 */
class PlaneScheduleUser extends Model
{
    use SoftDeletes, UsesTimestamptz;

    protected $table = 'plane_schedules_users';

    protected $fillable = [
        'plane_schedule_id',
        'user_id',
        'scheduler_id',
        'completion',
        'grade',
    ];

    protected $casts = [
        'plane_schedule_id' => 'integer',
        'user_id' => 'integer',
        'scheduler_id' => 'integer',
        'completion' => 'float',
        'grade' => 'float',
    ];

    public function planeSchedule(): BelongsTo
    {
        return $this->belongsTo(PlaneSchedule::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scheduler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scheduler_id');
    }
}
