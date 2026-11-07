<?php

namespace App\Models;

use App\Enums\DocumentKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DossierDocument extends Model
{
    protected $fillable = ['dossier_id', 'kind', 'path', 'original_name', 'corrected_at'];

    protected function casts(): array
    {
        return ['kind' => DocumentKind::class, 'corrected_at' => 'datetime'];
    }

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(Dossier::class);
    }
}