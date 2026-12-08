<?php

namespace App\Models;

use App\Services\Auth\CodeEmail;
use Database\Factories\UserFactory;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, MustVerifyEmailTrait, Notifiable;

    protected $primaryKey = 'id_user';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'mot_de_passe',
        'nom',
        'prenom',
        'telephone',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'mot_de_passe',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verifie_le' => 'datetime',
            'mot_de_passe' => 'hashed',
        ];
    }

    /**
     * Le mot de passe est stocké dans `mot_de_passe` (spec) et non `password` (défaut Laravel).
     */
    public function getAuthPassword(): ?string
    {
        return $this->mot_de_passe;
    }

    /** Utilisé par Laravel pour réécrire le hash (rehash à la connexion, logoutOtherDevices). */
    public function getAuthPasswordName(): string
    {
        return 'mot_de_passe';
    }

    /**
     * Faut-il redemander le mot de passe actuel avant une action sensible ? Non si le compte
     * n'en a pas (connexion par code uniquement) ou s'il vient de se connecter par code.
     */
    public function doitConfirmerMotDePasse(): bool
    {
        if (! $this->mot_de_passe) {
            return false;
        }

        $confirmeLe = (int) session('auth.password_confirmed_at', 0);

        return time() - $confirmeLe > (int) config('auth.password_timeout', 10800);
    }

    /**
     * La date de vérification est stockée dans `email_verifie_le` (spec) et non
     * `email_verified_at` (défaut du trait MustVerifyEmail).
     */
    public function hasVerifiedEmail(): bool
    {
        return ! is_null($this->email_verifie_le);
    }

    public function markEmailAsVerified(): bool
    {
        return $this->forceFill(['email_verifie_le' => $this->freshTimestamp()])->save();
    }

    /**
     * Nom complet, pour l'affichage (en-tête, menu) — prenom/nom restent la source de vérité.
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn () => trim("{$this->prenom} {$this->nom}"),
        );
    }

    public function participant(): HasOne
    {
        return $this->hasOne(Participant::class, 'id_user', 'id_user');
    }

    /** Participants gérés (enfants…) : sans email ni mot de passe, rattachés à ce compte. */
    /** Groupes dont ce compte est responsable (lot D). */
    public function groupes(): HasMany
    {
        return $this->hasMany(Groupe::class, 'id_responsable', 'id_user');
    }

    public function participantsGeres(): HasMany
    {
        return $this->hasMany(Participant::class, 'id_responsable', 'id_user');
    }

    public function commandes(): HasMany
    {
        return $this->hasMany(Commande::class, 'id_user', 'id_user');
    }

    /**
     * La vérification se fait par un code à 6 chiffres (et non par lien signé).
     */
    public function sendEmailVerificationNotification(): void
    {
        app(CodeEmail::class)->envoyer($this);
    }

    public function admin(): HasOne
    {
        return $this->hasOne(Admin::class, 'id_user', 'id_user');
    }

    /** Niveau d'accès admin (1 lecture seule, 2 inscriptions et documents, 3 super admin) ; 0 si pas admin. */
    public function niveauAdmin(): int
    {
        return (int) $this->admin?->niveau_acces;
    }

    public function peutAdmin(int $niveau = Admin::LECTURE): bool
    {
        return $this->niveauAdmin() >= $niveau;
    }

    /**
     * Le compte sert-il déjà côté participant (fiche, participants gérés, commandes) ? Un admin
     * a un compte à part : un tel compte ne devient pas admin, il perdrait son espace.
     */
    public function aUneActiviteParticipant(): bool
    {
        return $this->participant()->exists()
            || $this->participantsGeres()->exists()
            || $this->commandes()->exists()
            || $this->groupes()->exists()
            || $this->candidaturesBenevole()->exists();
    }

    public function candidaturesBenevole(): HasMany
    {
        return $this->hasMany(CandidatureBenevole::class, 'id_user', 'id_user');
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        return Str::of($this->prenom.' '.$this->nom)
            ->explode(' ')
            ->map(fn (string $name) => Str::of($name)->substr(0, 1))
            ->implode('');
    }
}
