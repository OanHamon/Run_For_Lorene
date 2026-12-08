# Recette des lots A à E (retours de la réunion de novembre 2026)

À dérouler dans l'ordre, lot par lot, en local. Chaque test donne les **étapes** et le
**résultat attendu**. Coche la case quand c'est bon ; sinon, note ce que tu as vu (capture,
message) sous le test. Les réponses par défaut à valider avec l'asso sont dans
`docs/QUESTIONS-LOTS.md` : ici, on vérifie seulement que ce qui est codé fonctionne.

---

## 0. Préparation (une fois)

1. **Base remise à zéro** (efface la base locale `rfl`) :
   ```bash
   cd /var/www/html/RFL
   php artisan migrate:fresh --seed
   ```
2. **`.env`** : vérifier `OPTIONS_ACTIVES=true` (sinon pas d'étape T-shirt).
3. **Voir les emails** : avec `MAIL_MAILER=log`, les emails sont dans `storage/logs/laravel.log`,
   mais les liens y sont coupés (encodage). Pour cliquer les liens (activation, invitation de
   groupe), le plus simple est **Mailpit** :
   ```bash
   mkdir -p ~/bin && cd ~/bin
   curl -sL https://github.com/axllent/mailpit/releases/latest/download/mailpit-linux-amd64.tar.gz | tar xz mailpit
   ~/bin/mailpit        # laisse tourner ; boîte mail sur http://localhost:8025
   ```
   puis dans `.env` : `MAIL_MAILER=smtp`, `MAIL_HOST=127.0.0.1`, `MAIL_PORT=1025`,
   `MAIL_SCHEME=null`, `MAIL_USERNAME=null`, `MAIL_PASSWORD=null`, et `php artisan config:clear`.
   (Remettre les réglages Brevo après la recette.)
4. **Lancer l'appli** (serveur, file d'attente des emails, Vite) : `composer run dev`,
   puis http://127.0.0.1:8000.
5. **Comptes** (créés par le seed) :
   - admin : `admin@runforlorene.fr` / `password`, sur http://127.0.0.1:8000/admin/connexion
     (un code arrive par email après le mot de passe) ;
   - participant : `camille@exemple.fr` / `password`.
6. **Paiement** : en local, pas de Stripe ; « Payer » mène à une page de **simulation** avec
   trois boutons : « Simuler un paiement réussi », « Simuler une carte refusée », « Abandonner ».
7. **Sans compte** : faire ces tests dans une **fenêtre de navigation privée** (sinon la session
   admin ou Camille s'en mêle). Une nouvelle fenêtre privée = une nouvelle visite.

Épreuves du seed : Course enfants (6 à 11 ans, souvent complète à cause des données de démo),
Course 5 km (dès 12 ans), Course 10 km (dès 16 ans), Marche 5 km (tout public).

---

## Lot A : courses, retrait, règlement

### A1. PDF du parcours
- [ ] **Étapes** : admin › Courses et tarifs › RFL3 › onglet Courses › « Marche 5 km » › bloc
  « Parcours » : déposer un PDF › Enregistrer. Puis ouvrir la page d'accueil (navigation privée).
- **Attendu** : sur la fiche, « Voir le parcours actuel (PDF) » ; sur l'accueil, sous Marche
  5 km, « Voir le parcours (PDF) » qui ouvre le PDF ; dans le tunnel (étape Épreuve), le lien
  « Voir le parcours Marche 5 km (PDF) ».
- [ ] **Refus** : déposer un fichier qui n'est pas un PDF (une image) › message « Le parcours doit être un fichier PDF ».
- [ ] **Remplacer puis retirer** : déposer un autre PDF (l'ancien lien sert le nouveau) ; cocher « Retirer le PDF » › le lien disparaît de l'accueil.

### A2. Dates d'inscription propres à une course
- [ ] **Étapes** : fiche « Course 5 km » › bloc « Inscriptions à cette course » › Ouverture = dans 3 jours › Enregistrer.
- **Attendu** : accueil : « Ouvre le … » à la place de « Choisir » ; tunnel : carte grisée avec
  « Ouvre le … », impossible de la sélectionner.
- [ ] **Course close** : Ouverture vide, Fermeture = hier › « Inscriptions closes » à l'accueil et dans le tunnel.
- [ ] **Hors période** : mettre une ouverture avant celle de l'événement › message d'erreur.
- [ ] **Remettre à vide** les deux dates › la course redevient normale.

### A3. Retrait des bracelets et t-shirts
- [ ] **Étapes** : admin › événement RFL3 › onglet Général › bloc « Retrait » : Début = veille de l'événement 14:00, Fin = même jour 19:00, Lieu = « au village » › Enregistrer.
- **Attendu** : la phrase « Le vendredi 2 avril de 14h à 19h, au village » apparaît ensuite sur
  la confirmation d'inscription, dans l'email de confirmation, sur le billet (écran et PDF) et
  dans l'étape T-shirt (vérifié aux lots B et C).
- [ ] **Refus** : fin avant le début › message « La fin du retrait doit venir après son début ».

### A4. Règlement à faire défiler
- [ ] **Étapes** : tunnel jusqu'au volet « Conditions » (documents).
- **Attendu** : le règlement s'affiche dans un cadre ; la case « J'ai lu et j'accepte le
  règlement » est grisée avec « Fais défiler jusqu'en bas… » ; arrivé en bas : « Règlement lu
  jusqu'au bout. » et la case s'active ; « Continuer » reste grisé tant que règlement et RGPD
  ne sont pas cochés.
- [ ] **Variante** : recommencer avec un autre participant et cliquer « Ouvrir en PDF » au lieu de défiler › la case s'active aussi.
- [ ] **Sur téléphone** (ou mode mobile du navigateur, F12) : le défilement dans le cadre fonctionne au doigt.

---

## Lot B : inscription sans compte

### B1. Parcours complet sans compte (navigation privée)
- [ ] **Étapes** : accueil › « Je m'inscris ».
- **Attendu** : « Étape 1 sur 6 · Épreuve » (5 si OPTIONS_ACTIVES=false), toutes les épreuves
  avec leur public (« Dès 16 ans »…) et un prix (« dès X € » si le tarif dépend de l'âge).
- [ ] Choisir « Marche 5 km » › Continuer › « Tes infos » : « Pas besoin de compte… Déjà un compte ? Connecte-toi ».
- [ ] « Moi-même » › cliquer Continuer sans rien remplir › erreurs sur prénom, nom, date de naissance, email, téléphone, adresse, code postal, ville.
- [ ] Remplir avec **un email neuf que tu peux lire** (Mailpit) › Continuer › Documents.
- [ ] Décharge, conditions (A4), T-shirt (lot C) › Récapitulatif (plus d'étape Don) : total correct › « Payer » › fenêtre « Tu veux faire un don ? » › « Non, passer au paiement » › simulation › « Simuler un paiement réussi ».
- **Attendu** : confirmation « C'est dans la boîte ! », dossard, encadré « Crée ton mot de
  passe » avec le bouton « Créer mon mot de passe », retrait (A3). Email reçu : récapitulatif,
  billet PDF joint, bouton « Créer mon mot de passe ».
- [ ] Cliquer « Créer mon mot de passe » (page ou email) › choisir un mot de passe › on arrive dans l'espace avec l'inscription.

### B2. Email déjà associé à un compte
- [ ] **Étapes** (navigation privée) : Épreuve › Tes infos › « Moi-même » avec l'email `camille@exemple.fr`.
- **Attendu** : « Tu as déjà un compte avec cet email : connecte-toi pour continuer » et un
  bouton « Me connecter » › identification › après connexion, retour à « Tes infos » avec
  l'épreuve déjà choisie.

### B3. Inscrire son enfant sans compte (navigation privée)
- [ ] **Étapes** : Épreuve « Marche 5 km » › Tes infos › « Une autre personne ».
- **Attendu** : un bloc « Toi, qui inscris » (prénom, nom, email, téléphone) au-dessus de « La
  personne inscrite ». Laisser l'email et le téléphone de l'enfant vides : ce sont ceux du
  parent qui sont enregistrés.
- [ ] Enfant de moins de 18 ans le jour J › le volet « Questionnaire de santé » apparaît entre la décharge et les conditions.
- [ ] Au récapitulatif › « + Inscrire une autre personne » › Épreuve › Tes infos : « Toi, qui inscris » n'est plus demandé ; « Une autre personne » est préremplie (email, téléphone, adresse du parent).

### B4. Âge et épreuve
- [ ] **Étapes** : Épreuve « Course 10 km » › Tes infos › une personne de 10 ans.
- **Attendu** : erreur « Course 10 km n'est pas ouverte à l'âge… » et bouton « Choisir une
  autre épreuve » › la liste ne propose plus que les épreuves possibles à cet âge.

### B5. Corriger son email sans compte
- [ ] **Étapes** : (navigation privée) inscription avec une faute dans l'email › au récapitulatif, « Participant » › corriger l'email › Continuer.
- **Attendu** : pas d'erreur ; l'email de confirmation part vers l'adresse corrigée.

### B6. Paiement non abouti
- [ ] Au paiement simulé : « Simuler une carte refusée » › page « Paiement non abouti » avec « Réessayer » et « Modifier ma commande ».
- [ ] « Abandonner » puis revenir sur `/inscription` › on repart du récapitulatif, rien n'est payé, aucune place gardée.

### B7. Avec un compte (non-régression)
- [ ] Connecté en `camille@exemple.fr` : `/inscription` › l'email du compte s'affiche (non modifiable) à « Tes infos » ; adresse et téléphone demandés ; inscription jusqu'au paiement OK ; la confirmation propose « Aller à mon espace » (pas de « Crée ton mot de passe »).

---

## Lot C : t-shirt

Préparation : admin › événement › onglet « Options et tailles » › « T-shirt » : Prix 5 › Enregistrer
(sans image d'abord, pour voir le placeholder). Vérifier les tailles et stocks.

### C1. Affichage du prix
- [ ] Accueil et étape Épreuve : le prix affiché = tarif seul, sans « t-shirt inclus ».

### C2. Étape T-shirt (refonte du 8/12/2026)
- [ ] Après les documents : « Étape 4 sur 6 · T-shirt », titre « Ton t-shirt », « T-shirt de l'événement : 5 € en plus de l'inscription. »
- [ ] Sans image dans l'admin : placeholder (t-shirt dessiné, « Visuel du t-shirt bientôt disponible »). Avec une image : l'image.
- [ ] Tailles, case « Je ne veux pas de t-shirt » décochée, rappel du retrait (A3), bouton « Continuer (+ 5 €) ».
- [ ] Continuer sans taille : bouton grisé. Cocher « Je ne veux pas de t-shirt » › tailles et aperçu grisés, plus de rappel du retrait, « Continuer ».
- [ ] Choisir M › Continuer › récapitulatif : ligne « T-shirt taille M · 5 € », total = tarif + 5 €.
- [ ] « T-shirt » (lien du récapitulatif) › cocher « Je ne veux pas de t-shirt » › récapitulatif : « Sans t-shirt », total = tarif.

### C2 bis. Don au moment de payer
- [ ] Récapitulatif : pas de ligne « Don ». « Payer » › fenêtre « Tu veux faire un don pour la cause ? ».
- [ ] « Revenir au récapitulatif » (ou Échap, ou clic à côté) › la fenêtre se ferme.
- [ ] « Oui, je fais un don » › 5/10/20/50 €, autre montant, reçu fiscal, anonymat › bouton « Payer X € (don de Y € compris) » › simulation : le total comprend le don.
- [ ] « Finalement, non » › retour à la question › « Non, passer au paiement » › simulation sans don.
- [ ] Abandonner un paiement avec don puis revenir au tunnel : ligne « Don » au récapitulatif avec « Retirer » ; « Payer » part sans fenêtre.
- [ ] Bouton « Faire un don » de la page de l'événement (don seul) : page de don inchangée.
- [ ] Payer (simulation réussie) › la page Stripe/simulation montre le bon total.

### C3. Stock
- [ ] Admin : taille XS stock 0 › tunnel : XS barrée et grisée, impossible à choisir.
- [ ] Admin › Retrait des dossards : chercher l'inscription payée en C2 › badge « T-shirt M ». Billet PDF : « Ton t-shirt : taille M ».
- [ ] Admin › fiche du T-shirt : colonne « Vendues » = 1 pour M (les brouillons ne comptent pas).

### C4. Options désactivées
- [ ] `OPTIONS_ACTIVES=false` + `php artisan config:clear` › plus d'étape T-shirt, prix sans « t-shirt inclus », « Étape 1 sur 6 ». Remettre `true` après.

---

## Lot D : groupes

### D1. Créer un groupe
- [ ] Accueil › section Épreuves › « Inscrire un groupe » › (connexion si besoin, avec `camille@exemple.fr`) › « Mes groupes ».
- [ ] Créer « Lycée test », mode « La structure paie pour tout le monde », un logo › page du groupe.
- **Attendu** : compteurs (Participants 0…), formulaire « Ajouter un participant ». « Mes groupes » est dans le menu de l'espace.

### D2. Ajouter des participants
- [ ] Ajouter Noé (email neuf lisible dans Mailpit, 15 ans, Marche 5 km) › « Noé est ajouté(e) : un email l'invite… ». Ligne « Documents à compléter ».
- [ ] Email reçu par Noé : « Lycée test t'inscrit à … », « Rien à payer : Lycée test règle ton inscription », bouton « Compléter mon inscription ».
- [ ] Refus : un enfant de 8 ans sur la Course 10 km › erreur d'âge ; un email déjà inscrit à l'événement (une inscription payée en B1) › « déjà inscrit(e) ».

### D3. La structure paie : côté participant (navigation privée)
- [ ] Cliquer « Compléter mon inscription » dans l'email de Noé › tunnel à « Tes infos », prénom, nom, date et épreuve déjà remplis › compléter téléphone et adresse › documents › t-shirt.
- **Attendu** : écran « C'est tout bon ! Lycée test règle ton inscription… ». Aucun paiement proposé.

### D4. La structure paie : côté responsable
- [ ] Page du groupe : Noé « Prêt, à régler » ; bandeau vert « 1 inscription prête à régler » avec « Régler X € » › simulation › réussi.
- **Attendu** : Noé « Inscrit » avec son dossard ; le responsable reçoit le récapitulatif ; Noé reçoit « Inscription validée » avec son billet, qui porte « Avec le groupe Lycée test » et le logo.
- [ ] Variante : « Simuler une carte refusée » puis « Modifier ma commande » › retour à la page du groupe, Noé redevient « Prêt, à régler ».

### D5. Mode « chacun paie »
- [ ] Créer un 2e groupe « Club test », mode « Chaque participant paie » › ajouter Lina (email neuf).
- [ ] Email de Lina : « …puis le paiement » › lien › tunnel › documents › récapitulatif › payer (fenêtre de don) › réussi.
- **Attendu** : Lina « Inscrit » côté responsable ; c'est Lina qui a payé (admin › Commandes).

### D6. Relancer, retirer, lien
- [ ] « Renvoyer l'email » › nouvel email reçu ; au 4e clic dans la journée : « Relance déjà envoyée plusieurs fois… ».
- [ ] « Retirer » un participant non réglé › il disparaît de la liste.
- [ ] Modifier un caractère du lien de l'email › page d'erreur (lien invalide).
- [ ] Un participant qui a déjà un compte avec mot de passe › le lien demande de se connecter, puis ouvre son inscription.

### D7. Admin
- [ ] Admin › Participants › Groupes : les deux groupes, responsable, mode, compteurs › fiche d'un groupe : participants et avancement.

---

## Lot E : page vitrine

### E1. Textes
- [ ] Admin › événement › onglet « Page vitrine » : changer le titre, la présentation, le texte « Pourquoi on court », le lieu, le chiffre clé › Enregistrer › « Voir la page publique ».
- **Attendu** : les nouveaux textes sur l'accueil (héro, repères, cause). Vider le titre › le texte par défaut revient.

### E2. Photos
- [ ] Ajouter une photo sans légende › erreur « Décris la photo… ».
- [ ] Ajouter 3 photos avec légende › la 1re dans le cercle « Pourquoi on court », les 2 autres dans « En images ».
- [ ] Changer l'ordre (champ Ordre › OK) › l'ordre change sur l'accueil. Supprimer une photo › elle disparaît.

### E3. Partenaires
- [ ] Ajouter un partenaire avec un lien invalide › erreur ; avec `https://…` › bandeau « Ils nous soutiennent », le logo ouvre le site dans un nouvel onglet.
- [ ] Modifier le nom, vider le lien, changer le logo › OK. Retirer tous les partenaires › le bandeau disparaît.
- [ ] Sur mobile : deux logos par ligne, rien ne passe sous le pied de page.

### E4. Droits
- [ ] Admin de niveau 1 ou 2 : l'onglet est visible en lecture seule, sans formulaires.
- [ ] Événement repassé en brouillon : photos et logos ne s'affichent plus pour le public.

---

## Pour finir

- [ ] `php artisan test` : tout passe.
- [ ] Noter ici les anomalies trouvées (lot, test, ce qui s'est passé) :

| Lot / test | Ce qui s'est passé | Corrigé |
| --- | --- | --- |
|  |  |  |
