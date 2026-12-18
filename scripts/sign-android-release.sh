#!/usr/bin/env bash
# Signs the already built Release APK (no recompilation) and writes release/apk/GymPark.apk.
# The first run creates the definitive signing key, outside the repository. Keep that file and its
# password safe: without them no later version can update the installed application.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
unsigned="${GYMPARK_UNSIGNED_APK:-$root/android/webview/build/outputs/apk/release/GymPark-release-unsigned.apk}"
keystore="${GYMPARK_KEYSTORE:-$HOME/GymPark-signature/gympark-release.jks}"
alias="${GYMPARK_KEY_ALIAS:-gympark}"
output="${GYMPARK_SIGNED_APK:-$root/release/apk/GymPark.apk}"

tools="$root/.gympark/android-tools"
JAVA_HOME="${JAVA_HOME:-$(ls -d "$tools"/runtime/*/Contents/Home 2>/dev/null | head -1)}"
apksigner="$(find "${ANDROID_HOME:-$tools/sdk}" -name apksigner -type f 2>/dev/null | sort | tail -1)"
[ -x "$JAVA_HOME/bin/keytool" ] && [ -n "$apksigner" ] || { echo "Run first: python3 android/webview/tools/setup.py" >&2; exit 1; }
[ -f "$unsigned" ] || { echo "Missing $unsigned (python3 android/webview/build.py release)" >&2; exit 1; }
export JAVA_HOME PATH="$JAVA_HOME/bin:$PATH"

case "$keystore" in "$root"/*) echo "Keep the signing key outside the repository." >&2; exit 1 ;; esac
if [ -z "${GYMPARK_STORE_PASSWORD:-}" ]; then
    read -rsp "Password of the signing key (6 characters or more, keep it safely): " GYMPARK_STORE_PASSWORD; echo
    if [ ! -f "$keystore" ]; then
        read -rsp "Type it again: " again; echo
        [ "$again" = "$GYMPARK_STORE_PASSWORD" ] || { echo "The passwords differ." >&2; exit 1; }
    fi
fi
export GYMPARK_STORE_PASSWORD
if [ ! -f "$keystore" ]; then
    (umask 077 && mkdir -p "$(dirname "$keystore")")
    "$JAVA_HOME/bin/keytool" -genkeypair -keystore "$keystore" -storetype PKCS12 -alias "$alias" -keyalg RSA -keysize 3072 \
        -validity 10000 -dname "CN=Gym Park,O=Gym Park,C=TN" -storepass:env GYMPARK_STORE_PASSWORD
    chmod 600 "$keystore"
    echo "Signing key created: $keystore (copy it to a second safe place)."
fi

mkdir -p "$(dirname "$output")"
"$apksigner" sign --ks "$keystore" --ks-key-alias "$alias" --ks-pass env:GYMPARK_STORE_PASSWORD \
    --key-pass env:GYMPARK_STORE_PASSWORD --v4-signing-enabled false --out "$output" "$unsigned"
"$apksigner" verify --verbose --print-certs "$output" | grep -E "^Verified using v[23]|certificate SHA-256"
echo "APK ready: $output"
echo "Upload it to /home/gymparkt/app.gympark.tn/downloads/GymPark.apk"
