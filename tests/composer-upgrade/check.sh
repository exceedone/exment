#!/usr/bin/env bash
# What "composer update" does on a site made with an older composer.json, with this checkout of
# Exment as the next version.
#
#   tests/composer-upgrade/check.sh <composer.json of the site> <expected exment version|old> [reorder]
#
# 1. The site as it was: its composer.json with exceedone/exment locked at OLD_VERSION (7.3.9).
# 2. This checkout is added as exceedone/exment NEW_VERSION (a path repository next to
#    Packagist, which keeps the older versions), and "composer update" is run as the site runs it
#    (only the lock is written: --no-install).
# 3. The versions of exment and of the SAML packages, before and after. The run fails when exment
#    is not the expected version ("old": it stays at OLD_VERSION).
#
# "reorder": aacotroneo/laravel-saml2 is put after exceedone/exment in "require" (composer takes
# the root requirements in their order).
set -euo pipefail

SITE_JSON=$(realpath "${1:?composer.json of the site}")
EXPECT=${2:?expected exment version, or old}
REORDER=${3:-}
EXMENT_DIR=$(realpath "${EXMENT_DIR:-$(dirname "$0")/../..}")
OLD_VERSION=${OLD_VERSION:-7.3.9}
NEW_VERSION=${NEW_VERSION:-7.3.11}
# Composer 2.9 and later stop on packages with security advisories (tecnickcom/tcpdf 6 has one
# with no fixed version); the composer.json files of these sites do not ignore it.
export COMPOSER_NO_SECURITY_BLOCKING=1
export COMPOSER_NO_INTERACTION=1

WORK=$(mktemp -d)
trap 'rm -rf -- "${WORK:?}"' EXIT
cp "$SITE_JSON" "$WORK/composer.json"
cd "$WORK"

if [ "$REORDER" = reorder ]; then
  php -r '
    $j = json_decode(file_get_contents("composer.json"), true);
    $v = $j["require"]["aacotroneo/laravel-saml2"];
    unset($j["require"]["aacotroneo/laravel-saml2"]);
    $j["require"]["aacotroneo/laravel-saml2"] = $v;
    file_put_contents("composer.json", json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));'
fi
cp composer.json composer.site.json

OPTS=(--no-install --no-scripts --no-plugins --no-progress --ignore-platform-req='ext-*')

versions() {
  php -r '
    $l = json_decode(file_get_contents("composer.lock"), true);
    $v = [];
    foreach (array_merge($l["packages"], $l["packages-dev"] ?? []) as $p) { $v[$p["name"]] = $p["version"]; }
    foreach (["exceedone/exment", "aacotroneo/laravel-saml2", "onelogin/php-saml", "robrichards/xmlseclibs", "laravel/socialite", "phpseclib/phpseclib"] as $n) {
      printf("  %-26s %s\n", $n, $v[$n] ?? "-");
    }'
}

echo "::group::the site at exment $OLD_VERSION ($(basename "$SITE_JSON") $REORDER)"
composer require --no-update --no-scripts --no-plugins "exceedone/exment:$OLD_VERSION"
composer update "${OPTS[@]}"
cp composer.site.json composer.json
echo "::endgroup::"
echo "before:"
versions | tee before.txt

composer config repositories.exment "$(printf '{"type":"path","url":"%s","canonical":false,"options":{"symlink":false,"versions":{"exceedone/exment":"%s"}}}' "$EXMENT_DIR" "$NEW_VERSION")"

echo "::group::composer update"
composer update "${OPTS[@]}" 2>&1 | tee update.log
echo "::endgroup::"
echo "after composer update:"
versions | tee after.txt

GOT=$(awk '$1 == "exceedone/exment" {print $2}' after.txt)
WANT=$EXPECT
[ "$EXPECT" = old ] && WANT=$OLD_VERSION
if [ "${GOT#v}" != "$WANT" ]; then
  echo "::error::$(basename "$SITE_JSON") $REORDER: exceedone/exment is $GOT after composer update, $WANT expected"
  exit 1
fi
if [ "$EXPECT" != old ] && [ "$(awk '$1 == "aacotroneo/laravel-saml2" {print $2}' after.txt)" != - ]; then
  echo "::error::$(basename "$SITE_JSON") $REORDER: aacotroneo/laravel-saml2 is still installed"
  exit 1
fi
echo "OK: exceedone/exment $GOT"
