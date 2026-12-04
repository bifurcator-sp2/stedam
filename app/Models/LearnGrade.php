<?php

namespace App\Models;

use App\Enums\LearnGradeStatus;
use App\Models\Concerns\UsesTimestamptz;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Тонкая Eloquent-модель «Оценка Прохождения» (Infrastructure/Persistence).
 *
 * Доменной логики не содержит: правила выставления оценки — в Application-слое.
 * pre_grade/pre_grade_confidence — предварительная оценка и её уверенность,
 * grade — итоговая оценка преподавателя. Значения в (0..1) или NULL.
 * pre_grade_coverage — полнота ответа; pre_grade_info — служебные данные
 * проверки (JSON); pre_grade_estimate — посчитанная методика
 * (LessonPreGradeEstimator, та же форма, что у /courses/pre-grade-estimate);
 * pre_grade_cost/time/memory — затраты на проверку.
 * pre_grade_worker/pre_grade_lease_until — аренда строки воркером:
 * кто взял pre_grading и до какого момента аренда считается живой.
 * grade_info — JSONB: оценки преподавателя по каждому заданию урока
 * (приходит отдельным ключом POST /learns/{learn}/grade).
 * Штрихи-комментарии преподавателя живут в learns.grader_comment.
 */
class LearnGrade extends Model
{
    use UsesTimestamptz;

    protected $fillable = [
        'learn_id',
        'status',
        'pre_grade',
        'pre_grade_confidence',
        'pre_grade_coverage',
        'pre_grade_info',
        'pre_grade_estimate',
        'pre_grade_cost',
        'pre_grade_time',
        'pre_grade_memory',
        'pre_grade_worker',
        'pre_grade_lease_until',
        'grade',
        'grader_user_id',
        'grade_info',
        'error',
    ];

    /**
     * Статус обработки оценки. Значения задаются в миграции
     * (enum: pending, in_progress, pre_graded, graded).
     */
    public const STATUS_PENDING = 'pending';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_PRE_GRADED = 'pre_graded';
    public const STATUS_GRADED = 'graded';

    protected $casts = [
        'learn_id'             => 'integer',
        'status'               => LearnGradeStatus::class,
        'pre_grade'            => 'float',
        'pre_grade_confidence' => 'float',
        'pre_grade_coverage'   => 'float',
        'pre_grade_info'       => 'array',
        'pre_grade_estimate'   => 'array',
        'pre_grade_cost'       => 'float',
        'pre_grade_time'       => 'float',
        'pre_grade_memory'      => 'float',
        'pre_grade_lease_until' => 'datetime',
        'grade'                => 'float',
        'grader_user_id'       => 'integer',
        'grade_info'           => 'array',
    ];

    // ==================== Связи ====================

    public function learn(): BelongsTo
    {
        return $this->belongsTo(Learn::class, 'learn_id');
    }

    /**
     * Преподаватель, выставивший оценку.
     */
    public function grader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'grader_user_id');
    }
}
