#!/usr/bin/env bash
# What "composer update" does on a site made with an older composer.json, with this checkout of
# Exment as the next version.
#
#   tests/composer-upgrade/check.sh <composer.json of the site> <expected exment version|new|old|blocked>
#
# 1. The site as it was: its composer.json with exceedone/exment locked at OLD_VERSION (7.2.13).
# 2. This checkout is added as exceedone/exment NEW_VERSION (a path repository next to
#    Packagist, which keeps the older versions), and "composer update" is run as the site runs it
#    (only the lock is written: --no-install).
# 3. The versions of exment and of the SAML packages, before and after. The run fails when exment
#    is not the expected version ("old": it stays at OLD_VERSION).
#
# OLD_FROM_CHECKOUT=1: the site's lock has OLD_VERSION from this checkout (a version taken off
# Packagist, e.g. 7.3.11 / 7.2.15); then this checkout is offered as NEW_VERSION only, and
# composer update must move exceedone/exment up to it.
#
# FIX=1: before "composer update", composer.json is fixed as "php artisan exment:update" fixes it
# when it runs composer (fix.php: SiteUpgrade::changes() of this checkout), and composer runs with
# its default (no COMPOSER_NO_SECURITY_BLOCKING): exment is expected to move, with the SAML
# libraries 4.6 / 4.0.2, without aacotroneo/laravel-saml2 and laravel/pint. (The database part of
# exment:update needs an installed site: not run here.)
#
# "blocked": Composer 2.9 and later with its default (packages with a security advisory are not
# installed). "composer update" is expected to stop; the packages it names are shown, then it is
# run again with the advisory of TCPDF 6 ignored, to show what is left (only shown, not checked).
set -euo pipefail

SITE_JSON=$(realpath "${1:?composer.json of the site}")
EXPECT=${2:?expected exment version, new, old or blocked}
EXMENT_DIR=$(realpath "${EXMENT_DIR:-$(dirname "$0")/../..}")
OLD_VERSION=${OLD_VERSION:-7.2.13}
# NEW_VERSION: the version this checkout is offered as. By default the next patch after the
# latest version of this line (EXMENT_LINE, 7.2) on Packagist, so that the check still means
# "the next release" after each release (a fixed 7.2.15 / 7.2.16 fails once that is on Packagist).
EXMENT_LINE=${EXMENT_LINE:-7.2}
if [ -z "${NEW_VERSION:-}" ]; then
  NEW_VERSION=$(php -r '
    $line = $argv[1];
    $json = @file_get_contents("https://repo.packagist.org/p2/exceedone/exment.json");
    if ($json === false) { fwrite(STDERR, "Packagist could not be read\n"); exit(1); }
    $latest = null;
    foreach (json_decode($json, true)["packages"]["exceedone/exment"] ?? [] as $p) {
      $v = ltrim($p["version"], "v");
      if (preg_match("/^" . preg_quote($line, "/") . "\.\d+$/", $v) && ($latest === null || version_compare($v, $latest, ">"))) { $latest = $v; }
    }
    if ($latest === null) { fwrite(STDERR, "no $line.x on Packagist\n"); exit(1); }
    $parts = explode(".", $latest);
    $parts[2] = (string) ((int) $parts[2] + 1);
    echo implode(".", $parts);' "$EXMENT_LINE")
  echo "this checkout is offered as exceedone/exment $NEW_VERSION (the next after the latest $EXMENT_LINE.x on Packagist)"
fi
# "new": the version this checkout is offered as
[ "$EXPECT" = new ] && EXPECT=$NEW_VERSION
export COMPOSER_NO_INTERACTION=1
composer --version

WORK=$(mktemp -d)
trap 'rm -rf -- "${WORK:?}"' EXIT
cp "$SITE_JSON" "$WORK/composer.json"
cd "$WORK"
cp composer.json composer.site.json

OPTS=(--no-install --no-scripts --no-plugins --no-progress --ignore-platform-req='ext-*')

versions() {
  php -r '
    $l = json_decode(file_get_contents("composer.lock"), true);
    $v = [];
    foreach (array_merge($l["packages"], $l["packages-dev"] ?? []) as $p) { $v[$p["name"]] = $p["version"]; }
    foreach (["exceedone/exment", "exceedone/exment-admin-core", "aacotroneo/laravel-saml2", "onelogin/php-saml", "robrichards/xmlseclibs", "laravel/socialite", "phpseclib/phpseclib", "tecnickcom/tcpdf", "laravel/pint"] as $n) {
      printf("  %-26s %s\n", $n, $v[$n] ?? "-");
    }'
}

# the site as it was (made before Composer blocked the packages with an advisory)
echo "::group::the site at exment $OLD_VERSION ($(basename "$SITE_JSON"))"
if [ "${OLD_FROM_CHECKOUT:-0}" = 1 ]; then
  # a version taken off Packagist (e.g. 7.3.11, 7.2.15): the site's lock has it from this checkout,
  # then only the new version is offered (composer must move up, not down)
  if [ "${FIX:-0}" = 1 ]; then
    php "$EXMENT_DIR/tests/composer-upgrade/fix.php" "$EXMENT_DIR" composer.json
    cp composer.json composer.site.json
  fi
  composer config repositories.exment "$(printf '{"type":"path","url":"%s","canonical":false,"options":{"symlink":false,"versions":{"exceedone/exment":"%s"}}}' "$EXMENT_DIR" "$OLD_VERSION")"
  COMPOSER_NO_SECURITY_BLOCKING=1 composer require --no-update --no-scripts --no-plugins "exceedone/exment:$OLD_VERSION"
  COMPOSER_NO_SECURITY_BLOCKING=1 composer update "${OPTS[@]}"
  composer config --unset repositories.exment
else
  COMPOSER_NO_SECURITY_BLOCKING=1 composer require --no-update --no-scripts --no-plugins "exceedone/exment:$OLD_VERSION"
  COMPOSER_NO_SECURITY_BLOCKING=1 composer update "${OPTS[@]}"
fi
cp composer.site.json composer.json
echo "::endgroup::"
echo "before:"
versions | tee before.txt

if [ "$EXPECT" = blocked ]; then
  # without this checkout: does it stop already with the versions of Exment on Packagist?
  echo "::group::composer update without the new version (Composer's default)"
  set +e
  composer update "${OPTS[@]}" > update0.log 2>&1
  STATUS0=$?
  set -e
  cat update0.log
  echo "::endgroup::"
  echo "without the new version of Exment: composer update $([ "$STATUS0" -eq 0 ] && echo 'went through' || echo 'stopped')"
  cp composer.site.json composer.json
fi

composer config repositories.exment "$(printf '{"type":"path","url":"%s","canonical":false,"options":{"symlink":false,"versions":{"exceedone/exment":"%s"}}}' "$EXMENT_DIR" "$NEW_VERSION")"

if [ "$EXPECT" = blocked ]; then
  echo "::group::composer update (Composer's default: packages with an advisory are blocked)"
  set +e
  composer update "${OPTS[@]}" > update.log 2>&1
  STATUS=$?
  set -e
  cat update.log
  echo "::endgroup::"
  if [ "$STATUS" -eq 0 ]; then
    echo "after composer update:"
    versions
    echo "::error::$(basename "$SITE_JSON"): composer update did not stop (blocked expected)"
    exit 1
  fi
  echo "composer update stopped. The packages it named:"
  grep -oE '(tecnickcom/tcpdf|laravel/pint|[a-z0-9-]+/[a-z0-9-]+)[^ ]* .*(advisor|insecure|security)[^.]*' update.log | sort -u | head -20 || true

  echo "::group::again, with the advisory of TCPDF 6 ignored (PKSA-2q83-1815-s24b)"
  composer config audit.ignore --json '["PKSA-2q83-1815-s24b"]'
  set +e
  composer update "${OPTS[@]}" > update2.log 2>&1
  STATUS=$?
  set -e
  cat update2.log
  echo "::endgroup::"
  if [ "$STATUS" -eq 0 ]; then
    echo "with the advisory of TCPDF 6 ignored:"
    versions
  else
    echo "still stopped with the advisory of TCPDF 6 ignored (see the log above)"
  fi
  echo "OK: blocked"
  exit 0
fi

if [ "${FIX:-0}" = 1 ]; then
  echo "composer.json fixed as php artisan exment:update fixes it:"
  php "$EXMENT_DIR/tests/composer-upgrade/fix.php" "$EXMENT_DIR" composer.json
  echo "::group::composer update (Composer's default)"
  composer update -W "${OPTS[@]}" 2>&1 | tee update.log
  echo "::endgroup::"
else
  echo "::group::composer update"
  COMPOSER_NO_SECURITY_BLOCKING=1 composer update "${OPTS[@]}" 2>&1 | tee update.log
  echo "::endgroup::"
fi
echo "after composer update:"
versions | tee after.txt

GOT=$(awk '$1 == "exceedone/exment" {print $2}' after.txt)
WANT=$EXPECT
[ "$EXPECT" = old ] && WANT=$OLD_VERSION
if [ "${GOT#v}" != "$WANT" ]; then
  echo "::error::$(basename "$SITE_JSON"): exceedone/exment is $GOT after composer update, $WANT expected"
  exit 1
fi
if [ "${FIX:-0}" = 1 ]; then
  php -r '
    $l = json_decode(file_get_contents("composer.lock"), true);
    $v = [];
    foreach (array_merge($l["packages"], $l["packages-dev"] ?? []) as $p) { $v[$p["name"]] = ltrim($p["version"], "v"); }
    $bad = [];
    foreach (["aacotroneo/laravel-saml2", "laravel/pint"] as $n) { if (isset($v[$n])) { $bad[] = "$n is still there"; } }
    foreach (["onelogin/php-saml" => "4.6.0", "robrichards/xmlseclibs" => "4.0.2"] as $n => $min) {
      if (isset($v[$n]) && version_compare($v[$n], $min, "<")) { $bad[] = "$n " . $v[$n] . " (before $min)"; }
    }
    foreach ($bad as $b) { echo "::error::$b\n"; }
    exit(count($bad) > 0 ? 1 : 0);'
fi
echo "OK: exceedone/exment $GOT"
