#!/usr/bin/env bash
# Prepares a new Contabo VPS (Ubuntu) and starts ZAMCOPS. Run it once, as root, from a copy of this repository:
#   bash deploy/contabo-setup.sh licensing.example.org admin@example.org
# Safe to run again: it keeps an existing deploy/.env. Guide: docs/zamcops/GOING-ONLINE.md
set -euo pipefail

domain="${1:-}"
email="${2:-}"
deploy="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

fail() { echo "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || fail "Run this as root (or with sudo)."
if [ ! -f "$deploy/.env" ]; then
    [[ "$domain" =~ ^[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || fail "Usage: bash deploy/contabo-setup.sh <web address, without https://> <email of the first user>"
    [[ "$email" == *@*.* ]] || fail "Give the email address of the first user as the second argument."
fi

export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -yq ca-certificates curl openssl ufw unattended-upgrades

# Security updates of the server install themselves
printf 'APT::Periodic::Update-Package-Lists "1";\nAPT::Periodic::Unattended-Upgrade "1";\n' > /etc/apt/apt.conf.d/20auto-upgrades

# Docker's own packages: Ubuntu's do not always include "docker compose"
if ! docker compose version > /dev/null 2>&1; then
    curl -fsSL https://get.docker.com | sh
fi
systemctl enable --now docker

# Room for building the image on a small server
if [ -z "$(swapon --show --noheadings)" ] && [ ! -e /swapfile ]; then
    fallocate -l 2G /swapfile
    chmod 600 /swapfile
    mkswap /swapfile
    swapon /swapfile
    echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

# Allow SSH on the port it really uses before closing the rest, so that nobody is locked out
ssh_ports="$(sshd -T 2> /dev/null | awk '$1 == "port" { print $2 }')"
for port in ${ssh_ports:-22}; do
    ufw allow "$port/tcp"
done
ufw allow 80/tcp
ufw allow 443/tcp
ufw --force enable

if [ ! -f "$deploy/.env" ]; then
    (
        umask 077
        sed -e "s|^APP_URL=.*|APP_URL=https://$domain|" \
            -e "s|^ADMIN_EMAIL=.*|ADMIN_EMAIL=$email|" \
            -e "s|^ADMIN_PASSWORD=.*|ADMIN_PASSWORD=$(openssl rand -hex 12)|" \
            -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$(openssl rand -hex 24)|" \
            "$deploy/.env.example" > "$deploy/.env"
    )
else
    echo "Keeping the existing $deploy/.env"
    domain="$(sed -n 's|^APP_URL=https\?://\([^/]*\).*|\1|p' "$deploy/.env")"
fi

# Without the address pointing here there is no HTTPS certificate
resolved="$(getent ahostsv4 "$domain" | awk 'NR == 1 { print $1 }' || true)"
if [ -z "$resolved" ] || ! hostname -I | tr ' ' '\n' | grep -qxF "$resolved"; then
    echo "WARNING: $domain does not point to this server yet (it gives: ${resolved:-nothing})." >&2
    echo "Add a DNS \"A\" record with this server's IP address. The certificate is made once it works." >&2
fi

cd "$deploy"
docker compose up -d --build

echo "Waiting for the first start..."
for _ in $(seq 60); do
    status="$(docker inspect --format '{{.State.Health.Status}}' "$(docker compose ps -q app)" 2> /dev/null || true)"
    [ "$status" = healthy ] && break
    sleep 10
done
[ "${status:-}" = healthy ] || fail "It did not start. See: cd $deploy && docker compose logs app"

cat <<MESSAGE

ZAMCOPS is running at https://$domain

Sign in with ADMIN_EMAIL and ADMIN_PASSWORD from $deploy/.env, change the password,
then empty ADMIN_PASSWORD in that file. Fill in MAIL_DSN there and run "docker compose up -d",
or no email is sent.
MESSAGE
