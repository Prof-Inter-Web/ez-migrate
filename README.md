# EZ Migrate

Extension WordPress libre (GPL) pour migrer un site d'un serveur à l'autre : **push / pull** de la base de données, de la médiathèque, des thèmes et des extensions entre deux WordPress, avec un **rechercher / remplacer compatible avec les données sérialisées**. Export, import SQL et WP-CLI inclus.

Elle couvre les fonctions de WP Migrate Pro, avec un code indépendant (voir `NOTICE.md`).

## Téléchargement

**[⬇ Télécharger ez-migrate.zip (dernière version)](https://github.com/Prof-Inter-Web/ez-migrate/releases/latest/download/ez-migrate.zip)**

Dans WordPress : *Extensions → Ajouter → Téléverser une extension*, choisir le fichier, puis *Activer*. À faire sur **les deux sites**. Toutes les versions sont sur la page [Releases](https://github.com/Prof-Inter-Web/ez-migrate/releases).

## Captures d'écran

**Push vers un site distant** : les URL et chemins sont remplis automatiquement, on choisit les tables, la médiathèque, les thèmes et les extensions.

![Écran de push](docs/screenshots/1-push.png)

| Confirmation avant écrasement | Migration terminée |
|---|---|
| ![Confirmation](docs/screenshots/2-confirm.png) | ![Progression](docs/screenshots/3-progress.png) |

| Export SQL téléchargeable | Réglages et clé de connexion |
|---|---|
| ![Export](docs/screenshots/4-export.png) | ![Réglages](docs/screenshots/5-settings.png) |

**Exports et sauvegardes** conservés sur le serveur :

![Exports et sauvegardes](docs/screenshots/6-files.png)

## Fonctions

| | |
|---|---|
| **Push / Pull** | Remplace la base d'un site distant par celle-ci, ou l'inverse. Les tables sont importées dans des copies temporaires (`_ezmtmp_*`), puis basculées d'un seul `RENAME TABLE` à la fin : le site de destination reste intact si la migration échoue ou est annulée. |
| **Rechercher / remplacer** | URL et chemins des deux sites pré-remplis. Les données sérialisées PHP sont réécrites jeton par jeton (jamais `unserialize()`), donc les objets de classes inconnues, les références et les enums sont préservés. Les URL échappées en JSON (`http:\/\/…`) sont aussi remplacées. Expressions régulières possibles. Pas de double remplacement quand la nouvelle URL contient l'ancienne. |
| **Préfixes différents** | `wp_` → `wpb_` : tables renommées, clés `wp_capabilities`, `wp_user_roles`… corrigées. |
| **Médias, thèmes, extensions** | Seuls les fichiers nouveaux ou modifiés (taille / date) sont copiés, par morceaux (gros fichiers OK). Option pour supprimer sur la destination les fichiers absents de la source. MU-plugins et autres fichiers de `wp-content` en option. L'extension ne se copie et ne se supprime jamais elle-même. |
| **Export / Import** | Export `.sql` ou `.sql.gz` lisible par `mysql`. Import de nos exports (URL remplacées automatiquement grâce à l'en-tête) ou de n'importe quel `mysqldump`. |
| **Sauvegarde** | Avant un pull, un import ou un rechercher/remplacer, les tables locales peuvent être sauvegardées dans un fichier téléchargeable. |
| **Options** | Exclure transients, révisions, spams ; remplacer ou non les GUID ; conserver les extensions actives ou la visibilité moteurs de recherche de la destination. |
| **WP-CLI** | `wp ez-migrate push|pull|export|import|find-replace|settings` |

## Installation

1. Installer [ez-migrate.zip](https://github.com/Prof-Inter-Web/ez-migrate/releases/latest/download/ez-migrate.zip) sur **les deux sites** (ou copier le dossier dans `wp-content/plugins/ez-migrate`), puis activer.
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
src/Admin/, assets/        Écran d'administration (JS sans dépendance ni build)
src/Cli/Command.php        Commandes WP-CLI
```

## Tests

```bash
php tests/replacer-test.php    # 3 000 cas aléatoires + cas limites du moteur de remplacement
```

Les scénarios de bout en bout (push, pull, import, export, rechercher/remplacer, fichiers de 21 Mo, table de 60 000 lignes, erreurs, annulation) ont été validés sur deux WordPress 6.8 / MariaDB / PHP 8.3 avec des préfixes de tables différents.

## Limites actuelles

- Pas de multisite (refusé explicitement).
- Pas de profils de migration enregistrés.
- Le scan des fichiers se fait en une requête : très grosses médiathèques (centaines de milliers de fichiers) non optimisées.
- Après un pull ou un import, l'utilisateur est déconnecté si les comptes diffèrent.
- Interface en anglais, prête pour la traduction (`ez-migrate`).
