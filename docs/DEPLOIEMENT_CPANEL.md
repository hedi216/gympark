# Déploiement de Gym Park sur cPanel (Ooredoo)

Tout le projet est hébergé chez Ooredoo : site vitrine, application, API et base de données. Aucun autre service n'est nécessaire. **Rien n'a encore été déployé.**

## 1. L'environnement

| Élément | Valeur |
| --- | --- |
| Compte cPanel | `gymparkt`, dossier `/home/gymparkt` |
| Serveur | `196.203.63.37` |
| Site vitrine | `https://www.gympark.tn` → `/home/gymparkt/public_html` |
| Application | `https://app.gympark.tn` → `/home/gymparkt/app.gympark.tn` |
| API (hors du web) | `/home/gymparkt/gympark-api` |
| PHP | 8.3, `alt-php83` |
| Base de données | MariaDB 10.3.39, `localhost:3306`, base `gymparkt_gymparkt_gympark`, utilisateur `gymparkt_app` |
| E-mail | `mail.gympark.tn:465` (TLS), expéditeur `no-reply@gympark.tn` |
| HTTPS | AutoSSL, redirection HTTPS activée |

L'application a été testée en local sur MariaDB 10.3.39 et sur Apache + PHP-FPM 8.3. **Rien n'a été essayé sur le serveur lui-même.** MariaDB 10.3 n'est plus maintenue depuis mai 2023 : demandez à Ooredoo si une mise à niveau est prévue (les versions plus récentes conviennent aussi).

## 2. Configuration : ce qui vient de GitHub, ce qui reste sur cPanel

| Fichier | Contenu | Où | Mis à jour par un déploiement ? |
| --- | --- | --- | --- |
| `gympark-api/production.env` | adresses, base, SMTP, réglages : **aucun secret** | GitHub | oui |
| `gympark-api/.env` | mots de passe et clés | **uniquement sur cPanel** | **jamais** |

Le dépôt GitHub est **public** : un mot de passe qui y est écrit est lisible par tout le monde et reste dans l'historique. N'ajoutez jamais `.env` à Git.

Une ligne ajoutée dans `.env` remplace la même ligne de `production.env` : c'est le moyen de changer un réglage sur le serveur sans toucher à GitHub.

## 3. Préparer la version à déployer (sur votre ordinateur)

Prérequis : PHP 8.3+, Composer, Node.js/npm, rsync, zip, et une première fois `(cd frontend && npm ci)`. Tout doit être commité.

```bash
scripts/publish-cpanel-release.sh --push
```

La commande construit le site, l'application et l'API avec ses dépendances, puis les enregistre sur la branche **`cpanel-release`** de GitHub. Le serveur n'a besoin ni de Composer ni de Node.js. Sans `--push`, rien n'est envoyé.

## 4. Première installation

### 4.1 Récupérer la version dans cPanel

1. « Files » → « Git™ Version Control » → « Create ».
2. Activer « Clone a Repository ». URL : `https://github.com/hedi216/gympark.git`. Chemin : `repositories/gympark` (jamais dans `public_html`).
3. « Manage » → « Basic Information » → « Checked-Out Branch » : choisir `cpanel-release`, puis « Update ».
4. Onglet « Pull or Deploy » → « Deploy HEAD Commit ».

Ce premier déploiement installe les fichiers et crée `/home/gymparkt/gympark-api/.env` avec des clés aléatoires neuves. Le journal est dans `/home/gymparkt/gympark-deploy.log`.

Avant de cliquer, sauvegardez le contenu actuel de `public_html` s'il y a déjà un site. Les fichiers de même nom (`index.html`, `.htaccess`) sont remplacés ; les autres sont conservés.

**Si « Git™ Version Control » n'est pas proposé** : envoyez `release/cpanel/release.zip` avec « File Manager » dans `/home/gymparkt/release`, extrayez-le, puis lancez une tâche Cron unique :

```bash
/bin/bash /home/gymparkt/release/deploy.sh > /home/gymparkt/deploy-cron.log 2>&1
```

### 4.2 Renseigner les secrets (une seule fois)

Dans « File Manager » (activer « Show Hidden Files »), ouvrez `gympark-api/.env` et remplissez :

| Ligne | Valeur |
| --- | --- |
| `DB_PASSWORD` | mot de passe de l'utilisateur `gymparkt_app` |
| `MAIL_PASSWORD` | mot de passe de la boîte `no-reply@gympark.tn` |
| `GYMPARK_BOOTSTRAP_ADMIN_EMAIL` | adresse du premier administrateur |
| `GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD` | mot de passe provisoire (12 caractères minimum, majuscule, minuscule, chiffre, symbole) |

Gardez les apostrophes autour des mots de passe. `APP_KEY` et `GYMPARK_JWT_KEY` sont déjà remplis : ne les changez pas.

### 4.3 Terminer

Relancez « Deploy HEAD Commit » (ou la tâche Cron). Le journal doit afficher « Gym Park is initialized. », une liste de lignes `OK`, puis « Deployment finished. ».

Connectez-vous sur `https://app.gympark.tn/connexion` : le changement de mot de passe est imposé. Videz ensuite `GYMPARK_BOOTSTRAP_ADMIN_EMAIL` et `GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD` dans `.env`.

## 5. Tâches Cron

PHP pour les tâches : `/opt/alt/php83/usr/bin/php`. C'est le chemin habituel d'`alt-php83` ; il n'a pas été vérifié sur votre serveur. Pour le vérifier, ainsi que les extensions, la base et la messagerie, créez une tâche unique puis lisez `gym-check.log` :

```bash
/opt/alt/php83/usr/bin/php /home/gymparkt/gympark-api/artisan gym:check > /home/gymparkt/gym-check.log 2>&1
```

Toutes les lignes doivent commencer par `OK`. Si une extension manque, activez-la dans « Select PHP Version » (`pdo_mysql` peut s'appeler `nd_pdo_mysql`).

Tâche permanente, qui planifie les cours récurrents toutes les six heures :

```bash
0 */6 * * * /opt/alt/php83/usr/bin/php /home/gymparkt/gympark-api/artisan gym:extend-schedule > /dev/null 2>&1
```

Tâche permanente du module Super Admin (rappels, suspensions, renouvellements ; voir `SUPER_ADMIN.md`) :

```bash
*/15 * * * * /opt/alt/php83/usr/bin/php /home/gymparkt/gympark-api/artisan gym:billing-run > /dev/null 2>&1
```

Diagnostic de performance, à lancer une seule fois si l'hébergement paraît lent : voir `PERFORMANCE.md` (commande `gym:perf`, en lecture seule).

Sauvegarde quotidienne de la base (sept jours conservés). Créez d'abord `/home/gymparkt/.my.cnf`, permissions 600, contenant `[client]`, `user=gymparkt_app` et `password="..."` :

```bash
30 2 * * * mkdir -p /home/gymparkt/backups && mysqldump --single-transaction gymparkt_gymparkt_gympark | gzip > /home/gymparkt/backups/gympark-$(date +\%u).sql.gz
```

Avec ce fichier, chaque déploiement sauvegarde aussi la base avant de modifier quoi que ce soit. Téléchargez régulièrement une copie des sauvegardes et de `.env` hors de l'hébergement.

## 6. Mettre à jour depuis GitHub

1. Sur votre ordinateur : `git pull`, puis `scripts/publish-cpanel-release.sh --push`.
2. Dans cPanel, « Git™ Version Control » → « Manage » → « Pull or Deploy » : « Update from Remote », puis « Deploy HEAD Commit ».
3. Vérifiez la fin de `gympark-deploy.log`.

C'est tout. Le déploiement conserve `.env`, `storage/` (journaux), l'APK publiée, le dossier `public_html/360view` et la base ; il applique les nouvelles migrations. Ne modifiez aucun fichier dans `repositories/gympark` : cPanel refuserait la mise à jour.

## 6 bis. Fichiers chargés à la main : APK et visite 360°

Ils ne passent pas par GitHub. Un déploiement ne les modifie ni ne les supprime.

### APK Android

1. Sur votre ordinateur :

```bash
scripts/sign-android-release.sh
```

Le script signe l'APK Release déjà compilé (adresse `https://app.gympark.tn/connexion`), sans le reconstruire, et écrit `release/apk/GymPark.apk`. La première fois, il crée la clé définitive dans `~/GymPark-signature/` avec le mot de passe que vous saisissez. **Conservez ce fichier et ce mot de passe en deux endroits** : sans eux, aucune mise à jour de l'application installée n'est possible.

2. « File Manager » → `/home/gymparkt/app.gympark.tn` → créer le dossier `downloads` s'il n'existe pas → « Upload » de `GymPark.apk` (permissions 644).
3. Vérifier : `https://app.gympark.tn/downloads/GymPark.apk` se télécharge.

Pour une version suivante, augmentez `versionCode` dans `android/webview/config.json`, lancez `python3 android/webview/build.py release`, puis le script. La version Debug utilisée pour les essais (`tn.gympark.app.debug`) est une application distincte : désinstallez-la des téléphones.

### Visite virtuelle 360°

1. Sur votre ordinateur, à partir de l'export `~/Downloads/360vr.zip` :

```bash
python3 scripts/prepare-360view.py
```

Le script écrit `release/360view.zip` : le même tour, dont le logo ramène au site dans le même onglet et sans le bouton menu ni son panneau.

2. « File Manager » → `/home/gymparkt/public_html` → « Upload » de `360view.zip` (environ 129 Mo) → « Extract » → supprimer ensuite le zip. Le résultat doit être `public_html/360view/index.htm`.
3. Vérifier : `https://www.gympark.tn/360view/`.

Pour remplacer le tour : supprimer d'abord le dossier `360view`, puis refaire ces étapes. Pour la première mise en ligne, chargez le tour **avant** « Deploy HEAD Commit » : la section « Le Club » pointe vers cette adresse dès le déploiement, et l'adresse ne répond correctement qu'après celui-ci.

## 7. Retour arrière et restauration

- **Code** : sur votre ordinateur, revenez à une version précédente (`git revert`), republiez, puis refaites l'étape 6. En urgence, la version précédente de l'API reste dans `/home/gymparkt/gympark-api.old` : renommez les dossiers (reprenez-y le `.env` actuel).
- **Base** : les migrations ne se défont pas. Restaurez le fichier de `/home/gymparkt/backups` avec phpMyAdmin dans une base vide, puis indiquez-la avec `DB_DATABASE` dans `.env`.

Faites un essai de restauration avant l'ouverture.

## 8. E-mails

L'application envoie un seul type d'e-mail : les identifiants d'un adhérent ou d'un employé, avec le bouton « Envoyer par e-mail ». Aucun envoi automatique n'est prévu à d'autres moments. Les réglages sont dans `production.env`, le mot de passe dans `.env`.

Utilisez un mot de passe de messagerie long et unique : s'il a été partagé, changez-le dans « Email Accounts » puis dans `.env`. Configurez SPF et DKIM (« Email Deliverability »). Premier essai : créez un adhérent de test avec **votre** adresse, envoyez ses identifiants, puis désactivez-le.

## 9. Reprendre les données de l'ancienne base PostgreSQL

À faire seulement s'il existe des données réelles, **avant** l'étape 4.3. La base PostgreSQL est lue, jamais modifiée. Arrêtez l'ancienne API pendant l'export.

1. Sur une machine ayant accès à PostgreSQL (`psql` et Python 3) :

```bash
PGHOST=... PGPORT=... PGDATABASE=... PGUSER=... PGPASSWORD=... python3 scripts/migrate-data/pg_to_mysql.py /chemin/prive/gympark-data.sql
```

2. Sur cPanel, base vide et `DB_PASSWORD` renseigné, tâche Cron unique :

```bash
/opt/alt/php83/usr/bin/php /home/gymparkt/gympark-api/artisan migrate --force > /home/gymparkt/migrate.log 2>&1
```

3. Importer `gympark-data.sql` dans phpMyAdmin (`.gz` accepté). La dernière requête affiche le nombre de lignes par table : comparez avec le résumé de l'export.
4. Faire l'étape 4.3, puis **supprimer le fichier SQL** partout (données personnelles et empreintes de mots de passe).

Les mots de passe des utilisateurs restent valides.

## 10. Vérifications après déploiement

```bash
curl -sS https://app.gympark.tn/api/health
```

```bash
curl -sSI https://www.gympark.tn/connexion
```

```bash
curl -sS -o /dev/null -w "%{http_code}\n" https://app.gympark.tn/.htaccess
```

Attendus : `{"status":"ok",…}` ; une redirection vers `app.gympark.tn/connexion` ; `403`. Puis :

- [ ] connexion, changement de mot de passe obligatoire, déconnexion ;
- [ ] rechargement direct de `/equipe/adherents` et `/espace-membre` ;
- [ ] création d'un adhérent, réservation et annulation d'un vélo (si ModSecurity bloque une requête `PUT` ou `DELETE` : erreur 403 ou 406, à signaler à Ooredoo) ;
- [ ] tarifs publics sur `www.gympark.tn` ;
- [ ] e-mail reçu ;
- [ ] `https://app.gympark.tn/downloads/GymPark.apk` se télécharge ;
- [ ] « Le Club » : l'aperçu ouvre `https://www.gympark.tn/360view/`, le logo du tour ramène au site ;
- [ ] **vrai téléphone Android** : installation, connexion, retour, clavier, WhatsApp, e-mail, coupure réseau ;
- [ ] « Télécharger pour iOS » sur la page de connexion : le guide s'ouvre, les cinq images de `/ios-guide/` s'affichent (essayer dans Safari et dans Chrome) ;
- [ ] **vrai iPhone** : « Sur l'écran d'accueil » depuis Safari, plein écran, session conservée.

## 11. Dépannage

Les erreurs sont dans `gympark-api/storage/logs/` (14 jours), sans valeurs saisies ni mots de passe.

| Symptôme | Cause probable |
| --- | --- |
| `503` vide sur `/api` | `gympark-api` absent : déploiement incomplet |
| `500` sur `/api` | lancer `gym:check` (section 5) |
| `403` « Origine de requête non autorisée » | application ouverte à une autre adresse que `https://app.gympark.tn` |
| Connexion acceptée puis retour au formulaire | site ouvert en HTTP : le cookie de session exige HTTPS |
| « Deploy HEAD Commit » grisé | un fichier a été modifié dans `repositories/gympark` |
| « Another deployment is running » | supprimer le dossier `/home/gymparkt/.gympark-deploy.lock` |
