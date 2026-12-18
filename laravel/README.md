# Gym Park API (Laravel)

Replaces the former ASP.NET Core / PostgreSQL API with the same HTTP contract. Requires PHP 8.3+ and MariaDB 10.3.39+ (tested on 10.3.39 and 10.11) or MySQL 8 (tested on 8.4).

## Local development

```bash
composer install
cp .env.example .env   # local development: APP_ENV=local, database access and secrets
# (production uses production.env plus a secrets-only .env on the server)
php artisan gym:install
PHP_CLI_SERVER_WORKERS=6 php artisan serve --port=5154
```

## Tests

They need a real MySQL/MariaDB database whose name ends in `_test` (it is wiped by every test):

```bash
DB_DATABASE=gympark_test DB_USERNAME=... DB_PASSWORD=... composer test
```

`../scripts/parity/parity.py` compares this API with the former one, request by request.

## Deployment

See [the cPanel guide](../docs/DEPLOIEMENT_CPANEL.md).
