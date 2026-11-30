# EZ Migrate

Extension WordPress libre (GPL) pour migrer un site d'un serveur à l'autre : **push / pull** de la base de données, de la médiathèque, des thèmes et des extensions entre deux WordPress, avec un **rechercher / remplacer compatible avec les données sérialisées**. Export, import SQL et WP-CLI inclus.

Une alternative libre et indépendante aux extensions de migration commerciales (voir `NOTICE.md`).

## Téléchargement

**[⬇ Télécharger ez-migrate.zip (version 0.2.1)](https://github.com/Prof-Inter-Web/ez-migrate/raw/main/dist/ez-migrate.zip)**

Dans WordPress : *Extensions → Ajouter → Téléverser une extension*, choisir le fichier, puis *Activer*. À faire sur **les deux sites**.

## Captures d'écran

**Choisir l'action** : six actions regroupées par effet.

![Choix de l'action](docs/screenshots/1-actions.png)

**Configurer** : chaque panneau se replie et affiche un résumé ; les remplacements standards (URL et chemins) sont calculés automatiquement, les remplacements personnalisés acceptent les expressions régulières (`.*`) et la casse (`Aa`).

![Options de base de données](docs/screenshots/2-database.png)

| Vue repliée, prête à lancer | Rechercher / remplacer |
|---|---|
| ![Résumé](docs/screenshots/3-summary.png) | ![Rechercher et remplacer](docs/screenshots/7-find-replace.png) |

**Suivre** : une barre par étape, pause, annulation, récapitulatif final.

| En cours | Terminé |
|---|---|
| ![En cours](docs/screenshots/5-running.png) | ![Terminé](docs/screenshots/6-done.png) |

| Profils enregistrés | Sauvegardes (téléchargement, restauration) |
|---|---|
| ![Profils](docs/screenshots/8-profiles.png) | ![Sauvegardes](docs/screenshots/9-backups.png) |

| Confirmation avant écrasement | Réglages et permissions |
|---|---|
| ![Confirmation](docs/screenshots/4-confirm.png) | ![Réglages](docs/screenshots/10-settings.png) |

## Fonctions

| | |
|---|---|
| **Push / Pull** | Remplace la base d'un site distant par celle-ci, ou l'inverse. Les tables sont importées dans des copies temporaires (`_ezmtmp_*`), puis basculées d'un seul `RENAME TABLE` à la fin : le site de destination reste intact si la migration échoue ou est annulée. |
| **Rechercher / remplacer** | URL et chemins des deux sites pré-remplis. Les données sérialisées PHP sont réécrites jeton par jeton (jamais `unserialize()`), donc les objets de classes inconnues, les références et les enums sont préservés. Les URL échappées en JSON (`http:\/\/…`) sont aussi remplacées. Expressions régulières possibles. Pas de double remplacement quand la nouvelle URL contient l'ancienne. |
| **Préfixes différents** | `wp_` → `wpb_` : tables renommées, clés `wp_capabilities`, `wp_user_roles`… corrigées. |
| **Médias, thèmes, extensions** | Seuls les fichiers nouveaux ou modifiés (taille / date) sont copiés, par morceaux (gros fichiers OK). Option pour supprimer sur la destination les fichiers absents de la source. MU-plugins et autres fichiers de `wp-content` en option. L'extension ne se copie et ne se supprime jamais elle-même. |
| **Export / Import** | Export `.sql` ou `.sql.gz` lisible par `mysql`. Import de nos exports (URL remplacées automatiquement grâce à l'en-tête) ou de n'importe quel `mysqldump`. |
| **Sauvegardes** | Action « Back up database », ou sauvegarde automatique avant un pull, un import ou un rechercher/remplacer. Onglet *Backups* : télécharger, restaurer en un clic, supprimer. |
| **Profils** | Enregistrer une migration (« Pull de la prod », « Push vers staging »…) et la relancer en un clic, ou avec `wp ez-migrate profile "<nom>"`. |
| **Types de contenu** | Ne migrer que certains types de contenu (articles, pages, produits…), métadonnées comprises. |
| **Suivi** | Progression par étape (tables, médias, thèmes, extensions), pause / reprise, annulation sans dégât, récapitulatif final. |
| **Options** | Exclure transients, révisions, spams ; remplacer ou non les GUID ; conserver les extensions actives ou la visibilité moteurs de recherche de la destination. |
| **Compatibilité** | MySQL, MariaDB, et SQLite (WordPress Playground). |
| **Langues** | Interface en anglais et en français (affichée selon la langue de WordPress). Fichier `languages/ez-migrate.pot` fourni pour d’autres traductions. |
| **WP-CLI** | `wp ez-migrate push|pull|export|import|find-replace|backup|profiles|profile|settings` |

## Installation

1. Installer [ez-migrate.zip](https://github.com/Prof-Inter-Web/ez-migrate/raw/main/dist/ez-migrate.zip) sur **les deux sites** (ou copier le dossier dans `wp-content/plugins/ez-migrate`), puis activer.
2. Sur le site qui sera contacté : **Outils → EZ Migrate → Settings**, cocher *Allow push* et/ou *Allow pull*, copier les *Connection info*.
3. Sur l'autre site : onglet *Migrate*, choisir Push ou Pull, coller les infos de connexion, ajuster, lancer.

## WP-CLI

```bash
# Sur le site distant
wp ez-migrate settings --allow-push=on --allow-pull=on   # affiche aussi l'URL et la clé

# Sur le site local
wp ez-migrate push https://staging.example.com <clé> --media --themes=all --plugins=all --yes
wp ez-migrate pull https://prod.example.com <clé> --media --delete-extra --backup --yes
wp ez-migrate export /tmp/site.sql.gz --find=//example.com --replace=//example.test
wp ez-migrate import /tmp/site.sql.gz --yes
wp ez-migrate find-replace --find=http://old.test --replace=https://new.test --backup --yes
wp ez-migrate backup
wp ez-migrate profiles
wp ez-migrate profile "Pull de la prod" --yes
```

`wp help ez-migrate push` liste toutes les options.

## Sécurité

- Chaque requête entre sites est signée en HMAC-SHA256 avec la clé de connexion (40 caractères aléatoires), horodatée (±10 min) et à usage unique (nonce anti-rejeu).
- Le push et le pull sont **désactivés par défaut** et s'activent séparément.
- Les requêtes passent par `admin-ajax.php` (souvent moins bloqué que l'API REST par les extensions de sécurité). Les sites protégés par mot de passe HTTP sont supportés : `https://user:pass@staging.example.com`.
- Transport sans perte : JSON compressé, les octets non UTF-8 sont transportés en base64 ; colonnes binaires en hexadécimal.
- Les fichiers ne peuvent être écrits que sous les racines connues (uploads, themes, plugins, mu-plugins, wp-content), sans `..` ni lien symbolique.
- L'état des migrations, les exports et les sauvegardes sont dans `wp-content/uploads/ez-migrate-data/` (protégé par `.htaccess` / `web.config` ; **sous Nginx, ajoutez une règle `deny`** pour ce dossier).

## Architecture

```
ez-migrate.php          Amorçage, autoload
src/Replacer.php           Rechercher/remplacer sûr pour sérialisé et JSON
src/Db/                    Exporter (par lots, curseur sur clé primaire), Importer,
                           Finalizer (bascule atomique), InPlaceReplacer, SqlFile (lecteur SQL en flux)
src/Files/Files.php        Scan, lecture/écriture par morceaux, suppression
src/Remote/                Signer (HMAC), Codec, Server (point d'entrée), Sites (local / distant)
src/Operations.php         Opérations unitaires, identiques en local et à distance
src/Migration/Migration.php Machine à états reprenable (pilotée par l'UI ou WP-CLI)
src/Profiles.php           Profils de migration enregistrés
src/Admin/, assets/        Écran d'administration (JS sans dépendance ni build)
src/Cli/Command.php        Commandes WP-CLI
languages/                 Traductions (modèle .pot, français .po/.mo)
```

## Tests

```bash
php tests/replacer-test.php    # 3 000 cas aléatoires + cas limites du moteur de remplacement
```

Les scénarios de bout en bout (push, pull, import, export, rechercher/remplacer, fichiers de 21 Mo, table de 60 000 lignes, erreurs, annulation) ont été validés sur deux WordPress 6.8 / MariaDB / PHP 8.3 avec des préfixes de tables différents.

## Limites actuelles

- Pas de multisite (refusé explicitement).
- Sur SQLite (WordPress Playground, certains hébergeurs), la bascule finale des tables se fait par copie au lieu d'un renommage atomique : c'est plus lent sur une grosse base. Playground ne peut pas recevoir de push ni de pull d'un autre site ; l'export, l'import, la sauvegarde et le rechercher/remplacer y fonctionnent.
- Le scan des fichiers se fait en une requête : très grosses médiathèques (centaines de milliers de fichiers) non optimisées.
- Après un pull ou un import, l'utilisateur est déconnecté si les comptes diffèrent.
