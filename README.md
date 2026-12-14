# Helpdesk

A simple helpdesk for IT support, built with PHP, MariaDB and jQuery.
Tickets can come from the web, from a Microsoft 365 mailbox or be created by operators.
Users only see their own tickets and get an email when something happens.

The interface is available in Swedish and English.

![The ticket list](screenshots/tickets.png)

## Features

- **Tickets** with status, priority, category, assignee and several participants
- **Cause and resolution** are required when a ticket is resolved or closed. Resolved tickets close automatically after a chosen number of days
- **Inbox** for new tickets from users, with sound and browser notifications for operators
- **Checklists** on tickets that must be completed before the ticket can be resolved
- **Self-registration** for chosen domains, activated through a link in an email
- **Swedish and English**: a default language for everyone, and each user can choose their own. Emails are sent in the recipient's language
- **Reports** for any period with statistics per category, assignee, priority and cause, exported to **Excel and PDF**
- **Email to ticket:** email to an M365 mailbox becomes tickets, and replies by email end up in the right ticket
- **Comments, internal notes and attachments.** Screenshots can be pasted straight into the text field, and comments can be edited
- **Email notifications** for new tickets, new comments, status changes and assignment
- **Knowledge base** articles with images and attachments, visible to everyone or only to chosen groups, companies, managers or people
- **Completed tickets** can be filtered and searched. The submitted and completed dates are shown
- **Works on mobile**
- **To-do lists for operators:** a personal list and shared lists with chosen operators, with dates, owners and links to tickets
- **Order page** for keyboards and mice, screens, computers, permissions and more, with companies and delivery addresses. Becomes a ticket for the operators
- **Managers** per company, who can approve orders, see their employees' tickets and access reports
- **Sign-in** with local accounts, Microsoft 365 (Entra ID), SAML 2.0 (SSO) and passkeys
- **Two-step verification** with an authenticator app (TOTP) and recovery codes. It can be required for users, operators and managers separately
- **Signed-in devices** are listed on the profile page, and each one can be signed out
- **Everything is configured in the web interface**, including Entra ID and email. Secrets are stored encrypted
- **Roles from groups in Entra ID**, set on the administration page (e.g. IT support become operators)
- **Forgot password** and invitations by email
- **Light and dark theme**, chosen by each user
- **Updates from GitHub** directly in the app, with backups and automatic database migrations. Releases are signed with Ed25519 and ML-DSA-65 (post-quantum)
- **API** so that other systems, such as [VM Monitor](https://github.com/pellle87/vmmon), can create tickets
- **Docker image** for amd64 and arm64

## Screenshots

| | |
|---|---|
| ![Ticket](screenshots/ticket.png) | ![Completed tickets](screenshots/tickets-done.png) |
| Ticket with timeline, internal note and participants | Completed tickets with cause and date |
| ![Reports](screenshots/reports.png) | ![The user's tickets](screenshots/user-dark.png) |
| Reports with export to Excel and PDF | The user's own tickets, dark theme |
| ![Knowledge base](screenshots/kb.png) | ![Article](screenshots/kb-article.png) |
| Knowledge base, sorted by category | An article with an image, dark theme |
| ![Order](screenshots/order.png) | ![Order seen by the user](screenshots/user-order-dark.png) |
| The order page | An order seen by the user |
| ![To-do](screenshots/todo.png) | ![New ticket](screenshots/new-ticket.png) |
| Shared to-do list for operators | New ticket |
| ![Update](screenshots/admin-update.png) | ![Users](screenshots/admin-users.png) |
| One-click update, with backup | User administration |
| ![Sign-in](screenshots/login.png) | |
| Sign in with M365, passkey or password | |
| ![Microsoft 365](screenshots/admin-m365.png) | ![Email](screenshots/admin-mail.png) |
| Entra ID and roles are set in the web interface | Fetching and sending email |

### Mobile

<p>
  <img src="screenshots/mobile-tickets.png" width="260" alt="The ticket list on mobile">
  &nbsp;
  <img src="screenshots/mobile-ticket.png" width="260" alt="A ticket on mobile">
</p>

## Installing with Docker (recommended)

### Docker Compose

The image is published on both GitHub and Docker Hub, with the same content:

- `ghcr.io/pellle87/helpdesk` (used in the examples below)
- `pellle87/helpdesk` on [Docker Hub](https://hub.docker.com/r/pellle87/helpdesk)

Tags: `latest` and each version, e.g. `0.98`. Both `linux/amd64` and `linux/arm64`.

Create a folder with two files.

`docker-compose.yml`:

```yaml
x-helpdesk: &helpdesk
  image: ghcr.io/pellle87/helpdesk:${HELPDESK_TAG:-latest}
  restart: unless-stopped
  depends_on:
    db:
      condition: service_healthy
  environment:
    HELPDESK_DB_HOST: db
    HELPDESK_DB_NAME: helpdesk
    HELPDESK_DB_USER: helpdesk
    HELPDESK_DB_PASS: ${DB_PASSWORD:?set DB_PASSWORD in .env}
    HELPDESK_BASE_URL: ${BASE_URL:-http://localhost:8080}
    TZ: ${TZ:-Europe/Stockholm}
  volumes:
    - helpdesk-data:/data

services:
  db:
    image: mariadb:11
    restart: unless-stopped
    environment:
      MARIADB_DATABASE: helpdesk
      MARIADB_USER: helpdesk
      MARIADB_PASSWORD: ${DB_PASSWORD:?set DB_PASSWORD in .env}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD:?set DB_ROOT_PASSWORD in .env}
    command:
      - --character-set-server=utf8mb4
      - --collation-server=utf8mb4_unicode_ci
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 12

  web:
    <<: *helpdesk
    command: ["web"]
    ports:
      - "${WEB_PORT:-8080}:80"

  worker:
    <<: *helpdesk
    command: ["worker"]

volumes:
  db-data:
  helpdesk-data:
```

`.env`:

```ini
DB_PASSWORD=change-to-a-long-password
DB_ROOT_PASSWORD=change-to-another-long-password
BASE_URL=https://helpdesk.example.com
WEB_PORT=8080
TZ=Europe/Stockholm
```

Start it:

```bash
docker compose up -d
```

Open `http://<server>:8080`. The first visit shows a page where you create the administrator account.

- **web** runs nginx and PHP.
- **worker** fetches email, sends the mail queue and checks for new versions every 60 seconds.
- The database is created and migrated automatically when the container starts.

### docker run

If you already have a MariaDB server:

```bash
docker volume create helpdesk-data

docker run -d --name helpdesk-web --restart unless-stopped \
  -p 8080:80 \
  -e HELPDESK_DB_HOST=192.168.1.10 \
  -e HELPDESK_DB_NAME=helpdesk \
  -e HELPDESK_DB_USER=helpdesk \
  -e HELPDESK_DB_PASS=secret \
  -e HELPDESK_BASE_URL=https://helpdesk.example.com \
  -v helpdesk-data:/data \
  ghcr.io/pellle87/helpdesk:latest web

docker run -d --name helpdesk-worker --restart unless-stopped \
  -e HELPDESK_DB_HOST=192.168.1.10 \
  -e HELPDESK_DB_NAME=helpdesk \
  -e HELPDESK_DB_USER=helpdesk \
  -e HELPDESK_DB_PASS=secret \
  -e HELPDESK_BASE_URL=https://helpdesk.example.com \
  -v helpdesk-data:/data \
  ghcr.io/pellle87/helpdesk:latest worker
```

The database and the user must exist. The tables are created automatically.

### Settings in the container

M365, SAML, sending email and similar settings can also be set in `config.php`, which is created in the
volume the first time (`/data/config.php` in the container). The database and address come from the
environment variables above.

```bash
docker compose exec web vi /data/config.php
docker compose restart web worker
```

If you run behind a reverse proxy with HTTPS (e.g. Nginx Proxy Manager), the proxy must send
`X-Forwarded-Proto` and `X-Forwarded-For`. Set `BASE_URL` to the public HTTPS address.
Passkeys, M365 and SAML require HTTPS.

### Updating

```bash
docker compose pull
docker compose up -d
```

Pin a specific version with `HELPDESK_TAG=0.68` in `.env`.

## Installing without Docker

Requirements: PHP 8.1+ (`pdo_mysql`, `curl`, `mbstring`, `openssl`, `fileinfo`, `zip`, `sodium`),
MariaDB 10.4+ and Apache or nginx. Checking the post-quantum (ML-DSA-65) signature of updates
requires the `openssl` command, version 3.5 or later.

1. Download `Helpdesk_<version>.zip` from [Releases](https://github.com/pellle87/Helpdesk/releases) and unpack it, e.g. in `/var/www/helpdesk`.
2. Point the web server's document root at `helpdesk/public/`.
3. Create the database and load the schema:

   ```bash
   mysql -u root -p -e "CREATE DATABASE helpdesk CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
     CREATE USER 'helpdesk'@'localhost' IDENTIFIED BY 'a-strong-password';
     GRANT ALL PRIVILEGES ON helpdesk.* TO 'helpdesk'@'localhost';"
   mysql -u helpdesk -p helpdesk < install/schema.sql
   ```

4. `cp config.sample.php config.php` and fill in the database and address.
5. `chown -R www-data:www-data /var/www/helpdesk` so that the web server can save attachments and update from the app.
6. Add the cron job:

   ```
   * * * * * php /var/www/helpdesk/cron/run.php >> /var/log/helpdesk-cron.log 2>&1
   ```

7. Open the page in a browser and create the administrator account.

### Updating

Go to **Administration → Update**. The system checks for new versions twice a day and emails the
administrators. When installing, a backup of the files and database is taken first, the signature of the
release is verified, then the files are replaced (`config.php` and `storage/` are not touched) and the
database is migrated. Backups can be downloaded and restored on the same page, and the backup folder can be chosen there.

### Integrity check

Every release contains `integrity.json`, the SHA-256 of every program file, signed with Ed25519 and
ML-DSA-65 like the release itself. The helpdesk compares its files with it every day, after every update and
when you click **Check now** under **Administration → Update**. Changed, missing and extra files are listed,
every admin page shows a warning, and administrators get an email when something new is found. Files removed
in a new release are deleted by the updater.

The check is a warning light, not a protection: it runs in the same PHP code that it checks, so it detects
changes but does not stop someone who can already write to the program folder. Installations from a git clone
have no `integrity.json`; the check then only says so.

## Microsoft 365 and email

Entra ID, fetching email and sending email are set in the web interface under **Administration → Microsoft 365**
and **Administration → Email**. The client secret and the SMTP password are stored encrypted.
In Docker the encryption key is in the volume (`/data/storage/secret.key`). You can also set your own with
the environment variable `HELPDESK_SECRET_KEY` (create one with `openssl rand -base64 32`).

See [helpdesk/README.md](helpdesk/README.md) for:

- the app registration in Entra ID and Graph permissions (sign-in, fetching and sending email)
- how to limit the app to the support mailbox with an Application Access Policy
- SAML settings for ADFS, Okta, Google Workspace and others
- how incoming email is handled

## Tickets from other systems (API)

Other systems, for example alarms from [VM Monitor](https://github.com/pellle87/vmmon), can create tickets.
Under **Administration → API**, create a token (shown once, only a hash is stored) and choose the category and priority.

```
POST /integration.php
Authorization: Bearer <token>
{"ref": "vmmon-12-3", "state": "problem", "subject": "Server A: disk full", "body": "C: is 96% full"}
```

- The same `ref` gives the same ticket: while it is open, new events are added as comments
- `"state": "ok"` resolves the ticket (if chosen on the token) or adds a comment
- `GET /integration.php` with the token answers `{"ok":true,...}` and can be used to test the connection
- The tickets are created by a separate account named after the token, without a password and without email

## Releasing a new version

1. Raise `APP_VERSION` in `helpdesk/src/bootstrap.php` and add a section to `helpdesk/CHANGELOG.md`.
2. Put database changes in `helpdesk/install/upgrade_<version>.sql`. The statements must be safe to run more than once. Update `schema.sql` too.
3. Run **Actions → Release → Run workflow**, or push a tag, e.g. `git tag v0.68 && git push origin v0.68`.

The workflow builds `Helpdesk_<version>.zip` for the release, signs it with the repository secrets
`HELPDESK_SIGN_ED25519` and `HELPDESK_SIGN_MLDSA`, and publishes `ghcr.io/pellle87/helpdesk:<version>` and `:latest`.
When the repository secrets `DOCKERHUB_USERNAME` and `DOCKERHUB_TOKEN` (a Docker Hub access token with
Read & Write) exist, the same image is also pushed to Docker Hub as `pellle87/helpdesk:<version>` and
`:latest`, and the Docker Hub description is updated from this README.
