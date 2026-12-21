<?php

namespace App\Models;

use App\Domain\Learn\Enums\LearnStatus;
use App\Models\Concerns\UsesTimestamptz;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Тонкая Eloquent-модель «Прохождение урока» (Infrastructure/Persistence).
 *
 * Доменной логики не содержит: правила жизненного цикла — в
 * App\Domain\Learn\Entities\Learn. Эта модель только маппит БД.
 */
class Learn extends Model
{
    use UsesTimestamptz;

    protected $fillable = [
        'user_id',
        'lesson_id',
        'learn_domain_id',
        'plane_schedule_id',
        'lesson_snapshot',
        'status',
        'status_date',
        'schedule_date',
        'started_at',
        'graded_by',
        'answers',
        'grader_comment',
        'questions',
        'complete_date',
        'archived_at',
    ];

    protected $casts = [
        'status'          => LearnStatus::class,

        'learn_domain_id' => 'integer',
        'plane_schedule_id' => 'integer',

        // JSONB → array при чтении / обратно при записи.
        'answers'         => 'array',
        'questions'       => 'array',
        // Штрихи-комментарии преподавателя к ответам ученика (JSONB).
        'grader_comment'  => 'array',

        'status_date'     => 'datetime',
        'schedule_date'   => 'datetime',
        'started_at'      => 'datetime',
        'complete_date'   => 'datetime',
        'archived_at'     => 'datetime',
    ];

    // ==================== Связи ====================

    /**
     * Пользователь, проходящий урок.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Домен, в котором идёт прохождение (nullable у legacy-строк).
     */
    public function learnDomain(): BelongsTo
    {
        return $this->belongsTo(LearnDomain::class);
    }

    /**
     * Учебный план, из которого создано прохождение (null — standalone).
     */
    public function planeSchedule(): BelongsTo
    {
        return $this->belongsTo(PlaneSchedule::class);
    }

    /**
     * Урок, который проходят.
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class, 'lesson_id');
    }

    /**
     * Преподаватель, выставивший оценку.
     */
    public function gradedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'graded_by');
    }

    /**
     * Профиль владельца прохождения (ФИО для поиска/вывода).
     */
    public function userData(): HasOne
    {
        return $this->hasOne(UserData::class, 'user_id', 'user_id');
    }

    /**
     * История смен статуса (аудит).
     */
    public function statuses(): HasMany
    {
        return $this->hasMany(LearnStatus::class, 'learn_id');
    }

    /**
     * Оценки прохождения (предварительная и итоговая).
     */
    public function grades(): HasMany
    {
        return $this->hasMany(LearnGrade::class, 'learn_id');
    }

    /**
     * Актуальная оценка прохождения: одна последняя строка learn_grades.
     * Используется в листингах вместо удалённой колонки learns.score.
     */
    public function latestGrade(): HasOne
    {
        return $this->hasOne(LearnGrade::class, 'learn_id')
            ->ofMany('id', 'MAX', 'latestGrade');
    }
}
