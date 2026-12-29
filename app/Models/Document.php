<?php

namespace App\Models;

use App\Models\Concerns\UsesTimestamptz;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use SolutionForest\FilamentTree\Concern\ModelTree;

/**
 * HTML-документ проекта.
 *
 * Дерево строится через parent_id (-1 — корень) и order. Модель использует
 * ModelTree из solution-forest/filament-tree: он же обеспечивает
 * перетаскивание и рекурсивное soft-delete дочерних узлов.
 */
class Document extends Model
{
    use ModelTree;
    use SoftDeletes;
    use UsesTimestamptz;

    protected $fillable = [
        'parent_id',
        'slug',
        'order',
    ];

    protected $casts = [
        'parent_id' => 'integer',
        'order' => 'integer',
    ];

    public function translations(): HasMany
    {
        return $this->hasMany(DocumentTranslation::class);
    }

    public function getTitleAttribute(): ?string
    {
        return $this->translationForCurrentLocale()?->title;
    }

    public function getDescriptionAttribute(): ?string
    {
        return $this->translationForCurrentLocale()?->description;
    }

    public function getHtmltextAttribute(): ?string
    {
        return $this->translationForCurrentLocale()?->htmltext;
    }

    /**
     * Перевод для текущей локали, затем для fallback-локали, затем первый
     * доступный. Схема и приоритеты совпадают с остальными переводами проекта.
     */
    private function translationForCurrentLocale(): ?DocumentTranslation
    {
        $translations = $this->translations;

        return $translations->firstWhere('locale', app()->getLocale())
            ?? $translations->firstWhere('locale', config('app.fallback_locale', 'en'))
            ?? $translations->first();
    }
}
