<?php

namespace App\Models;

use App\Domain\LearningDomains\Enums\DomainType;
use App\Models\Concerns\UsesTimestamptz;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Тонкая Eloquent-модель домена обучения (learn_domains).
 *
 * Доменные правила — в App\Domain\LearningDomains\Entities\LearnDomain.
 * Здесь только маппинг БД и связи.
 */
class LearnDomain extends Model
{
    use UsesTimestamptz;

    protected $fillable = [
        'user_id',
        'type',
        'timezone',
        'scheduled_date',
        'title',
        'description',
        'rules',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'type' => DomainType::class,
        'scheduled_date' => 'datetime',
        'rules' => 'array',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Учебные планы домена (включая мягко удалённые).
     */
    public function planeSchedules(): HasMany
    {
        return $this->hasMany(PlaneSchedule::class);
    }

    /**
     * Прохождения уроков, созданные в этом домене.
     */
    public function learns(): HasMany
    {
        return $this->hasMany(Learn::class);
    }

    public function isPersonal(): bool
    {
        return $this->type === DomainType::Personal;
    }

    public function isGroup(): bool
    {
        return $this->type !== null && $this->type->isGroup();
    }
}
