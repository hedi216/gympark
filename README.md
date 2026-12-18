# Gym Park / GymPlatform

Public website, member area and staff console for Gym Park, Ezzahra. One React/TypeScript application, ASP.NET Core 8 API, EF Core 8 and **PostgreSQL 16+**. The approved dark branding and supplied assets are preserved.

## Migration vers cPanel (Laravel + MySQL/MariaDB)

Sur la branche `migration/cpanel-laravel-mysql`, l'API destinée à la production est dans [`laravel/`](laravel/README.md). Le frontend et Android ne changent pas.

- [Guide de déploiement cPanel](docs/DEPLOIEMENT_CPANEL.md)
- [Rapport de migration](MIGRATION_REPORT.md)
- Paquet à envoyer sur l'hébergement : `scripts/package-cpanel.sh`

Les sections suivantes décrivent l'ancienne API .NET / PostgreSQL, conservée comme référence jusqu'à la validation sur l'hébergement réel.

## Local startup

Prerequisites: Node.js/npm, .NET 8 SDK, PostgreSQL 16+ binaries (`brew install postgresql@16` on macOS).

```sh
scripts/start-postgres.sh
scripts/start-api.sh
```

The scripts create an isolated PostgreSQL cluster under ignored `.gympark/`, listening on localhost:55432, with a generated database password. API: http://localhost:5154. Development startup applies PostgreSQL migrations. The scripts use the installed `dotnet`, with a fallback to the temporary SDK at `/tmp/gym-park-dotnet/dotnet` on this workstation.

Start the unified application:

```sh
cd frontend
npm ci
npm run dev:public   # http://localhost:5180 — website and all account roles
```

### Initial administrator

On a **new database**, set `GYMPARK_BOOTSTRAP_ADMIN_EMAIL` and `GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD` in the API process environment before the first startup. Use a secure password of at least 12 characters including uppercase, lowercase, digit and symbol. The application never logs this credential. On an existing database, bootstrap preserves the accounts and passwords.

Open http://localhost:5180/connexion and sign in using the configured email. Choose a new password on the mandatory change screen. Login accepts either username or email. Temporary credentials expire after 72 hours by default (`Auth__TemporaryPasswordHours`, 1–8760 hours). Staff can issue a new temporary password manually; this invalidates previous sessions.

## Operational flow — phase 2

1. Administrator: manage **Employés**, including the administrator checkbox. The last active administrator cannot be deactivated or demoted, including concurrent changes.
2. Administrator or employee: create **Adhérents** with first name, last name, unique username, email, phone and active status. The suggested username handles accents and duplicates. Copy the one-time credentials, open a prefilled WhatsApp message, or send via configured SMTP. Opening WhatsApp does not mean a message was sent.
3. Open **Salle de Spinning**, add rows/bikes, select a bike to remove it, preview and save. Existing future reservations protect their bikes from removal; published session plans remain immutable.
4. Open **Séances de Spinning** and choose a single date or a bounded recurring period with weekdays and Tunis local times. Preview the count, then confirm. The server rejects room overlaps atomically.
5. Use **Réservations et présences** to book for a member under the same eligibility rules, record attendance after a session ends, or correct a mistaken attendance status. Reset sanctions from the member profile; total absences remain intact.
6. Administrator: use **Paramètres** for sanctions/cancellation and public prices/promotions/visibility. Changes persist in PostgreSQL and refresh in the member/public UI on focus and every 15 seconds while visible. **Historique des actions** provides the audit trail without passwords or technical secrets.

The member area has only Accueil, Réserver and Mes réservations. No artificial room, timetable or production sample data is created. Existing legacy business records remain in the database, but their old administrative screens have been removed.

## Configuration and deployment

`config/gym-park.json` remains the source for branding, supplied asset paths, contacts, Tunis timezone, opening hours, official subscription variants and registration fee. Rebuild after editing this file. Public standard prices, promotions and section visibility are now persisted in PostgreSQL and managed from Paramètres, without rebuilding. The old `classSessions` configuration is no longer the planner's source: operational courses/schedules come from PostgreSQL.

Optional frontend build-time variables in `.env.local` (development defaults use the current browser hostname):

```dotenv
VITE_API_BASE_URL=http://localhost:5154/api
VITE_PUBLIC_SITE_URL=http://localhost:5180
```

Production backend configuration:

- `ConnectionStrings__GymDb`: PostgreSQL connection string, including deployment-appropriate TLS settings.
- `GYMPARK_JWT_KEY`: persistent cryptographically random signing secret, at least 32 bytes.
- `GYMPARK_BOOTSTRAP_ADMIN_EMAIL` and `GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD`: required for the first administrator on an empty database; supply through your secret manager, then remove the bootstrap password after use.
- `Frontend__Origins__0`, `Frontend__Origins__1`, etc.: exact permitted frontend origins.
- `Booking__RequireActiveSubscription=true` once the club has imported/validated memberships. Default false; inactive/suspended accounts are always rejected.
- `Database__AutoMigrate`: default false outside development. Prefer applying reviewed migrations before starting production.

Use HTTPS and the same site for frontend/API hosts, e.g. subdomains of one domain or a same-origin reverse proxy. Session JWTs are carried in HttpOnly, production-Secure, SameSite=Lax cookies, with explicit credentialed CORS and custom-header/origin CSRF checks. Unrelated cross-site frontend/API deployments are not supported by this cookie configuration. Access lasts one hour; sign in again after expiry. Password reset, status changes, password changes and logout revoke affected sessions.

### Migrations

PostgreSQL context: `PostgresGymDbContext`. Provider-specific migrations:

- `20261002195534_InitialPostgres`: equivalent baseline for PostgreSQL.
- `20261002195536_AuthenticationAndCourses`: additive accounts/auth, course series/sessions/reservations and plan semantics.
- `20261203194845_SpinningReservations`: immutable layouts, bike reservations, counters and audit.
- `20261204045620_SpinningAdministration`: usernames, temporary-password expiry, multiple admins, session cancellation, sanction epochs, configurable policies and public pricing.
- `20261204054428_AccountSearch`: normalized search text populated at startup.

```sh
# Install dotnet-ef 8.x if needed, then from repository root:
source .gympark/database.env
dotnet ef database update --context PostgresGymDbContext \
  --project backend/src/GymPlatform.Infrastructure \
  --startup-project backend/tools/GymPlatform.Migrations
```

The original SQL Server initial migration is intact. `20261002195539_AuthenticationAndCoursesSqlServer` provides the additive schema path for an existing SQL Server database, but the running application now uses PostgreSQL. SQL Server-to-PostgreSQL data transfer is a separate operator-managed step; no automatic destructive conversion is performed. The SQL Server migration has not been executed against a SQL Server instance in this phase.

Legacy member/staff profiles are imported into centralized `UserAccount` identities at startup. Duplicate/invalid normalized emails stop import atomically for correction. Multiple administrators are supported; the last active administrator is protected. Legacy columns remain intact. Imported members require a staff password reset; an unrecognized legacy administrator hash requires the configured bootstrap temporary password for recovery. Recognized ASP.NET Identity staff hashes can be retained, with mandatory password change.

## Verification

```sh
dotnet build GymPlatform.sln
source .gympark/database.env
dotnet test backend/tests/GymPlatform.Tests
cd frontend
npm run build --workspaces --if-present
npm run lint --workspaces --if-present
npm run test -w apps/public-site
cd ..
scripts/test-web.sh
```

Backend tests create/drop isolated PostgreSQL test databases using the configured local database role (requires CREATEDB). They exercise real HTTP authentication, permissions, password/session invalidation, concurrent capacity enforcement, publication, recurrence and additive migration with legacy data. Browser acceptance uses a separate temporary database and servers on 5155/5190/5192; installed Google Chrome is required. Test records never enter the working `gympark` database. Public route tests use the normal local API and expect its initially empty course schedule.

## Scope and remaining demos

A single `/connexion` form opens `/equipe` for administrators/employees and `/espace-membre` for members on the same origin. The main application compiles the existing team components directly; it does not embed or navigate to a second platform. Legacy `admin-console` and `member-portal` entry builds only redirect to the main application. They are optional and require `VITE_PUBLIC_SITE_URL` when hosted on a different production origin. The current interface only exposes Spinning reservations, cancellation and absence counters. Legacy subscription/payment/check-in data and APIs are preserved; their screens are no longer part of the phase 2 console.

Loyalty, rewards, challenges, referral, notifications and support remain explicitly labelled, isolated demonstrations. There is no waitlist, class attendance/no-show tracking, email delivery or reservation notification. Recurrence edits support an individual occurrence or future series; past history is retained. Sessions with bookings or individual overrides are preserved during series changes. Active membership checks currently verify dates/status, not morning access windows or session-pack consumption.

The initial promotion is disabled; administrators can configure its title, mode, values and visibility. Legal documents and real gallery images remain outside this phase.

See [IMPLEMENTATION.md](IMPLEMENTATION.md) for the detailed phase-2 report, API routes, security choices and validation results.

## Phase 2 verification and SMTP

See the French phase 2 report in `IMPLEMENTATION.md` for the complete API list, migrations, permissions matrix and Mac/iPhone procedure.

```sh
source .gympark/database.env
dotnet test backend/tests/GymPlatform.Tests
npm --prefix frontend run build --workspaces --if-present
npm --prefix frontend run lint --workspaces --if-present
GYMPARK_PLAYWRIGHT_CONFIG=playwright.administration.config.ts scripts/test-web.sh
GYMPARK_PLAYWRIGHT_CONFIG=playwright.spinning.config.ts scripts/test-web.sh
```

Configure SMTP only in the API process environment or secret manager:

- `Smtp__Host`, `Smtp__Port` (default 587), `Smtp__EnableSsl` (default true; STARTTLS).
- `Smtp__Username`, `Smtp__Password` if authentication is required.
- `Smtp__From` (authorized sender address).
- `Frontend__PublicUrl` (single absolute application URL included in emails for every role; `Frontend__AdminUrl` is no longer used).
- `Auth__TemporaryPasswordHours` (default 72).

No SMTP credentials are stored in source, and no emails are sent automatically at account creation. The delivery button checks the current temporary-password hash and reports SMTP acceptance or failure. Acceptance does not guarantee inbox delivery. In tests, a local SMTP stub accepts/rejects messages without sending anything externally.


## iOS home-screen launch and future domains

The initial HTML always links `/site.webmanifest`, with `start_url: /connexion`, `scope: /` and `display: standalone`. React no longer replaces that link after mounting. `/member.webmanifest` remains available for previously installed shortcuts; its existing ID and icons are retained. A standalone launch at `/` redirects to `/connexion`, while an ordinary browser opening `/` continues to show the public site. Login restores the authenticated role or requires the existing temporary-password change.

Development stays combined on `http://IP_OF_MAC:5180`; leave `VITE_APP_MODE=combined` (the default). No production domain or HTTPS redirect is activated locally.

Prepare the future deployments with these **build-time** variables:

| Variable | www.gympark.tn build | app.gympark.tn build |
| --- | --- | --- |
| `VITE_APP_MODE` | `combined` (public root) | `app` (root redirects to login) |
| `VITE_APP_URL` | `https://app.gympark.tn` | `https://app.gympark.tn` |
| `VITE_PUBLIC_SITE_URL` | `https://www.gympark.tn` | `https://www.gympark.tn` |
| `VITE_API_BASE_URL` | `/api` | `/api` |

Both hosts need SPA fallback to their `index.html` for client routes. Reverse-proxy `/api` to the existing API and configure its exact allowed origins for both HTTPS hosts. The existing API variable `Frontend__PublicUrl` must point to **https://app.gympark.tn** because it is the base URL for credential emails. Credential copy/WhatsApp uses `VITE_APP_URL`; the team's return-to-site link uses `VITE_PUBLIC_SITE_URL`. On the www host, configure the future reverse proxy to redirect application paths (`/connexion`, `/changer-mot-de-passe`, `/mot-de-passe-oublie`, `/equipe`, `/equipe/*`, `/espace-membre`, `/espace-membre/*`) to the equivalent app host paths. No DNS, hosting or proxy configuration has been deployed by this change.

Install from **app.gympark.tn/connexion** once those domains exist: manifest URLs remain relative and same-origin, rather than pointing the manifest's `start_url` across domains. Serve HTML and manifests with revalidation (`Cache-Control: no-cache`) so metadata changes can be picked up. Keep the existing icon assets on both origins. An installation made on a local IP or the www host does not migrate its origin/cookies to a new domain.

Local validation suite:

```sh
GYMPARK_PLAYWRIGHT_CONFIG=playwright.webapp.config.ts scripts/test-web.sh
```

This tests the initial HTML/manifest before JavaScript, preserved icons, ordinary browsing, simulated iOS standalone and display-mode launches, real sessions for all three roles, mandatory password changes and a separate local app-mode server. WebKit simulation cannot operate the physical iOS Add to Home Screen sheet. To re-test on an iPhone, remove the old shortcut, reopen the current local `/connexion` URL in Safari and add it again with Open as Web App enabled. Reopening an old root shortcut is also handled when iOS supplies the standalone signal.
