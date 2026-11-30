<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OptionEvenement extends Model
{
    protected $table = 'option_evenements';

    protected $primaryKey = 'id_option';

    public $timestamps = false;

    protected $fillable = [
        'libelle',
        'prix',
        'visuel',
        'incluse_par_defaut',
        'id_evenement',
    ];

    protected function casts(): array
    {
        return [
            'incluse_par_defaut' => 'boolean',
        ];
    }

    /**
     * L'option proposée dans le tunnel (le t-shirt) : la première de l'événement qui a des
     * tailles, si les options sont activées (OPTIONS_ACTIVES). Null sinon.
     */
    public static function duTunnel(?Evenement $evenement): ?self
    {
        if (! $evenement || ! config('rfl.options')) {
            return null;
        }

        return $evenement->optionEvenements()->whereHas('declinaisons')->with('declinaisons')->orderBy('id_option')->first();
    }

    /** Emplacement d'un nouveau visuel : nom unique, pour qu'aucun navigateur ne garde l'ancien en cache. */
    public static function cheminVisuel(self $option, string $extension): string
    {
        return "options/evenement-{$option->id_evenement}/option-{$option->id_option}-".Str::lower(Str::random(8)).".{$extension}";
    }

    public function aUnVisuel(): bool
    {
        return $this->visuel !== null && Storage::disk('local')->exists($this->visuel);
    }

    public function evenement(): BelongsTo
    {
        return $this->belongsTo(Evenement::class, 'id_evenement', 'id_evenement');
    }

    public function declinaisons(): HasMany
    {
        return $this->hasMany(Declinaison::class, 'id_option', 'id_option');
    }
}
