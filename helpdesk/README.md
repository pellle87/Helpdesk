# Helpdesk

A simple helpdesk in PHP, MariaDB, HTML, JavaScript and jQuery.
See the [README in the repository root](../README.md) for features, screenshots and the Docker version.

## Requirements

- PHP 8.1 or later with `pdo_mysql`, `curl`, `mbstring`, `openssl`, `fileinfo`, `zip` and `sodium`
- MariaDB 10.4+ (or MySQL 8+)
- Apache or nginx with HTTPS (passkeys and M365 sign-in require HTTPS)
- The `openssl` command, version 3.5 or later, to verify the post-quantum (ML-DSA-65) signature of updates.
  With an older version only the Ed25519 signature is checked

## Installation

1. Put the folder on the server, e.g. `/var/www/helpdesk`.
2. Point the web server's document root at **`public/`**. The other folders must not be reachable from the web.
   If you cannot do that (e.g. an installation in a subfolder), `https://server/helpdesk/public` works too.
   On Apache the included `.htaccess` blocks the other folders. On nginx you need to block them yourself:

   ```nginx
   location ~ ^/helpdesk/(src|install|cron|storage|config\.php) { deny all; }
   ```
3. Create the database and load the schema:

   ```sql
   CREATE DATABASE helpdesk CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'helpdesk'@'localhost' IDENTIFIED BY 'a-strong-password';
   GRANT ALL PRIVILEGES ON helpdesk.* TO 'helpdesk'@'localhost';
   ```

   ```bash
   mysql -u helpdesk -p helpdesk < install/schema.sql
   ```

4. Copy the configuration and fill it in. `app.base_url` is the address of the **public folder**,
   e.g. `https://helpdesk.example.com` or `https://server.example.com/helpdesk/public`:

   ```bash
   cp config.sample.php config.php
   ```

5. Give the web server write access to the storage folder:

   ```bash
   chown -R www-data:www-data storage
   chmod 750 storage/attachments
   ```

6. Open the page in a browser and create the administrator account (or from the command line:
   `php install/create_admin.php admin@example.com "First Last"`).

7. Background jobs run by themselves, so cron is not needed. They fetch email, send the mail queue, send reminders and close tickets automatically.
   - **Own background process (default):** the helpdesk starts `cron/worker.php` itself and it runs around the clock. If it stops, for example after the server restarts, the next page view starts it again and runs the jobs until it is back. After an update it restarts itself with the new code. PHP must be allowed to start programs (`proc_open`, or `popen` on Windows).
   - **Page views:** the fallback. Each page view sends a small request in the background, at most once a minute.
   - **Cron:** if you prefer, add cron. While it is running, the helpdesk uses it instead:

   ```
   * * * * * php /var/www/helpdesk/cron/run.php >> /var/log/helpdesk-cron.log 2>&1
   ```

   The mode and the status are under Administration → System → Background jobs.

### nginx example

```nginx
server {
    listen 443 ssl;
    server_name helpdesk.example.com;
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

Make sure `upload_max_filesize` and `post_max_size` in `php.ini` are at least as large as `uploads.max_size_mb`.

## Upgrading

From 0.03 onwards: **Administration → Update**. The update verifies the release signature,
takes a backup, replaces the files and runs the database migrations. Older versions are upgraded manually as below.

### From 0.01

1. Back up the database and the folder.
2. Replace the files but keep `config.php` and `storage/`.
3. Run the upgrade:

   ```bash
   mysql -u helpdesk -p helpdesk < install/upgrade_0.02.sql
   ```

4. Add the new blocks from `config.sample.php` to your `config.php`: `saml`, plus `password_reset_enabled`, `reset_link_hours` and `invite_link_days` under `auth`.

## Security: passwords and secrets

| What | How it is stored or protected |
|---|---|
| User passwords | Hashed with bcrypt (`password_hash`). Cannot be read back |
| Forgot-password and invitation links | Only a SHA-256 hash is stored |
| Passkeys | Only the public key is stored |
| Two-step verification (TOTP) | The secret is encrypted. Recovery codes are stored as SHA-256 hashes. A code cannot be used twice |
| Entra client secret, SMTP password, Graph token | Encrypted with XChaCha20-Poly1305 in the database |
| Users' email addresses | Encrypted with XChaCha20-Poly1305. Lookups use a keyed hash (HMAC-SHA256) in `email_hash`. Failed sign-ins are stored with the hash, not the address |
| The encryption key | `storage/secret.key` (permissions 0600), or the environment variable `HELPDESK_SECRET_KEY`. **Back it up together with the database**: without the key, a database backup has no readable email addresses |
| The database password | In config.php or an environment variable, since it is needed to reach the database |
| Password guessing | At most 5 failed attempts per account and 30 per IP address in 15 minutes, stored in the database. Emails from "Forgot password" and "Create account" are limited per address and IP address too |
| Browser protection | Content-Security-Policy (own scripts only), X-Frame-Options, nosniff, HSTS on HTTPS. All forms use CSRF tokens |
| Sign-in (session) | A cookie that is HttpOnly, SameSite=Lax and Secure on HTTPS, and lasts until the browser is closed. The session is stored in `storage/sessions` (0600) and ends after 7 days without activity. The session id changes at sign-in and every hour. Each session is listed on the profile page and can be signed out. Changing or resetting the password and deactivating the account end all other sessions |
| Updates | Releases are signed with Ed25519 and ML-DSA-65. An update with a missing or invalid signature is stopped |

The key is in `storage/`, which is never reachable from the web and never overwritten by an update.
Backups contain the key so that they can be restored. Keep them safe.
If the key is lost, the client secret and the SMTP password must be entered again, and two-step verification must be set up again.

## Microsoft 365 / Entra ID

One app registration is enough for sign-in, fetching email and sending email.
Everything is set under **Administration → Microsoft 365** and **Administration → Email**,
where the secrets are stored encrypted. Values in config.php are only used if nothing is saved there.

1. Go to **Entra admin center → Applications → App registrations → New registration**.
2. Name: `Helpdesk`. Account types: *This organization only*.
3. Redirect URI (Web): `https://helpdesk.example.com/oauth_m365.php`
4. Under **Certificates & secrets**: create a client secret and paste the value under Administration → Microsoft 365.
5. Under **API permissions**, add Microsoft Graph:
   - Delegated: `openid`, `profile`, `email`, `User.Read` (for sign-in)
   - Application: `Mail.ReadWrite` (read and move email in the mailbox)
   - Application: `Mail.Send` (send notifications)
   - Application: `User.Read.All` (first and last names of people created from an email address, checking that an account is not disabled when it signs in with a passkey, and reading fields such as department for the group rules)
6. Click **Grant admin consent**.
7. Fill in the directory (tenant) ID and application (client) ID under Administration → Microsoft 365 and click **Test the connection**.

### Roles from groups in Entra ID

Under **Administration → Microsoft 365** you link groups in Entra ID to roles, e.g. the group
*IT support* to Operator and *IT admin* to Administrator. There you also set the default role
and whether accounts are created automatically at the first sign-in.

- If any group is added, the role is set at every sign-in: the highest role among the user's groups,
  otherwise the default role. If the list is empty, roles are not changed, and you set them by hand under Users.
- The last active administrator is never demoted, so you cannot lock yourself out.
- Group membership is read in one of two ways:
  1. **Group claims in the token** (recommended): the app registration → *Token configuration* →
     *Add groups claim* → *Security groups*.
  2. **Microsoft Graph**: add the application permission `GroupMember.Read.All` and grant admin consent.
     It is also needed for the group search and the test button on the page, and for users in more than 200 groups.

### Groups from fields in Entra ID

Under **Administration → Groups/companies → Groups from Entra ID** you add rules such as
*department = Finance → group Finance*. The fields companyName, department, jobTitle, officeLocation, city,
country and employeeType can be used. The rules are applied when a user signs in with Microsoft 365
(case does not matter). If the value changes, the user is moved; groups added by hand are never removed.

Accounts linked to Microsoft 365 sign in there only. A password from before the account was linked stops working.

**Limit access to the mailbox.** Otherwise the application permissions apply to every mailbox in the organization. Limit them with an Application Access Policy in Exchange Online:

```powershell
New-DistributionGroup -Name "Helpdesk-app" -Type Security -Members support@example.com
New-ApplicationAccessPolicy -AppId <client_id> -PolicyScopeGroupId Helpdesk-app `
    -AccessRight RestrictAccess -Description "Helpdesk may only reach the support mailbox"
```

Email is sent from `mail.from_email`. That address must be in the same group.

### How incoming email is handled

Under Administration → Email, choose how email is fetched:

- **IMAP**: unread email is fetched from the chosen folder (INBOX by default), marked as read and optionally moved to a folder.
- **POP3**: email is fetched and either deleted from the server or left there. When it is left there, the helpdesk remembers which emails it has already fetched.
- **Microsoft 365**: via Graph, as described above. It can only be chosen when the Microsoft 365 module is activated and the app registration is filled in.

With Microsoft 365 you can also turn on **push**. Microsoft tells the helpdesk as soon as an email arrives, through `graph_notify.php`, and it is fetched within a few seconds. This requires the helpdesk to be reachable from the internet over https, with `app.base_url` set. The subscription is renewed automatically.

IMAP and POP3 support SSL/TLS and STARTTLS, and the server's certificate is always checked. The password is stored encrypted.

If sending email is not configured, meaning there is no sender address or no SMTP server or Microsoft 365, the helpdesk does not queue any email. Notifications still appear in the bell, but Forgot password, Create account and invitations are unavailable.

- New email is fetched at the chosen interval, by page views or by `cron/run.php`.
- If `[Ärende #123]` is in the subject and the sender takes part in the ticket, the email becomes a comment. Only the new reply is saved, not the quoted text.
- Otherwise a new ticket is created. Recipients in CC become participants.
- Unknown senders get an account without a password (can be turned off with `mail_fetch.create_unknown_users`).
- Auto-replies and email from the helpdesk's own address are ignored.
- Attachments are saved. Small embedded images, such as logos in signatures, are skipped.
- Handled email is marked as read and moved to the chosen folder (Microsoft 365 and IMAP).

## Fortnox (invoicing time)

Time entries can be sent to Fortnox as invoice drafts. Each company gets one draft, with one row per time entry.

1. In the [Fortnox developer portal](https://developer.fortnox.se), create an integration.
2. Add the redirect URI shown under Administration → Fortnox.
3. Give the integration the permissions **Invoice**, **Customer**, **Article** and **Company information**.
4. Copy the Client ID and Client Secret to Administration → Fortnox and click **Connect to Fortnox**. Sign in with a Fortnox user who is allowed to create invoices.
5. Choose the article used for time. The quantity is the hours, and the price comes from Fortnox.
6. Link each company to a customer in Fortnox.
7. Under Reports → Time report, click **Invoice in Fortnox**, choose the companies and create the drafts. Review and send them in Fortnox.

Invoiced time entries are marked with the invoice number, so they cannot be invoiced twice or removed. If a draft is deleted in Fortnox, its time entries can be released under Administration → Fortnox.

The tokens are stored encrypted. The refresh token is valid for 45 days and is renewed every time it is used. If the helpdesk does not use Fortnox for 45 days, connect again.

## SAML 2.0 (SSO)

Works with e.g. ADFS, Okta, Google Workspace, Keycloak and Entra ID (Enterprise App).

1. Get the SP metadata from `https://helpdesk.example.com/saml_metadata.php` and import it at the IdP,
   or fill in manually:
   - **Entity ID / Identifier:** `https://helpdesk.example.com/saml_metadata.php`
   - **ACS / Reply URL:** `https://helpdesk.example.com/saml_acs.php` (HTTP-POST)
2. Let the IdP send the email address, either as NameID or as an attribute (e.g. `email` or `mail`).
3. Sign the assertion or response with **SHA-256**. Encrypted assertions are not supported, turn that off.
4. Fill in `saml.idp_entity_id`, `saml.idp_sso_url` and `saml.idp_x509_cert` from the IdP's metadata and set `saml.enabled` to `true`.

Users are matched on email address. If no user exists, one is created when `saml.auto_provision` is on.
Sign-in started from the IdP's portal is off by default (`saml.allow_idp_initiated`), since that is safer.

## Forgot password and invitations

- The sign-in page has a link for a forgotten password that sends a one-time link.
- Accounts created when someone emailed in have no password. They can use the same link to choose one, and the notification emails mention it.
- Administrators can send an invitation when they create a user, or send a link from the user's page.
- Ordering for someone with a new email address creates an account and sends a welcome email.
- M365 and SAML accounts have no password here and cannot use the function.

## Two-step verification

Users with a password turn it on under **My profile** by scanning a QR code with an authenticator app.
Signing in with a password then also requires a 6-digit code. Passkeys already count as two-step verification.

Under **Administration → System** it can be required separately for users, for operators and administrators, and for managers.
Those covered must turn it on (or add a passkey) before they can use the helpdesk. An administrator can turn it off
for a user who has lost their phone, under Users.

## Roles

| Role          | Can                                                                    |
|---------------|------------------------------------------------------------------------|
| User          | Create tickets and orders, set priority, see and comment on their own tickets. Cannot assign tickets or change status (except marking their own ticket as resolved) |
| Manager       | Like a user, plus approving orders and seeing employees' tickets and reports, if this is turned on for the company |
| Operator      | See all tickets, change status and priority, assign, write internal notes, manage participants |
| Administrator | Everything above, plus users, groups and companies, categories, the order catalogue and the system |

An operator can also be a manager of a company.

## Passkeys

Users add a passkey on their profile page and can then sign in with the **Sign in with passkey** button.
It requires HTTPS and that `app.base_url` matches the address in the browser exactly.

## File structure

```
helpdesk/
├── config.sample.php     Configuration template
├── cron/run.php          Background jobs from cron
├── cron/worker.php       The helpdesk's own background process
├── install/
│   ├── schema.sql        Database schema and initial data
│   ├── upgrade_*.sql     Database migrations, run by the update
│   └── create_admin.php  Create the first administrator
├── keys/                 Public keys that release signatures are checked against
├── lang/                 English translations (the keys are the Swedish texts)
├── public/               Web root
│   ├── admin/            Administration pages
│   ├── assets/           CSS and JavaScript
│   ├── api.php           AJAX calls from the pages
│   ├── integration.php   API for other systems
│   ├── passkey.php       Passkey registration and sign-in
│   └── ...               Pages
├── src/                  PHP classes and helper functions
└── storage/              Attachments, sessions, backups and the encryption key (outside the web root)
```

See `CHANGELOG.md` for the history.
