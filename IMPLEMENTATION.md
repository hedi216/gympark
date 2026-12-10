# Gym Park — phase 2 implementation report

The existing branding is preserved. Authentication, staff account management, scheduling and reservations now use the .NET API and PostgreSQL. The public `/cours` planner and member planner display the same materialized sessions as staff management, with no participant data in public responses.

## 1. Authentication architecture

Central `UserAccount` identity, ASP.NET Core `PasswordHasher<UserAccount>` (PBKDF2, 210,000 iterations), signed HS256 JWT access tokens and database-backed `AuthSession` records. JWTs travel in HttpOnly cookies, Secure outside Development/Testing, SameSite=Lax, scoped to `/api`, with a one-hour expiry. No refresh tokens or browser localStorage authorization. Each request revalidates session status, account status, version, password readiness and role from the database. Explicit CORS origins, a required mutation header/origin check, login throttling and five-failure/15-minute account lockout are included. DTOs never expose password hashes.

## 2. Roles and permissions

| Operation | ADMIN | EMPLOYEE | MEMBER |
|---|---|---|---|
| Member accounts, subscriptions, attendance, payment records | Yes | Yes | Own data/profile only |
| Courses, schedules, participants, manual reservations | Yes | Yes | No |
| Employee accounts and password/status changes | Yes | No (403) | No (403) |
| Personal reservations | Staff can manage for members | Staff can manage for members | Own bookings only |

Exactly one bootstrap ADMIN is protected by a unique filtered database index. No UI/API role selector can create another ADMIN. Controllers use explicit RequireAdmin, RequireStaff and RequireMember policies. Members' own endpoints take member identity from the authenticated principal.

## 3. Entities and constraints

Added `UserAccount`, `AuthSession`, `Course`, `ClassSeries`, `ClassSession` and `ClassReservation`. Existing `Member`/`StaffUser` profiles remain linked one-to-one to identity. Legacy password columns remain for data safety but are not authoritative. `MembershipPlan` now has catalog code, access mode, duration months, session limit and optional morning access hours, preserving existing duration days.

Unique normalized email, unique account/profile relationships, unique ADMIN, valid role/profile check, unique series/occurrence date, unique session/member reservation and bounded session capacity constraints protect data. Existing member-number uniqueness is retained. Restrictive foreign keys preserve historical records. Creator/updater IDs and timestamps cover accounts, courses, series, sessions and reservations.

## 4. Migrations

- PostgreSQL baseline: `20261002195534_InitialPostgres`.
- Additive PostgreSQL phase: `20261002195536_AuthenticationAndCourses`.
- Additive legacy SQL Server path: `20261002195539_AuthenticationAndCoursesSqlServer`.

The original SQL Server initial migration is unchanged. PostgreSQL is the runtime provider; data transfer from an existing SQL Server installation is not automatic. Its additive migration has been generated but not executed against SQL Server. The PostgreSQL baseline-to-phase-2 migration was tested with an existing legacy member row.

## 5. Authentication endpoints

`POST /api/auth/login`, `GET /api/auth/me`, `POST /api/auth/change-password`, `POST /api/auth/logout`.

Unsafe requests require `X-GymPark-Request: 1`. Browser calls include credentials. Unknown/expired/revoked sessions receive 401; insufficient permissions receive 403. There is no self-registration or credential-retrieval endpoint.

## 6. Member management endpoints

Staff: `GET/POST /api/members`, `GET/PUT /api/members/{accountId}`, `POST /api/members/{accountId}/reset-password`, `/deactivate`, `/reactivate`. Listing supports search, active-state filter and pagination.

Member-owned data: `GET /api/me`, `PUT /api/me/profile`.

Operational staff routes: `GET /api/operations/overview`, `GET /api/operations/members/{memberId}`, `POST /api/operations/members/{memberId}/subscriptions`, `GET /api/operations/subscriptions`, `POST /api/operations/subscriptions/{id}/cancel`, `GET/POST /api/operations/attendance`, `GET/POST /api/operations/payments`.

Account IDs and member profile IDs are deliberately distinct in the typed DTOs.

## 7. Employee management endpoints

Administrator only: `GET/POST /api/employees`, `GET/PUT /api/employees/{accountId}`, `POST /api/employees/{accountId}/reset-password`, `/deactivate`, `/reactivate`. Employee requests receive 403 regardless of frontend visibility.

## 8. Course and reservation endpoints

Public: `GET /api/courses`, `GET /api/class-sessions?from=YYYY-MM-DD&to=YYYY-MM-DD`, `GET /api/class-sessions/{id}`. Only active, publicly visible courses and their sessions appear; cancelled occurrences remain visibly cancelled. Internal notes and participants are excluded.

Staff: `GET /api/courses/manage`, `POST /api/courses`, `PUT /api/courses/{id}`; `GET/POST /api/class-series`, `PUT /api/class-series/{id}`, `POST /api/class-series/generate`; `GET /api/class-sessions/manage`, `PUT /api/class-sessions/{id}`, `POST /api/class-sessions/{id}/cancel`; `GET/POST /api/class-sessions/{id}/reservations`, `DELETE /api/class-sessions/{id}/reservations/{memberId}`.

Members: `GET /api/me/class-reservations`, `POST/DELETE /api/me/class-reservations/{sessionId}`.

## 9. Frontend pages

Public-site: real `/connexion`, `/changer-mot-de-passe`, contact-only `/rejoindre`, API-backed `/cours`. Protected `/espace-membre` and subscription, card, attendance, payments, history and profile pages use own data; new `/espace-membre/cours` and `/espace-membre/reservations` support booking/cancellation.

Admin-console: `/connexion`, `/changer-mot-de-passe`, `/`, `/adherents`, `/employes` (ADMIN only), `/abonnements`, `/presences`, `/paiements`, `/cours`, `/reservations`, `/parametres`. Creation/reset dialogs show the temporary secret once, with a copy action. Branded dialogs confirm status changes and cancellations. Shared typed API client centralizes all requests/errors/authentication. The separate member-portal continues to link to the authoritative public-site member area.

Public planning and course catalog refresh on focus, visibility restoration and every 30 seconds while visible. Date changes reload the selected week; stale responses cannot overwrite a newer week. A course definition needs scheduled dates before it can appear in the weekly planner.

## 10. Bootstrap administrator

Startup serializes initialization using a PostgreSQL advisory transaction lock, imports unlinked legacy profiles safely, and creates the administrator only if none exists. Production requires configured bootstrap email/password. Development defaults to `admin@gympark.local` and a cryptographically random temporary password. The database enforces the single-admin invariant even with concurrent application startups. Duplicate legacy emails or multiple administrators abort import for correction.

## 11. Exact initial credential instructions

From the repository root:

```sh
scripts/start-postgres.sh
scripts/start-api.sh
```

In another terminal, retrieve the development first-run output:

```sh
sed -n '/GYMPARK FIRST SETUP/,+2p' .gympark/api.log
```

Use the displayed email/password at **http://localhost:5182/connexion**. Change it immediately when redirected. The log lives in ignored, private `.gympark/`; remove the first-setup log once the password is changed. Subsequent restarts neither reveal a password through the API nor reset it. Production credentials come from `GYMPARK_BOOTSTRAP_ADMIN_EMAIL` / `GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD` in your secret manager, not development log output.

## 12. Temporary passwords

Provisioning/reset generates 96 random bits encoded as a copyable hexadecimal string with a policy-compliant prefix. Only its PBKDF2 hash is persisted. The plaintext appears only in the successful provisioning/reset response and the current modal; closing the modal clears frontend state. Password reset creates a new secret, sets `MustChangePassword`, clears lockout and increments session version. No email delivery is implemented.

## 13. Forced password change

Temporary login creates a restricted authenticated session. UI redirects immediately to the change page, while API middleware independently rejects every unrelated API request with 403 and `password_change_required`. Auth me/change/logout/login remain available. Successful password change verifies the current password and policy/confirmation, invalidates old sessions, clears the flag and issues a replacement cookie. Old temporary passwords fail thereafter.

## 14. Recurrence and timezone

Once/Daily/Weekly series materialize a rolling horizon of 84 days in configured `Africa/Tunis`. Generation runs at startup, on schedule save, through an explicit staff endpoint and every six hours. Unique `(SeriesId, OccurrenceDate)` makes repeated generation idempotent. Local dates/time rules are converted to UTC timestamps for storage; UI converts back using the configured timezone, independently of the browser zone.

Editing supports one occurrence or future series from an effective date. Past sessions are untouched. Booked occurrences and explicit per-session overrides are preserved with a warning; other future occurrences update or soft-cancel. Staff cancellation marks a session cancelled and preserves all reservation links. No infinite generation or hard deletion occurs.

## 15. Capacity and eligibility

Booking uses a transaction with a conditional PostgreSQL row update (`BookedCount < Capacity`) before inserting/reactivating the unique member/session reservation. Concurrent writers serialize on the session row and recheck capacity; failed bookings roll back the increment. Cancellation uses the same lock order and releases a place once. Single-session capacity cannot be reduced below active bookings. Staff bookings obey the same limit.

Inactive/suspended accounts cannot reserve. Optional active-subscription validation is isolated in `BookingEligibility` and defaults off until real membership records are validated. It checks status/dates when enabled; morning windows and session-pack consumption are not enforced in this phase.

## 16. Tests

- Two PostgreSQL-backed .NET integration scenarios pass. They cover administrator/employee/member permissions, anonymous 401, normalization/uniqueness, ignored client role escalation, forced password change, old-password rejection, reset/deactivation revocation, single bootstrap, no hash/secret retrieval, own identity, public/privacy filters, recurring publication, UTC conversion, idempotency, booked-session preservation, cancellation, manual booking and real operation records.
- Concurrent booking: six members race for one remaining place in a capacity-two session; exactly one succeeds and five receive 409. Duplicate reservations and lowering capacity below current bookings are rejected.
- Migration scenario upgrades a baseline PostgreSQL database containing a legacy member, preserves its profile/hash columns and imports a separate reset-required identity.
- Eleven existing Playwright tests pass: public/protected route behavior at 1440/1024/768/390/320px, runtime errors, overflow, images, mobile keyboard navigation, pricing/promotion and Tunis opening hours.
- One real browser acceptance scenario passes with an isolated PostgreSQL database: administrator first login, creation of member/employee, employee restrictions and member provisioning, recurring Monday/Wednesday publication, already-open public planner/catalog refresh, per-session coach edit, member first login, booking/full/cancel/capacity recovery, private participant visibility and responsive staff/member routes (including 320px member cards).

Tests generate temporary data only in isolated databases and remove them after completion. Screenshots are generated under ignored `frontend/apps/public-site/artifacts/`.

## 17. Builds

All three React/TypeScript production builds pass. .NET solution builds successfully. Workspace lint passes. PostgreSQL migrations apply successfully on both fresh and baseline databases. See README for exact commands and local prerequisites.

## 18. Limitations

No refresh tokens, automatic emails, password self-service recovery, waitlist, class attendance/no-show workflow or cancellation notifications. Sessions expire after one hour. No bank processing or reconciliation; subscriptions/payments/attendance are manual staff records. The operation lists show the latest 200 records. Loyalty, rewards, challenges, referrals, notifications and support remain clearly labelled demonstrations. No QR admission hardware integration. Production needs HTTPS, same-site frontend/API deployment, configured secrets/CORS, backups and operator-managed migration rollout. SQL Server data transfer and SQL Server migration execution were not performed.

## 19. Changed files

- Domain: `backend/src/GymPlatform.Domain/Entities/{Accounts,Courses,Membership,Staff}.cs`.
- Persistence: `GymDbContext.cs`, `PostgresGymDbContext.cs`, infrastructure package reference, provider migrations/snapshots and migration tooling host.
- API: `Program.cs`, configuration/package reference, `Auth/`, `Contracts/`, `Services/` and account/auth/course/member-data controllers.
- Frontend shared: `packages/api-client` types/requests/auth provider; `packages/design-system` modal and functional styles.
- Admin-console: router/guards/shell, authentication screens and `pages/{AccountsPage,CoursesPage,OperationsPage}.tsx`, styles and app entry.
- Public-site: routes/guards, login/change/signup, real classes/planner, member data/courses/reservations, auth/member layouts, button disabled support and minimal functional copy/styles.
- Member-portal: environment-aware member-entry copy/link and dependencies.
- Verification/operations: backend integration tests, browser acceptance/config and existing route assertions; `scripts/start-postgres.sh`, `start-api.sh`, `test-web.sh`; app `.env.example` files; solution, package lock, `.gitignore`, README and this report.

`prompt1.txt` contains the user's updated task input and was not rewritten by this implementation. No commit or push was performed in this phase.

## Phase 1 Spinning — espace adhérent (3 décembre 2026)

Cette section décrit l’état actuel et remplace, pour l’espace adhérent, les descriptions historiques des sections précédentes.

### Architecture et périmètre

L’authentification existante (cookie HttpOnly, rôles, changement obligatoire du mot de passe et contrôle CSRF) est conservée. Le site vitrine, ses ancres/ScrollSpy, ses icônes iOS et les interfaces administrateur/employé ne sont pas modifiés.

L’espace adhérent ne contient plus que **Accueil**, **Réserver**, **Mes réservations**. Il présente les compteurs d’absences, le statut autorisé/bloqué, le prochain cours, toutes les séances futures, un plan de vélos issu du backend, la confirmation immédiate et l’annulation avec confirmation. Les disponibilités sont relues après mutation, au retour dans l’application et toutes les 15 secondes lorsque la page est visible. Les conflits de réservation sont expliqués et le plan rechargé. Les horaires sont affichés en `Africa/Tunis`, au format 24 heures.

Les anciens écrans adhérent et leurs démonstrations ont été retirés après analyse de leurs dépendances. `/espace-membre/cours` redirige vers `/espace-membre/reserver`; les autres anciennes routes adhérent redirigent vers l’accueil adhérent. Les données historiques sont conservées. Le POST adhérent historique `/api/me/class-reservations/{sessionId}` répond désormais 410 : il ne permet plus de contourner le nouveau périmètre. Les API et opérations de réservation manuelle de l’équipe restent disponibles.

### Modèle et migration

Migration PostgreSQL : `20261203194845_SpinningReservations` (fichier principal, Designer et snapshot EF actualisé). Elle ajoute huit tables : `SpinBikes`, `SpinLayouts`, `SpinLayoutBikes`, `SpinSessions`, `SpinReservations`, `SpinMemberCounters`, `SpinPolicies`, `SpinAudits`. Aucun ancien enregistrement ni aucune ancienne table n’est supprimé par la migration montante.

- Le vélo possède un UUID stable. Les positions et numéros visibles 1 à N appartiennent à une version de plan immuable.
- Chaque séance référence sa version du plan. Une nouvelle disposition ne change jamais les places des séances déjà programmées : elle sert aux nouvelles séances. Pour réutiliser un vélo dans un nouveau plan, transmettre son `bikeId`; omettre le champ crée une nouvelle identité physique.
- Une réservation référence la séance, la version et l’UUID du vélo par clés étrangères composites. Son numéro est également conservé pour l’historique.
- Le coach est fourni comme métadonnée non réservable, sans UUID de vélo ni place dans les capacités.
- Les contraintes uniques filtrées sur séance/vélo et séance/adhérent excluent les réservations annulées. Les transactions verrouillent l’adhérent puis la séance pour sérialiser les réservations concurrentes et les sanctions.
- Les présences/absences sont déclarées manuellement après la fin de la séance. Une déclaration identique répétée est sans effet; une présence/absence déjà enregistrée ne peut pas être remplacée par l’autre statut. Les compteurs et l’audit sont enregistrés dans une même transaction.
- Une réinitialisation ne touche qu’au compteur de sanction. Les absences totales, l’auteur, l’heure et l’historique de réinitialisation sont conservés. Aucune réservation existante n’est annulée à cause d’une sanction.
- La politique initiale autorise l’annulation jusqu’à une heure avant la séance. Ce paramètre persistant est modifiable uniquement par l’administrateur. Le seuil est inclus, y compris exactement au début pour un délai nul. L’horloge du serveur fait autorité.

Aucun plan ni aucune séance fictive n’est créé au démarrage. Le plan réel doit être renseigné par une personne autorisée via l’API en attendant la phase 2. La migration concerne PostgreSQL, utilisé par l’application actuelle; aucune nouvelle migration SQL Server n’est fournie.

### API ajoutées

Toutes les routes suivantes sont sous `/api/spinning`, requièrent une session valide et un mot de passe déjà changé. Les écritures utilisent le contrôle CSRF existant (`X-GymPark-Request: 1` et origine autorisée).

| Méthode / route | Rôle | Usage |
|---|---|---|
| GET `/sessions` | Adhérent / équipe | Toutes les séances futures et places disponibles |
| GET `/sessions/{id}` | Adhérent / équipe | Plan, coach, UUID, numéros et états disponibles/occupés/ma réservation, sans identité des autres adhérents |
| GET `/me` | Adhérent | Compteurs, sanction, nombre à venir et prochain cours |
| GET `/reservations` | Adhérent | Uniquement ses propres réservations et droit d’annulation calculé |
| POST `/sessions/{id}/reservations` | Adhérent | `{ "bikeId": "UUID" }`, réservation pour soi uniquement |
| DELETE `/reservations/{id}` | Adhérent | Annulation de sa réservation selon la politique courante |
| GET / POST `/layouts` | Employé / administrateur | Lire les versions / créer une version immuable du plan |
| POST `/sessions` | Employé / administrateur | Programmer une séance Spinning avec un `layoutId` |
| GET `/sessions/{id}/reservations` | Employé / administrateur | Réservations de la séance |
| POST `/reservations/{id}/attendance` | Employé / administrateur | `{ "status": "Present" }` ou `"Absent"` |
| POST `/members/{memberId}/reset-sanction` | Employé / administrateur | Remettre uniquement la sanction à zéro |
| GET `/members/{memberId}/audit` | Employé / administrateur | Historique des déclarations et réinitialisations |
| GET `/policy` | Employé / administrateur | Lire la politique |
| PUT `/policy` | Administrateur | `{ "cancellationEnabled": true, "cancellationDeadlineHours": 1 }` |

Exemple de **structure de requête**, à adapter au plan physique réel (ceci n’est pas une configuration intégrée à l’application) :

```json
{ "bikes": [
  { "row": 0, "column": 0 },
  { "row": 0, "column": 1 },
  { "row": 1, "column": 0 }
] }
```

Pour une nouvelle version, reprendre les `bikeId` retournés pour conserver les mêmes vélos. Les positions sont des entiers positifs ou nuls, distincts, triés par ligne puis colonne. Les lignes peuvent avoir des longueurs différentes et des espaces; le navigateur conserve cette disposition et propose un défilement interne sur écran étroit.

Une séance attend `layoutId`, `startsAt`, `endsAt`, avec des dates ISO 8601 **incluant leur décalage horaire** (par exemple `+01:00` pour Tunis). Choisir une date future. Les créneaux qui se chevauchent avec les mêmes vélos sont rejetés.

### Vérification et démarrage local

Prérequis : Node/npm, PostgreSQL 16+, .NET SDK 8. Sur cette machine, le SDK de test se trouve dans `/tmp/gym-park-dotnet`; ce répertoire est temporaire. Installer durablement .NET 8 ou ajouter ce dossier au PATH pour rejouer les commandes tant qu’il existe.

```sh
export PATH="/tmp/gym-park-dotnet:$PATH"
scripts/start-postgres.sh
source .gympark/database.env
dotnet build GymPlatform.sln
dotnet test backend/tests/GymPlatform.Tests
npm --prefix frontend run build --workspaces --if-present
npm --prefix frontend run lint --workspaces --if-present
npm --prefix frontend run test -w apps/public-site -- business.spec.ts single-page.spec.ts
GYMPARK_PLAYWRIGHT_CONFIG=playwright.spinning.config.ts scripts/test-web.sh
scripts/test-web.sh real-flow.spec.ts
```

Les tests backend et navigateur créent leurs propres bases PostgreSQL et les suppriment à la fin. Les tests navigateur créent des comptes et plans irréguliers uniquement dans ces bases, puis font une connexion réelle, un changement de mot de passe, une réservation, la consultation du tableau de bord, une annulation et une déconnexion. Les captures sont dans `frontend/apps/public-site/artifacts/spinning-*.png`. Chrome doit être installé; installer WebKit de Playwright au besoin (`cd frontend/apps/public-site && npx playwright install webkit`).

Pour utiliser l’application hors tests, lancer `scripts/start-api.sh`, puis `npm --prefix frontend run dev:public` et, si nécessaire, `npm --prefix frontend run dev:admin` dans des terminaux séparés. Ouvrir `http://localhost:5180/connexion`. Les migrations de développement sont appliquées au démarrage de l’API. Créer un adhérent depuis l’administration existante, puis configurer le plan et les séances via les API staff ci-dessus (Swagger disponible en développement à `http://localhost:5154/swagger`). Swagger décrit les API. Pour se connecter via `/api/auth/login`, changer le mot de passe via `/api/auth/change-password` si nécessaire, puis effectuer les écritures, utiliser un client HTTP qui conserve le cookie et transmet `X-GymPark-Request: 1`, y compris à la connexion.

Pour tester sur un iPhone réel connecté au **même Wi-Fi**, remplacer `IP_DU_MAC` par l’adresse réseau du Mac :

1. Charger `.gympark/database.env` et `.gympark/auth.env` dans le terminal API après un premier démarrage local. Garder ces fichiers privés.
2. Lancer l’API avec `ASPNETCORE_ENVIRONMENT=Development Frontend__Origins__3=http://IP_DU_MAC:5180 dotnet run --no-launch-profile --project backend/src/GymPlatform.Api --urls http://0.0.0.0:5154`.
3. Lancer le frontend avec `VITE_API_BASE_URL=http://IP_DU_MAC:5154/api npm --prefix frontend run dev -w apps/public-site -- --host 0.0.0.0`.
4. Ouvrir `http://IP_DU_MAC:5180/connexion` dans Safari, se connecter et ouvrir l’espace adhérent. Depuis cet espace, utiliser « Ajouter à l’écran d’accueil ».
5. Vérifier les trois onglets, le plan horizontal et la barre inférieure. Le manifest spécifique `member.webmanifest` ouvre `/espace-membre`; une session expirée redirige vers la connexion. Le manifest du site vitrine reste inchangé. Aucun mode hors ligne n’est ajouté.

Les validations automatiques utilisent une émulation iPhone/WebKit et Android/Chrome; elles ne remplacent pas un essai sur appareil physique. Aucun déploiement en production n’a été effectué.

### Réservé à la phase 2

Nouvelles interfaces administrateur/employé, éditeur visuel de la salle, programmation/modification des séances par interface, écrans de présences/absences, réinitialisation des sanctions par interface et écran de politique d’annulation. Le backend de configuration, programmation, déclaration et réinitialisation est prêt pour ces interfaces. Les séances et dispositions historiques restent immuables afin de protéger les réservations.

### Résultats de la validation

- Build .NET de la solution : réussi, sans avertissement ni erreur.
- Tests .NET avec PostgreSQL réel : **5 réussis**, aucun ignoré. Ils couvrent notamment les courses de réservation, les droits, les plans immuables/irréguliers, les seuils d’annulation inclusifs (y compris zéro heure), les compteurs atomiques et la conservation des anciennes données lors des migrations.
- Tests navigateur Spinning avec API et base isolées : **3 réussis**, desktop Chrome, iPhone/WebKit et Android/Chrome. Connexion et changement initial du mot de passe, trois onglets, plan dynamique, réservation, prochain cours, annulation désactivée puis autorisée, libération, redirections et déconnexion sont vérifiés.
- Tests navigateur publics : **13 réussis**, incluant responsive et navigation Single Page.
- Parcours navigateur administration/employé/adhérent existant adapté au nouveau périmètre : **1 réussi**.
- Builds de production des trois applications frontend : réussis. Build du site public relancé après la dernière correction du format horaire : réussi.
- Lint des workspaces et `git diff --check` : réussis.
- Contrôle visuel des captures desktop et iPhone : identité sombre/vert conservée, navigation inférieure fixe, plan irrégulier avec défilement interne. Horaires uniformisés sur 24 heures et vérifiés sur les trois navigateurs.

Les validations ont utilisé uniquement des bases temporaires. La migration Spinning n’a pas été appliquée à la base locale de travail ni à une base de production; elle sera appliquée au prochain démarrage de l’API en développement. Aucun déploiement, commit ou push n’a été effectué. La vérification d’ajout à l’écran d’accueil sur un iPhone physique reste à effectuer avec la procédure ci-dessus; la validation automatisée vérifie le manifest adhérent et le parcours WebKit, sans prétendre tester l’installation réelle par Safari.

### Liste complète des fichiers de cette phase

`M` : modifié; `A` : ajouté; `D` : supprimé (anciennes interfaces adhérent devenues inutiles).

```text
M	IMPLEMENTATION.md
A	backend/src/GymPlatform.Api/Contracts/Spinning.cs
M	backend/src/GymPlatform.Api/Controllers/CoursesControllers.cs
A	backend/src/GymPlatform.Api/Controllers/SpinningController.cs
M	backend/src/GymPlatform.Api/Program.cs
A	backend/src/GymPlatform.Api/Services/SpinningService.cs
A	backend/src/GymPlatform.Domain/Entities/Spinning.cs
M	backend/src/GymPlatform.Infrastructure/GymDbContext.cs
A	backend/src/GymPlatform.Infrastructure/Migrations/Postgres/20261203194845_SpinningReservations.Designer.cs
A	backend/src/GymPlatform.Infrastructure/Migrations/Postgres/20261203194845_SpinningReservations.cs
M	backend/src/GymPlatform.Infrastructure/Migrations/Postgres/PostgresGymDbContextModelSnapshot.cs
A	backend/src/GymPlatform.Infrastructure/SpinningModel.cs
M	backend/tests/GymPlatform.Tests/IntegrationTests.cs
A	backend/tests/GymPlatform.Tests/SpinningTests.cs
M	frontend/apps/public-site/acceptance/real-flow.spec.ts
A	frontend/apps/public-site/acceptance/spinning.spec.ts
A	frontend/apps/public-site/playwright.spinning.config.ts
A	frontend/apps/public-site/public/member.webmanifest
M	frontend/apps/public-site/src/App.tsx
D	frontend/apps/public-site/src/components/member/DashboardLayout.module.css
D	frontend/apps/public-site/src/components/member/DashboardLayout.tsx
D	frontend/apps/public-site/src/lib/demoData.ts
D	frontend/apps/public-site/src/pages/Dashboard.module.css
D	frontend/apps/public-site/src/pages/Dashboard.tsx
D	frontend/apps/public-site/src/pages/member/Attendance.module.css
D	frontend/apps/public-site/src/pages/member/Attendance.tsx
D	frontend/apps/public-site/src/pages/member/Challenges.module.css
D	frontend/apps/public-site/src/pages/member/Challenges.tsx
D	frontend/apps/public-site/src/pages/member/History.module.css
D	frontend/apps/public-site/src/pages/member/History.tsx
D	frontend/apps/public-site/src/pages/member/LoyaltyDashboard.module.css
D	frontend/apps/public-site/src/pages/member/LoyaltyDashboard.tsx
D	frontend/apps/public-site/src/pages/member/MemberCard.module.css
D	frontend/apps/public-site/src/pages/member/MemberCard.tsx
D	frontend/apps/public-site/src/pages/member/MemberCourses.tsx
D	frontend/apps/public-site/src/pages/member/MemberDataPage.tsx
D	frontend/apps/public-site/src/pages/member/Membership.tsx
D	frontend/apps/public-site/src/pages/member/Notifications.module.css
D	frontend/apps/public-site/src/pages/member/Notifications.tsx
D	frontend/apps/public-site/src/pages/member/Payments.tsx
D	frontend/apps/public-site/src/pages/member/Profile.tsx
D	frontend/apps/public-site/src/pages/member/Referral.module.css
D	frontend/apps/public-site/src/pages/member/Referral.tsx
D	frontend/apps/public-site/src/pages/member/Rewards.module.css
D	frontend/apps/public-site/src/pages/member/Rewards.tsx
D	frontend/apps/public-site/src/pages/member/Support.module.css
D	frontend/apps/public-site/src/pages/member/Support.tsx
D	frontend/apps/public-site/src/pages/member/member.module.css
A	frontend/apps/public-site/src/pages/spinning/Booking.tsx
A	frontend/apps/public-site/src/pages/spinning/Dashboard.tsx
A	frontend/apps/public-site/src/pages/spinning/MemberShell.tsx
A	frontend/apps/public-site/src/pages/spinning/Reservations.tsx
A	frontend/apps/public-site/src/pages/spinning/Spinning.module.css
A	frontend/apps/public-site/src/pages/spinning/api.ts
A	frontend/apps/public-site/src/pages/spinning/useResource.ts
M	scripts/test-web.sh
```


## Phase 2 — administration et employés (4 décembre 2026)

Cette section décrit l’état courant et remplace les règles des phases précédentes lorsqu’elles diffèrent (administrateur unique, seuil fixe de deux absences, refus de correction des présences et tarifs statiques).

### Fonctionnalités et architecture

L’interface commune de l’équipe contient Tableau de bord, Adhérents, Employés, Salle de Spinning, Séances de Spinning, Réservations et présences, Paramètres et Historique des actions. Les trois rubriques administrateur sont retirées de la navigation employé et protégées dans les routes et API. La navigation est persistante; le menu mobile se ferme après sélection. Les anciens écrans de cours génériques, paiements et abonnements individuels ont été supprimés après contrôle des imports. Leurs données et API historiques sont conservées.

Les comptes réutilisent l’authentification cookie existante. Connexion par username ou e-mail; suggestion `prenom.nom` sans accents, suffixe en cas de doublon, modification possible, index unique en base. La recherche est normalisée (accents/casse) et couvre prénom, nom, username, téléphone et e-mail. Les employés et administrateurs peuvent gérer les adhérents; seuls les administrateurs gèrent les comptes d’équipe et leurs rôles. La fiche adhérent montre les deux compteurs, l’éligibilité, les cours effectués, les réservations à venir et l’historique.

La création et la réinitialisation génèrent un secret cryptographique, affiché une seule fois dans une fenêtre avec copie, WhatsApp prérempli et envoi SMTP explicite. Seul le hash est stocké. Expiration configurable, 72 heures par défaut; changement obligatoire avant accès aux fonctionnalités. Un reset invalide les anciennes sessions. Le bootstrap d’une base neuve nécessite maintenant un secret configuré par environnement et ne l’imprime jamais dans les logs. Les mots de passe existants ne sont pas remplacés par cette migration.

Les mutations de comptes sont sérialisées par un verrou PostgreSQL transactionnel commun; le contrôle du dernier administrateur actif est effectué sous ce verrou, pour la désactivation comme pour la rétrogradation. Compte actif/désactivé et sanction individuelle restent indépendants.

L’éditeur ajoute un vélo à droite ou une ligne derrière, supprime une sélection, retire les lignes vides et renumérote 1 à N. Le coach est non réservable/non supprimable. Les UUID physiques sont conservés. Le serveur refuse tout retrait d’un vélo ayant une réservation future confirmée. Chaque sauvegarde publie une nouvelle version; les séances existantes restent attachées à leur plan d’origine. Le `baseLayoutId` permet de refuser une sauvegarde provenant d’un éditeur devenu obsolète. Les lignes ne sont pas redistribuées selon la largeur d’écran : elles défilent à l’intérieur du plan.

La programmation unique/récurrente convertit les dates et heures locales `Africa/Tunis` en UTC. Le serveur calcule l’aperçu, puis revérifie tous les créneaux dans une transaction avant de créer les occurrences. Un chevauchement annule toute la création. La salle est unique, même si deux versions contiennent des vélos différents. Une séance future peut changer d’horaire; son plan reste figé. L’annulation par le club annule les réservations sans absence et sans appliquer le délai adhérent. Une séance terminée utilise la correction de présence, pas l’annulation rétroactive.

La réservation pour un adhérent réutilise exactement le service de réservation de la phase 1. Les mutations Spinning prennent le verrou de politique/salle puis les verrous adhérent/séance : plan, planning, réservation, sanction et présence restent cohérents face aux appels simultanés.

Les présences se renseignent après la fin de la séance, individuellement ou par lot atomique. Une répétition identique est sans effet. Une correction Absent → Présent diminue le total; elle diminue la sanction uniquement si l’absence appartient encore à la période de sanction courante. Chaque reset incrémente un numéro de période (`SanctionEpoch`), ce qui évite les ambiguïtés de comparaison de dates ou de déclarations simultanées. La migration rattache les anciennes absences à leur période à partir de l’audit de phase 1. Les compteurs restent non négatifs et les corrections sont tracées.

Le seuil et l’activation des sanctions sont persistants. Les absences continuent d’alimenter les compteurs lorsque les sanctions sont désactivées. L’éligibilité est recalculée à chaque lecture/réservation; les réservations déjà confirmées restent valables. L’espace adhérent utilise le seuil courant dans ses messages et sa progression. Le délai d’annulation demeure inclusif, avec zéro heure autorisé.

Les huit formules publiques et leurs descriptions sont conservées. Les prix initiaux proviennent du projet : matin 1/3 mois **80/210 TND**, libre 1/3/6/12 mois **130/320/530/890 TND**, 20 séances **200 TND**, 2 semaines **70 TND**. Les montants des captures n’ont pas été utilisés comme données métier. Les prix sont des `decimal` PostgreSQL `numeric(12,3)`; les pourcentages ont deux décimales, les résultats sont arrondis au millime côté serveur. L’aperçu utilise le même calcul serveur. Les promotions conservent les tarifs standards et les valeurs configurées lorsqu’elles sont désactivées.

Le site lit `/api/public/pricing`, sans données personnelles. Tarifs, promotion et visibilité se rafraîchissent au retour sur l’onglet et toutes les 15 secondes lorsqu’il est visible. La désactivation de la section supprime son contenu, ses liens et son entrée desktop/mobile; Contact devient 03. Réactivation : Contact redevient 04. Les ancres anciennes sont adaptées et le ScrollSpy reste fondé sur les sections présentes. La page Rejoindre utilise aussi les prix persistés. La charte, les autres sections publiques et les fichiers d’icônes Apple/manifest sont conservés.

### Migrations de la phase 2

- `20261204045620_SpinningAdministration` (+ Designer et snapshot) : champs de comptes, suppression de l’ancien index limitant à un seul administrateur, index unique Username, annulation de séance, périodes de sanction, politique configurable, métadonnées d’audit et deux tables `PublicPrices`/`PublicPricingSettings` initialisées depuis le catalogue existant. Backfill des usernames existants sans conflit, des téléphones, du plan courant et des anciennes absences. Les comptes migrés restent accessibles par leur e-mail.
- `20261204054428_AccountSearch` (+ Designer et snapshot) : champ de recherche normalisé, rempli par le bootstrap pour les comptes existants.

Aucune table historique n’est supprimée dans les migrations montantes. PostgreSQL uniquement, conformément au runtime actuel; pas de nouvelle migration SQL Server. Les migrations ont été appliquées à la base locale après sauvegarde privée dans `.gympark/backups/before-phase2.dump`. Aucune base de production n’a été modifiée. Un retour à l’ancien index administrateur unique nécessite de résoudre les administrateurs supplémentaires avant une migration descendante.

### API créées ou étendues

| API | Accès / comportement |
| --- | --- |
| POST `/api/auth/login` | Username ou e-mail dans le champ `email` existant; expiration du secret temporaire contrôlée |
| GET/POST `/api/members`, GET/PUT `/api/members/{id}` | Équipe; username/téléphone/statut, recherche et filtre `sanctioned=true` |
| GET/POST `/api/employees`, GET/PUT `/api/employees/{id}` | Administrateur; inclut employés et administrateurs, champ `isAdmin` |
| POST `/api/{members\|employees}/{id}/reset-password`, `/reactivate`, `/deactivate` | Routes existantes conservées; protections renforcées |
| GET `/api/{members\|employees}/suggest-username` | Même permission que le groupe; `firstName`, `lastName`; réponse `{username}` |
| POST `/api/{members\|employees}/{id}/send-credentials` | Même permission; `{temporaryPassword}` validé contre le hash courant; SMTP explicite |
| GET `/api/spinning/overview` | Équipe; indicateurs du tableau de bord |
| GET `/api/spinning/members/{id}` | Équipe; compteurs, cours effectués, réservations et présences |
| GET/POST `/api/spinning/layouts` | Équipe; version courante en premier, protection des vélos réservés, `baseLayoutId` optionnel pour les clients historiques |
| GET `/api/spinning/manage/sessions?from=…&to=…` | Équipe; séances passées/futures/annulées dans la période choisie |
| POST `/api/spinning/schedule/preview` | Équipe; `{layoutId,startDate,endDate,weekdays,startTime,endTime}`; jours 0=dimanche à 6=samedi, heures `HH:mm:ss` |
| POST `/api/spinning/schedule` | Équipe; même contrat, création transactionnelle des occurrences |
| PUT `/api/spinning/sessions/{id}` | Équipe; modification des horaires d’une séance future, plan conservé |
| POST `/api/spinning/sessions/{id}/cancel` | Équipe; annulation par le club et des réservations associées |
| POST `/api/spinning/sessions/{id}/staff-reservations` | Équipe; `{memberId,bikeId}`, mêmes règles que l’adhérent |
| GET `/api/spinning/sessions/{id}/reservations` | Équipe; ajoute les noms aux réservations de séance |
| POST `/api/spinning/reservations/{id}/attendance` | Équipe; déclaration et correction, idempotence conservée |
| POST `/api/spinning/sessions/{id}/attendance` | Équipe; lot `{entries:[{reservationId,status}]}`, tout ou rien |
| POST `/api/spinning/members/{id}/reset-sanction` | Équipe; total conservé, nouvelle période de sanction |
| GET/PUT `/api/spinning/policy` | Administrateur uniquement; ajoute `sanctionsEnabled` et `sanctionThreshold` |
| GET `/api/spinning/me` | Adhérent; expose le seuil/activation pour adapter son interface |
| GET `/api/spinning/audit?page=…` | Administrateur; historique global paginé, auteur/instant/action/entité/détails |
| GET `/api/public/pricing` | Public; valeurs commerciales affichables, aucun prix si section masquée |
| GET/PUT `/api/settings/pricing` | Administrateur; prix, visibilité et promotion persistants |
| POST `/api/settings/pricing/preview` | Administrateur; aperçu exact des prix sans sauvegarde |

Les autres routes adhérent de la phase 1 sont conservées. Toutes les écritures authentifiées conservent cookie HttpOnly, contrôle d’origine et `X-GymPark-Request: 1`.

### Matrice des permissions implémentées

| Fonction | Administrateur | Employé | Adhérent / public |
| --- | --- | --- | --- |
| Gestion des adhérents, mots de passe et statuts | Oui | Oui | Non |
| Gestion des employés/administrateurs et rôles | Oui | Non | Non |
| Éditeur, programmation, réservation pour autrui | Oui | Oui | Non |
| Présences, corrections, reset individuel | Oui | Oui | Non |
| Historique individuel Spinning | Oui | Oui | Ses réservations uniquement |
| Politiques générales, tarifs, promotions, visibilité | Oui | Non | Lecture publique des valeurs affichables uniquement |
| Historique global des actions | Oui | Non | Non |
| Réservation et annulation personnelles | Via parcours équipe | Via parcours équipe | Adhérent authentifié, règles métier serveur |

### Configuration SMTP et mots de passe

Variables API : `Smtp__Host`, `Smtp__Port` (587 par défaut), `Smtp__EnableSsl` (true par défaut, STARTTLS), `Smtp__Username`, `Smtp__Password`, `Smtp__From`, `Frontend__PublicUrl`, `Frontend__AdminUrl`. Utiliser l’environnement ou un gestionnaire de secrets; ne pas les ajouter au dépôt. Le serveur SMTP doit autoriser l’adresse expéditrice.

`Auth__TemporaryPasswordHours` configure la validité (72 h par défaut, 1–8760 h). Sur une base neuve, fournir `GYMPARK_BOOTSTRAP_ADMIN_EMAIL` et `GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD` au premier démarrage, puis retirer ce secret de bootstrap après changement. Aucun secret n’est écrit dans le journal des actions ni dans les nouveaux logs applicatifs.

SMTP n’est pas configuré sur cette machine. Le bouton affiche donc une erreur explicite, sans prétendre avoir envoyé un e-mail. L’intégration a été testée avec un serveur SMTP local d’acceptation/refus; aucun e-mail externe ni message WhatsApp n’a été envoyé. La livraison réelle reste à tester avec la configuration du club. WhatsApp ouvre un message prérempli, et ne marque jamais automatiquement « envoyé ».

### Vérifications et limites

- Builds des trois applications (`admin-console`, `member-portal`, `public-site`) réussis avec `npm --prefix frontend run build --workspaces --if-present`. Compilation backend réussie pendant les tests .NET. Lint des trois applications réussi avec `npm --prefix frontend run lint --workspaces --if-present`; `git diff --check` sans erreur.
- Tests backend PostgreSQL réel : **9 réussis**, aucun ignoré. Authentification/permissions, usernames accentués et doublons, expiration/reset, protection simultanée du dernier administrateur, réservations concurrentes, plans versionnés, récurrence et doublons, annulation de séance, correction des absences avant/après reset, politiques, montants décimaux, SMTP accepté/refusé et migrations historiques.
- Tests Playwright administration : **5 réussis**, desktop 1440 px, iPhone/WebKit, Android/Chrome, tablette 820 px et mobile 320 px. Parcours complet comptes → salle → programmation → réservation → tarifs publics → présence/correction/reset. Les séances sont déplacées dans le passé uniquement par la fixture SQL de la base temporaire, jamais dans la base de travail.
- Tests Playwright adhérent : **3 réussis**, desktop, iPhone/WebKit, Android/Chrome.
- Tests Playwright publics : **22 réussis**, routes, tarifs de Rejoindre, responsive, ancres, menus, ScrollSpy, masquage/anciens liens et PNG Apple 180 × 180 accessible.
- Contrôle visuel des captures de salle, programmation et présences sur desktop et iPhone; rendus et défilement interne du plan contrôlés. Captures ignorées sous `frontend/apps/public-site/artifacts/admin-*.png`.
- Les données de test restent dans des bases temporaires supprimées en fin de suite. Aucun plan ou créneau fictif n’a été ajouté à la base locale de travail.
- Vérification physique de Safari / ajout à l’écran d’accueil encore à réaliser sur l’iPhone du club. Les tests WebKit ne prétendent pas remplacer une installation réelle.
- Aucun déploiement, commit ou push effectué. Les changements locaux des phases précédentes ont été préservés.

### Démarrage et test local Mac / iPhone

Les services locaux sont laissés en fonctionnement pour les essais. Le Mac a changé de réseau pendant la vérification : l’adresse actuelle constatée est **172.20.10.4** (l’ancienne `192.168.1.19` n’est plus attribuée).

- Administration/équipe : `http://172.20.10.4:5182/connexion` ou `http://localhost:5182/connexion` sur Mac.
- Adhérent : `http://172.20.10.4:5180/connexion` ou `http://localhost:5180/connexion` sur Mac.
- API locale : port 5154. Les mots de passe déjà choisis sont conservés; la connexion par e-mail reste disponible pour les comptes migrés.

Sur iPhone, rejoindre le même réseau que le Mac, ouvrir les liens dans Safari et utiliser un autre navigateur ou une session privée pour tester deux rôles simultanément. Les applications partagent leur cookie sur un même hôte. Depuis l’espace adhérent, « Ajouter à l’écran d’accueil » conserve le manifest et le logo existants.

Pour relancer ultérieurement :

```sh
export PATH="/tmp/gym-park-dotnet:$PATH" # ou un SDK .NET 8 installé durablement
scripts/start-postgres.sh
source .gympark/database.env
source .gympark/auth.env
# Remplacer IP_DU_MAC par l’adresse courante; changer les origines si le réseau change.
ASPNETCORE_ENVIRONMENT=Development \
Frontend__Origins__3=http://IP_DU_MAC:5180 \
Frontend__Origins__4=http://IP_DU_MAC:5182 \
Frontend__PublicUrl=http://IP_DU_MAC:5180 \
Frontend__AdminUrl=http://IP_DU_MAC:5182 \
dotnet run --no-launch-profile --project backend/src/GymPlatform.Api --urls http://0.0.0.0:5154
# Dans deux terminaux distincts :
npm --prefix frontend run dev -w apps/public-site -- --host 0.0.0.0
npm --prefix frontend run dev -w apps/admin-console -- --host 0.0.0.0
```

Sans `VITE_API_BASE_URL`, le frontend de développement utilise automatiquement le nom d’hôte courant et le port 5154. Les variables Vite explicites restent prioritaires. Pour tester le workflow : créer un adhérent, configurer le plan réel, programmer une séance future, réserver depuis l’adhérent ou l’équipe, puis utiliser une séance terminée pour les présences. Le réglage SMTP est indépendant; la copie/WhatsApp reste utilisable sans SMTP.


### Fichiers concernés par la phase 2

Les chemins ci-dessous sont relatifs au dépôt. Les fichiers Spinning de la phase 1 ont été étendus; leur présence comme fichiers non suivis dans Git ne signifie pas qu'ils ont été recréés pendant cette phase. Les suppressions historiques de l'espace adhérent visibles dans Git proviennent de la phase 1 et restent conservées.

**Backend — comptes, authentification et services**

```text
backend/src/GymPlatform.Api/Auth/AuthService.cs
backend/src/GymPlatform.Api/Auth/AuthSetup.cs
backend/src/GymPlatform.Api/Contracts/Accounts.cs
backend/src/GymPlatform.Api/Contracts/Spinning.cs
backend/src/GymPlatform.Api/Controllers/AccountsControllers.cs
backend/src/GymPlatform.Api/Controllers/SpinningController.cs
backend/src/GymPlatform.Api/Controllers/PublicPricingController.cs
backend/src/GymPlatform.Api/Services/AccountService.cs
backend/src/GymPlatform.Api/Services/BootstrapService.cs
backend/src/GymPlatform.Api/Services/CredentialDelivery.cs
backend/src/GymPlatform.Api/Services/SpinningService.cs
backend/src/GymPlatform.Api/Services/SpinningManagement.cs
backend/src/GymPlatform.Api/Services/PublicPricingService.cs
backend/src/GymPlatform.Api/Program.cs
```

**Modèles et migrations**

```text
backend/src/GymPlatform.Domain/Entities/Accounts.cs
backend/src/GymPlatform.Domain/Entities/Spinning.cs
backend/src/GymPlatform.Domain/Entities/PublicPricing.cs
backend/src/GymPlatform.Infrastructure/GymDbContext.cs
backend/src/GymPlatform.Infrastructure/SpinningModel.cs
backend/src/GymPlatform.Infrastructure/PublicPricingModel.cs
backend/src/GymPlatform.Infrastructure/Migrations/Postgres/20261204045620_SpinningAdministration.cs
backend/src/GymPlatform.Infrastructure/Migrations/Postgres/20261204045620_SpinningAdministration.Designer.cs
backend/src/GymPlatform.Infrastructure/Migrations/Postgres/20261204054428_AccountSearch.cs
backend/src/GymPlatform.Infrastructure/Migrations/Postgres/20261204054428_AccountSearch.Designer.cs
backend/src/GymPlatform.Infrastructure/Migrations/Postgres/PostgresGymDbContextModelSnapshot.cs
```

**Console d'administration**

```text
frontend/apps/admin-console/src/App.tsx
frontend/apps/admin-console/src/App.css
frontend/apps/admin-console/src/AuthPages.tsx
frontend/apps/admin-console/src/management.ts
frontend/apps/admin-console/src/management-data.ts
frontend/apps/admin-console/src/management-ui.tsx
frontend/apps/admin-console/src/useResource.ts
frontend/apps/admin-console/src/pages/AccountsPage.tsx
frontend/apps/admin-console/src/pages/OverviewPage.tsx
frontend/apps/admin-console/src/pages/RoomPage.tsx
frontend/apps/admin-console/src/pages/SessionsPage.tsx
frontend/apps/admin-console/src/pages/ReservationsPage.tsx
frontend/apps/admin-console/src/pages/SettingsPage.tsx
frontend/apps/admin-console/src/pages/AuditPage.tsx
```

Anciens écrans inutilisés supprimés : `frontend/apps/admin-console/src/pages/CoursesPage.tsx` et `frontend/apps/admin-console/src/pages/OperationsPage.tsx`.

**Site public, espace adhérent et composants partagés**

```text
frontend/apps/public-site/src/App.tsx
frontend/apps/public-site/src/main.tsx
frontend/apps/public-site/src/lib/PublicPricing.tsx
frontend/apps/public-site/src/lib/publicPricingContext.ts
frontend/apps/public-site/src/lib/usePublicNavigation.ts
frontend/apps/public-site/src/components/BrandSections.tsx
frontend/apps/public-site/src/components/layout/Header.tsx
frontend/apps/public-site/src/components/layout/Footer.tsx
frontend/apps/public-site/src/pages/Home.tsx
frontend/apps/public-site/src/pages/Login.tsx
frontend/apps/public-site/src/pages/Signup.tsx
frontend/apps/public-site/src/pages/Offers.tsx
frontend/apps/public-site/src/pages/spinning/api.ts
frontend/apps/public-site/src/pages/spinning/Dashboard.tsx
frontend/packages/api-client/src/index.ts
frontend/packages/api-client/src/types.ts
frontend/packages/design-system/src/Modal.tsx
```

**Tests et documentation**

```text
backend/tests/GymPlatform.Tests/AdministrationTests.cs
backend/tests/GymPlatform.Tests/CredentialEmailTests.cs
backend/tests/GymPlatform.Tests/SpinningTests.cs
frontend/apps/public-site/acceptance/real-flow.spec.ts
frontend/apps/public-site/acceptance/spinning.spec.ts
frontend/apps/public-site/playwright.administration.config.ts
frontend/apps/public-site/tests/single-page.spec.ts
scripts/start-api.sh
README.md
IMPLEMENTATION.md
```


## Accès unifié — 4 décembre 2026

À la demande du club, les trois rôles utilisent maintenant **la même application et la même page `/connexion`**, sur le port local 5180. Cette section remplace les indications précédentes d'accès séparé sur le port 5182.

- La connexion, le changement de mot de passe et la récupération d'accès n'affichent plus la navigation ni le pied de page du site vitrine. Le formulaire conserve le logo et la charte existants.
- Après authentification : ADMIN et EMPLOYEE ouvrent `/equipe`; MEMBER ouvre `/espace-membre`. Le changement obligatoire de mot de passe utilise le même écran pour les trois rôles, puis redirige selon le rôle. Les déplacements restent dans le même routeur et sur la même origine.
- Le rôle employé conserve son menu de cinq rubriques et ne peut pas consulter les paramètres, employés ou historique global. L'administrateur conserve les huit rubriques. Les contrôles serveur restent inchangés.
- Les accès directs à l'espace d'un autre rôle redirigent vers son propre espace. La déconnexion revient à `/connexion`.
- Les composants de gestion existants dans `admin-console/src` sont importés dans le build principal comme module chargé à la demande. Leurs styles sont limités à `.team-app`, pour préserver le site vitrine et l'espace adhérent lors des changements de page.
- Les anciens points d'entrée sur 5182 et 5181 servent uniquement de redirections de compatibilité. Le seul serveur frontend nécessaire est celui de `public-site` sur 5180. En cas d'hébergement d'un ancien point d'entrée sur un autre domaine, sa compilation nécessite `VITE_PUBLIC_SITE_URL` pointant vers l'application principale.
- La copie/WhatsApp et les e-mails de création ou réinitialisation utilisent tous `/connexion` de l'application principale. SMTP utilise uniquement `Frontend__PublicUrl`; `Frontend__AdminUrl` et `VITE_ADMIN_CONSOLE_URL` ne sont plus utilisés.
- Le manifest de l'application ouvre `/connexion`, qui retrouve le rôle de la session. Les identifiants de manifest existants et les icônes du logo sont conservés.

Fichiers concernés par cette unification :

```text
frontend/apps/public-site/src/App.tsx
frontend/apps/public-site/src/pages/Login.tsx
frontend/apps/public-site/src/pages/ChangePassword.tsx
frontend/apps/public-site/src/components/auth/RequireMember.tsx
frontend/apps/public-site/src/components/auth/AuthLayout.module.css
frontend/apps/public-site/src/pages/spinning/MemberShell.tsx
frontend/apps/public-site/public/member.webmanifest
frontend/apps/admin-console/src/App.tsx
frontend/apps/admin-console/src/App.css
frontend/apps/admin-console/src/AuthPages.tsx
frontend/apps/admin-console/src/main.tsx
frontend/apps/admin-console/src/pages/AccountsPage.tsx
frontend/apps/admin-console/src/pages/OverviewPage.tsx
frontend/apps/admin-console/src/pages/SessionsPage.tsx
frontend/apps/member-portal/src/App.tsx
frontend/packages/api-client/src/index.ts
backend/src/GymPlatform.Api/Services/CredentialDelivery.cs
frontend/apps/public-site/acceptance/real-flow.spec.ts
frontend/apps/public-site/acceptance/spinning.spec.ts
scripts/test-web.sh
README.md
IMPLEMENTATION.md
```

Aucune migration, aucun changement de compte ou de mot de passe, aucun déploiement. L'accès unique local est `http://172.20.10.4:5180/connexion` sur le réseau actuel du Mac, ou `http://localhost:5180/connexion` sur le Mac.

Validation de l'accès unifié : **9 tests backend et 30 tests Playwright réussis** (5 parcours complets de gestion sur desktop/iPhone/Android/tablette/320 px, 3 parcours de réservation adhérent, 22 contrôles du site public). Le parcours vérifie l'absence de navbar vitrine sur la connexion, le changement obligatoire du mot de passe, la même origine après connexion, le rechargement, les accès directs selon le rôle, la déconnexion, les anciens liens et l'URL commune dans WhatsApp. Builds et lint des trois workspaces réussis; `git diff --check` sans erreur. Captures de connexion desktop/iPhone et de gestion contrôlées visuellement. L'ouverture sur un iPhone physique reste à tester.

Les trois `frontend/apps/{public-site,admin-console,member-portal}/.env.example` ont également été nettoyés pour retirer l'ancienne variable `VITE_ADMIN_CONSOLE_URL`.


## Correction du lancement iOS — 4 décembre 2026

**Cause constatée dans les fichiers servis :** `index.html` annonçait initialement `/site.webmanifest`, qui contenait `start_url: /`. Le composant `App` remplaçait ensuite ce lien par `/member.webmanifest` (start_url `/connexion`, identité différente) dans un effet React. Le manifest déclaré au chargement et celui affiché après exécution JavaScript n'étaient donc pas cohérents. Le lancement sur la vitrine correspondait bien au start_url du manifest initial.

**Correction :** lien initial et permanent vers `/site.webmanifest`, start_url `/connexion`, suppression de la substitution du manifest par React. L'ancien fichier member reste accessible avec son start_url `/connexion`, sans changer les identités existantes. Logo, icônes, scope et mode standalone conservés. Si une ancienne icône ouvre encore `/`, une redirection vers `/connexion` s'applique uniquement au mode standalone (signal iOS `navigator.standalone` ou `display-mode: standalone`) ou au futur build applicatif explicitement configuré. Le navigateur normal conserve la vitrine à `/`. La connexion existante détermine le rôle et applique le changement obligatoire du mot de passe si nécessaire.

**Préparation des domaines :** `VITE_APP_MODE=app` ouvre la connexion à la racine du futur hôte applicatif. `VITE_APP_URL` distingue l'origine de l'application de `VITE_PUBLIC_SITE_URL`, utilisé pour revenir à la vitrine. Les liens d'identifiants et les anciens points d'entrée utilisent l'origine applicative. Les deux domaines peuvent servir le même code avec des configurations de build distinctes. Les exigences de proxy, d'origines API, d'e-mails et de cache sont documentées dans README. Aucun domaine n'est activé localement et aucun déploiement n'a été effectué.

La [spécification W3C du manifest](https://www.w3.org/TR/appmanifest/#start_url-member) définit start_url comme l'URL de lancement proposée, et impose sa même origine avec le document. Le mécanisme de secours tient compte du fait qu'un navigateur ou une icône existante peut conserver une autre URL. La séparation des domaines doit donc installer l'application depuis son propre domaine, avec `/connexion` comme chemin relatif.

Fichiers : `frontend/apps/public-site/index.html`, `public/site.webmanifest`, `src/App.tsx`, `.env.example`, `frontend/packages/api-client/src/index.ts`, les points d'entrée historiques admin/member, le composant équipe `App.tsx` et `AccountsPage.tsx`, les assertions manifest des tests existants, les nouveaux `playwright.webapp.config.ts`/`acceptance/webapp.spec.ts`, `scripts/test-web.sh`, README et ce rapport. Aucun style, icône, modèle de données ou endpoint métier modifié.


Validation : **27 tests Playwright Web App réussis** (9 scénarios sur desktop, iPhone/WebKit et Android/Chrome), **22 tests publics réussis**, builds des trois workspaces et lint réussis, `git diff --check` sans erreur. Les tests authentifiés utilisent une base PostgreSQL temporaire et les vrais cookies/API; aucun compte de travail n'a été modifié. Vérification supplémentaire via WebKit sur `http://192.168.1.198:5180` : navigation normale → `/#accueil`, standalone simulé → `/connexion`, sans erreur JavaScript. Le menu natif iOS « Ajouter à l'écran d'accueil » et l'icône sur un appareil physique restent à vérifier par l'utilisateur; aucune installation physique n'est revendiquée.
