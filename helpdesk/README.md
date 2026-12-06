# Helpdesk

Enkelt helpdesksystem i PHP, MariaDB, HTML, JavaScript och jQuery.

**Version:** 0.03

## Funktioner

- Lokala konton, inloggning med Microsoft 365 (Entra ID), SAML 2.0 (SSO) och passkeys
- "Glömt lösenord" och inbjudningslänkar via mail
- Ärenden från webben, från operatörer eller via mail till en M365-brevlåda
- Användare ser bara ärenden där de är beställare eller deltagare
- Operatörer kan lägga till fler deltagare i ett ärende
- Kommentarer, interna anteckningar och bilagor. Skärmdumpar kan klistras in direkt i textfältet
- Mailnotiser vid nytt ärende, ny kommentar, statusändring, tilldelning och när någon läggs till
- Svar via mail hamnar som kommentar i rätt ärende (taggen `[Ärende #123]` i ämnesraden)
- Status, prioritet, kategori och handläggare. Operatörer kan tilldela ärenden till varandra
- Beställningssida med en katalog (tangentbord och mus, skärm, dator, behörigheter osv.) som skapar ett ärende till operatörerna
- Ljust eller mörkt tema, eller följ systemet, valt per användare
- Profilsida: byt namn, e-post och lösenord (gäller inte M365-konton), hantera passkeys
- Administration: användare, kategorier, beställningskatalog, mailkö och test av mail
- Uppdatering från GitHub direkt i appen, med backup och automatiska databasmigreringar
- Docker-version (se README.md i repots rot)

## Krav

- PHP 8.1 eller senare med `pdo_mysql`, `curl`, `mbstring`, `openssl` och `fileinfo`
- MariaDB 10.4+ (eller MySQL 8+)
- Apache eller nginx med HTTPS (passkeys och M365-inloggning kräver HTTPS)

## Installation

1. Lägg mappen på servern, t.ex. `/var/www/helpdesk`.
2. Peka webbserverns dokumentrot på **`public/`**. Övriga mappar ska inte nås från webben.
   Kan du inte det (t.ex. installation i en undermapp) fungerar `https://server/helpdesk/public` också.
   På Apache spärrar medföljande `.htaccess` de andra mapparna. På nginx behöver du spärra dem själv:

   ```nginx
   location ~ ^/helpdesk/(src|install|cron|storage|config\.php) { deny all; }
   ```
3. Skapa databasen och läs in schemat:

   ```sql
   CREATE DATABASE helpdesk CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'helpdesk'@'localhost' IDENTIFIED BY 'ett-starkt-lösenord';
   GRANT ALL PRIVILEGES ON helpdesk.* TO 'helpdesk'@'localhost';
   ```

   ```bash
   mysql -u helpdesk -p helpdesk < install/schema.sql
   ```

4. Kopiera konfigurationen och fyll i den. `app.base_url` är adressen till **public-mappen**,
   t.ex. `https://helpdesk.example.se` eller `https://server.example.se/helpdesk/public`:

   ```bash
   cp config.sample.php config.php
   ```

5. Ge webbservern skrivrätt till bilagemappen:

   ```bash
   chown -R www-data:www-data storage
   chmod 750 storage/attachments
   ```

6. Öppna sidan i webbläsaren och skapa administratörskontot (eller från kommandoraden:
   `php install/create_admin.php admin@example.se "Förnamn Efternamn"`).

7. Lägg in cron som hämtar mail och skickar mailkön varje minut:

   ```
   * * * * * php /var/www/helpdesk/cron/run.php >> /var/log/helpdesk-cron.log 2>&1
   ```

### nginx-exempel

```nginx
server {
    listen 443 ssl;
    server_name helpdesk.example.se;
    root /var/www/helpdesk/public;
    index index.php;

    client_max_body_size 20M;

    location / {
        try_files $uri $uri/ =404;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
}
```

Se till att `upload_max_filesize` och `post_max_size` i `php.ini` är minst lika stora som `uploads.max_size_mb`.

## Uppgradera

Från 0.03 och framåt: **Administration → Uppdatering**. Äldre versioner uppgraderas manuellt enligt nedan.

### Från 0.01

1. Ta en säkerhetskopia av databasen och mappen.
2. Ersätt filerna men behåll `config.php` och `storage/`.
3. Kör uppgraderingen:

   ```bash
   mysql -u helpdesk -p helpdesk < install/upgrade_0.02.sql
   ```

4. Lägg till de nya blocken från `config.sample.php` i din `config.php`: `saml` samt `password_reset_enabled`, `reset_link_hours` och `invite_link_days` under `auth`.

## Säkerhet: lösenord och hemligheter

| Vad | Hur det lagras |
|---|---|
| Användarnas lösenord | Hashas med bcrypt (`password_hash`). Kan inte läsas tillbaka |
| Länkar för glömt lösenord och inbjudan | Bara en SHA-256-hash sparas |
| Passkeys | Bara den publika nyckeln sparas |
| Entra-klienthemlighet, SMTP-lösenord, Graph-token | Krypteras med XChaCha20-Poly1305 i databasen |
| Krypteringsnyckeln | `storage/secret.key` (rättigheter 0600), eller miljövariabeln `HELPDESK_SECRET_KEY` |
| Databaslösenordet | I config.php eller miljövariabel, eftersom det behövs för att nå databasen |
| Lösenordsgissning | Max 5 misslyckade försök per konto och 30 per IP-adress på 15 minuter, sparat i databasen |
| Webbläsarskydd | Content-Security-Policy (bara egna skript), X-Frame-Options, nosniff, HSTS på HTTPS |
| Inloggning (session) | Cookie som är HttpOnly, SameSite=Lax och Secure på HTTPS, och som gäller tills webbläsaren stängs. Sessionen sparas i `storage/sessions` (0600) och upphör efter 7 dagar utan aktivitet. Session-id byts vid inloggning och varje timme. Lösenordsbyte, återställning och inaktivering avslutar övriga inloggningar |

Nyckeln ligger i `storage/`, som aldrig nås från webben och aldrig skrivs över vid uppdatering.
Backuper innehåller nyckeln, så att de kan återställas. Förvara dem säkert.
Försvinner nyckeln måste klienthemligheten och SMTP-lösenordet fyllas i igen.

## Microsoft 365 / Entra ID

En app-registrering räcker för inloggning, mailhämtning och mailutskick.
Allt ställs in under **Administration → Microsoft 365** och **Administration → E-post**,
där hemligheterna lagras krypterade. Värden i config.php används bara om inget är sparat där.

1. Gå till **Entra admin center → Applikationer → Appregistreringar → Ny registrering**.
2. Namn: `Helpdesk`. Kontotyper: *Endast den här organisationen*.
3. Omdirigerings-URI (Webb): `https://helpdesk.example.se/oauth_m365.php`
4. Under **Certifikat och hemligheter**: skapa en klienthemlighet och klistra in värdet under Administration → Microsoft 365.
5. Under **API-behörigheter**, lägg till Microsoft Graph:
   - Delegerade: `openid`, `profile`, `email`, `User.Read` (för inloggning)
   - Program: `Mail.ReadWrite` (läsa och flytta mail i brevlådan)
   - Program: `Mail.Send` (skicka notiser)
   - Program: `User.Read.All` (för- och efternamn på rapportörer som skapas från en e-postadress)
6. Klicka på **Bevilja administratörsmedgivande**.
7. Fyll i katalog-id och program-id under Administration → Microsoft 365 och klicka **Testa anslutningen**.

### Roller via grupper i Entra ID

Under **Administration → Microsoft 365** kopplar du grupper i Entra ID till roller, t.ex. gruppen
*IT-support* till Operatör och *IT-admin* till Administratör. Där ställer du också in standardrollen
och om konton skapas automatiskt vid första inloggningen.

- Är någon grupp tillagd sätts rollen vid varje inloggning: högsta rollen bland användarens grupper,
  annars standardrollen. Är listan tom ändras rollerna inte, och du sätter dem för hand under Användare.
- Den sista aktiva administratören degraderas aldrig, så du kan inte låsa ute dig själv.
- Gruppmedlemskapet läses på ett av två sätt:
  1. **Gruppanspråk i token** (rekommenderas): app-registreringen → *Token configuration* →
     *Add groups claim* → *Security groups*.
  2. **Microsoft Graph**: lägg till programbehörigheten `GroupMember.Read.All` och ge administratörsmedgivande.
     Den behövs också för gruppsökningen och testknappen på sidan, och för användare i fler än 200 grupper.

**Begränsa åtkomsten till brevlådan.** Programbehörigheterna gäller annars alla brevlådor i organisationen. Begränsa dem med en Application Access Policy i Exchange Online:

```powershell
New-DistributionGroup -Name "Helpdesk-app" -Type Security -Members support@example.se
New-ApplicationAccessPolicy -AppId <client_id> -PolicyScopeGroupId Helpdesk-app `
    -AccessRight RestrictAccess -Description "Helpdesk får bara nå supportlådan"
```

Utskick sker från `mail.from_email`. Den adressen måste finnas i samma grupp.

### Så hanteras inkommande mail

- Nya mail i inkorgen hämtas varje minut av `cron/run.php`.
- Finns `[Ärende #123]` i ämnet och avsändaren deltar i ärendet blir mailet en kommentar. Bara det nya svaret sparas, inte den citerade texten.
- Annars skapas ett nytt ärende. Kopierade mottagare (CC) blir deltagare.
- Okända avsändare får ett konto utan lösenord (kan stängas av med `mail_fetch.create_unknown_users`).
- Autosvar och mail från helpdeskens egen adress ignoreras.
- Bilagor sparas. Små inbäddade bilder, som logotyper i signaturer, hoppas över.
- Hanterade mail markeras som lästa och flyttas till mappen i `mail_fetch.processed_folder`.

## SAML 2.0 (SSO)

Fungerar med t.ex. ADFS, Okta, Google Workspace, Keycloak och Entra ID (Enterprise App).

1. Hämta SP-metadata från `https://helpdesk.example.se/saml_metadata.php` och importera hos IdP:n,
   eller fyll i manuellt:
   - **Entity ID / Identifier:** `https://helpdesk.example.se/saml_metadata.php`
   - **ACS / Reply URL:** `https://helpdesk.example.se/saml_acs.php` (HTTP-POST)
2. Låt IdP:n skicka e-postadressen, antingen som NameID eller som attribut (t.ex. `email` eller `mail`).
3. Signera assertion eller response med **SHA-256**. Kryptering av assertions stöds inte, stäng av den.
4. Fyll i `saml.idp_entity_id`, `saml.idp_sso_url` och `saml.idp_x509_cert` från IdP:ns metadata och sätt `saml.enabled` till `true`.

Användare matchas på e-postadress. Finns ingen användare skapas en om `saml.auto_provision` är på.
Inloggning som startas från IdP:ns portal är avstängd som standard (`saml.allow_idp_initiated`), eftersom det är säkrare.

## Glömt lösenord och inbjudningar

- På inloggningssidan finns länken *Glömt lösenordet eller har inget?* som skickar en engångslänk.
- Konton som skapats när någon mailat in har inget lösenord. De kan använda samma länk för att välja ett, och notismailen tipsar om det.
- Administratörer kan skicka inbjudan när de skapar en användare, eller skicka länk från användarens sida.
- M365- och SAML-konton har inget lösenord här och kan inte använda funktionen.

## Roller

| Roll          | Kan                                                                    |
|---------------|------------------------------------------------------------------------|
| Användare     | Skapa ärenden och beställningar, sätta prioritet, se och kommentera sina egna ärenden. Kan inte tilldela ärenden eller ändra status (förutom att markera sitt ärende som löst) |
| Operatör      | Se alla ärenden, ändra status och prioritet, tilldela, interna anteckningar, hantera deltagare |
| Administratör | Allt ovan plus användare, kategorier, beställningskatalog och system  |

## Passkeys

Användarna lägger till en passkey på sin profilsida och kan sedan logga in med knappen **Logga in med passkey**. Det kräver HTTPS och att `app.base_url` stämmer exakt med adressen i webbläsaren.

## Filstruktur

```
helpdesk/
├── config.sample.php     Mall för konfiguration
├── cron/run.php          Mailhämtning och mailkö (cron)
├── install/
│   ├── schema.sql        Databasschema och startdata
│   └── create_admin.php  Skapa första administratören
├── public/               Webbrot
│   ├── admin/            Administrationssidor
│   ├── assets/           CSS och JavaScript
│   ├── api.php           AJAX-anrop från ärendesidan
│   ├── passkey.php       Passkey-registrering och -inloggning
│   └── ...               Sidor
├── src/                  PHP-klasser och hjälpfunktioner
└── storage/attachments/  Bilagor (utanför webbroten)
```

## Planerat

Se `CHANGELOG.md`.
