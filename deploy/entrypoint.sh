#!/usr/bin/env bash
# Starts ZAMCOPS: installs on the first run, upgrades the database on later ones, then runs the web
# server and the background worker (emails, licence expiry and other scheduled tasks) together.
set -euo pipefail

CONFIG_DIR="${SOLIDINVOICE_CONFIG_DIR:?}"

if [ "$(id -u)" = 0 ]; then
    mkdir -p "$CONFIG_DIR" "$XDG_DATA_HOME" /app/var
    chown -R www-data:www-data /data /app/var
    exec setpriv --reuid=www-data --regid=www-data --init-groups env HOME=/tmp "$0" "$@"
fi

cd /app
console() { php bin/console --no-interaction "$@"; }

# A command that fails is logged with everything it was given, passwords included
without_passwords() {
    local line
    while IFS= read -r line; do
        line="${line//"$DB_PASSWORD"/***}"
        printf '%s\n' "${line//"$ADMIN_PASSWORD"/***}"
    done
}

# `docker compose exec app zamcops-entrypoint console <command>`
if [ "${1:-}" = console ]; then
    shift
    exec php bin/console "$@"
fi

: "${SOLIDINVOICE_APPLICATION_URL:?Set it to the public address, e.g. https://licensing.example.org. It is printed in the QR code of every document.}"
: "${DB_HOST:?}" "${DB_NAME:?}" "${DB_USER:?}" "${DB_PASSWORD:?}"

for attempt in $(seq 60); do
    php -r 'try { new PDO(sprintf("pgsql:host=%s;port=%s;dbname=%s", getenv("DB_HOST"), getenv("DB_PORT") ?: "5432", getenv("DB_NAME")), getenv("DB_USER"), getenv("DB_PASSWORD")); } catch (Throwable) { exit(1); }' && break
    [ "$attempt" = 60 ] && { echo "The database at $DB_HOST did not answer." >&2; exit 1; }
    sleep 2
done

# Also right when the password is changed later: this wins over what the installation saved
SOLIDINVOICE_DATABASE_URL="$(php -r 'printf("postgresql://%s:%s@%s:%s/%s?serverVersion=%s", rawurlencode(getenv("DB_USER")), rawurlencode(getenv("DB_PASSWORD")), getenv("DB_HOST"), getenv("DB_PORT") ?: "5432", rawurlencode(getenv("DB_NAME")), getenv("DB_VERSION") ?: "16");')"
export SOLIDINVOICE_DATABASE_URL

console cache:clear
console platform:kms:generate-key --if-missing

if [ -f "$CONFIG_DIR/.zamcops-installed" ]; then
    console doctrine:migrations:migrate --allow-no-migration
else
    : "${ADMIN_EMAIL:?The first run needs the email address of the first user.}" "${ADMIN_PASSWORD:?The first run needs a password for the first user.}"
    console solidinvoice:install \
        --database-driver=pdo_pgsql --database-host="$DB_HOST" --database-port="${DB_PORT:-5432}" \
        --database-name="$DB_NAME" --database-user="$DB_USER" --database-password="$DB_PASSWORD" \
        --admin-email="$ADMIN_EMAIL" --admin-password="$ADMIN_PASSWORD" \
        --application-url="$SOLIDINVOICE_APPLICATION_URL" --locale=en --disable-telemetry 2>&1 | without_passwords
    touch "$CONFIG_DIR/.zamcops-installed"
    console cache:clear
fi

unset ADMIN_PASSWORD
console mcp:keys:generate
console messenger:setup-transports
# Money already taken gets its licence without anyone asking for it. The worker does the work below.
console zamcops:licences:catch-up || echo 'Could not queue licences already paid for.'

host="${SOLIDINVOICE_APPLICATION_URL#*://}"
host="${host%%/*}"
if [ -n "${PORT:-}" ]; then
    # Behind a host such as Railway, which does the HTTPS and says which port to use.
    export SERVER_NAME=":$PORT" AUTO_HTTPS=off
    export SYMFONY_TRUSTED_PROXIES="${SYMFONY_TRUSTED_PROXIES:-PRIVATE_SUBNETS,REMOTE_ADDR}"
    export CADDY_TRUSTED_PROXIES="${CADDY_TRUSTED_PROXIES:-private_ranges 100.64.0.0/10}"
elif [[ "$SOLIDINVOICE_APPLICATION_URL" == https://* ]]; then
    # On our own server: Caddy gets and renews the certificate itself.
    export SERVER_NAME="$host"
    export CADDY_EXTRA_CONFIG="http://$host {
	redir https://$host{uri} permanent
}"
else
    export SERVER_NAME="http://$host"
fi

worker() {
    while true; do
        php bin/console messenger:consume --all --limit=100 --time-limit=3600 --memory-limit=256M || true
        sleep 2
    done
}

worker &
worker_pid=$!
frankenphp run --config /app/Caddyfile --adapter caddyfile &
web_pid=$!

stop() {
    kill "$worker_pid" 2>/dev/null || true
    pkill -TERM -f 'messenger:consume' 2>/dev/null || true
    kill -TERM "$web_pid" 2>/dev/null || true
}
trap stop TERM INT

# Leave with the web server's own exit code, so that the host restarts the container if it dies.
status=0
wait "$web_pid" || status=$?
stop
wait || true
exit "$status"
