# Run For Lorène : plateforme d'inscription

Application Laravel qui remplace TimePulse pour l'inscription aux courses Run For Lorène (association Effervescence Jeunes, Nantes). Édition visée : RFL3, samedi 3 avril 2027.

## Sources de vérité

- `docs/SPEC.md` : spécifications V1 complètes (périmètre, modèle de données, règles métier, écrans, paiement, découpage en lots). À lire en entier avant de commencer un lot.
- `docs/Maquette_flow_user_v1.pdf` : maquettes Figma exportées. À consulter avant de coder un écran ; les numéros d'écran (01 à 11, 09b) sont ceux du spec.
- `docs/26 02 2026 - CHARTE Identite visuelle - Effervescence jeunes.pdf` : charte graphique (agence Pop Com, 26/02/2026). Source de vérité absolue pour tout le front : couleurs, typographies, logos, formes, pictogrammes, ton. Résumé exploitable dans la section « Charte graphique » ci-dessous ; relire le PDF en cas de doute.
- Logos sources dans `docs/` (`LOGO Run for Lorene*`, `imgi_1_effervescence-jeunes.png`, `Logos_EffervescenceJeunes-03.png`) : ne jamais les référencer depuis le code, utiliser les copies web de `public/images/`.
- En cas de contradiction : la charte l'emporte sur tout pour le visuel (y compris la section « Direction artistique » du spec) ; pour le reste, le spec l'emporte sur les maquettes.

## Stack

- Laravel 12, PHP 8.3+, MySQL (InnoDB, `utf8mb4_unicode_ci`), base locale `rfl`.
- Front : Blade, JS léger pour les panneaux du tunnel. Pas de SPA.
- Paiement : Stripe Checkout (mode test en local) et webhooks.
- Emails : Brevo, envoyés via les files d'attente Laravel.
- Environnement : WSL (Ubuntu), projet dans `/var/www/html/RFL`. Hébergement de production chez OVH (offre à confirmer).

## Commandes

```bash
composer run dev          # serveur, queue, logs et Vite
php artisan migrate:fresh --seed
php artisan test
```

## Façon de travailler

1. Avancer lot par lot, dans l'ordre de la section « Découpage en lots » du spec.
2. Avant chaque lot : lire le spec, proposer un plan court (fichiers, migrations, écrans), attendre la validation avant d'écrire le code.
3. Fin de lot : vérifier le critère « Terminé quand » du spec, lancer les tests, faire un commit clair par lot.
4. Toute règle métier absente du spec : poser la question, ne jamais l'inventer.
5. Avant le lot 1, vérifier ce qui est déjà installé (starter kit ou Laravel nu) et le signaler.

## Conventions

- Interface en français, tutoiement côté participant.
- Tables au pluriel en snake_case (convention Eloquent), colonnes selon le MLD du spec.
- Clés primaires en `increments()` ou `smallIncrements()` selon le spec, clés étrangères du même type.
- Montants en `DECIMAL(8,2)`, conversion en centimes uniquement à l'appel Stripe.
- `inscriptions.id_evenement` est une dénormalisation voulue : contraintes UNIQUE (participant, événement) et (dossard, événement).
- Réponses au questionnaire de santé chiffrées (cast `encrypted`), jamais exposées sans droit d'accès.
- Documents et consentements en soft delete, purge planifiée 12 mois après l'événement.

## Charte graphique

Esprit : « élan collectif ». Positif sans naïveté, humain, clair, accessible. Formes arrondies, angles doux, beaucoup d'espace, une idée principale par écran. En cas de doute : sobre et lisible.

### Couleurs (uniquement celles-ci)

| Charte | Hex | Usage |
| --- | --- | --- |
| Vert profond | #006B61 | Couleur principale : titres, fonds forts, boutons, éléments structurants |
| Vert doux | #5FBAAE | Aplats secondaires, pictogrammes, encadrés, contenus pédagogiques |
| Jaune moutarde | #D9B21E | Accent en touche : dates, chiffres clés, mots importants. Jamais en excès |
| Vert sombre | #23463F | Contraste : texte sur aplat ou photo, fonds très foncés |
| Vert clair | #BEECE6 | Contraste : fonds clairs, aplats doux |

- Proportions : le vert profond structure, le vert doux apporte la profondeur, la moutarde reste un accent.
- La moutarde n'est pas lisible en texte sur fond blanc (contraste AA non atteint) : la réserver aux fonds, pastilles, soulignements, ou au texte sur fond vert profond / sombre.
- Tokens Tailwind dans `resources/css/app.css` (`@theme`), aux noms de la charte : `vert`, `vert-doux`, `moutarde`, `vert-sombre`, `vert-clair`, plus des dérivés : `gris-texte` (texte secondaire), `fond` (fond de page), `fond-admin` (fond du back-office), `bordure` (traits), `moutarde-texte` (moutarde lisible en texte sur blanc) et `erreur`, `erreur-fond`, `erreur-bord` (erreurs et actions destructrices, voir DECISION.md n° 13). Toujours passer par eux, jamais de hex en dur dans les vues. Hors Tailwind (PDF, images générées en PHP) : `App\Support\Charte::COULEURS`, mêmes noms et valeurs (vérifié par un test).
- Tunnel sans compte (novembre 2026) : Épreuve → Tes infos → Documents → T-shirt → Récap → Paiement. Le don n'est plus une étape : « Payer » au récap ouvre une fenêtre « Un don ? » (`payerSansDon` / `payerAvecDon`) ; le panneau Don ne sert plus qu'au don seul (`?don=1`). Le payeur est le compte connecté ou, sans compte, un `User` créé sans mot de passe et retenu dans la session (`App\Support\PayeurTunnel`, à utiliser à la place de `Auth::id()` dans le tunnel et le paiement). Le mot de passe se choisit après le paiement par le lien d'activation (`Activation`). Paiement et confirmation sont hors du middleware `auth` : le contrôleur vérifie `PayeurTunnel::possede()`.
- Groupes (lot D) : modèle `Groupe` (`inscriptions.id_groupe`), espace responsable `espace/groupes` (`GroupeController`), ajout par `Services\Groupes\AjouterMembre` + email `InvitationGroupe` (lien signé `groupe.rejoindre` qui ouvre le tunnel sur l'inscription). Mode `centralise` : le tunnel s'arrête après les documents (étape `groupe`, exclu du `panier`), le responsable règle les inscriptions prêtes. Questions en attente : `docs/QUESTIONS-LOTS.md`.
- Page vitrine (lot E) : onglet « Page vitrine » de l'événement (`Admin\VitrineController`) : textes (`Evenement::vitrine()`, repli sur `VITRINE_DEFAUTS`), photos `PhotoVitrine` (la première dans le cercle de la cause, les suivantes en galerie) et `Partenaire` (logo, lien) ; images servies par `VitrineImageController` (événement publié ou admin).
- Billet imprimable : `Billet::pdf()` (dompdf, vue `billet-pdf`, polices OFL dans `resources/fonts/`), joint aux emails `CommandeConfirmee` et `InscriptionValidee`, lien signé `billet.pdf`. L'empreinte y est dessinée par `App\Support\Empreinte`, reprise PHP exacte de `resources/js/track/` : toute modification de `code.js`, `rs.js`, `masque.js` ou du gabarit doit y être reportée, puis vérifiée par `npm run test:billet`.
- Titres en `text-vert`, texte courant en `text-vert-sombre`. Chiffre clé ou date en moutarde : uniquement sur fond `bg-vert` (voir le dossard dans l'espace, la date du héro).

### Composants

- Classes partagées (`app.css`) : `rfl-btn` (pilule vert), `rfl-btn-secondaire`, `rfl-btn-moutarde` (action principale de la page événement uniquement), `rfl-lien`, `rfl-ruban` (bandeau de titre de la charte : pilule vert doux, texte blanc), `rfl-surligne` (mot dans un aplat), `rfl-champ`, `rfl-label`, `rfl-alerte*`, et pour les espaces connectés et l'admin : `rfl-carte`, `rfl-tableau`, `rfl-badge`, `rfl-champ-compact`.
- Back-office : espace séparé de l'espace participant. Garde `admin` (connexion `/admin/connexion` : mot de passe puis code email, routes dans `routes/admin-connexion.php`) ; un compte admin n'a pas d'espace participant et un compte qui sert déjà à des inscriptions ne devient pas admin. Layout `<x-admin-shell>` (routes dans `routes/admin.php`, middleware `admin:{niveau}`), composants `resources/views/components/admin/` (`titre`, `champ`, `statut`, `filtre-evenement`). Toute action sensible passe par `App\Services\Admin\Journal`. Barre latérale en 5 sections définie dans `App\Support\NavigationAdmin` (une rubrique sans route est masquée) ; l'événement suivi est global (session, `EvenementAdmin::choisi`). Modules : « À traiter » (`Services\Admin\ATraiter`), Statistiques (`Services\Admin\Graphiques`, Chart.js via `resources/js/admin-graphiques.js`), relances ciblées (`Services\Admin\RelancesCiblees`, modèles et choix « À qui ? » dans `Support\ModelesRelance`, jamais d'inscription non finalisée ; envois programmés `RelanceProgrammee` partis par `rfl:envois-programmes` toutes les 5 min ; réglages des relances automatiques du site dans `Support\ReglagesRelances`, table `reglages`). Page relances pensée pour des bénévoles peu à l'aise avec l'informatique : choix en français, gros boutons, aperçu obligatoire, billet QR (`Support\Billet`) et retrait des dossards (`Services\Retrait\Retraits`, postes bénévoles sans compte `/retrait/{jeton}`), exports et émargement, notes internes, état technique. Options (t-shirts) masquées tant que `OPTIONS_ACTIVES=false` (`config/rfl.php`) ; activées, la première option à tailles devient l'étape T-shirt du tunnel (`OptionEvenement::duTunnel`, payant, proposé par défaut avec la case « Je ne veux pas de t-shirt » ; prix, stocks et visuel réglés dans l'admin, placeholder tant qu'il n'y a pas de visuel ; la colonne `incluse_par_defaut` n'est plus utilisée).
- Bénévoles (brief complémentaire du 8/11/2026) : formulaire natif `/benevoles/candidature` (Volt, 5 panneaux, brouillon repris, figé une fois envoyé), modèle `CandidatureBenevole` (données sensibles chiffrées, historique `CandidatureStatut`), listes à confirmer dans `Support\Benevolat` (ouverture des candidatures : réglage admin), fichiers privés via `Services\Benevoles\FichiersCandidature`, admin `admin/benevoles` (niveau 1 sans données sensibles, décisions et exports au niveau 2). Moins de 16 ans : autorisation parentale (texte `autorisation_benevole`).
- Formes de la charte en composants Blade (`resources/views/components/charte/`) : `<x-charte.colline>` (bas de section ondulé), `<x-charte.cercle>` (disque + arc décalé), `<x-charte.tache>` (tache de fond).
- Rayons : 28 px pour les grands panneaux, `rounded-3xl` pour les cartes, `rounded-2xl` pour les blocs internes, pilules pour boutons et badges. Jamais d'angle vif.
- Pas de libellés en capitales espacées, pas d'ombres portées : des contours `ring-bordure`.

### Typographies

- Varela Round : titres et éléments de marque (la plus proche du logo Effervescence).
- Calibri : texte courant et formulaires. Police non libre : pile `Calibri, Carlito, sans-serif` (Carlito est l'équivalent métrique libre).
- Lumios Marker (manuscrite) : disponible uniquement dans Canva, pas utilisée sur le site.
- Pas d'effets typographiques ; titres courts, textes aérés, interlignage confortable.

### Logos et images

Copies web dans `public/images/`, à utiliser telles quelles :

| Fichier | Contenu | Usage |
| --- | --- | --- |
| `logo-run-for-lorene.svg` | Logo Run for Lorène (vectoriel, issu du `.ai`) | En-têtes du site, du tunnel et de l'espace participant |
| `logo-effervescence-jeunes.png` | Logo Effervescence Jeunes complet | Mise en avant de l'association organisatrice, sur fond clair |
| `pastille-ej.png` | Déclinaison ronde « ej » | Petits formats, signature en pied de page, fond foncé |
| `etoile-filante.png` | Symbole de l'étoile filante, extrait du logo Effervescence | En petit, pour l'élan : héro, confirmation d'inscription. Jamais en simple décoration ni multipliée |
| `pictos/*.png` | Pictos officiels de la galerie p. 11 (santé mentale, solidarité, collectif, protection, écoute, événement, espoir, soleil, croissance, don, transmission) | Un picto par idée, avec un libellé à côté |

Favicons (`public/favicon.ico`, `favicon-32.png`, `apple-touch-icon.png`) générés à partir de la pastille « ej ».

- Toujours la version officielle : jamais déformer, recolorer, ni ajouter d'effet (ombre, filtre, opacité).
- Zone de protection autour du logo : au moins la hauteur du « e » d'Effervescence. Rien ne doit empiéter dessus.
- Logo jamais centré au milieu d'un contenu ni intégré dans un paragraphe ; en signature, en bas à droite.
- Sur fond foncé : version monochrome blanche (pas encore fournie, la demander) ou pastille « ej ». Ne pas poser le logo couleur sur du vert.
- Pictogrammes : uniquement ceux de la charte (galerie p. 11), aux couleurs de la charte, un picto par idée, jamais à la place d'un message important.
- Photos : personnes réelles, moments de partage, lumineuses. Rien de sombre, anxiogène ou artificiel.

### Ton

Simple, direct, humain, inclusif, verbes d'action, phrases courtes. À éviter : culpabilisation, sensationnalisme, ton alarmiste, jargon institutionnel.

## Tests

- Pest ou PHPUnit, écrits en même temps que le code.
- Priorité : statuts d'inscription, attribution des dossards, unicité, règles d'âge, webhooks Stripe (idempotence).

## Sécurité

- Aucune clé (Stripe, Brevo) dans le code : `.env` uniquement, `.env.example` tenu à jour.
- Fichiers privés servis par un contrôleur qui vérifie les droits.
- Validation serveur de chaque champ, protection CSRF.
