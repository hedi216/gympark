# Rapport de migration Gym Park : ASP.NET Core + PostgreSQL vers Laravel + MySQL/MariaDB

Branche `migration/cpanel-laravel-mysql`, à partir du commit `c3fe1fc`. **Rien n'a été déployé, aucun DNS n'a été modifié, `main` n'a pas été touchée.**

## 1. Résumé

L'API a été réécrite en Laravel avec le même contrat HTTP. Le frontend React, l'application Android et le comportement iOS sont **inchangés** (aucun fichier modifié sous `frontend/`, `android/`, `backend/`). Les validations locales passent. Il reste des vérifications qui ne peuvent se faire que sur l'hébergement réel et sur de vrais téléphones (section 9).

## 2. Architecture

| | Avant | Après |
| --- | --- | --- |
| Frontend | React / TypeScript / Vite | identique, compilé deux fois (`www` et `app`) |
| API | ASP.NET Core 8, processus permanent | Laravel 13.46 sur PHP 8.3, PHP-FPM / LSAPI de cPanel |
| Base | PostgreSQL 16 | MariaDB 10.3.39 (hébergement Ooredoo Basic) ; aussi MariaDB 10.11 et MySQL 8.4 |
| Hébergement | serveur Contabo | cPanel mutualisé |
| Tâche de fond | worker .NET toutes les 6 h | Cron `artisan gym:extend-schedule` |
| Démarrage (migrations, premier admin) | au lancement de l'API | commande `artisan gym:install` |
| Android | WebView Java vers `app.gympark.tn/connexion` | inchangée |
| iOS | application web installable | inchangée |

## 3. Fichiers ajoutés ou modifiés

| Chemin | Rôle |
| --- | --- |
| `laravel/` | nouvelle API, migration du schéma, tests |
| `deploy/cpanel/` | `.htaccess` des deux sites, point d'entrée `api.php`, protection du dossier privé |
| `scripts/package-cpanel.sh`, `scripts/publish-cpanel-release.sh` | version reproductible sans secrets ni données de test, publiée sur la branche `cpanel-release` |
| `deploy/cpanel/deploy.sh` | installation et mise à jour sur le serveur, en conservant `.env`, `storage` et la base |
| `laravel/production.env` | réglages de production non sensibles |
| `scripts/migrate-data/pg_to_mysql.py` | reprise des données PostgreSQL |
| `scripts/parity/parity.py` | comparaison requête par requête des deux API |
| `docs/DEPLOIEMENT_CPANEL.md` | guide d'installation, sauvegarde, mise à jour, retour arrière |
| `README.md`, `.gitignore` | documentation, exclusion de `/release/` |

## 4. Fonctionnalités reprises

Authentification (connexion par e-mail ou identifiant, changement obligatoire, expiration des mots de passe temporaires, verrouillage après 5 échecs, révocation des sessions), comptes adhérents et employés (dernier administrateur protégé), cours et séries récurrentes, réservations de cours, Spinning (salle, versions de salle, séances, réservations, présences, absences, sanctions, politique d'annulation), journal d'audit, tarifs publics et promotions, abonnements, paiements, présences, envoi des identifiants par e-mail, profil public du club.

## 5. Correspondance des API

85 routes .NET, 85 routes Laravel, aucune manquante (comparaison automatique des méthodes et chemins). `health` et `membershipplans` répondent aussi sous leur ancienne casse `Health` / `MembershipPlans`.

| Méthode | Chemin | Accès | Laravel | Contrôleur(s) .NET d’origine |
| --- | --- | --- | --- | --- |
| POST | `/api/auth/change-password` | connecté, débit limité | `AuthController@changePassword` | Auth |
| POST | `/api/auth/login` | public, débit limité | `AuthController@login` | Auth |
| POST | `/api/auth/logout` | connecté | `AuthController@logout` | Auth |
| GET | `/api/auth/me` | connecté | `AuthController@me` | Auth |
| GET | `/api/class-series` | équipe | `CoursesController@series` | Courses, ClassSeries, ClassSessions, MyReservations |
| POST | `/api/class-series` | équipe | `CoursesController@storeSeries` | Courses, ClassSeries, ClassSessions, MyReservations |
| POST | `/api/class-series/generate` | équipe | `CoursesController@generate` | Courses, ClassSeries, ClassSessions, MyReservations |
| PUT | `/api/class-series/{id}` | équipe | `CoursesController@updateSeries` | Courses, ClassSeries, ClassSessions, MyReservations |
| GET | `/api/class-sessions` | public | `CoursesController@sessions` | Courses, ClassSeries, ClassSessions, MyReservations |
| GET | `/api/class-sessions/manage` | équipe | `CoursesController@manageSessions` | Courses, ClassSeries, ClassSessions, MyReservations |
| GET | `/api/class-sessions/{id}` | public | `CoursesController@session` | Courses, ClassSeries, ClassSessions, MyReservations |
| PUT | `/api/class-sessions/{id}` | équipe | `CoursesController@updateSession` | Courses, ClassSeries, ClassSessions, MyReservations |
| POST | `/api/class-sessions/{id}/cancel` | équipe | `CoursesController@cancelSession` | Courses, ClassSeries, ClassSessions, MyReservations |
| GET | `/api/class-sessions/{id}/reservations` | équipe | `CoursesController@participants` | Courses, ClassSeries, ClassSessions, MyReservations |
| POST | `/api/class-sessions/{id}/reservations` | équipe | `CoursesController@book` | Courses, ClassSeries, ClassSessions, MyReservations |
| DELETE | `/api/class-sessions/{id}/reservations/{memberId}` | équipe | `CoursesController@cancelBooking` | Courses, ClassSeries, ClassSessions, MyReservations |
| GET | `/api/courses` | public | `CoursesController@index` | Courses, ClassSeries, ClassSessions, MyReservations |
| POST | `/api/courses` | équipe | `CoursesController@store` | Courses, ClassSeries, ClassSessions, MyReservations |
| GET | `/api/courses/manage` | équipe | `CoursesController@manage` | Courses, ClassSeries, ClassSessions, MyReservations |
| PUT | `/api/courses/{id}` | équipe | `CoursesController@update` | Courses, ClassSeries, ClassSessions, MyReservations |
| GET | `/api/employees` | administrateur | `AccountsController@index` | Members / Employees |
| POST | `/api/employees` | administrateur | `AccountsController@store` | Members / Employees |
| GET | `/api/employees/suggest-username` | administrateur | `AccountsController@suggest` | Members / Employees |
| GET | `/api/employees/{id}` | administrateur | `AccountsController@show` | Members / Employees |
| PUT | `/api/employees/{id}` | administrateur | `AccountsController@update` | Members / Employees |
| POST | `/api/employees/{id}/deactivate` | administrateur | `AccountsController@deactivate` | Members / Employees |
| POST | `/api/employees/{id}/reactivate` | administrateur | `AccountsController@reactivate` | Members / Employees |
| POST | `/api/employees/{id}/reset-password` | administrateur | `AccountsController@resetPassword` | Members / Employees |
| POST | `/api/employees/{id}/send-credentials` | administrateur | `AccountsController@sendCredentials` | Members / Employees |
| GET | `/api/gymprofile` | public | `PublicController@gymProfile` | Health, GymProfile, MembershipPlans |
| GET | `/api/health` | public | `PublicController@health` | Health, GymProfile, MembershipPlans |
| GET | `/api/me` | adhérent | `MemberController@show` | MemberData |
| GET | `/api/me/class-reservations` | adhérent | `CoursesController@myReservations` | Courses, ClassSeries, ClassSessions, MyReservations |
| DELETE | `/api/me/class-reservations/{sessionId}` | adhérent | `CoursesController@myCancel` | Courses, ClassSeries, ClassSessions, MyReservations |
| POST | `/api/me/class-reservations/{sessionId}` | adhérent | `CoursesController@myBook` | Courses, ClassSeries, ClassSessions, MyReservations |
| PUT | `/api/me/profile` | adhérent | `MemberController@profile` | MemberData |
| GET | `/api/members` | équipe | `AccountsController@index` | Members / Employees |
| POST | `/api/members` | équipe | `AccountsController@store` | Members / Employees |
| GET | `/api/members/suggest-username` | équipe | `AccountsController@suggest` | Members / Employees |
| GET | `/api/members/{id}` | équipe | `AccountsController@show` | Members / Employees |
| PUT | `/api/members/{id}` | équipe | `AccountsController@update` | Members / Employees |
| POST | `/api/members/{id}/deactivate` | équipe | `AccountsController@deactivate` | Members / Employees |
| POST | `/api/members/{id}/reactivate` | équipe | `AccountsController@reactivate` | Members / Employees |
| POST | `/api/members/{id}/reset-password` | équipe | `AccountsController@resetPassword` | Members / Employees |
| POST | `/api/members/{id}/send-credentials` | équipe | `AccountsController@sendCredentials` | Members / Employees |
| GET | `/api/membershipplans` | public | `PublicController@plans` | Health, GymProfile, MembershipPlans |
| GET | `/api/membershipplans/{id}` | public | `PublicController@showPlan` | Health, GymProfile, MembershipPlans |
| GET | `/api/operations/attendance` | équipe | `OperationsController@attendance` | Operations |
| POST | `/api/operations/attendance` | équipe | `OperationsController@checkIn` | Operations |
| GET | `/api/operations/members/{memberId}` | équipe | `OperationsController@member` | Operations |
| POST | `/api/operations/members/{memberId}/subscriptions` | équipe | `OperationsController@subscribe` | Operations |
| GET | `/api/operations/overview` | équipe | `OperationsController@overview` | Operations |
| GET | `/api/operations/payments` | équipe | `OperationsController@payments` | Operations |
| POST | `/api/operations/payments` | équipe | `OperationsController@payment` | Operations |
| GET | `/api/operations/subscriptions` | équipe | `OperationsController@subscriptions` | Operations |
| POST | `/api/operations/subscriptions/{id}/cancel` | équipe | `OperationsController@cancelSubscription` | Operations |
| GET | `/api/public/pricing` | public | `PricingController@public` | PublicPricing, PricingSettings |
| GET | `/api/settings/pricing` | administrateur | `PricingController@show` | PublicPricing, PricingSettings |
| PUT | `/api/settings/pricing` | administrateur | `PricingController@update` | PublicPricing, PricingSettings |
| POST | `/api/settings/pricing/preview` | administrateur | `PricingController@preview` | PublicPricing, PricingSettings |
| GET | `/api/spinning/audit` | administrateur | `SpinningController@globalAudit` | Spinning |
| GET | `/api/spinning/layouts` | équipe | `SpinningController@layouts` | Spinning |
| POST | `/api/spinning/layouts` | équipe | `SpinningController@createLayout` | Spinning |
| GET | `/api/spinning/manage/sessions` | équipe | `SpinningController@manageSessions` | Spinning |
| GET | `/api/spinning/me` | adhérent | `SpinningController@dashboard` | Spinning |
| GET | `/api/spinning/members/{id}` | équipe | `SpinningController@memberDetails` | Spinning |
| GET | `/api/spinning/members/{id}/audit` | équipe | `SpinningController@memberAudit` | Spinning |
| POST | `/api/spinning/members/{id}/reset-sanction` | équipe | `SpinningController@resetSanction` | Spinning |
| GET | `/api/spinning/overview` | équipe | `SpinningController@overview` | Spinning |
| GET | `/api/spinning/policy` | administrateur | `SpinningController@policy` | Spinning |
| PUT | `/api/spinning/policy` | administrateur | `SpinningController@setPolicy` | Spinning |
| GET | `/api/spinning/reservations` | adhérent | `SpinningController@reservations` | Spinning |
| DELETE | `/api/spinning/reservations/{id}` | adhérent | `SpinningController@cancel` | Spinning |
| POST | `/api/spinning/reservations/{id}/attendance` | équipe | `SpinningController@attendance` | Spinning |
| POST | `/api/spinning/schedule` | équipe | `SpinningController@schedule` | Spinning |
| POST | `/api/spinning/schedule/preview` | équipe | `SpinningController@previewSchedule` | Spinning |
| GET | `/api/spinning/sessions` | connecté | `SpinningController@sessions` | Spinning |
| POST | `/api/spinning/sessions` | équipe | `SpinningController@createSession` | Spinning |
| GET | `/api/spinning/sessions/{id}` | connecté | `SpinningController@session` | Spinning |
| PUT | `/api/spinning/sessions/{id}` | équipe | `SpinningController@updateSession` | Spinning |
| POST | `/api/spinning/sessions/{id}/attendance` | équipe | `SpinningController@attendanceBatch` | Spinning |
| POST | `/api/spinning/sessions/{id}/cancel` | équipe | `SpinningController@cancelSession` | Spinning |
| GET | `/api/spinning/sessions/{id}/reservations` | équipe | `SpinningController@participants` | Spinning |
| POST | `/api/spinning/sessions/{id}/reservations` | adhérent | `SpinningController@book` | Spinning |
| POST | `/api/spinning/sessions/{id}/staff-reservations` | équipe | `SpinningController@staffBook` | Spinning |

## 6. Correspondance des tables

Les **41 tables métier gardent leur nom et leurs colonnes** : AccessAttempts, Achievements, Announcements, AuthSessions, ChallengeProgressEntries, Challenges, CheckIns, ClassReservations, ClassSeries, ClassSessions, Courses, GymSettings, LoyaltyAccounts, MemberAchievements, Members, MembershipPlans, Notifications, OpeningHours, PauseRequests, Payments, PointTransactions, Promotions, PublicPrices, PublicPricingSettings, Referrals, RewardRedemptions, Rewards, SpecialDates, SpinAudits, SpinBikes, SpinLayoutBikes, SpinLayouts, SpinMemberCounters, SpinPolicies, SpinReservations, SpinSessions, StaffUsers, Subscriptions, SupportMessages, SupportTickets, UserAccounts. `__EFMigrationsHistory` est remplacée par `migrations`.

| PostgreSQL | MySQL / MariaDB |
| --- | --- |
| `uuid` | `VARCHAR(36)` en minuscules |
| `timestamp with time zone` | `DATETIME(6)` en UTC |
| tableaux (`integer[]`, `text[]`, `uuid[]`) | JSON |
| index uniques filtrés | colonnes générées `ActiveBikeId` / `ActiveMemberId` + index unique |
| verrous consultatifs | table `AppLocks` (seule table ajoutée) + `SELECT … FOR UPDATE` |
| comparaison sensible à la casse | interclassement `utf8mb4_bin` |
| isolation par défaut (READ COMMITTED) | READ COMMITTED imposée à la connexion |
| tableaux : type vérifié par la base | contraintes `json_valid` déclarées explicitement (MariaDB 10.3 ne les ajoute pas seule) |
| `SpinAudits.EntityId` texte | `VARCHAR(255)` (colonne indexée) |

La base PostgreSQL existante n'a été ni modifiée ni supprimée.

## 7. Dépendances remplacées

| .NET | Laravel |
| --- | --- |
| Entity Framework Core + Npgsql | Query Builder + PDO MySQL |
| ASP.NET Identity `PasswordHasher` | même format réimplémenté (PBKDF2-HMAC-SHA512, 210 000 itérations) : les mots de passe existants restent valides |
| JWT Bearer | JWT HS256 vérifié côté serveur, même cookie `gympark_access` et sessions en base |
| Limiteur de débit | `RateLimiter` Laravel (cache fichier) |
| `SmtpClient` | Symfony Mailer |
| Swagger (développement seulement) | non repris |

## 8. Tests exécutés

| Vérification | Résultat |
| --- | --- |
| Référence .NET avant migration : build, 9 tests, build et lint frontend | réussis |
| Comparaison .NET / Laravel (`parity.py`) | 242 appels, 0 différence |
| Tests Laravel sur MariaDB **10.3.39** (image officielle) | 17 tests, 512 assertions, réussis |
| Tests Laravel sur MariaDB 10.11 et MySQL 8.4 | 17 tests, 512 assertions, réussis |
| Comparaison .NET / Laravel sur MariaDB 10.3.39 | 242 appels, 0 différence |
| Reprise PostgreSQL → MariaDB 10.3.39 | 41 tables aux volumes identiques, 40 réponses identiques |
| Réservations simultanées (serveur PHP à plusieurs processus) | un seul gagnant : dernière place, même vélo, même adhérent, même e-mail, même planning |
| Playwright public / mobile / installation web contre Laravel | 26/26, 22/22, 27/27 |
| Playwright Spinning contre Laravel | 3/3 |
| Playwright administration contre Laravel | desktop, Android, tablette, écran étroit réussis ; iPhone (WebKit) instable, voir ci-dessous |
| SMTP de test local (acceptation et refus) | réussi, aucun e-mail réel envoyé |
| Reprise PostgreSQL → MariaDB et MySQL | 41 tables aux volumes identiques, 40 réponses API identiques |
| Paquet sur Apache + PHP-FPM en HTTPS local | installation, routage, cookie `Secure`, connexion et création d'adhérent au navigateur, protections, redirections : réussis |
| `/downloads/GymPark.apk` | type MIME, nom, `HEAD`, `Range`, 404 vérifiés avec un **fichier factice** (aucune APK signée n'existe) |
| Refus d'une APK Debug par le script de paquet | vérifié |
| Politique de navigation Android | 53 vérifications réussies |

**Parcours iPhone (simulation WebKit).** Le test change de page pendant que des requêtes sont encore en cours, et WebKit signale ces annulations comme des erreurs de page. Avec le serveur de développement, il échoue aussi contre .NET (1 fois sur 4) et plus souvent contre Laravel (4 fois sur 5). Avec le frontend compilé : .NET 6/6, Laravel 4/5 puis un nouvel échec au premier essai de diagnostic, où la chronologie montre la requête annulée par la navigation, sans erreur serveur. La différence de fréquence vient vraisemblablement du temps de réponse plus long du serveur PHP de développement ; ce n'est pas mesuré. Le test n'a pas été modifié.

Performance (3 000 adhérents) : 3 à 6 requêtes SQL par écran, listes paginées inchangées. Aucun test de charge.

## 9. Ce qui reste à vérifier

- Sur le serveur Ooredoo Basic (PHP 8.3 `alt-php83`, MariaDB 10.3.39) : extensions, chemin PHP des Cron, ModSecurity, SMTP (guide, section 1). Rien n'a été essayé sur le serveur lui-même ; les essais Playwright et Apache ont utilisé MariaDB 10.11.
- MariaDB 10.3 n'est plus maintenue depuis mai 2023.
- Domaines réels (certificats AutoSSL annoncés actifs).
- APK Release : la clé de signature définitive demande votre accord ; installation sur un vrai Android.
- Installation sur un vrai iPhone.
- Délivrabilité des e-mails (SPF, DKIM).

## 10. Problèmes rencontrés et solutions

| Problème | Solution |
| --- | --- |
| MariaDB refuse d'indexer une colonne générée à partir de `CHAR` | identifiants en `VARCHAR(36)` |
| .NET exige les heures au format `HH:mm:ss` et signale une seule erreur de liaison à la fois | même comportement reproduit |
| Journaux Laravel contenant les valeurs SQL (e-mails, empreintes) | journalisation limitée au code d'erreur et à la requête sans valeurs |
| MariaDB 10.3 acceptait du texte non JSON dans 4 colonnes (contraintes implicites absentes) | contraintes `CHECK (json_valid(…))` ajoutées à la migration et testées |
| Routes `/storage` ajoutées par défaut par Laravel | désactivées |
| Course préexistante dans un test Playwright (capture « séances » prise avant le rafraîchissement) | constatée, test non modifié |

## 11. Limites de cPanel et écarts assumés

- Pas de processus permanent : la planification dépend du Cron.
- La limite de connexion (20 par minute et par adresse) utilise un cache fichier.
- Les migrations ne se défont pas : le retour arrière passe par la sauvegarde.
- Ajout défensif : une planification Spinning est plafonnée à 3 700 séances par demande, pour rester dans le temps d'exécution d'un mutualisé.

## 12. Nettoyage proposé (non effectué)

Après validation sur l'hébergement réel, et avec votre accord : `backend/`, `GymPlatform.sln`, `scripts/start-postgres.sh`, `scripts/start-api.sh`, `scripts/test-web.sh` (à adapter à Laravel), `scripts/parity/`, la section .NET du README, et `deploy/nginx-apk.conf` (remplacé par `.htaccess`). `config/gym-park.json` reste nécessaire. L'interrogation de PostgreSQL dans `acceptance/real-flow.spec.ts` devra alors viser MariaDB.
