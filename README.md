# Helpdesk

Ett enkelt helpdesksystem för IT-supporten, byggt i PHP, MariaDB och jQuery.
Ärenden kan komma från webben, från en Microsoft 365-brevlåda eller skapas av operatörer.
Användare ser bara sina egna ärenden och får mail när något händer.

![Ärendelistan](screenshots/tickets.png)

## Funktioner

- **Ärenden** med status, prioritet, kategori, handläggare och flera deltagare
- **Orsak och lösning** krävs när ett ärende löses eller stängs. Lösta ärenden stängs automatiskt efter valfritt antal dagar
- **Självregistrering** för valda domäner, med aktivering via länk i mail
- **Svenska och engelska**: standardspråk för alla, och varje användare kan välja eget språk. Mail skickas på mottagarens språk
- **Rapporter** för valfri period med statistik per kategori, handläggare, prioritet och orsak, export till **Excel och PDF**
- **Mail till ärende:** mail till en M365-brevlåda blir ärenden, och svar via mail hamnar i rätt ärende
- **Kommentarer, interna anteckningar och bilagor.** Skärmdumpar kan klistras in direkt i textfältet
- **Mailnotiser** vid nytt ärende, ny kommentar, statusändring och tilldelning
- **Instruktioner** med bilder som operatörer skriver. Välj om de är synliga för användarna eller bara för operatörer
- **Avklarade ärenden** kan filtreras fram och sökas i. Datum för inskickat och klarmarkerat visas
- **Fungerar på mobil**
- **Att göra för operatörer:** en personlig lista och gemensamma listor med valfria operatörer, med datum, ansvarig och koppling till ärenden
- **Beställningssida** för tangentbord och mus, skärmar, datorer, behörigheter med mera. Blir ett ärende till operatörerna
- **Inloggning** med lokala konton, Microsoft 365 (Entra ID), SAML 2.0 (SSO) och passkeys
- **Allt ställs in i webbgränssnittet**, även Entra ID och e-post. Hemligheter lagras krypterade
- **Roller via grupper i Entra ID**, inställt på administrationssidan (t.ex. IT-support blir operatörer)
- **Glömt lösenord** och inbjudningar via mail
- **Ljust och mörkt tema** som varje användare väljer själv
- **Uppdatering från GitHub** direkt i appen, med backup och automatiska databasmigreringar
- **Docker-image** för amd64 och arm64

## Skärmdumpar

| | |
|---|---|
| ![Ärende](screenshots/ticket.png) | ![Avklarade ärenden](screenshots/tickets-done.png) |
| Ärende med tidslinje, intern anteckning och deltagare | Avklarade ärenden med orsak och datum |
| ![Rapporter](screenshots/reports.png) | ![Användarens ärenden](screenshots/user-dark.png) |
| Rapporter med export till Excel och PDF | Användarens egna ärenden, mörkt tema |
| ![Instruktioner](screenshots/kb.png) | ![Instruktion](screenshots/kb-article.png) |
| Instruktioner, sorterade per kategori | En instruktion med bild, mörkt tema |
| ![Beställning](screenshots/order.png) | ![Beställning sedd av användaren](screenshots/user-order-dark.png) |
| Beställningssidan | Beställning sedd av användaren |
| ![Att göra](screenshots/todo.png) | ![Nytt ärende](screenshots/new-ticket.png) |
| Gemensam att göra-lista för operatörer | Nytt ärende |
| ![Uppdatering](screenshots/admin-update.png) | ![Användare](screenshots/admin-users.png) |
| Uppdatering i ett klick, med backup | Administration av användare |
| ![Inloggning](screenshots/login.png) | |
| Inloggning med M365, passkey eller lösenord | |
| ![Microsoft 365](screenshots/admin-m365.png) | ![E-post](screenshots/admin-mail.png) |
| Entra ID och roller ställs in i webbgränssnittet | Mailhämtning och utskick |

### Mobil

<p>
  <img src="screenshots/mobile-tickets.png" width="260" alt="Ärendelistan på mobil">
  &nbsp;
  <img src="screenshots/mobile-ticket.png" width="260" alt="Ärende på mobil">
</p>

## Installation med Docker (rekommenderas)

### Docker Compose

Skapa en mapp med två filer.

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
    HELPDESK_DB_PASS: ${DB_PASSWORD:?sätt DB_PASSWORD i .env}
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
      MARIADB_PASSWORD: ${DB_PASSWORD:?sätt DB_PASSWORD i .env}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD:?sätt DB_ROOT_PASSWORD i .env}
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
DB_PASSWORD=byt-till-ett-langt-losenord
DB_ROOT_PASSWORD=byt-till-ett-annat-langt-losenord
BASE_URL=https://helpdesk.example.se
WEB_PORT=8080
TZ=Europe/Stockholm
```

Starta:

```bash
docker compose up -d
```

Öppna `http://<server>:8080`. Första besöket visar en sida där du skapar administratörskontot.

- **web** kör nginx och PHP.
- **worker** hämtar mail, skickar mailkön och söker efter nya versioner var 60:e sekund.
- Databasen skapas och migreras automatiskt när containern startar.

### docker run

Om du redan har en MariaDB-server:

```bash
docker volume create helpdesk-data

docker run -d --name helpdesk-web --restart unless-stopped \
  -p 8080:80 \
  -e HELPDESK_DB_HOST=192.168.1.10 \
  -e HELPDESK_DB_NAME=helpdesk \
  -e HELPDESK_DB_USER=helpdesk \
  -e HELPDESK_DB_PASS=hemligt \
  -e HELPDESK_BASE_URL=https://helpdesk.example.se \
  -v helpdesk-data:/data \
  ghcr.io/pellle87/helpdesk:latest web

docker run -d --name helpdesk-worker --restart unless-stopped \
  -e HELPDESK_DB_HOST=192.168.1.10 \
  -e HELPDESK_DB_NAME=helpdesk \
  -e HELPDESK_DB_USER=helpdesk \
  -e HELPDESK_DB_PASS=hemligt \
  -e HELPDESK_BASE_URL=https://helpdesk.example.se \
  -v helpdesk-data:/data \
  ghcr.io/pellle87/helpdesk:latest worker
```

Databasen och användaren måste finnas, tabellerna skapas automatiskt.

### Inställningar i containern

M365, SAML, mailutskick och liknande ställs in i `config.php`, som skapas i volymen första gången
(`/data/config.php` i containern). Databas och adress styrs av miljövariablerna ovan.

```bash
docker compose exec web vi /data/config.php
docker compose restart web worker
```

Kör du bakom en reverse proxy med HTTPS (t.ex. Nginx Proxy Manager) ska proxyn skicka `X-Forwarded-Proto`.
Sätt `BASE_URL` till den publika HTTPS-adressen. Passkeys, M365 och SAML kräver HTTPS.

### Uppdatera

```bash
docker compose pull
docker compose up -d
```

Lås till en viss version med `HELPDESK_TAG=0.03` i `.env`.

## Installation utan Docker

Krav: PHP 8.1+ (`pdo_mysql`, `curl`, `mbstring`, `openssl`, `fileinfo`, `zip`), MariaDB 10.4+ och Apache eller nginx.

1. Ladda ner `Helpdesk_<version>.zip` från [Releases](https://github.com/pellle87/Helpdesk/releases) och packa upp, t.ex. i `/var/www/helpdesk`.
2. Peka webbserverns dokumentrot på `helpdesk/public/`.
3. Skapa databasen och läs in schemat:

   ```bash
   mysql -u root -p -e "CREATE DATABASE helpdesk CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
     CREATE USER 'helpdesk'@'localhost' IDENTIFIED BY 'ett-starkt-losenord';
     GRANT ALL PRIVILEGES ON helpdesk.* TO 'helpdesk'@'localhost';"
   mysql -u helpdesk -p helpdesk < install/schema.sql
   ```

4. `cp config.sample.php config.php` och fyll i databas och adress.
5. `chown -R www-data:www-data /var/www/helpdesk` så att webbservern kan spara bilagor och uppdatera från appen.
6. Lägg in cron:

   ```
   * * * * * php /var/www/helpdesk/cron/run.php >> /var/log/helpdesk-cron.log 2>&1
   ```

7. Öppna sidan i webbläsaren och skapa administratörskontot.

### Uppdatera

Gå till **Administration → Uppdatering**. Systemet söker själv efter nya versioner två gånger per dygn
och mailar administratörerna. Vid installation tas först en backup av filer och databas, sedan ersätts filerna
(`config.php` och `storage/` rörs inte) och databasen migreras. Backuper kan laddas ner och återställas på samma sida.

## Microsoft 365 och e-post

Entra ID, mailhämtning och utskick ställs in i webbgränssnittet under **Administration → Microsoft 365**
och **Administration → E-post**. Klienthemligheten och SMTP-lösenordet lagras krypterade.
I Docker ligger krypteringsnyckeln i volymen (`/data/storage/secret.key`). Du kan också ange en egen med
miljövariabeln `HELPDESK_SECRET_KEY` (skapa med `openssl rand -base64 32`).

Se [helpdesk/README.md](helpdesk/README.md) för:

- app-registrering i Entra ID och Graph-behörigheter (inloggning, mailhämtning och utskick)
- hur du begränsar appen till supportbrevlådan med en Application Access Policy
- SAML-inställningar för ADFS, Okta, Google Workspace och andra
- hur inkommande mail hanteras

## Ärenden från andra system (API)

Andra system, t.ex. larm från [VM Monitor](https://github.com/pellle87/vmmon), kan skapa ärenden under
**Administration → API**. Skapa en token (visas en gång, bara en hash sparas) och välj kategori och prioritet.

```
POST /integration.php
Authorization: Bearer <token>
{"ref": "vmmon-12-3", "state": "problem", "subject": "Server A: disk full", "body": "C: är 96 % full"}
```

- Samma `ref` ger samma ärende: så länge det är öppet läggs nya händelser till som kommentarer
- `"state": "ok"` löser ärendet (om det är valt på token) eller lägger en kommentar
- `GET /integration.php` med token svarar `{"ok":true,...}` och kan användas för att testa anslutningen
- Ärendena skapas av ett eget konto med tokens namn, utan lösenord och utan mail

## Släppa en ny version

1. Höj `APP_VERSION` i `helpdesk/src/bootstrap.php` och lägg till ett avsnitt i `helpdesk/CHANGELOG.md`.
2. Lägg databasändringar i `helpdesk/install/upgrade_<version>.sql`. Satserna ska tåla att köras flera gånger. Uppdatera även `schema.sql`.
3. Pusha en tagg, t.ex. `git tag v0.04 && git push origin v0.04`, eller kör **Actions → Release → Run workflow**.

Arbetsflödet bygger `Helpdesk_<version>.zip` till releasen och publicerar `ghcr.io/pellle87/helpdesk:<version>` och `:latest`.
