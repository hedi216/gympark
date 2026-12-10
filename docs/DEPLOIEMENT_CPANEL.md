# Déploiement de Gym Park sur cPanel

Ce guide installe l'application sur un hébergement mutualisé cPanel, sans VPS, sans Docker et sans SSH ni Composer sur le serveur. **Aucun déploiement ni changement DNS n'a été effectué.**

Le paquet a été essayé en local sur Apache 2.4 + PHP-FPM 8.3 en HTTPS, avec MariaDB 10.11 ; les tests backend passent sur MariaDB 10.3.39 (version de l'hébergement), 10.11 et MySQL 8.4. Il n'a pas été essayé sur le serveur Ooredoo lui-même (voir section 1).

## 1. L'hébergement

Offre retenue : **Ooredoo Basic**. Caractéristiques communiquées après activation :

| Élément | Valeur | Statut |
| --- | --- | --- |
| PHP | 8.3 (`alt-php83`) | activé |
| Base de données | MariaDB **10.3.39**, `localhost:3306` | migrations et tests exécutés en local sur cette version exacte |
| phpMyAdmin | 5.2.3 | disponible |
| Cron Jobs | cPanel | disponible |

MariaDB 10.3 n'est plus maintenue depuis mai 2023 : demandez à l'hébergeur si une mise à niveau est prévue. L'application fonctionne aussi sur 10.11 et MySQL 8.4, aucune adaptation ne sera nécessaire.

Reste à vérifier sur le serveur avant l'installation :

| Besoin | Où le voir |
| --- | --- |
| Extensions PHP : ctype, dom, fileinfo, filter, hash, iconv, json, libxml, mbstring, openssl, pcre, pdo_mysql (ou nd_pdo_mysql), session, tokenizer | « Select PHP Version » |
| Chemin du PHP 8.3 en ligne de commande pour les Cron (habituellement `/opt/alt/php83/usr/bin/php`) | support, ou tâche Cron d'essai `... -v` |
| `.htaccess` autorisé, `mod_rewrite`, `mod_headers` | essai ou support |
| Création d'un dossier hors du web (`/home/USER/gympark-api`) | « File Manager » |
| Certificat HTTPS (AutoSSL) | « SSL/TLS Status » |
| Compte SMTP, port 587 (STARTTLS) ou 465 (TLS) | « Email Accounts » |
| Requêtes `PUT` et `DELETE` non bloquées par ModSecurity | support en cas d'erreur 403/406 |

## 2. Préparer le paquet (sur votre ordinateur)

Prérequis : PHP 8.3+, Composer, Node.js/npm, rsync, zip.

```bash
(cd frontend && npm ci)
```

```bash
scripts/package-cpanel.sh
```

Résultat dans `release/cpanel/` : `gympark-api.zip`, `app.zip`, `www.zip` et `SHA256SUMS`. Les dépendances PHP de production sont incluses : rien à installer sur le serveur. Le paquet ne contient ni `.env`, ni tests, ni données.

Pour publier l'APK Android, uniquement une version **Release signée** (le script refuse la version Debug, non signée ou signée avec la clé Debug) :

```bash
GYMPARK_APK_FILE=android/webview/build/outputs/apk/release/GymPark-release.apk scripts/package-cpanel.sh
```

La clé de signature définitive n'est pas créée. Elle demande votre accord, puis devra être conservée en lieu sûr (la perdre empêche toute mise à jour de l'application installée) :

```bash
python3 android/webview/build.py release
```

(avec `GYMPARK_KEYSTORE`, `GYMPARK_KEY_ALIAS`, `GYMPARK_STORE_PASSWORD`, `GYMPARK_KEY_PASSWORD` dans l'environnement).

## 3. Domaines

Dans cPanel (« Domains ») :

| Domaine | Racine web | Contenu |
| --- | --- | --- |
| `gympark.tn` + `www.gympark.tn` | par ex. `/home/USER/public_html` | `www.zip` |
| `app.gympark.tn` | par ex. `/home/USER/app.gympark.tn` | `app.zip` |
| (aucun) | `/home/USER/gympark-api` | `gympark-api.zip` |

`gympark-api` doit se trouver à côté des racines web, ou un niveau au-dessus (racine web placée dans `public_html`) : `api.php` le cherche à ces deux endroits. **Ne le placez jamais dans une racine web.** Un `.htaccess` y refuse tout accès par sécurité.

Envoyez chaque archive avec « File Manager », puis « Extract ». Activez « Show Hidden Files » et vérifiez la présence des `.htaccess`. Si cPanel avait ajouté des lignes `AddHandler … php` dans un `.htaccess` existant (choix de la version PHP), recopiez-les en tête du nouveau fichier.

Permissions : dossiers 755, fichiers 644, `.env` en 600. `gympark-api/storage` et `gympark-api/bootstrap/cache` doivent être inscriptibles par votre compte.

## 4. Base de données et configuration

1. « MySQL Databases » : créer une base, un utilisateur avec un mot de passe long, et lui donner tous les privilèges sur cette base uniquement.
2. Dans phpMyAdmin, mettre l'interclassement de la base à `utf8mb4_bin`.
3. Copier `gympark-api/.env.example` en `gympark-api/.env` et le remplir.

| Variable | Valeur |
| --- | --- |
| `APP_KEY` | `php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"` sur votre ordinateur |
| `DB_*` | base, utilisateur, mot de passe de l'étape 1 |
| `GYMPARK_JWT_KEY` | au moins 32 caractères aléatoires : `php -r "echo bin2hex(random_bytes(48)).PHP_EOL;"` |
| `GYMPARK_BOOTSTRAP_ADMIN_EMAIL` / `_TEMP_PASSWORD` | premier administrateur ; mot de passe de 12 caractères minimum avec majuscule, minuscule, chiffre et symbole |
| `FRONTEND_PUBLIC_URL`, `FRONTEND_ORIGINS` | `https://app.gympark.tn` |
| `MAIL_*` | voir section 7 |
| `TRUSTED_PROXIES` | voir section 6 |

Gardez `APP_ENV=production` et `APP_DEBUG=false`.

## 5. Installation

Dans la configuration, `DB_HOST=localhost` et `DB_PORT=3306`. Sans SSH, créez dans « Cron Jobs » une tâche qui s'exécute une fois (réglez-la quelques minutes à l'avance), puis supprimez-la. Vérifiez le chemin de PHP auprès de l'hébergeur (sur les hébergements `alt-php`, habituellement `/opt/alt/php83/usr/bin/php` ; non vérifié sur ce serveur) :

```bash
/opt/alt/php83/usr/bin/php /home/USER/gympark-api/artisan gym:install > /home/USER/gym-install.log 2>&1
```

Lisez `gym-install.log` (il doit finir par « Gym Park is initialized. »), supprimez-le, puis **retirez `GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD` du `.env`**. Connectez-vous sur `https://app.gympark.tn/connexion` : le changement de mot de passe est imposé. La commande peut être relancée sans risque.

Tâche permanente (planification des cours récurrents), toutes les six heures :

```bash
0 */6 * * * /opt/alt/php83/usr/bin/php /home/USER/gympark-api/artisan gym:extend-schedule > /dev/null 2>&1
```

### Reprendre les données de l'ancienne base PostgreSQL

À faire seulement s'il existe des données réelles. La base PostgreSQL est lue, jamais modifiée. Arrêtez l'ancienne API pendant l'export pour ne rien perdre.

1. Sur une machine ayant accès à PostgreSQL (`psql` et Python 3) :

```bash
PGHOST=... PGPORT=... PGDATABASE=... PGUSER=... PGPASSWORD=... python3 scripts/migrate-data/pg_to_mysql.py /chemin/prive/gympark-data.sql
```

2. Sur cPanel, base **vide** : exécuter par Cron `artisan migrate --force` (et non `gym:install`).
3. Importer `gympark-data.sql` dans phpMyAdmin (compresser en `.gz` si le fichier est gros). La dernière requête affiche le nombre de lignes par table : comparez avec le résumé de l'export.
4. Exécuter `artisan gym:install`, puis **supprimer le fichier SQL** partout (il contient des données personnelles et des empreintes de mots de passe).

Les mots de passe existants restent valides. Les sessions ouvertes sont fermées si `GYMPARK_JWT_KEY` change.

## 6. Cloudflare et HTTPS

- SSL/TLS : **Full (strict)**. Ne jamais utiliser « Flexible » (boucle de redirection et trafic en clair vers le serveur).
- Obtenez le certificat côté hébergeur avant d'activer le proxy (AutoSSL, ou certificat d'origine Cloudflare).
- Aucune règle « Cache Everything » sur `app.gympark.tn/api/*`.
- Désactivez les fonctions qui réécrivent le JavaScript (Rocket Loader).
- Derrière le proxy Cloudflare, toutes les requêtes semblent venir des mêmes adresses, et la limite de connexion (20 par minute et par adresse) serait partagée entre tous les visiteurs. Renseignez dans `TRUSTED_PROXIES` les plages publiées sur <https://www.cloudflare.com/ips/>, séparées par des virgules.

## 7. E-mails (SMTP)

Créez l'adresse d'envoi (par ex. `no-reply@gympark.tn`), puis renseignez `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`. Port 587 : `MAIL_SCHEME=smtp` ; port 465 : `MAIL_SCHEME=smtps`. Gardez `MAIL_REQUIRE_TLS=true`. Configurez SPF et DKIM (« Email Deliverability »). Sans `MAIL_HOST`, le bouton d'envoi signale que l'e-mail n'est pas configuré ; Copier et WhatsApp restent disponibles.

Premier essai : créez un adhérent de test avec **votre** adresse, envoyez ses identifiants, puis désactivez-le.

## 8. Vérifications après déploiement

```bash
curl -sS https://app.gympark.tn/api/health
```

```bash
curl -sSI https://app.gympark.tn/downloads/GymPark.apk
```

```bash
curl -sSI https://www.gympark.tn/connexion
```

```bash
curl -sS -o /dev/null -w "%{http_code}\n" https://app.gympark.tn/.htaccess
```

Attendus : `{"status":"ok",…}` ; pour l'APK `200` avec `application/vnd.android.package-archive` et `attachment; filename="GymPark.apk"` (ou `404` tant qu'il n'est pas publié) ; une redirection vers `app.gympark.tn/connexion` ; `403`. Vérifiez aussi :

- [ ] connexion, changement de mot de passe obligatoire, déconnexion ;
- [ ] rechargement direct de `/equipe/adherents` et `/espace-membre` ;
- [ ] création d'un adhérent, réservation et annulation d'un vélo ;
- [ ] tarifs publics sur `www.gympark.tn` ;
- [ ] e-mail reçu ;
- [ ] **sur un vrai téléphone Android** : installation de l'APK, connexion, retour, clavier, WhatsApp, e-mail, coupure réseau ;
- [ ] **sur un vrai iPhone** : « Sur l'écran d'accueil » depuis Safari, ouverture plein écran, session conservée.

## 9. Sauvegardes et restauration

Créez `/home/USER/.my.cnf` (permissions 600) avec `[client]`, `user=` et `password=`, puis une tâche Cron quotidienne :

```bash
30 2 * * * mkdir -p /home/USER/backups && mysqldump --single-transaction USER_gympark | gzip > /home/USER/backups/gympark-$(date +\%u).sql.gz
```

Cette commande garde sept jours. Téléchargez régulièrement une copie hors de l'hébergement, avec le fichier `.env`. Les sauvegardes ne doivent jamais se trouver dans une racine web.

Restauration : créer une base vide, importer le fichier dans phpMyAdmin, mettre à jour `DB_DATABASE` dans `.env`. Faites un essai de restauration avant l'ouverture.

## 10. Mise à jour depuis GitHub et retour arrière

1. Sauvegarder la base.
2. Sur votre ordinateur : `git pull`, `npm ci`, puis `scripts/package-cpanel.sh`. Conservez le paquet précédent.
3. Optionnel, maintenance : Cron unique `artisan down`.
4. Extraire la nouvelle application dans `gympark-api-new`, y copier `.env` et `storage/`, puis renommer `gympark-api` en `gympark-api-old` et `gympark-api-new` en `gympark-api`.
5. Remplacer le contenu des deux racines web (en gardant les dossiers `.well-known`).
6. Cron unique `artisan gym:install` (applique les migrations), puis `artisan up`.

Retour arrière : remettre l'ancien dossier et les anciennes archives web. Si une migration de base a été appliquée, restaurer aussi la sauvegarde de l'étape 1 (les migrations ne se défont pas automatiquement).

## 11. Journaux et dépannage

Les erreurs sont dans `gympark-api/storage/logs/` (14 jours), sans valeurs saisies ni mots de passe.

| Symptôme | Cause probable |
| --- | --- |
| `503` vide sur `/api` | `gympark-api` introuvable depuis la racine web |
| `500` sur `/api` | version PHP, `.env`, accès à la base ou droits sur `storage/` |
| `403` « Origine de requête non autorisée » | `FRONTEND_ORIGINS` ne correspond pas à l'adresse utilisée |
| Connexion acceptée puis retour au formulaire | site ouvert en HTTP : le cookie de session exige HTTPS |
| `500` sur toutes les pages | directive `.htaccess` refusée par l'hébergeur (`Options`, `Header … expr`) |
