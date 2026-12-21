<?php

namespace App\Models;

use App\Models\Concerns\UsesTimestamptz;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Тонкая Eloquent-модель учебного плана (plane_schedules).
 *
 * Что (object/object_id), когда (date_from..date_to), где (learn_domain_id).
 * rules — jsonb с версионированными правилами плана.
 */
class PlaneSchedule extends Model
{
    use SoftDeletes, UsesTimestamptz;

    protected $fillable = [
        'user_id',
        'teacher_id',
        'date_from',
        'duration',
        'date_to',
        'object',
        'object_id',
        'learn_domain_id',
        'rules',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'teacher_id' => 'integer',
        'date_from' => 'datetime',
        'duration' => 'integer',
        'date_to' => 'datetime',
        'object_id' => 'integer',
        'learn_domain_id' => 'integer',
        'rules' => 'array',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function learnDomain(): BelongsTo
    {
        return $this->belongsTo(LearnDomain::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(PlaneScheduleUser::class);
    }

    public function learns(): HasMany
    {
        return $this->hasMany(Learn::class);
    }
}
