<?php

namespace App\Support;

use App\Models\Commande;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Qui passe la commande dans le tunnel (retours de l'association, novembre 2026 : plus de
 * compte à créer avant de s'inscrire).
 *
 * - Compte connecté : c'est lui.
 * - Sinon, la personne qui s'inscrit sans compte : le tunnel crée pour elle un compte avec son
 *   email mais sans mot de passe, et le retient dans la session. Elle choisit son mot de passe
 *   après le paiement (lien d'activation, confirmation et email).
 *
 * La session ne vaut que pour un compte sans mot de passe : dès qu'il est activé, il faut se
 * connecter comme tout le monde. Seul le tunnel inscrit un compte dans la session, jamais à
 * partir d'un email saisi qui existait déjà (« tu as déjà un compte, connecte-toi »).
 */
class PayeurTunnel
{
    public const CLE = 'tunnel.payeur';

    public static function user(): ?User
    {
        if (Auth::check()) {
            return Auth::user();
        }

        $id = session(self::CLE);

        return $id ? User::whereKey($id)->whereNull('mot_de_passe')->whereNotNull('email')->first() : null;
    }

    public static function id(): ?int
    {
        return self::user()?->id_user;
    }

    /** Compte créé par le tunnel pendant cette visite. */
    public static function retenir(User $user): void
    {
        session()->put(self::CLE, $user->id_user);
    }

    public static function oublier(): void
    {
        session()->forget(self::CLE);
    }

    /** La commande appartient-elle à la personne de cette visite ? */
    public static function possede(Commande $commande): bool
    {
        $id = self::id();

        return $id !== null && $commande->id_user === $id;
    }
}
