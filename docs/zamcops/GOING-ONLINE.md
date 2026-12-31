# Putting ZAMCOPS online

Everything is in `deploy/`. One container runs the website and the background work (emails, licence expiry, reminders),
one runs PostgreSQL, and one makes a daily backup.

## What is needed first
- **The final web address**, for example `licensing.example.org`. It is printed in the QR code of every licence and
  receipt, so it must not change once real documents are issued.
- **A server**: any Linux machine with 2 CPUs, 4 GB of memory and 40 GB of disk, with Docker and ports 80 and 443 open.
  Or a Railway account (see below).
- **A mail account** (SMTP address, user and password) for invoices, receipts, licences, reminders and invitations.
  Without it nothing is sent, including password resets.
- **A Lenco account** for mobile money, with its API token.

## On a Contabo VPS
**Ubuntu 24.04** or **Debian 13** with at least 4 GB of memory free for this system. Sign in as your own user (here `jagaban`),
not root.

1. At your domain provider, add a DNS "A" record that points the web address to the server's IP address. It
   must be an address that no other application uses.
2. Sign in to the server and run:
   ```
   ssh jagaban@SERVER_IP
   sudo apt-get update && sudo apt-get install -y git
   sudo git clone https://github.com/megamind33-tech/zamcopslicesingsoftware.git /opt/zamcops
   cd /opt/zamcops
   sudo bash deploy/contabo-setup.sh licensing.example.org admin@example.org
   ```
   The script installs Docker if it is missing, writes `deploy/.env` with new passwords, then builds and starts
   the system. The first build takes several minutes. On a server with nothing else it also switches on the
   firewall and automatic security updates.
3. Sign in as described in step 4 under "On a server", with the password from `deploy/.env`
   (`sudo nano deploy/.env`).
4. Put the mail account in `deploy/.env` as `MAIL_DSN` (port 587 or 465) and `MAIL_FROM`, then run
   `cd /opt/zamcops/deploy && sudo docker compose up -d`.

**A server that already runs other sites:** the script stops without changing anything if port 80 or 443 is
taken, or if Docker names would collide. If Apache or Nginx is what holds those ports, give ZAMCOPS a web
address of its own and run:

```
sudo bash deploy/contabo-setup.sh --behind-web-server licensing.example.org admin@example.org
```

ZAMCOPS then listens only on `127.0.0.1:8200` (set `PROXY_PORT` if that is taken) and the script prints the
commands that add one new site to Apache. It does not change Apache itself.

Updating and backups work as below, from `/opt/zamcops/deploy`, with `sudo` before `git` and `docker`. Copy the
backups off the server every day: pack them on the server, then fetch the file from your own computer.

    sudo tar -C /opt/zamcops/deploy -czf /home/jagaban/zamcops-backups.tar.gz backups && sudo chown jagaban /home/jagaban/zamcops-backups.tar.gz
    scp jagaban@SERVER_IP:zamcops-backups.tar.gz .

## On a server
1. Point the web address to the server's IP address (a DNS "A" record).
2. Get the code and fill in the settings:
   ```
   cd deploy
   cp .env.example .env
   nano .env
   ```
3. Start it. The first build takes several minutes:
   ```
   docker compose up -d --build
   docker compose logs -f app
   ```
   The database, the first user and the HTTPS certificate are made automatically.
4. Sign in with `ADMIN_EMAIL` and `ADMIN_PASSWORD`. The office (ZAMCOPS, Zambia, ZMW) and its 27
   tariffs are already there. That person is the administrator and gives out the other roles under Licensing > Staff roles.
5. Change that password, then empty `ADMIN_PASSWORD` in `.env`.

### Updating
```
docker compose exec backup bash /backup.sh once
git pull
docker compose up -d --build
```
The database is upgraded when the new version starts.

### Backups
Made every day into `deploy/backups/`, kept for 30 days. Each has `database.dump` and `files.tar.gz`; **both are
needed**, because the files hold the encryption keys. They are on the same machine as the system, so copy them to
another place every day. Look now and then that `docker compose logs backup` says "done".

### Restoring
Into an empty system, with the same `.env` (replace `STAMP` with the folder's name):
```
docker compose up -d db
docker compose run --rm --no-deps -v zamcops_app_data:/restore --entrypoint bash backup -c \
  "pg_restore --clean --if-exists --no-owner --dbname=zamcops /backups/STAMP/database.dump && tar -C /restore -xzf /backups/STAMP/files.tar.gz"
docker compose up -d
```

## On Railway
`railway.json` points at the same image. In a new project:
1. Add a PostgreSQL database, then a service from this repository.
2. Give that service a **volume mounted at `/data`**. Without it the encryption keys and documents are lost at the next
   deployment.
3. Set these variables on the service:

   | Variable | Value |
   |---|---|
   | `SOLIDINVOICE_APPLICATION_URL` | the final address, with `https://` |
   | `DB_HOST`, `DB_PORT` | `${{Postgres.PGHOST}}`, `${{Postgres.PGPORT}}` |
   | `DB_NAME`, `DB_USER`, `DB_PASSWORD` | `${{Postgres.PGDATABASE}}`, `${{Postgres.PGUSER}}`, `${{Postgres.PGPASSWORD}}` |
   | `DB_VERSION` | the database's main version, e.g. `17` |
   | `ADMIN_EMAIL`, `ADMIN_PASSWORD` | the first user |
   | `SOLIDINVOICE_MAILER_DSN`, `SOLIDINVOICE_MAILER_SENDER` | the mail account and the sender |

4. Keep one replica. Switch on backups for **both** the database and the volume; the backup container above is not part of
   a Railway setup.

## Connecting mobile money
1. Sign in as administrator and open Payments > Payment methods > Lenco mobile money.
2. Give it a name such as "Mobile money", enter the API token from Lenco, switch the method on and save. Tick "Test mode" to try it with a token of Lenco's test
   system: nothing is marked as paid then.
3. Copy the webhook address shown on that page into the Lenco dashboard. It only works at the final web address.
4. Switch off the other online methods, so that the link in an invoice goes straight to mobile money.
5. Pay one small real invoice from start to end before telling clients.

## Who may do what
Give every member of staff their roles under Licensing > Staff roles before they start. Only staff with the role Finance
can create or change invoices, record payments, or delete a client. An administrator needs that role too. A payment
reversal needs two people: one with the role Finance asks for it, another with the role Approver approves it.

## Signing in with a phone
Administrators, the Chief Licensing Officer, Approvers and Finance sign in with their password and a code from an app such as Google Authenticator. The first time,
the system shows them how to set it up; the others can switch it on in their profile. The phone's clock must be set to
automatic. Have everybody keep their backup codes somewhere safe, and give two people the role Administrator: one can let
the other back in under Licensing > Staff roles ("Lost their phone"). If the only administrator is locked out, run on the server:

    docker compose exec app zamcops-entrypoint console zamcops:staff:reset-phone-code name@example.org

## Security updates
The makers of the building blocks publish fixes all the time. Once a month, and before going live, a developer runs
`composer audit --locked` and `bun audit`, updates what they list, runs the tests and deploys. In the update of
22 December 2026 the first list became empty; what is left in the second are tools for building the system.

## Before the first real licence
- Open a test licence's QR code on a phone: it must show the verification page at the final address.
- Settings > Email > "Send me a test email", and check that it arrives. The mail account can also be entered there. Set the
  sender to an address of that account, or the emails end up as spam.
- Give somebody the role Chief Licensing Officer: only they can add tariffs and set fees.
- Have them check every rate under Licensing > Tariffs against the current ZAMCOPS tariff, set the price index, and check the bank details on the documents.
- Do one restore, to know that it works.
