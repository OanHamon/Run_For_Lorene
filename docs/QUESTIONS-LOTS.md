# Questions en attente : lots A à E (retours de la réunion de novembre 2026)

Pendant les lots A à E, chaque règle que l'association n'a pas tranchée a reçu une réponse
par défaut, la plus simple possible. Cette liste est à revoir point par point avec l'asso une
fois tous les lots livrés. Pour chaque point : ce qui est codé, et ce qu'il faut confirmer.

## Lot A : courses, retrait, règlement

| # | Sujet | Codé par défaut | À confirmer |
| --- | --- | --- | --- |
| A1 | Dates d'inscription par course | Facultatives, comprises dans la période de l'événement ; vides = celles de l'événement | OK tel quel ? |
| A2 | Règlement « à faire défiler » | Affiché dans le panneau (PDF) ; la case s'active en bas du document, ou après l'avoir ouvert en PDF (accessibilité) | L'ouverture du PDF suffit-elle comme « lu » ? |
| A3 | Retrait des bracelets et t-shirts | Un seul créneau (début, fin) et un lieu, sur l'événement | Plusieurs créneaux (veille et matin même) ? |
| A4 | Autorisation parentale des mineurs | Rien de codé (le spec disait « pas d'autorisation ») | Oui ou non ? Forme (texte accepté en ligne par le parent, document signé) et âges concernés |
| A5 | Textes de confidentialité | Inchangés | Relecture par un juriste avant l'ouverture |

## Lot B : inscription sans compte

| # | Sujet | Codé par défaut | À confirmer |
| --- | --- | --- | --- |
| B1 | Inscrire un enfant ou un proche sans compte | On demande d'abord les coordonnées de qui inscrit (et paie) | OK ? |
| B2 | Email et téléphone d'un enfant | Obligatoires, mais vides = ceux de la personne qui inscrit | OK ? |
| B3 | Adresse | Obligatoire pour chaque participant ; pas de contrôle du format du code postal (étrangers) | OK ? |
| B4 | Retrouver une inscription sans compte | Seulement pendant la visite ; ensuite par l'email (lien « Créer mon mot de passe », valable 7 jours) | Durée du lien suffisante ? |
| B5 | Don seul | Demande toujours un compte (reçu fiscal rattaché) | OK ? |
| B6 | Anti-abus | 10 comptes sans mot de passe au plus par heure et par adresse IP | OK ? (un lycée derrière une même IP pourrait buter) |

## Lot C : t-shirt

| # | Sujet | Codé par défaut | À confirmer |
| --- | --- | --- | --- |
| C1 | Prix | Tarif de l'épreuve 5 € + t-shirt 5 € coché par défaut, affiché « 10 € t-shirt inclus » | Montants exacts, et tarifs enfants |
| C2 | Visuel, tailles, stocks | Réglés dans l'admin | Fournir le visuel, la liste des tailles et les stocks |
| C3 | Stock | Comptent les inscriptions payées ou en cours de paiement (30 min) | OK ? |
| C4 | Changement de taille après paiement | Pas possible en ligne (passer par l'asso) | Faut-il le permettre jusqu'à une date limite (spec : « t-shirt modifiable jusqu'à une date limite ») ? |

## Lot D : groupes

| # | Sujet | Codé par défaut | À confirmer |
| --- | --- | --- | --- |
| D1 | Qui peut créer un groupe | Tout compte connecté, depuis « Mes groupes » ; aucune validation par l'asso | Faut-il une validation (code, accord de l'asso) ? |
| D2 | Mode de paiement | Choisi à la création, non modifiable ensuite | OK ? |
| D3 | Participant mineur | Le responsable met l'email d'un parent ; c'est cette personne qui remplit les documents | OK ? Le responsable (enseignant) peut-il remplir pour l'élève ? |
| D4 | Structure qui paie | Le responsable règle par carte les inscriptions prêtes (documents complets), en une ou plusieurs fois | Faut-il un paiement par virement ou sur facture (mandat administratif des écoles) ? |
| D5 | T-shirt d'un groupe payé par la structure | Choisi par chaque participant, payé par la structure avec l'inscription | OK ? |
| D6 | Don | Pas de don proposé au participant d'un groupe payé par la structure | OK ? |
| D7 | Tarif de groupe | Aucun : chaque inscription au tarif normal de la course | Faut-il un tarif réduit pour les groupes ? |
| D8 | Retirer un participant | Possible pour le responsable tant que l'inscription n'est pas réglée | OK ? |
| D9 | Lien de l'email | Valable 30 jours ; « Renvoyer l'email » 3 fois par jour au plus | OK ? |
| D10 | Justificatif | Nom et logo du groupe sur le billet (écran et PDF) | Faut-il aussi une attestation de groupe (liste des inscrits) pour la structure ? |

## Lot E : page vitrine

| # | Sujet | Codé par défaut | À confirmer |
| --- | --- | --- | --- |
| E1 | Textes modifiables | Titre, présentation, texte « Pourquoi on court », lieu, chiffre clé « L'an dernier » ; vides = textes actuels | Faut-il d'autres textes modifiables (FAQ, infos pratiques, horaires du village) ? |
| E2 | Photos | La première dans le cercle « Pourquoi on court », les suivantes dans la galerie « En images » ; légende obligatoire | Photos à fournir (personnes réelles, lumineuses, droit à l'image des personnes photographiées) |
| E3 | Partenaires | Nom, logo, lien facultatif, ordre ; bandeau « Ils nous soutiennent » | Liste des partenaires, logos et liens ; faut-il des niveaux (partenaire principal, soutien) ? |
| E4 | Duplication d'une édition à l'autre | Textes et partenaires repris, photos non | OK ? |
| E5 | Validation de la page | Réunion avec d'autres membres de l'association prévue | Date, et qui valide les textes définitifs |
| E6 | Règlement | Le PDF publié dans « Textes légaux » | Version définitive du règlement à publier |
