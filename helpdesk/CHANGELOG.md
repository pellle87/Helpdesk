# Changelog

Release notes are written in English from 0.58 (older entries are in Swedish).

## 1.03

- **PKCE for Microsoft 365 sign-in.** The OpenID Connect sign-in now uses PKCE with S256 (RFC 7636), as recommended by RFC 9700 also for confidential clients. A random code verifier is created for every sign-in and kept in the session; Microsoft only gets its SHA-256 hash, and the verifier itself is sent when the code is exchanged for a token. An intercepted or injected authorization code can therefore not be used. This works alongside the existing state, nonce and client secret checks. No change is needed in Entra ID.

## 1.02

- **The ticket list remembers your filters and sort order.** View, status, type, resolution, search and sort column are saved on your account. Opening Tickets from the menu (or on another device) shows the list as you left it. The page number is not remembered.
- A **Reset** button next to the filters goes back to active tickets with the default sort order. It is only shown when something differs from the default.

## 1.01

- **Delete categories.** Administration → Categories has a Delete button on every row. A dialog shows how many tickets have the category and lets you choose which category they get instead, or no category. Tickets that already have the target category keep it once, the main category follows the move, and every changed ticket gets a line in its history. API tokens that created tickets in the deleted category use the new one.
- The ticket count on the Categories page now counts every ticket that has the category, not only tickets where it is the main category.

## 1.00

- Integrity check: the result is only shown in the integrity check box on the Update page. **Check now** no longer adds a message at the top of the page, and the warning that other admin pages show is not repeated on the Update page.

## 0.99

- **Integrity check of the program files**, like Nextcloud's code integrity check:
  - Every release now contains `integrity.json` with the SHA-256 of every program file, signed with Ed25519 and ML-DSA-65 (`integrity.json.sig`) in the release workflow. The Docker image gets the same list.
  - The helpdesk compares its files with the signed list and lists changed, missing and extra files (files that are not part of the release). `config.php` and `storage/` are not checked.
  - Runs as a daily background job, after every update and with **Check now** under Administration → Update. Every admin page shows a warning when files have not passed, and administrators get an email when the check finds something new (not every day for the same finding).
  - It is a warning light, not a protection: the check runs in the same PHP code it checks, so it detects changes but does not stop someone who can already write to the program folder. Downloads are still verified with Ed25519 and ML-DSA-65 before they are unpacked.
- The updater now removes files that were part of the previous release but not of the new one, so they do not remain as extra files.

## 0.98

- **Real client address behind a reverse proxy.** New setting under Administration → System → Reverse proxy: list the trusted proxies (IP or CIDR), or add all private networks with one click. Requests from a trusted proxy take the client address from `X-Forwarded-For` (or `X-Real-IP`), read from the right so that addresses a client adds itself are ignored. Requests from any other address cannot change their address with a header.
- The client address is used for login lockouts, the session list, API rate limits and the allowed addresses of API tokens.
- The card shows the connection address, `X-Forwarded-For` and the address the helpdesk uses, so the setting is easy to check.
- The Docker image still trusts proxies on private networks by default; the setting is for proxies with public addresses (e.g. Cloudflare) and for installations without the container.

## 0.97

- **General REST API** (`rest.php`) for other systems, documented in `API.md` and on Administration → API:
  - Tickets: list with filters and paging, read one ticket with comments, attachments and checklist, download attachments, create tickets, comment, and change status, priority, assignee and categories.
  - Inbox (count and tickets), statistics, categories, users and agents, instructions, shared calendar events and time entries.
- **Permissions per API token.** Each token gets exactly the scopes it needs, for example only `inbox.read` to show the inbox count, or `tickets.read` to fetch all tickets. Internal notes need their own scope (`tickets.internal`).
- Tokens can be limited to certain IP addresses or networks (CIDR) and given a last valid day. Existing tokens can now be edited without changing the key.
- Rate limits per token: 1200 requests and 120 changes per 10 minutes.
- Existing tokens keep working: they get the `alerts` scope, which `integration.php` (VM Monitor alerts) now requires.

### Upgrade

Run `install/upgrade_0.97.sql`.

## 0.96

- Two new themes: **Monokai dark** and **Nord dark**. They use the same text and accent colours as Monokai and Nord, but with darker backgrounds and cards.

## 0.95

- Three new themes:
  - **Extra dark:** black, for OLED screens and dark rooms.
  - **Monokai:** green, pink and orange on a dark olive background.
  - **Nord:** frosty blue on a grey-blue background.
- The theme button in the menu now steps through all six themes, and you can also choose a theme under My profile. Status and priority badges, comment colours and highlights follow each theme's palette.
- The organisation's own brand colour is still used in Light, Dark and Extra dark. Monokai and Nord keep their own accent colours.

## 0.94

- Reminders for shared calendar events. When you add an event or import from Excel, you can send a reminder to all users: the same day, the day before, two days before or a week before, at a time you choose, such as 08:00. You can also send it as an email.
- Every active user gets the reminder in the bell. It links to the calendar. If the reminder is also sent by email, the email has links to the calendar and "Add to Outlook".
- If the chosen time has already passed when the event is created, the reminder is sent straight away, as long as the event has not started. A reminder is never sent twice.
- The list of shared events shows when each reminder will be sent, or when it was sent.

## 0.93

- The helpdesk now has its own background process. It runs the background jobs around the clock without cron or any services in the operating system: mail fetching, the mail queue, reminders and so on. The helpdesk starts it itself. If it stops, for example after the server restarts, the next page view starts it again and runs the jobs until it is back. After an update it restarts itself with the new code. This is the default mode. You can also choose to use only page views, or only cron or the worker container.
- Push from Microsoft 365. Turn it on under Administration → Email when mail is fetched via Microsoft 365. Microsoft then tells the helpdesk as soon as an email arrives, and it is fetched within a few seconds, whatever fetch interval is chosen. The subscription is created and renewed automatically, and its status is shown on the Email page. This requires the helpdesk to be reachable from the internet over https, with base_url set.
- Administration → System → Background jobs shows whether the background process is running, with its process number and when it started, and any errors. It has buttons to start or restart the process, and an optional field for the path to PHP if the helpdesk cannot find it.

## 0.92

- Shared calendar events, such as patch days, that all users see in the calendar. This includes users created after the event was added.
- Operators can add events one at a time or import them from Excel (.xlsx) or CSV under Calendar → Shared events. A template can be downloaded. The columns are Title, Date, Start time, End date, End time and Description. Only title and date are required, and without a start time the event lasts all day.
  - Dates and times in Excel's own format are read correctly, as are text such as 2026-12-15 and 18:00.
  - The import shows a preview first. Rows with errors are listed with their Excel row number and a reason, and events that already exist can be skipped.
  - Each import can be removed in one go.
- Everyone can export the calendar to Outlook with "Export to Outlook (.ics)". The file contains the shared events and the user's own scheduled times. Each shared event also has an "Add to Outlook" link. Importing again updates the same events instead of creating duplicates.
- Shared events are shown in orange in the calendar, with an "upcoming" list next to it.

## 0.91

- Inbox: click a ticket to see it in full, as it looks on the ticket page, with formatting, images and attachments. Next to it you choose categories, priority and handler, then create or reject the ticket straight away. "Create and take the ticket" opens the same view with yourself chosen as handler.
- The handler can be any active operator, not just yourself.
- Ctrl/Cmd-click on the subject still opens the ticket page.

## 0.90

- Background jobs no longer need cron. The jobs are fetching email, the mail queue, reminders, waiting for reply, automatic closing, clean-up and the version check. Like Nextcloud's AJAX mode, each page view sends a small request in the background when it is time, at most once a minute. Nobody has to wait for it, and pages that stay open check again every minute.
- When cron or the worker container is running, it is used automatically and the page views do nothing. You can also choose to run the jobs only via cron.
- New card, Administration → System → Background jobs. It shows what runs the jobs, when they last ran and how long it took, when cron last ran, and any errors. It also has a "Run the jobs now" button.
- Only one run happens at a time, even when the web server and the worker are separate containers. The nightly clean-up and the name update no longer depend on a run happening at an exact minute.

## 0.89

- Replies in an email thread now end up in the right ticket even without "[Ticket #123]" in the subject, for example when someone replies in their own original thread. The helpdesk uses the thread headers In-Reply-To and References, which works for IMAP, POP3 and Microsoft 365. The sender must still be allowed to see the ticket. Otherwise a new ticket is created.
- Reply and forward prefixes such as "SV: SV: RE: AW: VB:" are removed from the subject of new tickets. A ticket number in the subject is still found however many prefixes come before it.
- More quote lines are recognised and removed from replies, such as Gmail's "Den lör 12 dec. 2026 kl 14:00 skrev Per <…>:" and the English and German equivalents.

## 0.88

- You can now choose how often mail is fetched: every minute, every 2, 5, 10, 15 or 30 minutes, or every hour. The setting is under Administration → Email and applies to IMAP, POP3 and Microsoft 365. "Save and fetch mail now" still fetches straight away.
- Placeholders for embedded images, such as "[image: image.png]" from Gmail and "[cid:image001.png@…]" from Outlook, are removed from the text of emails. The images are still saved as attachments.

## 0.87

- Mail fetching can now use IMAP or POP3, as well as Microsoft 365. Choose the method under Administration → Email. Both support SSL/TLS and STARTTLS, and the server certificate is always checked. The password is stored encrypted.
  - IMAP reads unread mail from the chosen folder, marks it as read and can move it to a folder.
  - POP3 can delete fetched mail from the server, or leave it there and remember which mail has already been fetched.
- "Save and test the connection" checks the server and sign-in and shows how many unread emails are waiting.
- Microsoft 365 can only be chosen, for both fetching and sending, when the module is activated and the app registration is filled in.
- If sending email is not configured, the helpdesk no longer queues any notification emails. Configured means a sender address and either an SMTP server or Microsoft 365. Notifications still appear in the bell. Forgot password and Create account are hidden. When an administrator invites a user or sends a link, they are told that no email was sent.
- Email from IMAP and POP3 is read with a new MIME parser. It handles encoded headers, different character sets, HTML-only email, attachments with international file names and attached emails. Auto-replies are recognised by their headers.

## 0.86

- Microsoft 365 is now a module under Administration → Modules. When it is deactivated, the following stop: sign-in with Microsoft 365, mail fetching and sending via Graph, and roles and groups from Entra ID. The settings are kept.
- Before Microsoft 365 is deactivated, the helpdesk warns about what will stop, such as users who can only sign in with Microsoft 365, or mail sent via Graph. An administrator who only signs in with Microsoft 365 cannot deactivate the module, so they cannot lock themselves out.
- Dates are always shown as YYYY-MM-DD and times in 24-hour format, whatever the browser's language. The browser's own date fields, which for example showed 12/12/2026, are replaced by fields with the helpdesk's own calendar, where the week starts on Monday. You can also type the date, as 2026-12-12, 2026/12/12 or 20261212.

## 0.85

- New menu, Administration → Modules, with an overview where each module is turned on and off with a switch: Time tracking, Response times (SLA), Fortnox and Order catalogue. Each module has its own settings page under the same menu, which also has the switch.
- A deactivated module is not shown anywhere: no time card, time report, response time column, Fortnox button, "Order" menu or "New order" button, and the order page cannot be opened. The data is kept and comes back when the module is activated again.
- Fortnox requires Time tracking, and the Fortnox page says so if Time tracking is deactivated.
- The time tracking and SLA settings have moved from Administration → Tickets to their module pages. The Order catalogue and Fortnox pages are now under Modules.

## 0.84

- Fortnox: the time report can be sent to Fortnox as invoice drafts, one per company. Each time entry becomes an invoice row with the chosen article, the hours as quantity and the date, ticket number and note as text. Long notes continue on extra text rows. Prices come from the article or the customer's price list in Fortnox.
- New page, Administration → Fortnox: connect with OAuth2 using your own integration from the Fortnox developer portal, choose the article for time, and link each company to a Fortnox customer from a list fetched from Fortnox. The client secret and tokens are stored encrypted, and the token is renewed automatically.
- Reports → Time report → "Invoice in Fortnox" (administrators): shows uninvoiced time per company for the period, so you can choose which companies to invoice. Companies without a customer are skipped, and errors from Fortnox are shown per company.
- Invoiced time entries are marked with the invoice number. They are not included again and cannot be removed. The time report and the Excel export show the invoice number. If a draft is deleted in Fortnox, its time entries can be released under Administration → Fortnox.
- The time report's "What was done" column is now called "Note".

## 0.83

- Time tracking: you can now fill in several rows at once with "+ New row", each with its own time, date and note, and save them together. If one row is wrong, the error says which row and nothing is saved until it is fixed.
- The "What was done?" field is now called "Note".
- On mobile, the time and date fields now stay inside the card.

## 0.82

- Users' email addresses are now encrypted in the database with XChaCha20-Poly1305, using the same key as the other saved secrets. Sign-in and other lookups use a keyed hash (HMAC-SHA256), so the address never has to be stored in plain text. Everything that shows or searches email addresses works as before, including partial matches.
- Failed sign-ins and the limits on "Forgot password" and "Create account" emails are stored with the hash instead of the address. Old rows are removed during the upgrade.
- Existing addresses are encrypted automatically by cron within a minute of the upgrade. Until then, sign-in works as before.
- Important: back up the encryption key (`storage/secret.key`, or `/data/storage/secret.key` in Docker, or `HELPDESK_SECRET_KEY`) together with the database. A database backup without the key has no readable email addresses. Administration → System shows where the key is kept.

## 0.81

- Response times (SLA): targets for first response and resolution per priority. The defaults are Urgent 1/4 h, High 2/8 h, Normal 4/24 h and Low 8/40 h, and you can change them under Administration → Tickets.
- By default only office hours count: Monday–Friday, 08:00–17:00, skipping Swedish public holidays including Midsummer Eve, Christmas Eve and New Year's Eve. All of this can be changed, or time can be counted around the clock.
- The resolution clock stops while a ticket is waiting for a reply from the user or is resolved. The time it was stopped is added to the target when the ticket opens again.
- The first response is the operator's first public reply, or the resolution if that comes first. Internal notes do not count, and neither do replies from the person who reported the ticket.
- The ticket list has a new "Response time" column for operators, showing the time left, overdue or paused. You can sort by it to see the most urgent tickets first. The ticket page shows both targets under Times.
- Reports show the share of tickets that met each target, per priority. This is also included in the Excel and PDF exports, and the Excel ticket list says for each ticket whether its targets were met.
- Orders are not counted. Deadlines for existing tickets are calculated automatically by cron after the upgrade.

## 0.80

- Time tracking: operators can add time to a ticket in the new "Time" card on the ticket page, for example 0.5, 3 or 1:30 hours, with the date and a short note about what was done. The card shows the total. You can remove your own entries, and administrators can remove any.
- Each entry is saved with the company of the person who created the ticket at the time, so earlier records do not change if someone moves to another company.
- Time report (Reports → Time report): time per company and per operator for any period, with every entry and its note grouped by company. It can be filtered by company and operator and exported to Excel and PDF, to use as a basis for invoicing. In the PDF, long notes wrap instead of being cut off.
- Time tracking can be turned off under Administration → Tickets. The card and the report are then hidden.
- Merging tickets also moves their time.

## 0.79

- Ticket replies: the status menu under the reply box is gone. A reply from an operator always sets the ticket to "Waiting for reply" (unless that is turned off under Administration → Tickets), and an internal note never changes the status.
- New "Send and resolve" button next to Send. It opens the resolve dialog, where you only choose the reason: your reply is sent and saved as the resolution. With an empty reply, the dialog asks for the resolution text instead.

## 0.78

- Waiting for reply: when an operator replies to a ticket, the status is set to "Waiting for reply" automatically. The status menu under the reply box shows this, and "Keep status" can be chosen instead. Internal notes never change the status.
- Reminders: the user gets a reminder by email and in the notification bell every morning at 08:00 while the ticket is waiting, with the latest reply from support. The last reminder says that the ticket will be closed the next day, and the day after it is closed with the reason "No reply from the user". The number of reminders (default 3) is set under Administration → Tickets, where the automatic status on reply can also be turned off. When the user replies, the ticket is reopened and the count starts over.
- Text editor: text that is both bold (or italic, underlined, struck through) and coloured keeps its colour when it is saved. Before, only the bold formatting was kept.

## 0.77

- Merge tickets: operators can merge a ticket into another one from the ticket page ("Merge with another ticket"). The dialog shows which ticket the number belongs to before you confirm.
- Comments, attachments, the checklist, planned times and participants are moved to the chosen ticket, and the categories are combined. Moved comments are marked "from #n". The person who created the old ticket becomes a participant and gets an email about the merge.
- The old ticket is closed as a duplicate and shows a link to the new ticket. It no longer takes replies, and email replies to it end up in the new ticket.
- Orders cannot be merged.

## 0.76

- New ticket: regular users no longer choose category or priority. Only the subject, description and attachments are asked for. Operators still see both fields when they create a ticket themselves.
- Inbox: "Create ticket" and "Create and take ticket" open a dialog where the operator sets the categories and the priority before the ticket is created. The dialog is prefilled with what the ticket already has (for example categories from an order). It works both on the inbox page and on the ticket page.

## 0.75

- Text editor: bold, colours and the other formatting buttons now work on selected text even when the selection was made by dragging the mouse past the end of the line and releasing outside the text field. Before, the selection was only remembered if the mouse button was released inside the field.

## 0.74

- Smoother page changes: in browsers that support view transitions (Chrome, Edge and Safari), the old page fades quickly into the new one and the top bar stays still, so the background image no longer flashes when you move between pages. Other browsers change pages as before, and the effect is off for anyone who has asked their system for reduced motion.

## 0.73

- Administration → Microsoft 365: the card "Settings in Entra ID" lists exactly which API permissions the app needs and what each one is used for (User.Read.All, GroupMember.Read.All, Mail.Send, Mail.ReadWrite), and how to set up the groups claim (Security groups, Group ID).
- "Test a user" says that the User.Read.All permission is missing instead of showing Microsoft Graph's error message.

## 0.72

- Images in tickets, comments and knowledge base articles open in an image viewer on the page instead of a new tab.
- When there are several images on the page, the viewer works as a slideshow: use the arrow buttons, the left and right arrow keys, or swipe on mobile. A counter shows which image you are on, and "Open original" opens the full image in a new tab. Escape, the cross or a click outside the image closes it.
- Ctrl/Cmd-click still opens an image in a new tab.

## 0.71

- Groups from Entra ID: under Administration → Groups/companies you can add rules that put users in groups based on fields on their account in Entra ID, for example "department = Finance → group Finance" or "companyName = Company AB → company Company AB". Supported fields: companyName, department, jobTitle, officeLocation, city, country and employeeType.
- The rules are applied when a user signs in with Microsoft 365, read with Microsoft Graph (application permission User.Read.All). If a value changes, the user is moved to the new group. Memberships added by hand, and managers, are never removed by the rules.

## 0.70

- Order: a person chosen in "Order for" is shown as a card with initial, name and email address, with a cross to remove the choice, so it is clear that a user has been selected. The choice is kept if the form shows an error.

## 0.69

Mobile improvements:

- Tables in the administration (users, groups, catalogue, categories, tokens, passkeys and more) are shown as stacked rows with labels on small screens instead of scrolling sideways.
- Ticket list: the sort menu sits at the top of the list card.
- Ticket timeline: events and their time wrap as one line of text.
- API page: long addresses and code wrap instead of making the page wider than the screen.
- Update page: the backup settings wrap on several rows, and the backup heading lines up with other cards.
- More space between the administration menu and the page heading.

## 0.68

- "Companies and delivery addresses" has moved from the order catalogue to the groups page, which is now called Groups/companies.
- Administration → System: spacing restored between the settings and "Latest failed emails".
- The READMEs are now in English and describe two-step verification, managers and signed updates.

## 0.67

- Administration → System: every setting (language, remote support, self-registration, two-step verification requirements) has its own card with its own Save button.
- Administration: the same spacing under the heading on every page (Groups now matches Users), and the short descriptions under the headings on Microsoft 365, Tickets, Email, API and Appearance are removed.
- Administration → Update: hovering over a missing ML-DSA check shows the version of the server's openssl command.

## 0.66

- My profile: new layout. Passkeys and two-step verification share one card under Details, and Sign-ins sits under Change password.
- Sign-ins now lists every device where you are signed in (browser, system, IP address, when it signed in and was last active), and each one can be signed out separately.
- Microsoft 365 and SSO accounts see email and password greyed out instead of hidden.
- Order: "Order for" searches users as you type. A new email address gets an account and a welcome email. The recipient becomes a participant in the order ticket. Leaving it empty, or entering yourself, orders for yourself without adding a participant.
- The search field in the ticket list has a shorter placeholder.
- Administration → System: the system information has its own card under the mail queue, and self-registration has moved here. The separate Registration page is gone.
- Administration → Update: the backup folder can be chosen (absolute path, empty = default). Folders inside public/ are refused.
- Removed some explanatory texts on the System, Update and To-do pages, and fixed the padding of "No tokens yet" on the API page.

## 0.65

More fixes from the security review:

- Signing out is now a POST request with a security token, so another website can no longer sign people out with a link. Opening the old logout address shows a button instead.
- @-mentions: users who are not operators only see and can mention operators and people in their own groups and companies, instead of the whole user directory with email addresses. The same rule is checked on the server when a comment is saved.
- Product images in the catalogue now require access to the order page.
- Microsoft 365 accounts that are disabled or deleted in Entra ID can no longer sign in with a passkey. The check uses Microsoft Graph and requires the application permission User.Read.All (already used for name lookups).
- For accounts that must sign in with a passkey, the login page no longer checks the password, so it does not reveal whether the password was correct.

## 0.64

- New settings under Administration → System to require two-step verification, separately for users, for operators and administrators, and for managers (the manager role and anyone who is a manager of a company).
- Covered accounts must turn on codes from an authenticator app or add a passkey before they can use the helpdesk. Until then every page leads to My profile.
- A covered account that only has a passkey must sign in with the passkey; the password alone is not enough.
- The last two-step method cannot be removed while the requirement applies.
- The requirement applies to accounts that sign in with a password. Microsoft 365 and SSO accounts handle MFA in their own sign-in.

## 0.63

Security fixes from a code review:

- Accounts linked to Microsoft 365 or SSO can no longer sign in with a password left over from before they were linked. Previously such a password kept working, which bypassed MFA in Entra ID and kept working after the account was disabled there. Linking an account to Microsoft 365 now also removes its old password and two-step verification.
- "Forgot password" and "Create account" are now rate limited per email address and IP address in the database (3 emails per address and 10 per IP address per 15 minutes). Before, the limit was per browser session only and could be bypassed by discarding the cookie.
- Docker: nginx now takes the client's real IP address from X-Forwarded-For when the request comes from a reverse proxy on a private network. Previously every visitor appeared to come from the proxy, so the per-IP brake against password guessing could lock everyone out at once.

## 0.62

- Two-step verification (TOTP): users with a password can turn it on under My profile by scanning a QR code with an authenticator app (Microsoft Authenticator, Google Authenticator, Aegis etc.).
- Signing in with a password then also requires a 6-digit code. Codes cannot be reused, and wrong codes are rate limited.
- Eight one-time recovery codes are shown when it is turned on and can be regenerated from the profile.
- Administrators can turn off two-step verification for a user who has lost their phone (Users → edit).
- Resetting the password no longer signs the user in directly when two-step verification is on; the code is required first.
- The authenticator secret is stored encrypted in the database.

## 0.61

- Groups: clicking a group in Administration > Groups now opens it in a dialog on the same page instead of a separate page. Save and Delete return to the list. Ctrl/Cmd-click still opens the group's own page.

## 0.60

- Groups: clicking a group in Administration > Groups opens its own page where you change the name and description and see and edit its users. The New group form only asks for a name and description.
- Managers can only be set on companies. A company's page shows its managers, employees and the manager settings (see employees' tickets, approve orders). Plain groups have users only.
- New groups no longer become companies automatically. Companies are still created under Order catalog and get a group automatically.
- Guides: companies are listed only under Companies in "Who may see the guide", not again under Groups. The "All managers" checkbox is removed (it is only shown, as a legacy setting, on guides that already use it).
- Order: the fields are now in the order Ordered for, Company, Delivery address and Other information ("Övrigt" is renamed "Övrig info").

## 0.59

- The remote support link (TeamViewer by default) can be changed under Administration > System: both the name and the link. It is shown in the menu and in the top right corner of the login page. Leave the link empty to hide it.

## 0.58

- Post-quantum preparation. The container image is now built on Debian trixie (OpenSSL 3.5), so outgoing HTTPS from the helpdesk (GitHub, Microsoft 365, mail etc.) uses hybrid quantum-safe key exchange (X25519MLKEM768) when the other side supports it.
- Signed releases. Every release zip is signed with Ed25519 and ML-DSA-65 (FIPS 204, post-quantum). The in-app updater checks the signature before installing and refuses unsigned or tampered releases. ML-DSA is checked when OpenSSL 3.5+ is available; otherwise it is shown as not checked. Manually uploaded zip files are installed as before.
- New Cryptography section under Administration > Update that shows what the installation supports.
- Confirmations and messages (for example when deleting a backup) now use a dialog that matches the rest of the helpdesk instead of the browser's own pop-up. Delete actions get a red button, and Escape or Cancel closes the dialog.
- Release notes are now written in English.

## 0.57

- Bolag och grupper hålls ihop: ett bolag som skapas under Katalog blir också en grupp, och en ny grupp blir ett bolag. Byter man namn följer det andra med. Första gången synkas alla befintliga grupper och bolag. Borttagning synkas inte.
- Flera leveransadresser per bolag (Administration > Katalog). Vid beställning ersätter en rullista med bolagets adresser textfältet och visas under bolagsvalet. Har bolaget inga adresser döljs den. Utan bolag i listan finns textfältet kvar som förut.

## 0.56

- Instruktioner: "Vem får se instruktionen" har nu en rullista med alla bolag och grupper där man kan välja ett eller flera. Bolag matchas mot användarens bolag (samma lista som vid beställning). Enskilda personer och "Alla chefer" finns kvar, och "Synlig för användare" är oförändrad.
- Kommentarer på instruktioner. Alla som får läsa en instruktion kan kommentera. Operatörer kan ta bort alla kommentarer, andra bara sina egna.

## 0.55

- Bilagor på instruktioner, t.ex. PDF, Word och Excel, som användarna kan ladda ner. Upp till 15 MB per fil. PDF och bilder öppnas i webbläsaren, andra filer laddas ner.
- "Vem får se instruktionen" kan begränsas till alla chefer, vissa grupper och vissa personer, i valfri kombination. Väljer man inget ser alla användare instruktionen som tidigare. Operatörer ser alltid allt.
- Bilagorna har samma behörighet som instruktionen.

## 0.54

- En operatör som är chef ser beställningar som väntar på hens godkännande i ärendelistan. Valet "Väntar på mitt godkännande" visar bara dem. Andra operatörer ser dem inte förrän de är godkända.

## 0.53

- Länk till TeamViewer QuickSupport i menyn och uppe till höger på inloggningssidan.

## 0.52

- Tydligare rubriker och hjälptexter under Administration > Grupper: Grupp eller bolag, Antal chefer, Antal medlemmar och Cheferna får.

## 0.51

- Bilder i Utseende och Beställningskatalogen får vara upp till 15 MB, eller mindre om PHP:s upload_max_filesize eller post_max_size är lägre. Den gräns som gäller visas i formuläret.
- Bakgrundsbilder skalas ned till högst 2560 pixlar och sparas som JPEG, och loggan till högst 1000 pixlar. Produktbilder skalas ned till 800 pixlar. Bilder som redan är uppladdade krymps när man öppnar Administration > Utseende.
- Bakgrundsbilden förladdas, så att den visas samtidigt som resten av sidan.
- Containern har bildbiblioteket GD och 512 MB minne för PHP, så att stora bilder kan skalas ned.

## 0.50

- Ny roll: Chef. Användare kan få en närmaste chef på sin användarsida.
- Grupper (Administration > Grupper) med chefer och medlemmar. Per grupp väljer man om cheferna ser medlemmarnas ärenden och om medlemmarnas beställningar måste godkännas av en chef. Samma val finns för närmaste chef.
- Godkännande av beställningar: chefen får notis och mail, och godkänner eller avslår på ärendet. Supporten ser beställningen först när den är godkänd. Vid avslag stängs ärendet och beställaren får chefens meddelande.
- Behörigheter till Beställ och Rapporter per grupp eller person. Utan val ser alla Beställ som tidigare. Chefer med tillgång till Rapporter ser bara sina medarbetares ärenden.
- Instruktioner kan begränsas till vissa grupper.
- Chefer kan filtrera ärendelistan på egna eller medarbetarnas ärenden.

## 0.49

- Artikellistan i Beställningskatalogen har en kolumn med artikelns sorteringsnummer.

## 0.48

- Bolag vid beställning. Bolagen anges under Administration > Beställningskatalog, ett per rad. Finns det bolag måste beställaren välja ett i en lista. Är listan tom visas inget val.
- Bolaget syns i ärendet och mailen. Senast valda bolaget förväljs vid nästa beställning.

## 0.47

- Beställningsrutan på Beställ börjar i höjd med första raden artiklar, inte uppe vid gruppens rubrik.
- Nytt fält "Leveransadress" i beställningen. Adressen syns i ärendet och fylls i automatiskt vid nästa beställning.

## 0.46

- Förslagslistan i fält där man väljer eller skriver en ny grupp eller kategori (Beställningskatalog och Instruktioner) visade den markerade bokstaven på en egen rad. Det är rättat.

## 0.45

- Artiklar i beställningskatalogen kan ha en länk till produktsidan. Produktbilden hämtas automatiskt från sidan, eller laddas upp för hand om butiken blockerar hämtningen.
- På Beställ visas produktbilden och "Läs mer", som öppnar produktsidan i en ny flik. I ärendet länkar artikelnamnet till produktsidan.
- En artikel kan ha flera textfält, var och ett obligatoriskt eller frivilligt (t.ex. Namn och Domän för en e-postadress). Befintliga artiklar med "kräver text" behåller sitt fält.
- Räknaren vid Inkorg visades som 0 när inkorgen var tom. Det är rättat.

## 0.44

- Ärendelistan kan sorteras på mobil och andra smala skärmar. En Sortera-meny visas ovanför korten, eftersom rubrikraden är dold där.

## 0.43

- Hela rubrikcellen sorterar i ärendelistan och andra sorterbara tabeller, inte bara texten. Tidigare var det svårt att träffa den smala kolumnen #.

## 0.42

- Egna kommentarer kan redigeras på plats via Redigera, som visas när man håller musen över kommentaren. Samma redigerare används, med formatering, bilder och @-taggning.
- Redigerade kommentarer visar "redigerad" med datum och tid. Det gäller även en redigerad ärendebeskrivning.
- Den som taggas först vid redigeringen får notis. Den som redan var taggad meddelas inte igen.
- Användare kan inte redigera i stängda ärenden. Beskrivningen redigeras som tidigare via Redigera ärende.

## 0.41

- Tog bort förklarande underrubriker på Inkorg, Beställ, Instruktioner och Kalender.

## 0.40

- Notiser om nya ärenden i inkorgen räknas som olästa tills ärendet tas emot eller avvisas. Att öppna ärendet, klicka på notisen eller välja "Markera alla som lästa" ändrar dem inte.

## 0.39

- Inkorg: ärenden som användare skapar (via webben, beställningar och mail) hamnar i en inkorg. Alla operatörer får en notis.
- En operatör tar emot ärendet med "Skapa ärende" eller "Skapa och ta ärendet". Först då får användaren bekräftelse, både på mail och som notis i webben.
- "Avvisa" stänger ärendet med en orsak och ett meddelande, som mailas till användaren.
- Ärenden i inkorgen visas inte i ärendelistan, räknarna eller rapporterna. Användaren ser sitt ärende med beskedet att det väntar på att tas emot.
- Nya notiser i webben ger ett pling. Notiser kontrolleras var 30:e sekund.
- Inkorgen kan stängas av under Administration > Ärenden. Ärenden som operatörer skapar och ärenden via API:t hamnar aldrig i inkorgen.

## 0.38

- Checklista på ärenden. Operatörer lägger till, bockar av och tar bort punkter. Användaren ser listan.
- Ärendet kan inte få status Löst eller Stängt förrän alla punkter är avbockade. Spärren gäller statuslistan, svar med statusbyte, "Markera som löst" och API:t.
- Larm från integrationen löser inte ärendet automatiskt om checklistan inte är klar. Larmet läggs i stället som en kommentar.
- Allt som görs med checklistan syns i ärendets historik.

## 0.37

- Radbrytningar i nya ärenden fungerar. Tidigare hamnade första och andra raden ihop.
- Den som skapat ett ärende kan redigera ämne och beskrivning via knappen Redigera, tills någon har svarat eller kommenterat. Ändringen syns i ärendets historik.

## 0.36

- Fetstil, kursiv, understruken och genomstruken text försvann när ärenden och kommentarer sparades. Det är rättat.
- Formatering som webbläsaren eller inklistrad text anger som stil sparas nu som riktiga taggar.
- "Ingen färg" avslutar nu färgen, så att texten man skriver efteråt inte får färg.

## 0.35 - 2026-12-07

- **Planera tider på ärenden** (rutan Planerat på ärendet, "+ Planera"): start, valfritt slut, titel,
  anteckning, deltagare och påminnelser. Ett ärende kan ha flera planerade tider
- **Tagga deltagare:** sök och lägg till personer. Du och handläggaren är med från början. Nya deltagare
  får en notis och ett mail, och användare blir deltagare i ärendet så att de kan se det
- **Påminnelser** när det börjar, 15 minuter, 1 timme (förvalt) eller 1 dag före, som notis i webben
  och som mail till alla deltagare. Flyttas tiden skickas påminnelserna på nytt
- **Kalender** i menyn: månadsvy med de planerade tider där du är med, och en lista över de kommande
  två veckorna. Operatörer kan även se allas. Klicka på en tid för att gå till ärendet
- Planering och borttagning syns i ärendets tidslinje
- Databasen uppgraderas (install/upgrade_0.35.sql): ticket_schedules, schedule_users, schedule_reminders

## 0.34 - 2026-12-07

- **Utseende** (Administration → Utseende): namn, huvudfärg, logga och bakgrundsbilder
- Loggan visas överst i inloggningsrutan (även registrering och lösenordssidorna), och kan visas i
  menyn i stället för ikonen och namnet
- Bakgrundsbild bakom inloggningen och en egen bakom ärendelistan och övriga sidor. Bilden kan tonas
  ner med temats färg så att texten går att läsa, i både ljust och mörkt tema
- Huvudfärgen används för knappar, länkar och markeringar
- Bilderna sparas i storage/branding och följer med i backuper och uppdateringar

## 0.33 - 2026-12-07

- **Formaterad text** i nya ärenden och kommentarer. Verktygsraden har fetstil, kursiv, understruken,
  genomstruken, textfärg, överstrykning, rubrik, punktlista, numrerad lista, tabell, länk, bild och
  rensa formatering. Ctrl+B, Ctrl+I och Ctrl+U fungerar som vanligt
- **Bilder i texten:** klistra in en skärmdump eller dra in en bild så hamnar den där markören står.
  Bilderna visas i kommentaren och öppnas i full storlek med ett klick
- **Tabeller:** infoga en tabell och lägg till eller ta bort rader och kolumner med knapparna som visas
  när markören står i tabellen. Tab flyttar till nästa cell
- Inklistrad text från t.ex. Word eller webbsidor rensas, och allt rensas igen på servern mot en strikt
  vitlista så att det inte går att smyga in skript eller externa bilder
- @-taggning fungerar i redigeraren. Mailnotiser visar formateringen, bilder blir länkar
- Kommentarer från mail och äldre kommentarer visas som förut
- Databasen uppgraderas (install/upgrade_0.33.sql): body_html på kommentarer, inklistrade bilder på bilagor

## 0.32 - 2026-12-07

- Ärendelistan visar 20 ärenden per sida som standard. Välj 50, 100, 150 eller 200 i filterraden.
  Valet sparas på kontot och gäller tills man ändrar det

## 0.31 - 2026-12-07

- **Redigera katalog** (Administration → Beställningskatalog, under Redigera artikel): ändra ordningen på
  katalogens kategorier genom att dra eller med pilarna, byt namn direkt i listan och lägg till nya.
  Kategorier utan artiklar kan tas bort. Beställningssidan visar kategorierna i den ordningen
- Byter en kategori namn följer alla dess artiklar med. Får den samma namn som en befintlig slås de ihop
- Databasen uppgraderas (install/upgrade_0.31.sql): tabellen catalog_groups. Befintliga kategorier
  flyttas dit i den ordning de visas i dag

## 0.30 - 2026-12-07

- Ärendelistan filtreras direkt när man ändrar ett val (t.ex. Tilldelade mig, Ej tilldelade, Aktiva),
  och knappen Filtrera är borttagen. Sökfältet söker en kort stund efter att man slutat skriva
  eller när man trycker Enter, och markören står kvar i fältet

## 0.29 - 2026-12-07

- **Kolumnordning i ärendelistan.** Under "Kolumner" drar man kolumnerna i den ordning man vill,
  eller flyttar dem med pilarna. Kryssa för vilka som ska synas (Ämne visas alltid)
- Ordning och synliga kolumner sparas **på användarens konto** och följer med till andra datorer
  och webbläsare (tidigare bara i webbläsaren)
- Databasen uppgraderas (install/upgrade_0.29.sql): kolumnen list_columns på användare

## 0.28 - 2026-12-07

- @-taggning: förslagslistan visas raden under markören i stället för under hela textfältet,
  och ovanför raden om den inte får plats nedanför
- När ett nytt ärende tilldelas en handläggare får det status Pågående. Ärenden som väntar på svar
  eller redan är lösta behåller sin status

## 0.27 - 2026-12-07

- **Bocka av beställda artiklar.** Tabellen "Beställda artiklar" har en kolumn Beställd. Operatörer kryssar
  i när en artikel är beställd, och användaren ser en grön bock. Överst står hur många som är beställda,
  och när och av vem syns när man håller muspekaren över bocken. Varje ändring loggas i tidslinjen
- Databasen uppgraderas (install/upgrade_0.27.sql): kolumnerna ordered_at och ordered_by på order_lines

## 0.26 - 2026-12-07

- **Notiser i webben.** En klocka i menyn visar antalet olästa notiser. Klicka för att se de senaste,
  och klicka på en notis för att gå till ärendet. Notiser markeras som lästa när man öppnar ärendet,
  eller med "Markera alla som lästa". Antalet uppdateras varje minut
- Notis när man **tilldelas** ett ärende eller **@-taggas**, även om mailnotiser är avstängda på profilen
- **Mail vid tilldelning** innehåller ärendets beskrivning. **Mail vid @-taggning** innehåller det som skrevs
- **Nya ärenden:** bara rapportören får ett bekräftelsemail. Operatörer får inte längre mail om varje
  nytt ärende (inställningen `notify.operators_on_new_ticket` är borttagen)
- Lästa notiser äldre än 90 dagar rensas automatiskt
- Databasen uppgraderas (install/upgrade_0.26.sql): tabellen notifications

## 0.25 - 2026-12-07

- **@-taggning** när man skapar ärenden och skriver kommentarer. Skriv @ och början av ett namn,
  välj med piltangenterna och Enter eller med musen. Fungerar för både användare och operatörer
- Den som taggas blir deltagare i ärendet och får ett mail ("Anna Lind nämnde dig i ärendet") på sitt språk.
  Taggningen markeras i kommentaren
- I interna anteckningar kan bara operatörer taggas, så att inget syns för användare
- Taggningen gäller bara om "@Namn" står kvar i texten när den skickas. API-konton kan inte taggas
- Databasen uppgraderas (install/upgrade_0.25.sql): tabellen comment_mentions

## 0.24 - 2026-12-07

- **Flera kategorier per ärende.** På ärendet väljer operatören kategorier med kryssrutor ("Ändra kategorier"),
  och de visas som taggar. Den första blir huvudkategori. Ändringar syns i tidslinjen
- **Kolumnen Kategori** i ärendelistan kan slås på under "Kolumner". Där kan även Rapportör, Handläggare,
  Inskickat och Uppdaterad döljas. Valet sparas i webbläsaren. Kategorikolumnen går att sortera
- Rapporter: ett ärende med flera kategorier räknas i varje kategori, och kategorifiltret hittar alla
  ärenden som har kategorin
- **API-konton** (tjänstekonton för tokens) syns inte i sökningen när man väljer rapportör eller deltagare,
  och kan inte väljas genom att skriva adressen. De skapar bara ärenden via API:t
- Databasen uppgraderas (install/upgrade_0.24.sql): tabellen ticket_categories. Befintliga kategorier flyttas dit

## 0.23 - 2026-12-07

- Rapporter (sidan och export till Excel/PDF) är bara tillgängliga för administratörer.
  Menyvalet Rapporter visas inte längre för operatörer

## 0.22 - 2026-12-07

- **Svenska och engelska.** Standardspråket väljs under Administration → System och gäller alla som inte
  valt eget språk. Varje användare kan välja Standard, Svenska eller English på sin profil
- Hela gränssnittet är översatt: menyer, formulär, meddelanden, felmeddelanden, rapporter (även Excel och PDF),
  tidslinjen ("2 h ago") och JavaScript-texter
- **Mail skickas på mottagarens språk**: notiser om ärenden, inbjudningar, återställning av lösenord och
  registrering. Ärendetaggen i ämnesraden (`[Ärende #123]`) är densamma på alla språk så att svar kopplas rätt
- Svarsmarkeringen i mail är tvåspråkig. Svar på äldre mail känns fortfarande igen
- Händelser i tidslinjen sparas på svenska och visas på läsarens språk
- Innehåll som ärenden, kategorier, instruktioner och katalogartiklar översätts inte
- Översättningar ligger i `lang/en.php` med den svenska texten som nyckel. Saknas en översättning visas svenskan
- Databasen uppgraderas (install/upgrade_0.22.sql): kolumnen language på användare

## 0.21 - 2026-12-07

- **API för ärenden från andra system** (Administration → API): skapa tokens, och system som VM Monitor kan
  skapa ärenden via `integration.php`. Ett larm-id ger ett ärende; fler händelser blir kommentarer,
  och när larmet är åtgärdat löses ärendet (valbart per token). Prioritet höjs men sänks aldrig
- Varje token har ett eget tjänstekonto utan lösenord och utan mail. Bara en hash av token sparas
- Källan visas som "via API" på ärendet och som "API/larm" i rapporterna
- Databasen uppgraderas (install/upgrade_0.21.sql): tabellen api_tokens och kolumnen external_ref på ärenden

## 0.20 - 2026-12-07

- E-post: "Spara och skicka testmail" och "Spara och hämta mail nu" visar bara testets resultat,
  inte även meddelandet om att inställningarna sparades

## 0.19 - 2026-12-07

- Nytt ärende: formuläret är centrerat på sidan tillsammans med rubriken
- Instruktioner: tre kategorier per rad med instruktionerna under varje kategori
  (två på mellanstora skärmar, en på mobil). Antal instruktioner visas vid kategorinamnet

## 0.18 - 2026-12-07

- **Självregistrering** (Administration → Registrering): välj vilka domäner som får skapa konto själva,
  t.ex. `example.se` eller `*.example.se` för underdomäner. Användaren anger namn och e-post och får en
  länk där lösenordet väljs, så bara den som äger adressen kan aktivera kontot. Länk på inloggningssidan
- **Bildbibliotek för instruktioner:** knappen Bild visar alla uppladdade bilder. Klicka på en för att
  infoga den, eller ladda upp nya. Varje bild visar var den används, och oanvända bilder kan tas bort
  en och en eller alla på en gång. Sidan Instruktioner → Bilder visar samma sak
- Bilder kan återanvändas i flera instruktioner. En bild tas bara bort med instruktionen om ingen annan
  instruktion använder den, och den syns för användare om någon synlig instruktion använder den
- **Instruktionslistan** visar de första raderna med radbrytningar, listpunkter och numrering kvar,
  och en miniatyr av första bilden
- **Uppdatering i containrar** är avstängd även när containern inte är Helpdesk-imagen (Docker, Podman,
  Kubernetes känns igen). Uppdateringssidan visar alltid hur man uppdaterar med en ny image.
  `HELPDESK_CONTAINER=0` slår på uppdatering inifrån igen
- E-post: testknapparna ligger i korten de hör till och sparar inställningarna innan testet körs.
  System: kö- och testknappar i egna rader

## 0.17 - 2026-12-06

- **Rapportör visas med för- och efternamn.** När en användare skapas från en e-postadress hämtas namnet från
  Entra ID (kräver programbehörigheten `User.Read.All`). Finns personen inte där görs namnet om från adressen,
  t.ex. anna.lind@… blir "Anna Lind". Kommer ett riktigt namn senare (mail eller inloggning) ersätts det.
  Befintliga användare som bara har adressen som namn uppdateras automatiskt
- M365-inloggning använder för- och efternamn när de finns
- **Sortering:** klicka på en kolumnrubrik för att sortera, klicka igen för omvänd ordning. Ärendelistan sorteras
  på servern så att sorteringen gäller alla sidor, övriga tabeller (rapporter, administration) i webbläsaren
- Ärenden där du själv är handläggare visar **Jag** i listan

## 0.16 - 2026-12-06

- **Löst och Stängt kräver orsak och lösning.** Orsak väljs i en lista (t.ex. Åtgärdat, Dubblett, Åtgärdas inte,
  Inget svar från användaren). Lösningen läggs in som kommentar, visas överst i ärendet och mailas till användaren.
  Svarar man och sätter Löst/Stängd samtidigt blir svaret lösningen. Användare som markerar sitt ärende som löst
  skriver vad som löste problemet
- **Löst** väntar på bekräftelse: svarar användaren öppnas ärendet igen. Lösta ärenden **stängs automatiskt**
  efter ett antal dagar (Administration → Ärenden, standard 7)
- **Stängt** är slutgiltigt: användare kan inte kommentera, och ett mailsvar blir ett nytt ärende med hänvisning
  till det gamla. Operatörer kan öppna det igen genom att byta status
- Avklarade ärenden visar orsak och kan filtreras på orsak
- **Rapporter** (meny Rapporter, för operatörer): välj period (eller förval som förra månaden, kvartal, år),
  typ, kategori, handläggare, prioritet och status. Visar inskickade, klara, öppna vid periodens slut,
  snittid och median till klart, tid till första svar, andel klara inom 24 timmar, utveckling över tid,
  fördelning per kategori, handläggare, prioritet, orsak och källa, de som skickat in flest ärenden
  samt beställda artiklar
- **Export till Excel** (ett blad per sammanställning plus alla ärenden med tider, orsak och lösning)
  och **PDF** (nyckeltal, diagram och ärendelista)
- **Backup**: välj själv hur många backuper som sparas och om bilagor ska ingå.
  Återställning tar nu även med bilagor, bilder i instruktioner och krypteringsnyckeln
- Favicon i alla format (ICO, PNG och app-ikon för iPhone/Android) med samma ikon som i menyn
- Databas: `install/upgrade_0.16.sql`

## 0.15 - 2026-12-06

Säkerhetsgranskning av koden. Rättat:

- **Öppen omdirigering**: en adress som `/\evil.se` efter inloggning kunde skicka vidare till en annan webbplats.
  Alla omdirigeringar (inloggning, passkey, SAML) går nu genom en gemensam kontroll
- **Falsk Host-header**: om `app.base_url` var tom kunde länkar i mail (t.ex. återställning av lösenord)
  få en annan adress. Nu används bara den adress som en administratör senast använde
- **Lösenordsgissning**: spärren låg i sessionen och gick att kringgå genom att slänga cookien.
  Nu sparas misslyckade försök i databasen: max 5 per konto och 30 per IP-adress på 15 minuter.
  Passkey, Microsoft 365 och SAML påverkas inte
- **Glömt lösenord**: högst ett mail per konto och 5 minuter
- **Microsoft 365**: konton matchas på UPN, som styrs av organisationen, i stället för e-postanspråket
- **Säkerhetshuvuden** skickas från PHP oavsett webbserver: Content-Security-Policy (bara egna skript),
  X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy och HSTS på HTTPS
- Nytt ärende: ogiltig kategori ger inte längre fel 500

Kontrollerat utan anmärkning: escaping av all utskrift (XSS), parametriserade SQL-frågor, CSRF-skydd på alla formulär,
behörighet till ärenden, bilagor, interna anteckningar och instruktioner, uppladdningar,
zip-uppackning vid uppdatering, SAML-signaturer och kryptering av hemligheter.

Utseende:

- Kommentarer: dina egna har alltid samma blå färg och är lite indragna. Övriga personer får en egen fast färg
- Förslagslistor (grupp, kategori) följer sidans tema i stället för webbläsarens standardlista
- Databas: `install/upgrade_0.15.sql`

## 0.14 - 2026-12-06

Säkrare långa inloggningar:

- Byter man lösenord eller e-post loggas alla andra enheter ut. Den egna enheten fortsätter
- Återställt lösenord via länk loggar ut alla tidigare inloggningar
- Sätter en administratör nytt lösenord eller inaktiverar ett konto loggas användaren ut överallt
- Knappen "Logga ut från alla andra enheter" på profilsidan
- Session-id byts varje timme, så att ett stulet id slutar fungera
- Databas: `install/upgrade_0.14.sql`

## 0.13 - 2026-12-06

- E-post: SMTP-inställningarna (server, port, kryptering, användare, lösenord) har en egen ruta som alltid syns.
  Välj "SMTP" under "Skicka via" för att använda dem
- Inloggningen varar mycket längre: man förblir inloggad tills webbläsaren stängs, eller i 7 dagar utan aktivitet.
  Tidigare kastade PHP ut sessionen efter 24 minuter. Sessioner sparas nu i `storage/sessions`
  (överlever omstart av Docker-containern). Antalet dagar ställs in med `auth.session_idle_days`

## 0.12 - 2026-12-06

- **Entra ID ställs in i webbgränssnittet** (Administration → Microsoft 365): katalog-id, program-id,
  klienthemlighet och om inloggning med Microsoft 365 visas. Omdirigerings-URI:n visas med kopieringsknapp,
  och "Testa anslutningen" kontrollerar uppgifterna mot Microsoft
- Ny sida **Administration → E-post**: mailhämtning (brevlåda, mapp, okända avsändare) och utskick
  (Graph eller SMTP, avsändare), med testmail och "Hämta mail nu"
- **Hemligheter krypteras**: klienthemligheten, SMTP-lösenordet och den cachade Graph-token lagras krypterade
  (XChaCha20-Poly1305). Nyckeln skapas automatiskt i `storage/secret.key` (bara läsbar för webbservern)
  eller anges med miljövariabeln `HELPDESK_SECRET_KEY`
- Värden i webbgränssnittet går före config.php. Ligger en hemlighet kvar i klartext i config.php visas en varning

## 0.11 - 2026-12-05

- Ljust och mörkt tema är enhetliga:
  - Toppmenyn följer temat (ljus i ljust läge, mörk i mörkt läge)
  - Status-, prioritets- och beställningsmärken har egna färger för mörkt läge i stället för ljusa klossar
  - Meddelanden (lyckat, fel, info) och interna anteckningar är dämpade i mörkt läge
- Mobilmenyn: namn, tema och Logga ut i en egen del. Temat är en rad med text, t.ex. "Tema: mörkt".
  Menyn följer med när man skrollar
- Logga vid namnet i toppmenyn

## 0.10 - 2026-12-05

- Ny administrationssida **Microsoft 365**:
  - Standardroll och automatisk kontoskapning för M365-konton ställs in här (i stället för config.php)
  - Koppla grupper i Entra ID till roller. Rollen sätts vid varje inloggning: högsta rollen bland
    användarens grupper, annars standardrollen. Den sista administratören degraderas aldrig
  - Sök grupper på namn eller klistra in Object ID
  - Testa vilken roll en viss användare skulle få
- Gruppmedlemskap läses från gruppanspråk i token, eller från Microsoft Graph (GroupMember.Read.All)

## 0.09 - 2026-12-05

- **Instruktioner** (meny "Instruktioner"): korta guider för att lösa vanliga problem
  - Bara operatörer skapar och redigerar. Välj om instruktionen är synlig för användare eller bara för operatörer
  - Bilder: klistra in skärmdumpar, dra in filer eller använd knappen Bild
  - Enkel formatering: rubriker, punkt- och steglistor, fet text, kod och kodblock, förhandsgranskning
  - Sök och kategorier. Användare tipsas om instruktionerna när de skapar ett ärende
- **Avklarade ärenden**: flikarna Aktiva, Avklarade och Alla. Sök fungerar även bland avklarade
- Ärendelistan visar när ärendet skickades in, och för avklarade när det klarmarkerades
- Ärendesidan visar Inskickat, Senaste aktivitet och Klarmarkerat
- **Enklare uppdatering**: "Sök efter uppdatering" och sedan en knapp "Uppdatera till x.xx" som hämtar,
  tar backup och installerar i ett steg. Allt i samma ruta. Uppladdning av zip installerar också direkt
- **Bättre på mobil**: ärendelistan visas som kort, kompakta siffror, filter i två kolumner,
  fast knapp till beställningen, tabeller scrollar inuti sitt kort, ingen inzoomning i fält på iPhone,
  undermenyn i administrationen kan svepas
- Databas: `install/upgrade_0.09.sql`

## 0.08 - 2026-12-05

- Att göra för operatörer (menyn "Att göra"):
  - Personlig lista som bara du ser
  - Gemensamma listor med valfria operatörer. Ägaren byter namn, ändrar medlemmar och tar bort listan
  - Punkter med datum (försenade markeras rött), ansvarig i gemensamma listor och koppling till ärende med `#123`
  - Bocka av, ta bort och rensa klara punkter
  - Antal öppna punkter (personliga och tilldelade dig) visas i menyn
- Databas: `install/upgrade_0.08.sql` (körs automatiskt vid uppdatering)

## 0.07 - 2026-12-05

- Nytt ärende: "Beställare" heter nu "Rapportör" (beställningar säger fortfarande beställare)
- E-postfältet för rapportör och deltagare visar en lista direkt när man klickar i det och filtrerar
  för varje tecken. Piltangenter och Enter väljer, träffen markeras.
  Finns inte adressen visas "Skapa ny användare", och användaren skapas när ärendet sparas
- Beställning: fälten Leveransplats och Önskas senast är borttagna

## 0.06 - 2026-12-05

- Uppdateringssidan visade "HTTP 404" när repot ännu inte har några releaser. Nu står det att inga releaser är publicerade
- Felet från versionskontrollen visas bara en gång direkt efter en kontroll

## 0.05 - 2026-12-05

- Uppdateringssidan gav fel 500 om webbservern inte fick skapa `storage/backups`.
  Nu visas i stället vilka mappar som saknar skrivrätt och vilket kommando som rättar det
- Oväntade fel visar en felsida i stället för en tom sida. Med `app.debug` visas detaljerna

## 0.04 - 2026-12-05

- Fungerar i en undermapp, t.ex. `https://server/helpdesk/public`. Lämnas `app.base_url` tom räknas adressen ut automatiskt
- Varning på inloggningssidan och för administratörer om `app.base_url` inte stämmer med adressen sidan nås på
  (gav tidigare omdirigering till fel sida och sidor utan stil)
- `https://server/helpdesk/` skickar vidare till `public/`
- Apache: `.htaccess` spärrar config.php, src/, install/, cron/ och storage/ men släpper fram public/ även i en undermapp
- Systemsidan visar vilken adress som används

## 0.03 - 2026-12-05

- Uppdatering från GitHub-releaser direkt i appen (Administration → Uppdatering), som i vmmon:
  backup av filer och databas, underhållsläge, ersättning av filer och automatiska SQL-migreringar
- Automatisk versionskontroll två gånger per dygn med mail till administratörerna
- Backuper kan tas, laddas ner, återställas och tas bort. De fem senaste sparas
- Docker-version: `ghcr.io/pellle87/helpdesk` med rollerna web och worker, compose-exempel och automatisk databasmigrering vid start
- Sida för första start där administratörskontot skapas i webbläsaren
- jQuery skickas med lokalt, så att systemet fungerar utan internetåtkomst
- Ikon (favicon)
- "X tog ärendet" i tidslinjen när någon tilldelar sig själv
- GitHub Actions-arbetsflöde som bygger release-zip och Docker-image

## 0.02 - 2026-12-05

- SAML 2.0-inloggning (SP-initierad, HTTP-Redirect/HTTP-POST, signerad assertion eller response med SHA-256/512)
  med skydd mot signature wrapping, återanvändning av svar och XML-attacker. SP-metadata på `saml_metadata.php`
- "Glömt lösenord" på inloggningssidan med engångslänk (lagras som hash, giltig i 2 timmar)
- Inbjudningar via mail när administratören skapar användare, och knapp för att skicka länk i efterhand
- Konton som skapats via inkommande mail kan välja lösenord och blir då lokala konton
- Notismail till sådana konton tipsar om hur man loggar in på webben
- Profilsidan hanterar SAML-konton som M365-konton (e-post och lösenord hanteras hos IdP:n)
- Uppgraderingsskript: `install/upgrade_0.02.sql`

## 0.01 - 2026-12-05

Första versionen.

- Inloggning med lokala konton, Microsoft 365 (OpenID Connect) och passkeys (WebAuthn)
- Roller: användare, operatör och administratör
- Ärenden med status, prioritet, kategori, handläggare och deltagare
- Kommentarer, interna anteckningar och bilagor (dra och släpp, klistra in skärmdumpar)
- Mailhämtning från en M365-brevlåda via Microsoft Graph. Svar via mail blir kommentarer
- Mailnotiser via Graph eller SMTP med mailkö
- Beställningssida med katalog som admin underhåller
- Ljust och mörkt tema per användare
- Profilsida med byte av namn, e-post och lösenord samt hantering av passkeys
- Administration av användare, kategorier, beställningskatalog och systemstatus

## Planerat till 0.03

- Färdiga svarsmallar för operatörer
- SLA / svarstider per prioritet med markering av försenade ärenden
- Sammanslagning av dubblettärenden
- Godkännande av beställningar (t.ex. chef godkänner innan operatören tar den)

## Senare

- Kunskapsbank / vanliga frågor
- Rapporter och statistik
- Synkning av användare och grupper från Entra ID
