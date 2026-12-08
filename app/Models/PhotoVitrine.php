<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Photo de la page vitrine (lot E) : la première remplit le cercle « Pourquoi on court », les autres la galerie. */
class PhotoVitrine extends Model
{
    protected $table = 'photos_vitrine';

    protected $primaryKey = 'id_photo';

    protected $fillable = ['fichier', 'legende', 'ordre', 'id_evenement'];

    public static function chemin(Evenement $evenement, string $extension): string
    {
        return "vitrine/evenement-{$evenement->id_evenement}/photo-".Str::lower(Str::random(12)).".{$extension}";
    }

    public function present(): bool
    {
        return Storage::disk('local')->exists($this->fichier);
    }

    public function evenement(): BelongsTo
    {
        return $this->belongsTo(Evenement::class, 'id_evenement', 'id_evenement');
    }
}
