#!/usr/bin/env bash
#
# Prepares a fresh Ubuntu container (e.g. a Claude Code cloud session) for ZAMCOPS development:
# PHP 8.4, Composer and Bun dependencies, frontend build, warmed test cache. Safe to re-run.
#
# GitHub zip downloads are refused in those containers while git fetches are allowed, so each locked
# package is fetched at its exact commit and placed in Composer's cache as the zip it expects.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
export COMPOSER_ALLOW_SUPERUSER=1

if ! command -v php8.4 > /dev/null; then
    add-apt-repository -y ppa:ondrej/php
    apt-get update -q
    apt-get install -yq php8.4-{cli,bcmath,curl,gd,igbinary,intl,mbstring,mysql,pgsql,redis,soap,sqlite3,xml,xsl,zip}
fi
update-alternatives --set php /usr/bin/php8.4

fetch_package() {
    local target=$1 repository=$2 commit=$3 work
    [[ -s $target ]] && return 0
    work=$(mktemp -d)
    git init -q --bare "$work"
    for attempt in 1 2 3; do
        if git -C "$work" fetch -q --depth 1 "$repository" "$commit" 2> /dev/null; then
            mkdir -p "$(dirname "$target")"
            git -C "$work" archive --format=zip --prefix=package/ -o "$work/package.zip" "$commit"
            mv "$work/package.zip" "$target"
            break
        fi
        sleep "$attempt"
    done
    rm -rf "$work"
    # A miss is not fatal: Composer then tries the package itself.
    [[ -s $target ]] || echo "Could not prefetch $repository" >&2
}
export -f fetch_package

CACHE_DIR=$(composer config --global cache-files-dir 2> /dev/null)
export CACHE_DIR

# shellcheck disable=SC2016
php -r '
    $lock = json_decode(file_get_contents("composer.lock"), true);
    foreach ([...$lock["packages"], ...$lock["packages-dev"]] as $package) {
        $url = $package["dist"]["url"] ?? "";
        if (preg_match("{^https://api\.github\.com/repos/([^/]+/[^/]+)/zipball/([0-9a-f]{40})$}", $url, $match)) {
            printf("%s/%s/%s.zip https://github.com/%s.git %s\n", getenv("CACHE_DIR"), $package["name"], sha1($url), $match[1], $match[2]);
        }
    }
' | xargs -P 6 -L 1 bash -c 'fetch_package "$@"' _

composer install --no-interaction --no-progress --no-scripts
[[ -f .env ]] || cp .env.dist .env

bun install --frozen-lockfile
bun run build > /dev/null
php bin/console cache:warmup -n -e test

echo 'Ready. Run the tests with: bin/paratest'
