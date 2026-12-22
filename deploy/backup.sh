#!/usr/bin/env bash
# One backup when it starts and then one a day: the database, and the files the database cannot be read
# or checked without (encryption keys, settings, issued documents). `backup.sh once` makes one and stops.
set -euo pipefail
umask 077

backup() {
    local stamp part
    stamp="$(date -u +%Y%m%d-%H%M%S)"
    part="/backups/.part-$stamp"
    rm -rf /backups/.part-*
    mkdir -p "$part"
    pg_dump --format=custom --file="$part/database.dump"
    tar -C /data -czf "$part/files.tar.gz" app
    # Only a complete backup gets a proper name
    mv "$part" "/backups/$stamp"
    find /backups -mindepth 1 -maxdepth 1 -type d -name '20*' -mtime "+${KEEP_DAYS:-30}" -exec rm -rf {} +
    echo "Backup $stamp done"
}

if [ "${1:-}" = once ]; then
    backup
    exit
fi

# A separate process, because "set -e" does not work inside a command that is followed by "||"
while true; do
    if bash "$0" once; then
        sleep 86400
    else
        echo "BACKUP FAILED $(date -u), trying again in 5 minutes" >&2
        sleep 300
    fi
done
