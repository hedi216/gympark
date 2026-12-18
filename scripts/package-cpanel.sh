#!/usr/bin/env bash
# Builds the cPanel release (three folders and the installer), without secrets, tests or test data:
#   release/cpanel/gympark-api  application (outside every web root)
#   release/cpanel/app          web root of app.gympark.tn
#   release/cpanel/www          web root of gympark.tn / www.gympark.tn
# Optional: GYMPARK_APK_FILE=<signed Release APK> publishes /downloads/GymPark.apk.
# Needs: bash, php 8.3+, composer, node/npm (after "npm ci" in frontend/), rsync, zip.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
out="$root/release/cpanel"
www_url="${GYMPARK_WWW_URL:-https://www.gympark.tn}"
app_url="${GYMPARK_APP_URL:-https://app.gympark.tn}"

apk="${GYMPARK_APK_FILE:-}"
if [ -n "$apk" ]; then
    case "$apk" in /*) ;; *) apk="$root/$apk" ;; esac
    tools="$root/.gympark/android-tools"
    signer="${APKSIGNER:-$(find "$tools" -name apksigner -type f 2>/dev/null | sort | tail -1)}"
    aapt="${AAPT2:-$(find "$tools" -name aapt2 -type f 2>/dev/null | sort | tail -1)}"
    [ -n "$signer" ] && [ -n "$aapt" ] || { echo "Cannot verify the APK: set APKSIGNER and AAPT2." >&2; exit 1; }
    if [ -z "${JAVA_HOME:-}" ]; then
        JAVA_HOME="$(find "$tools/runtime" -type d -path '*/Contents/Home' 2>/dev/null | head -1)"
    fi
    export JAVA_HOME PATH="${JAVA_HOME:+$JAVA_HOME/bin:}$PATH"
    certificates="$("$signer" verify --print-certs "$apk")" || { echo "The APK is not correctly signed." >&2; exit 1; }
    case "$certificates" in *"Android Debug"*) echo "Refusing an APK signed with the debug key." >&2; exit 1 ;; esac
    badging="$("$aapt" dump badging "$apk")"
    case "$badging" in *application-debuggable*) echo "Refusing a debuggable APK." >&2; exit 1 ;; esac
    case "$badging" in *"package: name='tn.gympark.app'"*) ;; *) echo "Unexpected application id (Release is tn.gympark.app)." >&2; exit 1 ;; esac
fi

rm -rf "$out"
mkdir -p "$out/gympark-api"

# Application: sources and production dependencies only.
rsync -a --exclude-from=- "$root/laravel/" "$out/gympark-api/" <<'LIST'
/vendor/
/tests/
/phpunit.xml
/.phpunit.cache/
.phpunit.result.cache
/.env
/.env.local
/.env.production
/bootstrap/cache/*.php
/storage/logs/*.log
/storage/framework/cache/data/*/
/storage/framework/views/*.php
/storage/framework/sessions/*
.DS_Store
LIST
mkdir -p "$out/gympark-api/resources"
cp "$root/config/gym-park.json" "$out/gympark-api/resources/gym-park.json"
cp "$root/deploy/cpanel/private.htaccess" "$out/gympark-api/.htaccess"
composer install --working-dir="$out/gympark-api" --no-dev --optimize-autoloader --no-interaction --no-progress --quiet

# Web roots: the same React application, built once per host.
build() { # target mode
    (cd "$root/frontend/apps/public-site" &&
        VITE_APP_MODE="$2" VITE_APP_URL="$app_url" VITE_PUBLIC_SITE_URL="$www_url" VITE_API_BASE_URL=/api \
            npx vite build --outDir "$out/$1" --emptyOutDir --logLevel warn)
    cp "$root/deploy/cpanel/api.php" "$out/$1/api.php"
    cp "$root/deploy/cpanel/$1.htaccess" "$out/$1/.htaccess"
}
(cd "$root/frontend/apps/public-site" && npx tsc -b)
GYMPARK_APK_FILE= build www combined
# Neutral notice served (503) while the site vitrine is suspended; it never states a reason.
cp "$root/deploy/cpanel/service-unavailable.html" "$out/www/service-unavailable.html"
GYMPARK_APK_FILE="$apk" build app app

# Server-side installer, run by cPanel's Git deployment or by hand.
cp "$root/deploy/cpanel/deploy.sh" "$root/deploy/cpanel/env.secrets.example" "$out/"
cp "$root/deploy/cpanel/cpanel.yml" "$out/.cpanel.yml"
git -C "$root" rev-parse --short HEAD >"$out/VERSION"

# Nothing private may leave this machine.
if find "$out" \( -name '.env' -o -name '*.keystore' -o -name '*.jks' -o -name '*.sql' -o -name '*.dump' -o -name '*.log' \) -not -path '*/vendor/*' | grep .; then
    echo "Private files found in the package." >&2
    exit 1
fi
commit="$(git -C "$root" rev-parse --short HEAD)$(git -C "$root" diff --quiet HEAD -- || echo '+local changes')"
(cd "$out" && zip -qr release.zip gympark-api app www deploy.sh env.secrets.example VERSION .cpanel.yml && shasum -a 256 release.zip >SHA256SUMS)
echo "Package ready in $out (source $commit)$([ -n "$apk" ] || echo ' - WITHOUT the Android APK')"
