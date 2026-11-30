<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Declinaison extends Model
{
    protected $table = 'declinaisons';

    protected $primaryKey = 'id_declinaison';

    public $timestamps = false;

    protected $fillable = [
        'libelle',
        'stock',
        'id_option',
    ];

    public function optionEvenement(): BelongsTo
    {
        return $this->belongsTo(OptionEvenement::class, 'id_option', 'id_option');
    }

    /**
     * Pièces engagées : inscriptions payées ou en cours de paiement (comme les places d'une
     * course). Une commande non payée est abandonnée en quelques minutes et libère sa taille.
     */
    public function prises(?int $saufCommande = null): int
    {
        return (int) InscriptionDeclinaison::where('id_declinaison', $this->id_declinaison)
            ->whereHas('inscription', fn ($q) => $q->whereIn('statut', Inscription::ENGAGEES)
                ->when($saufCommande, fn ($q2) => $q2->where('id_commande', '!=', $saufCommande)))
            ->sum('quantite');
    }

    /** Null = illimité ; 0 = épuisée (taille grisée). Le stock est la quantité mise en vente. */
    public function restantes(?int $saufCommande = null): ?int
    {
        return $this->stock === null ? null : max($this->stock - $this->prises($saufCommande), 0);
    }

    public function epuisee(): bool
    {
        $restantes = $this->restantes();

        return $restantes !== null && $restantes <= 0;
    }
}
