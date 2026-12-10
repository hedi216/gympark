#!/bin/bash
# Installs or updates Gym Park from this release folder, on the cPanel server.
# Run by cPanel ("Deploy HEAD Commit", see .cpanel.yml) or by hand/cron: /bin/bash deploy.sh
# Kept across updates: gympark-api/.env, gympark-api/storage, a published APK and the database.
set -euo pipefail
umask 022

src="$(cd "$(dirname "$0")" && pwd)"
home="${GYMPARK_HOME:-$HOME}"
php="${GYMPARK_PHP:-/opt/alt/php83/usr/bin/php}"
api="$home/gympark-api"
app_root="${GYMPARK_APP_ROOT:-$home/app.gympark.tn}"
www_root="${GYMPARK_WWW_ROOT:-$home/public_html}"
state="$home/.gympark"

setting() { # name: value from .env, otherwise from production.env
    local file line
    for file in "$api/.env" "$src/gympark-api/production.env"; do
        [ -f "$file" ] || continue
        line="$(grep -E "^$1=" "$file" | tail -1 || true)"
        [ -n "$line" ] || continue
        line="${line#*=}"
        line="${line%$'\r'}"
        line="${line#[\"\']}"
        printf '%s' "${line%[\"\']}"
        return
    done
}

backup_database() {
    [ -f "$api/.env" ] || return 0
    if [ ! -f "$home/.my.cnf" ] || ! command -v mysqldump >/dev/null; then
        echo "WARNING: database NOT backed up (create $home/.my.cnf, see the guide)."
        return 0
    fi
    mkdir -p "$home/backups"
    local file="$home/backups/before-deploy-$(date +%Y%m%d-%H%M%S).sql.gz"
    (umask 077 && mysqldump --single-transaction "$(setting DB_DATABASE)" | gzip >"$file")
    echo "Database backed up to $file"
}

create_env() {
    local key jwt
    key="$("$php" -r "echo 'base64:'.base64_encode(random_bytes(32));")"
    jwt="$("$php" -r 'echo bin2hex(random_bytes(48));')"
    (umask 077 && sed -e "s|^APP_KEY=.*|APP_KEY=$key|" -e "s|^GYMPARK_JWT_KEY=.*|GYMPARK_JWT_KEY=$jwt|" \
        "$src/env.secrets.example" >"$1")
    echo "Created $api/.env with new random keys: fill in the passwords, then deploy again."
}

install_api() {
    local new="$api.new"
    rm -rf "$new"
    cp -R "$src/gympark-api" "$new"
    if [ -f "$api/.env" ]; then
        cp -p "$api/.env" "$new/.env"
    else
        create_env "$new/.env"
    fi
    if [ -d "$api/storage" ]; then
        rm -rf "$new/storage"
        cp -Rp "$api/storage" "$new/storage"
    fi
    rm -rf "$api.old"
    if [ -d "$api" ]; then mv "$api" "$api.old"; fi
    mv "$new" "$api"
}

publish_web() { # name target
    local name="$1" target="$2" block="" list="$state/$1.files" file
    mkdir -p "$target" "$state"
    # Keep the PHP handler that cPanel may have written into .htaccess.
    if [ -f "$target/.htaccess" ]; then
        cp -p "$target/.htaccess" "$state/$name.htaccess.previous"
        block="$(sed -n '/BEGIN cPanel-generated/,/END cPanel-generated/p' "$target/.htaccess")"
    fi
    (cd "$src/$name" && find . -type f | LC_ALL=C sort) >"$state/$name.files.new"
    cp -R "$src/$name/." "$target/"
    if [ -n "$block" ]; then printf '\n%s\n' "$block" >>"$target/.htaccess"; fi
    # Remove what the previous release had and this one does not (never other files, never downloads).
    if [ -f "$list" ]; then
        LC_ALL=C comm -23 "$list" "$state/$name.files.new" | while IFS= read -r file; do
            case "$file" in ./downloads/*) ;; *) rm -f "$target/$file" ;; esac
        done
    fi
    mv "$state/$name.files.new" "$list"
}

main() {
    echo "== Gym Park deployment $(date '+%Y-%m-%d %H:%M:%S') ($(cat "$src/VERSION" 2>/dev/null || echo unknown))"
    [ -x "$php" ] || command -v "$php" >/dev/null || { echo "PHP not found: $php (set GYMPARK_PHP)."; exit 1; }
    "$php" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || { echo "PHP 8.3 or later is required: $php"; exit 1; }
    for file in gympark-api/vendor/autoload.php gympark-api/production.env app/index.html www/index.html env.secrets.example; do
        [ -f "$src/$file" ] || { echo "Incomplete release: $file is missing."; exit 1; }
    done

    backup_database
    install_api
    publish_web app "$app_root"
    publish_web www "$www_root"

    if [ -z "$(setting DB_PASSWORD)" ]; then
        echo "Files installed. Next: fill in $api/.env and deploy again."
        return 0
    fi
    "$php" "$api/artisan" gym:install
    "$php" "$api/artisan" gym:check || echo "WARNING: some checks failed (lines marked ERROR above)."
    echo "== Deployment finished."
}

mkdir -p "$home"
if ! mkdir "$home/.gympark-deploy.lock" 2>/dev/null; then
    echo "Another deployment is running (remove $home/.gympark-deploy.lock if it is not)." >&2
    exit 1
fi
trap 'rmdir "$home/.gympark-deploy.lock"' EXIT
main 2>&1 | tee -a "$home/gympark-deploy.log"
