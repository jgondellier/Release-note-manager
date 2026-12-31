# Release Note Manager

Application Symfony 7.4 LTS de production de release notes à partir de Jira, avec maîtrise
complète du wording, deux formats (liste des tickets, fonctionnel) et
publication vers **Confluence Cloud** et **Confluence Server / Data Center** (jusqu'à 4 cibles).

- Connexions Jira / Confluence (Cloud et Server/DC) administrées depuis l'interface, secrets chiffrés.
- Import des tickets **de la seule Fix Version choisie**, pagination Cloud (`nextPageToken`) et Server (`startAt`).
- Regroupement automatique : une section par Epic, puis par étiquette Jira pour les tickets sans Epic, puis par
  type de ticket (table de conversion et correspondances de types administrables) ; par **composant** pour les projets
  qui le demandent.
- Éditeur : sections manuelles, réordonnancement (glisser-déposer), déplacement / ajout / retrait de tickets,
  wording indépendant par format, aperçu immédiat.
- Actualisation depuis Jira **non destructive** (aucun texte éditorial modifié, classements manuels conservés ;
  reclassement des tickets dont l'Epic, l'étiquette ou le composant a changé), avec plan préalable.
- Rendu web soigné + rendu au format de stockage Confluence (macros natives).
- Publication création/mise à jour sans doublon, statut par cible, historique, nouvelles tentatives, verrous.

- **Sans les API Jira et Confluence** (réglage par défaut) : tickets importés par export XML, HTML ou CSV, ou liste collée, release
  notes et PV copiés dans Confluence en un clic. Voir [Utilisation sans API](#0-utilisation-sans-les-api-jira-et-confluence).

---

## Sommaire

0. [Utilisation sans les API Jira et Confluence](#0-utilisation-sans-les-api-jira-et-confluence)
1. [Prérequis](#1-prérequis)
2. [Création de la base MySQL](#2-création-de-la-base-mysql)
3. [Installation des dépendances](#3-installation-des-dépendances)
4. [Configuration de `.env.local`](#4-configuration-de-envlocal)
5. [Clé de chiffrement](#5-clé-de-chiffrement)
6. [Migrations](#6-migrations)
7. [Accès à l'application](#7-accès-à-lapplication)
8. [Démarrage en local](#8-démarrage-en-local)
9. [Serveur web (Apache / EasyPHP)](#9-serveur-web-apache--easyphp)
10. [Jira Cloud](#10-jira-cloud)
11. [Jira Server / Data Center](#11-jira-server--data-center)
12. [Confluence Cloud](#12-confluence-cloud)
13. [Confluence Server / Data Center](#13-confluence-server--data-center)
14. [Test des connexions](#14-test-des-connexions)
15. [Import d'une première release](#15-import-dune-première-release)
16. [Publication et republication](#16-publication-et-republication) (+ PV de recette, mises à jour, [sauvegarde](#16-quater-sauvegarde))
17. [Tests](#17-tests)
18. [Diagnostic](#18-diagnostic)
19. [Proxy d'entreprise](#19-proxy-dentreprise)
20. [Architecture](#20-architecture)
21. [Modèle de données](#21-modèle-de-données)
22. [Sécurité](#22-sécurité)
23. [Limites connues](#23-limites-connues)

---

## 0. Utilisation sans les API Jira et Confluence

Réglage `RNM_ATLASSIAN_API` (`.env`, à surcharger dans `.env.local`) :

| Valeur | Effet |
|---|---|
| `0` (par défaut) | Aucun appel à Jira ni à Confluence. Les écrans qui en dépendent sont masqués : connexions, versions Jira, actualisation, ajout par clé, duplication, publication, validation de configuration, couverture Octane. Leurs réglages restent en base. |
| `1` | Import Jira et publication Confluence automatiques (suite de ce document). L'import par liste et la copie restent disponibles. |

Après un changement : `php bin/console cache:clear`.

### Importer les tickets

*Nouvelle release* › choisir le projet, indiquer la version, puis **déposer un export** de Jira ou **coller une
liste**. *Analyser la liste* montre le regroupement et ce qui est ignoré, sans rien écrire ; *Créer le brouillon*
enregistre. Formats reconnus :

- **export XML de Jira** (*Exporter › XML*, conseillé) : type, statut et sa catégorie, Epic, étiquettes, composants,
  versions, liens et début de la description. Un export limité par Jira est signalé ;
- **export HTML de Jira**, ou page imprimable **enregistrée au format HTML** (un PDF n'est pas lu). Seules les colonnes
  affichées sont lues ; si l'Epic n'y figure que par son nom, il n'est retrouvé que si son ticket est dans l'export ;
- **export CSV de Jira** (*Exporter › CSV*), en français ou en anglais, séparé par « , », « ; » ou tabulation, en UTF-8,
  UTF-16 ou Windows-1252 ; les colonnes répétées (étiquettes, composants) sont réunies ;
- **tableau copié** depuis Jira ou Excel, avec sa ligne d'en-tête. Colonnes utilisées : *Clé*, *Résumé*, *Type*, *Statut*,
  *Catégorie de statut*, *Priorité*, *Résolution*, *Étiquettes*, *Composants*, *Version corrigée*, *Epic Link* (ou
  *Parent key*), *Description* ; les autres sont ignorées ;
- **une ligne par ticket** : `CCS-101 Export des contrats`, ou `CCS-102 ; Bug ; Date erronée ; Terminé`.

Les fichiers Excel (`.xlsx`) ne sont pas lus : exportez en XML, HTML ou CSV, ou copiez les cellules. Les sous-tâches et les doublons
sont ignorés, et signalés. Un export XML ou HTML est converti en tableau dans la zone de texte, où il peut être corrigé
avant la création. Taille : 30 Mo au plus pour un fichier (5 Mo pour la liste), dans la limite de `upload_max_filesize` et
`post_max_size` de `php.ini` (souvent 2 et 8 Mo) ; la limite réelle est affichée sous le champ.

- Le regroupement est celui décrit au § 15 (Epic, étiquette, type, et composant selon le projet). Le titre d'un Epic vient de son ticket ou de la colonne
  *Parent summary* ; sinon sa clé sert de titre, à compléter dans l'éditeur.
- **Statut** : un ticket est terminé si sa catégorie, son statut (*Terminé*, *Fermé*, *Done*…) ou sa résolution le dit.
  Sans statut dans la liste, cochez *Tous ces tickets sont terminés*, sinon la livraison est signalée
  comme non confirmée.
- **Liens vers Jira** : créés avec l'adresse de la connexion Jira du projet, si elle est renseignée. La connexion est
  facultative.

**Mettre à jour les tickets** (éditeur) : même écran pour une release existante. Les nouveaux tickets rejoignent leur
section, les tickets connus sont mis à jour pour les seules colonnes présentes dans la liste. Les textes, le classement,
les tickets retirés et ceux absents de la liste ne changent pas.

### Copier dans Confluence

Dans l'aperçu de la **Liste des tickets** ou du format **Fonctionnel**, **Copier pour Confluence** copie la mise en page
affichée : collez-la (Ctrl+V) dans une page ouverte en modification. **Copier le titre** donne le titre de la page. Le même
bouton de l'éditeur ouvre cet aperçu. Confluence n'accepte pas les blocs web : bandeau, compteurs, cartes et encadrés
sont copiés sous forme de tableaux à fond coloré, sans coins arrondis ni ombres. Selon la version de l'éditeur, Confluence
peut retirer certaines couleurs. Le sommaire est à ajouter avec la macro *Sommaire*.

La **Liste des tickets** a deux présentations, si des tickets ont un composant ; le bouton copie celle qui est affichée :

- **Par catégorie** : le classement de la release.
- **Par composant et liste complète** : un tableau par composant (noms de *Étiquettes et composants*), puis les tickets sans
  composant, puis **Tous les tickets**, avec une colonne *Composants*. Un ticket à plusieurs composants est repris dans le
  tableau de chacun, et une seule fois dans la liste complète. Fonctionne aussi pour les releases existantes.

Ces tableaux sont fixes : Confluence n'a pas de filtre interactif sur un tableau collé (sauf application complémentaire).

Le **PV** garde son écran de copie (titre, contenu, aperçu), dont la mise en page vient des mêmes templates que la
publication automatique (`templates/render/confluence`).

### PV de recette

Le périmètre et les anomalies viennent des tickets de la release (**Reprendre les tickets** pour les rafraîchir).
L'exécution des tests, les anomalies liées et la couverture Octane, lues par l'API, ne sont pas reprises ; celles d'un PV
déjà rempli sont conservées.

## 1. Prérequis

| Composant | Version |
|---|---|
| PHP | **8.2 minimum** (testé en 8.3) |
| Extensions PHP | `ctype`, `iconv`, `json`, `mbstring`, `sodium`, `pdo_mysql`, `intl` (recommandée), `curl` (recommandée), `pdo_sqlite` (tests) |
| Composer | 2.x |
| MySQL | 8.0+ (ou MariaDB 10.4+) |
| Serveur web | Apache 2.4 avec `mod_rewrite` (EasyPHP, WAMP, XAMPP…) ou serveur PHP intégré pour le développement |

Aucune chaîne de build front (Node, Webpack) n'est nécessaire : CSS et JavaScript sont servis tels quels
depuis `public/assets/`.

> **Symfony Flex n'est pas utilisé** : la configuration (`config/`) et les points d'entrée
> (`public/index.php`, `bin/console`) sont fournis complets. Cela évite toute réécriture de fichiers
> par des recettes et fonctionne même lorsque les plugins Composer sont interdits.

## 2. Création de la base MySQL

```sql
CREATE DATABASE release_notes CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'rnm'@'localhost' IDENTIFIED BY 'un_mot_de_passe_solide';
GRANT ALL PRIVILEGES ON release_notes.* TO 'rnm'@'localhost';
FLUSH PRIVILEGES;
```

Sous EasyPHP, ces commandes peuvent être exécutées dans phpMyAdmin (onglet SQL).

## 3. Installation des dépendances

```bash
cd release-note-manager
composer install            # développement (inclut PHPUnit et les fixtures)
composer install --no-dev --optimize-autoloader   # production
```

Le fichier `composer.lock` fourni fige des versions compatibles PHP 8.2 (`config.platform.php = 8.2.0`).

## 4. Configuration de `.env.local`

```bash
cp .env.example .env.local
```

Puis renseigner (voir les commentaires de `.env.example`) :

| Variable | Rôle |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `prod` / `0` en production |
| `APP_SECRET` | secret Symfony (CSRF, sessions) : `php -r "echo bin2hex(random_bytes(32));"` |
| `DATABASE_URL` | `mysql://rnm:MDP@127.0.0.1:3306/release_notes?serverVersion=8.0.32&charset=utf8mb4` |
| `RNM_ATLASSIAN_API` | `0` (défaut) : sans API ; `1` : import et publication automatiques (§ 0) |
| `APP_ENCRYPTION_KEY` | clé de chiffrement des secrets Jira/Confluence |
| `APP_HTTP_PROXY`, `APP_HTTP_NO_PROXY`, `APP_HTTP_CAFILE`, `APP_HTTP_VERIFY_PEER` | réseau sortant (proxy, CA d'entreprise) |
| `APP_HTTP_TIMEOUT`, `APP_HTTP_MAX_DURATION` | délais des appels Jira/Confluence (secondes) |

`.env.local` ne doit **jamais** être versionné (déjà exclu par `.gitignore`). Le fichier `.env` versionné
ne contient aucun secret.

## 5. Clé de chiffrement

```bash
php bin/console app:encryption:generate-key
# APP_ENCRYPTION_KEY=xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx=
```

Copier la ligne dans `.env.local` et **sauvegarder la clé** dans un coffre : sans elle, les tokens
enregistrés sont irrécupérables (il faudrait les ressaisir).

**Rotation de la clé** (tout ou rien, dans une transaction) :

```bash
php bin/console app:encryption:rotate-key --old-key=ANCIENNE --new-key=NOUVELLE --dry-run   # vérification
php bin/console app:encryption:rotate-key --old-key=ANCIENNE --new-key=NOUVELLE
# puis remplacer APP_ENCRYPTION_KEY dans .env.local et : php bin/console cache:clear
```

## 6. Migrations

```bash
php bin/console doctrine:migrations:migrate
php bin/console doctrine:schema:validate      # doit indiquer « in sync »
```

La migration initiale crée les 8 tables principales (les suivantes ajoutent `publication_container` et `acceptance_report`) et insère les correspondances de types par défaut
(Bug → Corrections, Story → Évolutions, Task → Tâches techniques, « * » → Autres changements, ainsi que
les libellés français : Bogue, Récit, Tâche…).

Données de démonstration (développement uniquement, **purge la base**) :

```bash
php bin/console doctrine:fixtures:load
```

Les connexions de démonstration sont **inactives** et pointent vers des domaines `.invalid` : aucun appel
réel n'est possible avec elles. Il n'existe pas d'autre « mode démo » : en usage normal, toutes les données
viennent des vraies API.

## 7. Accès à l'application

Il n'y a **pas d'authentification** (usage local, comme WSUse) : l'application s'ouvre directement sur le
tableau de bord. Toute personne qui atteint l'URL peut donc consulter, modifier et publier les release notes
et utiliser les connexions Jira / Confluence enregistrées (leurs secrets ne sont jamais réaffichés).

- Gardez l'application **sur le poste** : `php -S 127.0.0.1:8000` ou, sous Apache, `Require local`
  (voir § 9). Pour la partager sur le réseau, limitez l'accès aux postes autorisés
  (`Require ip 10.1.2.0/24`…) ou placez-la derrière une authentification du serveur web.
- Les écrans *Mises à jour* et *Sauvegarde* restent réservés au poste lui-même (127.0.0.1), sauf
  `RNM_UPDATE_ALLOW_REMOTE=1`. Ils s'ouvrent avec `localhost`, `127.0.0.1` ou un nom déclaré dans
  `RNM_UPDATE_HOSTS` (`release-notes.local` par défaut, séparés par des virgules) : tout autre nom est refusé,
  pour qu'un site malveillant ouvert sur le poste ne puisse pas les atteindre (« DNS rebinding »).
- Les actions de modification restent protégées contre le CSRF (jeton dans chaque formulaire).

## 8. Démarrage en local

```bash
php -S 127.0.0.1:8000 -t public
```

> Ne pas passer `public/index.php` comme script routeur : les fichiers CSS/JS ne seraient plus servis
> directement.

Ouvrir http://127.0.0.1:8000.

## 9. Serveur web (Apache / EasyPHP)

La racine web **doit** être le dossier `public/` (jamais la racine du projet, qui contient `.env.local`).

**VirtualHost Apache :**

```apache
<VirtualHost *:80>
    ServerName release-notes.local
    DocumentRoot "C:/EasyPHP/eds-www/release-note-manager/public"
    <Directory "C:/EasyPHP/eds-www/release-note-manager/public">
        AllowOverride All
        # Pas d'authentification dans l'application : accès depuis ce poste seulement
        # (ou « Require ip 10.1.2.0/24 » pour les postes autorisés du réseau).
        Require local
        FallbackResource /index.php
    </Directory>
    ErrorLog  "logs/release-notes-error.log"
    CustomLog "logs/release-notes-access.log" common
</VirtualHost>
```

- `public/.htaccess` (fourni) gère la réécriture d'URL : activer `mod_rewrite` (et `mod_headers`
  pour les en-têtes de sécurité).
- EasyPHP : déposer le projet dans `eds-www`, pointer un alias ou un VirtualHost sur `public/`,
  activer `extension=sodium`, `extension=pdo_mysql`, `extension=intl`, `extension=curl` dans `php.ini`.
- Droits d'écriture du serveur web sur `var/` (cache, logs, verrous).
- Production : `APP_ENV=prod`, `APP_DEBUG=0`, puis `php bin/console cache:clear` ; HTTPS fortement
  recommandé (cookie de session `secure` automatique en HTTPS).
- Derrière un reverse proxy : définir `TRUSTED_PROXIES`.

## 10. Jira Cloud

1. Créer un API token : https://id.atlassian.com/manage-profile/security/api-tokens (compte technique recommandé).
2. *Connexions › Nouvelle connexion* : Outil **Jira**, type **Cloud**, URL `https://votre-site.atlassian.net`,
   authentification **Basic**, identifiant = **e-mail** du compte, token = API token.
3. Le compte doit pouvoir parcourir le projet (permission *Browse projects*).

Détails techniques : API REST v3, recherche via `POST /rest/api/3/search/jql` (pagination `nextPageToken`),
descriptions au format ADF converties en texte, Epic détecté via la relation `parent` (hiérarchie unifiée).

## 11. Jira Server / Data Center

1. **Personal Access Token** (Jira 8.14+) : *Profil › Jetons d'accès personnels*, puis connexion de type
   **Server / Data Center**, authentification **Personal Access Token (Bearer)**.
2. Sinon, si l'instance l'autorise : **Basic** avec identifiant + mot de passe.
3. URL de base complète, contexte inclus (ex. `https://jira.interne.local` ou `https://intranet/jira`).
4. **Champ Epic Link** : son identifiant varie selon les instances (`customfield_10100`, `customfield_12001`…).
   Laissez-le vide : il est **détecté et enregistré automatiquement** au premier test de connexion
   (recherche du champ de type `gh-epic-link`). Sinon saisissez-le manuellement.

Chaque instance a sa propre connexion : Finagora et l'autre projet interne peuvent utiliser des méthodes
d'authentification différentes.

## 12. Confluence Cloud

- Connexion **Confluence**, type **Cloud**, URL `https://votre-site.atlassian.net` (le suffixe `/wiki` est
  ajouté automatiquement s'il manque), Basic e-mail + API token.
- API REST v2 (`/wiki/api/v2/pages`). Le compte doit pouvoir créer et modifier des pages dans l'espace.
- Dans le projet : clé d'espace (ex. `CCS`) et, facultatif, l'identifiant numérique de la page parente
  (visible dans l'URL `…/pages/123456/…`).

## 13. Confluence Server / Data Center

- Connexion **Confluence**, type **Server / Data Center**, URL avec contexte (ex.
  `https://wiki.interne.local/confluence`), PAT (Confluence 7.9+) ou Basic.
- API REST v1 (`/rest/api/content`).
- Page parente : paramètre `pageId` de l'URL `viewpage.action?pageId=…`.

## 14. Test des connexions

- Bouton **Tester la connexion** sur chaque connexion (et dans la liste). Le résultat (date, statut,
  message) est conservé et affiché au tableau de bord en cas d'échec.
  - Jira : `/myself` + `/serverInfo` (+ détection Epic Link sur Server/DC).
  - Confluence Cloud : liste des espaces ; Server/DC : utilisateur courant (refus si anonyme) + espaces.
- Sur un projet : **Valider la configuration** contrôle la connexion Jira, l'accès au projet Jira,
  chaque connexion Confluence, l'espace et la page parente.
- En ligne de commande (pratique pour diagnostiquer un proxy) :

```bash
php bin/console app:connection:test        # toutes
php bin/console app:connection:test 3      # une seule
```

## 15. Import d'une première release

1. *Nouvelle release* › choisir le projet.
2. Les versions Jira du projet sont chargées (non livrées d'abord). Les versions ayant déjà une release
   proposent « Ouvrir la release existante ».
3. *Sélectionner* : informations de la version + **aperçu du regroupement** (aucune écriture).
   La JQL utilisée est affichée : `project = "CCS" AND fixVersion = <id> AND issuetype not in subTaskIssueTypes() ORDER BY issuetype ASC, key ASC`
   (**sous-tâches exclues**)
   (l'identifiant de version évite toute ambiguïté ; chaque ticket reçu est en outre contrôlé).
4. *Importer et créer le brouillon*.
5. Éditeur : onglets **Liste des tickets / Fonctionnel**, sections (glisser-déposer ou ↑↓),
   *Modifier le wording* (formulaire à onglets + aperçu immédiat), déplacement de tickets (liste déroulante),
   retrait/réinclusion, ajout par clé, section manuelle.
6. **Actualiser depuis Jira** : un plan est présenté (ajouts, métadonnées, retraits potentiels, sections
   proposées, reclassements) ; rien n'est appliqué avant confirmation. Les titres et textes ne sont jamais
   remplacés ; les tickets retirés restent en place (signalés) sauf si vous cochez explicitement
   « Détacher ».
   Les **sous-tâches** ne sont jamais reprises (ni à l'import, ni à l'actualisation, ni en ajout par clé) ;
   celles importées par une version antérieure sont retirées à la prochaine actualisation.
   **Reclassement** (case cochée par défaut) : si l'Epic, l'étiquette ou le composant d'un ticket a changé dans Jira, le
   ticket rejoint la section correspondante (créée au besoin), à condition qu'il soit encore dans la section où
   le regroupement automatique l'avait placé. Un ticket déplacé à la main n'est jamais déplacé (il est
   seulement signalé). Une section automatique vidée par le reclassement est supprimée si aucun texte n'y a
   été rédigé ; sinon elle est conservée.

### Règles de regroupement

Chaque ticket est rangé dans **une seule** section, selon cette priorité :

1. **Epic** : une section par Epic (titre = résumé de l'Epic).
2. **Étiquette** (`labels` Jira) si le ticket n'a pas d'Epic : une section par étiquette. Le menu
   **Étiquettes et composants** (`/settings/labels`) contient la **table de conversion** mot-clé → phrase lisible :

   | Étiquette | Phrase lisible | Effet |
   |---|---|---|
   | `gestion-client` | Évolutions de la gestion des clients | titre de la section |
   | `release` | *(ignorée)* | ne crée jamais de section |

   - casse ignorée (`Gestion-Client` = `gestion-client`) ; une règle propre à un projet l'emporte sur une
     règle globale ;
   - ticket portant plusieurs étiquettes : les étiquettes **converties** passent d'abord, par *priorité*
     croissante ; à défaut, la première étiquette par ordre alphabétique, avec son nom brut comme titre ;
   - la catégorie (badge) peut être imposée, sinon elle suit le type majoritaire des tickets ;
   - cochez **Ignorer** pour les étiquettes techniques (`release`, `sprint-12`…).
3. **Type de ticket** (menu *Types de tickets*) pour les tickets sans Epic ni étiquette utile.

**Composant Jira** (réglage *Composant Jira* de chaque projet) :

| Réglage | Effet |
|---|---|
| *Non utilisé* (défaut) | les règles ci-dessus, sans changement |
| *Utilisé à défaut d'étiquette* | Epic → étiquette → **composant** → type : une section par composant pour les tickets sans Epic ni étiquette utile |
| *Catégorie principale* | **composant** puis étiquette, avant l'Epic : le composant remplace « Évolutions », « Corrections »… comme grand titre des deux formats ; chaque étiquette y est une section avec son texte (sous-titre du format Fonctionnel, colonne *Sujet* de la liste). Les tickets du composant sans étiquette viennent en premier |

- En *Catégorie principale*, un ticket **sans composant** suit les règles habituelles (Epic, étiquette, type), sous les
  titres habituels, après les composants.
- Les composants se traduisent dans la même table que les étiquettes : *Champ Jira* = **Composant**. Nom lisible, priorité,
  catégorie et *Ignorer* fonctionnent de la même façon ; la priorité donne aussi l'ordre des composants.
- Un ticket portant **plusieurs composants** est rangé avec ceux qui portent exactement les mêmes, sous un titre qui les
  réunit : « Espace client + Traitements de nuit ». L'ordre dans Jira ne compte pas ; un composant *ignoré* n'est pas repris.
  Il n'apparaît donc qu'une fois, et non sous chaque composant.
- La **catégorie principale** d'une section se modifie dans son écran de texte (elle existe aussi pour une section manuelle).
- Export HTML : affichez la colonne *Composants* dans Jira avant d'exporter.

La table s'applique aux **prochains imports et actualisations** : les releases existantes ne sont pas
réorganisées, mais un nouveau ticket portant une étiquette déjà présente rejoint la section existante, même
si son titre a été retouché, et un ticket dont l'étiquette change dans Jira est reclassé à l'actualisation.

Syntaxe des champs de texte : ligne vide = paragraphe, `- ` = puce, `1. ` = liste numérotée,
`**gras**`, `` `code` ``, URL → lien, numéro de ticket (`CCS-123`) → lien vers Jira. Tout le reste est échappé
(aucun HTML saisi n'est interprété). Les numéros de ticket sont reconnus dans tous les textes (sections, réserves,
commentaires de test du PV, « liée à … ») pour les préfixes connus de la release : clé du projet Jira et projets
des tickets, Epics et anomalies importés — « UTF-8 » ou « ISO-9001 » ne deviennent pas des liens.

### Les deux formats

| Format | Contenu |
|---|---|
| **Liste des tickets** | un tableau par catégorie (évolutions, corrections, autres, techniques) : clé, type, résumé, sujet (section) et statut ; priorité et composants s'ils sont renseignés. Puis, s'ils sont saisis, les compléments techniques, risques et validations, et les actions à prévoir. |
| **Fonctionnel** | présentation de la version, puis par catégorie : titre, texte rédigé, impacts métier, liens, et au choix les résumés des tickets sans clé Jira (toujours affichés si aucun texte n'est rédigé). |

- **Catégorie d'un ticket** (liste et compteurs) : celle de son propre type (*Types de tickets*) ; à défaut, celle de sa
  section. Le ticket Epic n'est pas listé, son titre étant le sujet de ses tickets, sauf s'il est seul dans sa section.
- **Ancien format Communication** : supprimé. Ses textes restent en base et sont utilisés par le format Fonctionnel tant
  que le texte fonctionnel est vide. Les pages déjà publiées dans Confluence ne sont ni modifiées ni supprimées.
- **Modifier les templates** : `templates/render/web/it.html.twig` et `functional.html.twig` (aperçu et copie pour
  Confluence), même nom dans `templates/render/confluence` (publication automatique).
- **Charte** : palette du design system Cardif Digital Platform v2.2, police Open Sans, en-tête et pied de page sur chaque
  document (PV compris). Couleurs de l'e-mail et de Confluence : `src/Service/ReleaseNote/Design/DesignSystem.php` et
  `ConfluencePasteConverter.php` ; de l'aperçu : `public/assets/css/release-note.css`. `PreviewPasteConverter.php`
  traduit l'aperçu en tableaux pour la copie.

### Envoi par e-mail

Bouton **✉ E-mail** (éditeur et aperçus) : version de la release note conçue pour les messageries
(mise en page en tableaux et styles en ligne, rendue correctement par Outlook), pour chacun des deux formats.

- **Ouvrir dans Outlook (.eml)** : télécharge un brouillon ; ouvert, Outlook l'affiche comme un **nouveau
  message mis en forme**, objet et destinataires (À / Cc saisis sur l'écran) déjà remplis, prêt à envoyer.
  Fonctionne avec Outlook « classique » ; le nouvel Outlook et Outlook Web ouvrent le fichier en lecture :
  utilisez alors la copie.
- **Copier le message mis en forme** : copie le HTML dans le presse-papiers ; collez (Ctrl+V) dans un nouveau
  message, la mise en forme est conservée.
- **Messagerie par défaut** : lien `mailto:` en texte simple (tronqué au-delà de 1 500 caractères).

Si la release est publiée, un lien « Consulter la version complète dans Confluence » termine le message.

## 16. Publication et republication

1. **Publier…** : matrice des 4 cibles (2 formats × 2 instances). Les cibles non configurées ou
   désactivées sont grisées. Indications « Jamais publiée », « À jour », « Modifiée depuis la publication ».
2. **Vérifier avant publication** : tableau de confirmation (release, format, destination, espace,
   titre de page, résultat attendu : création ou mise à jour de la page n°…, version n → n+1).
3. **Publier maintenant** : chaque cible est traitée indépendamment ; résultat affiché par cible.
4. **Historique** : statut par cible, lien vers la page, version, nombre de tentatives, journal détaillé,
   boutons **Réessayer** (échec) / **Republier**.

**Arborescence Confluence** (identique sur Cloud et Server/DC) : sur chaque instance, les versions sont
classées par **année de mise en production** sous la page parente du projet (ou à la racine de l'espace) ;
une page de regroupement par release contient les release notes et le PV :

```
Page parente du projet (facultative)
├── CCS — 2026                           ← page d'année, créée à la 1re publication de l'année
│   ├── CCS 2.4.0 — Release notes        ← page de regroupement, liste ses sous-pages (macro « children »)
│   │   ├── CCS 2.4.0 — Release note IT
│   │   ├── CCS 2.4.0 — Release note fonctionnelle
│   │   ├── CCS 2.4.0 — Nouveautés
│   │   └── CCS 2.4.0 — PV de recette    (si pas de page parente dédiée aux PV)
│   └── CCS 2.5.0 — Release notes
└── CCS — 2027
    └── …

Page parente dédiée aux PV (facultative)
└── CCS — PV de recette 2026
    └── CCS 2.4.0 — PV de recette
```

- **Année** : date de MEP de la release, à défaut date de livraison de la version Jira, à défaut date de
  création de la release. Pour un PV sous la page parente dédiée : date de MEP du PV.
- **Page d'année** : titre `<Projet> — <Année>` (`<Projet> — PV de recette <Année>` sous la page dédiée aux PV),
  unique dans l'espace. Une page de ce titre déjà présente est réutilisée avec **son contenu** (vous pouvez
  l'enrichir) ; sinon elle est créée.
- **Changement de page parente** (*Projets › Modifier*) : à la prochaine publication d'une release, sa page
  d'année est **déplacée** sous la nouvelle page parente, avec toutes ses sous-pages (versions, release notes,
  PV) et sans modifier son contenu. Republiez une release par année concernée.
- Les pages publiées avant ce classement, ou dont l'année de MEP change, sont **déplacées** sous la bonne page
  d'année à leur prochaine publication (aucun doublon).

La page de regroupement est mémorisée par release et par instance, et n'est republiée que si son contenu
change. Les pages publiées avant cette organisation sont déplacées sous elle à leur prochaine republication.
Une page parente est utilisée plutôt qu'un « dossier » Confluence, qui n'existe que sur Cloud.

Règles anti-doublon : identifiant de page mémorisé par (release, format, cible) ; si la page a été supprimée,
recherche d'une page de même titre dans l'espace ; création seulement en dernier recours ; conflit de version
(409) → relecture et nouvelle tentative. Titre de page stable : `<Projet> <Version> — <Format>`.
Verrou par cible + statut « en cours » contre les publications concurrentes.

Statut de la release : **Publiée** quand toutes les cibles configurées ont été publiées avec succès,
**Partiellement publiée** sinon (au moins une).

Une release publiée ne peut être supprimée qu'en ressaisissant le nom de la version ; les pages Confluence
ne sont jamais supprimées par l'application. L'archivage (lecture seule) est préférable.

## 16 bis. PV de recette

Depuis l'éditeur d'une release : **PV de recette** (procès-verbal de tests système de la version).

1. **Créer le PV** : il est prérempli avec le **dernier PV du même projet** (titre du document, code,
   responsables, phases et environnements sans leurs dates, textes, préfixe, signataires), la version
   (« Projet - v X.Y.Z ») et la date de mise en production de la release, puis les données Jira sont lues.
2. **Données Jira** (instantané, rafraîchi par *Actualiser depuis Jira*, sans toucher aux textes saisis) :
   - **2.2 Périmètre** : tickets de la Fix Version hors Epics, sous-tâches et anomalies ;
   - **2.2.1 Exécution des tests** : commentaires de ces tickets commençant par le préfixe configuré
     (`TEST :` par défaut ; casse et espaces autour du « : » ignorés, `*TEST :*` accepté), préfixe retiré,
     regroupés par ticket (titre = clé + résumé), avec auteur et date ;
   - **2.2.2 Anomalies** : tickets de la version dont le type est rattaché à la catégorie « Correction »
     (*Types de tickets*), **plus les anomalies liées** (liens Jira : « bloque », « est lié à »…) aux fiches
     du périmètre, même sans la Fix Version (relues dans Jira, sans doublon). Elles sont présentées en deux
     tableaux, **non terminées** puis **terminées**, avec leur origine (« Version » ou « Liée à FIN-101
     (est bloqué par) »). Un commentaire libre complète la synthèse calculée.
   - **Couverture de tests Octane** (si activée dans le projet) : pour chaque fiche du périmètre, nombre de
     tests liés dans Octane (lien vers l'onglet Tests) et résultats des derniers passages (Passed, Failed,
     Requires Attention, Planned, Skipped, sans passage), plus un total. Les données sont lues via l'API de
     l'extension Jira « Core Software Delivery Platform » (`/rest/octane-coverage/1.0/coverage`, celle de
     l'encart « test coverage »), avec la connexion Jira du projet : aucune clé Octane n'est nécessaire.
     L'espace Octane est découvert automatiquement comme dans l'encart ; s'il y en a plusieurs, renseignez
     `workspace-config-id` et `workspace-id` dans le projet (valeurs visibles dans l'appel de l'encart, onglet
     Réseau du navigateur). Une indisponibilité de l'extension est signalée sans bloquer l'actualisation.
     Code couleur par fiche : rouge « En échec » (au moins un Failed), orange « À surveiller » (Requires
     Attention, Skipped, Planned ou test sans passage), vert « Conforme » (tous Passed), gris « Non couvert »
     (pas de test / pas d'entité Octane) — cellule surlignée dans Confluence. Le résumé présente une ligne par
     type de résultat (nombre et %), « Sans passage », le total et la répartition des fiches par couleur.
   - **Réserves par défaut** : liste des anomalies non terminées, mise à jour à chaque actualisation tant
     que vous n'avez pas modifié ce texte (un texte modifié n'est jamais remplacé).
   L'écran signale les fiches du périmètre sans commentaire de test.
3. **Compléter** : identification, responsables (un par ligne), déroulement (phases avec dates prévues /
   réelles — vides = « N/A » —, environnements, commentaires), hors périmètre, décision (acceptée sans
   réserve / avec réserves / refusée), réserves, commentaires, signatures, statut Brouillon / Définitif.
   Un PV définitif exige une décision ; « avec réserves » exige le texte des réserves.
4. **Publier** : le PV apparaît comme format « PV de recette » dans l'écran de publication (Cloud et/ou
   Server). Sa page « <Projet> <Version> — PV de recette » est rangée sous la page de regroupement de la
   version, avec les release notes, **ou** sous la page d'année « <Projet> — PV de recette <Année> » de la
   **page parente dédiée aux PV** si elle est renseignée
   dans le projet (*Projets › Modifier*, un identifiant pour Cloud et un pour Server/DC). Changer ce réglage
   déplace la page à la prochaine republication. Republication = mise à jour de la même page. Le PV n'intervient pas
   dans le statut « Publiée » des release notes.

## 16 ter. Mises à jour de l'application

Menu **Administration › Mises à jour** (comme dans WSUse) : met à jour **cette installation** sans `git` :

1. téléchargement de l'archive zip du dépôt (branche, tag ou commit) depuis GitHub, GitLab, Bitbucket ou une URL ;
2. copie dans le dossier de l'application, **sans toucher** aux fichiers protégés (`.env.local`, `var/`,
   `vendor/`, `.git/`…) ; seuls les fichiers modifiés sont réécrits, les fichiers retirés du dépôt sont
   supprimés, et les fichiers remplacés sont sauvegardés dans `var/local-updates/backups` ;
3. lancement des commandes : `composer install`, `doctrine:migrations:migrate`, `cache:clear` (modifiables
   dans *Paramètres*).

Le journal s'affiche en direct (processus séparé) et l'historique est conservé. Une **simulation** liste les
fichiers qui changeraient sans rien écrire ni lancer. En ligne de commande : `php bin/console app:local-update`
(`--ref=v1.2`, `--dry-run`, `--no-deploy`, `--no-commands`).

**Dépôt privé** : laissez `env:GITHUB_TOKEN` dans le champ *Jeton* des paramètres et ajoutez dans `.env.local` :

```dotenv
GITHUB_TOKEN=github_pat_xxx          # jeton GitHub, droit « Contents: read » sur le dépôt
RNM_UPDATE_PHP_BINARY=C:/EasyPHP/eds-binaries/php/php829vs16x64/php.exe   # sous EasyPHP / Apache
```

L'écran n'est accessible **que depuis le poste lui-même** (127.0.0.1), car il lance des commandes sur ce poste
(`RNM_UPDATE_ALLOW_REMOTE=1` pour lever la restriction, déconseillé). Avec un VirtualHost d'un autre nom que `release-notes.local`,
déclarez ce nom dans `RNM_UPDATE_HOSTS` (`.env.local`). Autres réglages : variables
`RNM_UPDATE_*` commentées dans `.env` (proxy, certificat d'entreprise, Composer, délais).

Si le journal reste « En attente » : vérifiez `RNM_UPDATE_PHP_BINARY` et `var/local-updates/worker.log`, ou
passez `RNM_UPDATE_BACKGROUND=0`. Si Composer échoue depuis Apache faute de dossier utilisateur, ajoutez
`COMPOSER_HOME=C:/Users/<vous>/AppData/Roaming/Composer` dans les variables d'environnement des paramètres.

Première mise en place (une seule fois, à la main) : `git pull`, `composer install`,
`php bin/console doctrine:migrations:migrate`, `php bin/console cache:clear` ; ensuite tout passe par l'écran.

## 16 quater. Sauvegarde

Menu **Administration › Sauvegarde** (comme dans WSUse) : crée une archive
`rnm_sauvegarde_AAAAMMJJ_HHMMSS.zip` dans un répertoire choisi (chemin absolu, local ou partage réseau ;
interdits : `public/` et `var/cache/` de l'application). L'archive contient :

- la base : script SQL (`database/release_notes.sql`) pour MySQL / MariaDB, copie du fichier pour SQLite ;
- les fichiers et dossiers listés dans les paramètres (par défaut `.env.local`, qui porte `APP_ENCRYPTION_KEY`) :
  relatifs au dossier de l'application ou absolus, `*` accepté, `#` pour commenter ;
- un `manifest.json` (date, format de la base, contenu, avertissements).

Les sauvegardes au-delà du nombre conservé sont supprimées (seulement les `rnm_sauvegarde_*.zip`). Elles
sont listées et téléchargeables depuis l'écran, accessible **depuis le poste seulement** (comme les mises à
jour, `RNM_UPDATE_ALLOW_REMOTE`). L'archive contient les secrets : choisissez un répertoire protégé.

Sauvegarde planifiée (planificateur de tâches Windows) :

```bash
php bin/console app:backup
php bin/console app:backup --destination=D:/Sauvegardes/ReleaseNoteManager
```

Restauration : arrêter Apache, extraire l'archive, exécuter `database/release_notes.sql`
(`mysql -u rnm -p release_notes < release_notes.sql`), recopier `fichiers/` dans le dossier de l'application
(`externe/` : fichiers hors de l'application), puis `php bin/console doctrine:migrations:migrate -n` et
`php bin/console cache:clear`.

## 17. Tests

```bash
composer install                       # dépendances de dev incluses
php vendor/bin/phpunit                 # 128 tests (unitaires, intégration, fonctionnels, mises à jour, sauvegarde)
php vendor/bin/phpunit --testsuite unit
php vendor/bin/phpunit --testsuite integration
php vendor/bin/phpunit --testsuite functional
composer lint                          # lint:container, lint:twig, lint:yaml, schema:validate
```

Les tests utilisent une base **SQLite** isolée (`var/test.db`, extension `pdo_sqlite`) et un
**MockHttpClient** (`tests/Support/FakeAtlassianServer.php`) : aucune instance Jira/Confluence réelle
n'est contactée.

Couverture fonctionnelle : accès direct sans connexion, protection CSRF, accès local seulement aux écrans
Mises à jour et Sauvegarde, validation des formulaires, chiffrement/déchiffrement, regroupement par Epic, par étiquette (conversion, priorité, étiquettes ignorées) et par type, respect de
la Fix Version (JQL + filtrage défensif), pagination Cloud et Server, absence de doublons à l'import et à
l'actualisation, actualisation sans perte de wording ni de classement, rendu des deux formats (et XHTML
Confluence bien formé), création / mise à jour de pages Cloud et Server, conflit de version, isolation des
erreurs entre cibles, nouvelles tentatives, parcours complet de l'éditeur via HTTP.

## 18. Diagnostic

| Symptôme | Piste |
|---|---|
| « Authentification refusée (401) » | e-mail + API token (Cloud) ; type Bearer vs Basic (Server) ; token expiré |
| « CAPTCHA » | se connecter une fois au navigateur avec le compte, ou utiliser un PAT |
| « Réponse HTML inattendue » | URL de base incorrecte (contexte `/jira`, `/confluence` manquant) ou page SSO/proxy |
| « Serveur injoignable » / délai dépassé | DNS, proxy (`APP_HTTP_PROXY`), certificats (`APP_HTTP_CAFILE`), `APP_HTTP_TIMEOUT` |
| « Secret illisible » | `APP_ENCRYPTION_KEY` modifiée sans rotation : ressaisir le token ou restaurer la clé |
| Tickets sans Epic sur Server | champ Epic Link absent : relancer le test de connexion ou le saisir |
| Publication en échec 403 | droits de création/modification de pages dans l'espace |
| Publication « déjà en cours » | une autre publication tourne ; sinon le statut est libéré après 10 min |

Journaux : `var/log/prod.log` (erreurs), `var/log/integration.log` (appels Jira/Confluence : connexion,
méthode, chemin, statut HTTP, durée — **jamais** d'en-têtes ni de secrets).

Autres commandes utiles : `php bin/console debug:router`, `php bin/console doctrine:migrations:status`,
`php bin/console about`.

### Appels Jira

Chaque appel est tracé (méthode, chemin, statut, durée) dans le journal d'intégration (`var/log`).
Volume pour une version de *N* tickets :

| Action | Appels |
|---|---|
| Aperçu d'import ou d'actualisation | 1 (versions) + ⌈N/100⌉ (recherche) + 1 par lot de 50 Epics dont le titre manque |
| Confirmation de l'import / de l'actualisation | **0** si l'aperçu a moins de 15 min (données affichées réutilisées), sinon comme l'aperçu |
| Actualisation du PV de recette | versions + recherche (**commentaires inclus**) + 1 par lot de 50 anomalies liées ; un appel de commentaires seulement pour un ticket dont Jira tronque les commentaires |
| Couverture Octane | 1 par fiche (API de l'extension), la 1re seule puis **6 en parallèle** ; arrêt immédiat si l'extension est absente |

Tickets sortis de la version (retirés, devenus sous-tâches, supprimés) : relus par lots de 50 ; si Jira refuse
un lot parce qu'une clé n'existe plus, les clés citées dans l'erreur sont retirées et le lot est rejoué (pas
d'appel ticket par ticket). Cette relecture fait partie des données réutilisées à la confirmation.

**Limitation de débit (429)** : la requête est rejouée après le délai demandé par Jira/Confluence (en-tête
`Retry-After`, sinon 2, 4, 8, 16 s), au plus 4 fois et 60 s d'attente cumulée ; au-delà, l'erreur est affichée.
Chaque attente est tracée dans le journal d'intégration (`rate_limited`).

La réutilisation entre aperçu et confirmation garantit aussi que ce qui est appliqué est exactement ce qui a été
affiché. Elle utilise le pool de cache `cache.jira_snapshot` (fichiers sous `var/cache`, 15 min, usage unique).

## 19. Proxy d'entreprise

```dotenv
APP_HTTP_PROXY=http://utilisateur:motdepasse@proxy.entreprise.local:8080
APP_HTTP_NO_PROXY=jira.interne.local,.corp.local,localhost
APP_HTTP_CAFILE=C:/certs/ca-entreprise.pem      # si le proxy inspecte le TLS
APP_HTTP_VERIFY_PEER=1
```

- Typiquement : instances Cloud via le proxy, instances internes en `NO_PROXY`.
- Si `APP_HTTP_PROXY` est vide, les variables système `HTTPS_PROXY` / `NO_PROXY` sont utilisées par HttpClient.
- Encodez les caractères spéciaux de l'identifiant proxy (`@` → `%40`).
- Désactiver la vérification TLS (`APP_HTTP_VERIFY_PEER=0`) uniquement pour un diagnostic ponctuel.
- Vérification : `php bin/console app:connection:test` affiche la configuration réseau effective (sans
  identifiants de proxy).

## 20. Architecture

```
src/
├── Command/               commandes console (clé, rotation, test de connexion, mise à jour, sauvegarde)
├── Controller/            contrôleurs minces (délèguent aux services)
├── DataFixtures/          données de démonstration (dev)
├── Entity/                entités Doctrine
├── Enum/                  statuts et types (enums PHP)
├── Form/                  formulaires Symfony
├── Repository/            requêtes Doctrine
├── Twig/                  filtres rn_text / rn_inline, fonction rn_links
└── Service/
    ├── Http/              AtlassianApiClient (auth, erreurs, proxy), HttpClientOptionsProvider
    ├── Security/          SecretEncryptionService
    ├── Jira/              JiraConnectionTester, JiraVersionService, JiraIssueService,
    │                      JiraEpicResolver, JiraIssueNormalizer, JiraJqlBuilder, AdfTextExtractor
    ├── Confluence/        ConfluenceConnectionTester, ConfluencePagePublisher,
    │                      ConfluenceCloudApi (v2), ConfluenceServerApi (v1), ConfluenceApiResolver
    ├── ReleaseNote/       ReleaseImportService, ReleaseRefreshService, ReleaseSectionService,
    │                      ReleaseDuplicationService, SectionBuilder, IssueTypeMappingResolver,
    │                      JiraTicketMapper, ReleaseNoteViewBuilder, ReleaseNoteRenderer,
    │                      TextFormatter, LinkListParser
    ├── TicketList/        TicketListParser (CSV, liste collée), JiraExportConverter (XML, HTML), TicketListImportService
    ├── Publication/       PublicationService
    ├── ConnectionTestService.php
    └── ProjectConfigurationChecker.php
templates/
├── base.html.twig, _components/ (macros UI), form/ (thème)
├── dashboard/ project/ connection/ issue_type_mapping/ release/ release_section/ ticket/ publication/ security/
└── render/web/ (aperçu HTML) et render/confluence/ (format de stockage)
public/assets/css/ (app.css, release-note.css) et public/assets/js/app.js
```

**Rendu** : un même modèle de vue (`ReleaseNoteViewBuilder`) alimente deux jeux de templates. L'aperçu web
utilise du CSS ; le rendu Confluence n'utilise que du XHTML et des macros natives (`panel`, `info`, `note`,
`warning`, `tip`, `status`, `toc`), identiques sur Cloud et Server/DC, car Confluence ignore les styles
navigateur. Le XHTML est validé (bien formé) avant envoi.

**Principales routes** (`php bin/console debug:router` pour la liste complète, 50 routes) :

| Route | Rôle |
|---|---|
| `GET /` | tableau de bord |
| `/projects…`, `/connections…`, `/settings/issue-types…` | administration (CRUD, test, validation, activation) |
| `GET /releases/new` → `/releases/new/{projet}` → `/releases/new/{projet}/{version}` | création en 3 étapes |
| `GET\|POST /releases/import/{projet}`, `/releases/{id}/import` | création et mise à jour par liste de tickets |
| `GET /releases/{id}/confluence/{format}` | copie pour Confluence |
| `GET /releases/{id}` | éditeur |
| `GET|POST /releases/{id}/refresh` | plan puis application de l'actualisation |
| `GET /releases/{id}/preview/{it|functional}[/storage]` | aperçus |
| `/sections/{id}/…`, `/tickets/{id}/…` | édition, déplacement, réordonnancement |
| `GET /releases/{id}/publish`, `POST …/confirm`, `POST …/execute` | publication |
| `GET /releases/{id}/publications`, `POST /publications/{id}/retry` | historique, nouvelle tentative |
| `POST /releases/{id}/archive|unarchive`, `GET|POST …/delete`, `…/duplicate` | cycle de vie |

Aucune authentification (voir § 7) ; toutes les actions de modification sont en POST
avec jeton CSRF.

## 21. Modèle de données

```mermaid
erDiagram
    EXTERNAL_CONNECTION ||--o{ PROJECT : "jira / confluence cloud / confluence server"
    PROJECT ||--o{ RELEASE_NOTE : contient
    PROJECT ||--o{ ISSUE_TYPE_MAPPING : "règles spécifiques (optionnel)"
    PROJECT ||--o{ LABEL_MAPPING : "conversions spécifiques (optionnel)"
    RELEASE_NOTE ||--o{ RELEASE_SECTION : contient
    RELEASE_NOTE ||--o{ JIRA_TICKET : importe
    RELEASE_SECTION ||--o{ JIRA_TICKET : regroupe
    RELEASE_NOTE ||--o{ PUBLICATION : "format x cible"
    RELEASE_NOTE ||--o{ PUBLICATION_CONTAINER : "page de regroupement par cible"
    RELEASE_NOTE ||--o| ACCEPTANCE_REPORT : "PV de recette"
    PUBLICATION ||--o{ PUBLICATION_ATTEMPT : historise

    EXTERNAL_CONNECTION {
        int id PK
        string name UK
        string provider "jira | confluence"
        string deployment_type "cloud | server"
        string base_url
        string authentication_type "basic | bearer"
        string username
        text encrypted_secret "libsodium, jamais en clair"
        string jira_epic_link_field
        bool active
        datetime last_tested_at
        string last_test_status
    }
    PROJECT {
        int id PK
        string code UK
        string name
        int jira_connection_id FK
        string jira_project_key
        int confluence_cloud_connection_id FK
        string confluence_cloud_space_key
        string confluence_cloud_parent_page_id
        int confluence_server_connection_id FK
        string confluence_server_space_key
        string confluence_server_parent_page_id
    }
    RELEASE_NOTE {
        int id PK
        int project_id FK
        string jira_version_id "UK avec project_id"
        string jira_version_name
        string title
        date release_date
        string status
        text it_intro
        text functional_intro
        text communication_intro
    }
    RELEASE_SECTION {
        int id PK
        int release_id FK
        string source_type "epic | issue_type | manual"
        string source_key
        string title
        text it_content
        text functional_content
        text communication_content
        text impact
        text action_required
        bool visible_it
        bool visible_functional
        bool visible_communication
        int position
    }
    JIRA_TICKET {
        int id PK
        int release_id FK
        int section_id FK "SET NULL"
        string jira_issue_id "UK avec release_id"
        string jira_key "UK avec release_id"
        string issue_type
        string summary
        string status
        string epic_key
        json components
        json labels
        json fix_versions
        json raw_data
        string sync_state
        bool excluded
        int position
    }
    PUBLICATION {
        int id PK
        int release_id FK
        string format "UK release+format+target"
        string target
        string status
        string confluence_page_id
        string confluence_page_url
        int confluence_page_version
        string content_hash
        string error_message
        int attempt_count
        datetime published_at
    }
    PUBLICATION_ATTEMPT {
        int id PK
        int publication_id FK
        string status
        string action
        string message
        int page_version
        datetime created_at
    }
    PUBLICATION_CONTAINER {
        int id PK
        int release_id FK "UK avec target"
        string target "cloud | server"
        string confluence_page_id
        string confluence_page_url
        string page_title
        int confluence_page_version
        string content_hash
    }
    ACCEPTANCE_REPORT {
        int id PK
        int release_id FK "UK"
        string document_title
        string document_status "draft | final"
        string application_name
        string code
        string version_label
        date mep_date
        json phases
        string test_comment_prefix
        string decision
        json jira_snapshot "périmètre, tests, anomalies"
    }
    LABEL_MAPPING {
        int id PK
        int project_id FK "NULL = global"
        string label "unique par projet"
        string title "phrase lisible"
        string category "NULL = automatique"
        bool ignored
        int position
    }
    ISSUE_TYPE_MAPPING {
        int id PK
        int project_id FK "NULL = global"
        string jira_issue_type "* = défaut"
        string section_title
        string category
        int position
    }
```

Correspondance avec le cahier des charges :

- `Connection` → table `external_connection` (nom évitant la confusion avec la connexion DBAL) ; `type` →
  `deployment_type`, `provider` → `provider`.
- `Release` → table `release_note` (`RELEASE` est un mot réservé MySQL).
- Les variantes éditoriales des sections sont des colonnes dédiées (titres/contenus IT, fonctionnel,
  communication, impact, action, risques, validations, audience, liens) ; les données de diagnostic Jira
  sont un sous-ensemble non sensible en JSON (`raw_data`).
- Contraintes : unicité (projet, version Jira) ; (release, clé Jira) et (release, id Jira) ; (release, format,
  cible) ; (projet, type Jira) ; nom de connexion ; code projet. Suppression d'une release → cascade sur
  sections, tickets, publications et historique ; suppression d'une connexion utilisée → refusée (RESTRICT) ;
  l'application propose la désactivation, pas la suppression.
- Toutes les tables portent `created_at` / `updated_at` (sauf l'historique, immuable : `created_at`).

## 22. Sécurité

- Pas d'authentification : l'accès se limite au niveau du serveur web (`Require local` ou liste d'IP, § 7 et
  § 9) ; écrans Mises à jour et Sauvegarde réservés à 127.0.0.1 (`LocalOnlyListener`).
- Cookie de session `HttpOnly`, `SameSite=Lax`, `Secure` en HTTPS.
- CSRF sur tous les formulaires et toutes les actions POST ; actions de modification uniquement en POST.
- Requêtes Doctrine paramétrées ; JQL construite avec échappement et identifiants numériques ; clés Jira
  validées par expression régulière.
- Twig en échappement automatique ; texte éditorial échappé avant la conversion de syntaxe légère ; liens
  limités à `http(s)`.
- Secrets chiffrés (XSalsa20-Poly1305, libsodium) avec une clé externe ; jamais réaffichés (champ
  toujours vide) ; jamais journalisés ; masqués (`***`) s'ils apparaissent dans un message d'erreur d'API.
- En-têtes `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` (Apache, `.htaccess`) ;
  `noindex` sur toutes les pages.

## 23. Limites connues

- Les pages Confluence modifiées à la main sont **écrasées** à la republication (un avertissement figure en
  pied de page publiée).
- Après un changement de page parente, seules les pages d'année des releases republiées sont déplacées : les
  années sans republication restent à l'ancien emplacement.
- La publication est synchrone (4 cibles maximum, délais bornés par `APP_HTTP_MAX_DURATION`) ; pas de file
  d'attente asynchrone.
- Verrous de publication sur fichiers locaux (`var/lock`) : adaptés à un seul serveur web ; en
  multi-serveurs, configurer un store partagé (`framework.lock`).
- Pas de comptes utilisateurs : pas de traçabilité par utilisateur.
- Les liens vers Jira sont des liens hypertexte simples (pas de macro Jira, qui exigerait un *application
  link* configuré entre Confluence et Jira).
- Doctrine ORM 3.7 émet des avis de dépréciation (directions de tri en chaîne, à remplacer par l'enum
  `SortDirection` de PHP 8.5 en vue d'ORM 4) : sans effet fonctionnel.
- La recherche Jira est plafonnée à 5 000 tickets par version (sécurité).
- Non vérifié contre de vraies instances Jira/Confluence : les intégrations sont testées sur des réponses
  simulées conformes aux API documentées ; un test sur vos instances (bouton *Tester la connexion*,
  *Valider la configuration*, puis une publication dans un espace de test) est indispensable avant usage.
