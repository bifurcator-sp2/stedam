<?php

namespace App\Models;

use App\Models\Concerns\UsesTimestamptz;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Связь "тема курса → урок". Не урок и не прохождение — только привязка
 * с локальным порядком (order).
 *
 * Тип урока здесь не хранится: он берётся из самого урока (lessons.type).
 */
class CourseThemeLesson extends Model
{
    use UsesTimestamptz;

    protected $fillable = [
        'theme_id',
        'lesson_id',
        'order',
    ];

    protected $casts = [
        'theme_id' => 'integer',
        'lesson_id' => 'integer',
        'order' => 'integer',
    ];

    public function theme(): BelongsTo
    {
        return $this->belongsTo(CourseTheme::class, 'theme_id');
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }
}
