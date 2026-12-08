<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Partenaire de l'événement (lot E) : logo et lien, sur la page vitrine. */
class Partenaire extends Model
{
    protected $table = 'partenaires';

    protected $primaryKey = 'id_partenaire';

    protected $fillable = ['nom', 'logo', 'lien', 'ordre', 'id_evenement'];

    public static function chemin(Evenement $evenement, string $extension): string
    {
        return "vitrine/evenement-{$evenement->id_evenement}/partenaire-".Str::lower(Str::random(12)).".{$extension}";
    }

    public function logoPresent(): bool
    {
        return Storage::disk('local')->exists($this->logo);
    }

    public function evenement(): BelongsTo
    {
        return $this->belongsTo(Evenement::class, 'id_evenement', 'id_evenement');
    }
}
