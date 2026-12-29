<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentTranslation extends Model
{
    protected $fillable = [
        'document_id',
        'locale',
        'title',
        'description',
        'htmltext',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
