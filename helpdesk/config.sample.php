<?php
/**
 * Helpdesk - konfiguration
 *
 * Kopiera denna fil till config.php och fyll i värdena.
 * config.php ska INTE ligga i webbroten (den här mappen är ovanför public/).
 */

return [

    'app' => [
        'name'      => 'Helpdesk',
        // Fullständig URL till public-mappen, utan avslutande snedstreck.
        // Ligger systemet i en undermapp ska /public vara med, t.ex.
        // 'https://server.example.se/helpdesk/public'
        // Lämna tomt för att räkna ut adressen automatiskt. Länkar i mail som skapas
        // av cron (inkommande mail) blir då fel, så fyll gärna i den.
        'base_url'  => getenv('HELPDESK_BASE_URL') ?: '',
        'timezone'  => getenv('TZ') ?: 'Europe/Stockholm',
        // Sätt till true under utveckling för att visa fel
        'debug'     => false,
    ],

    'db' => [
        // Miljövariablerna används av Docker-versionen
        'host'     => getenv('HELPDESK_DB_HOST') ?: 'localhost',
        'port'     => (int) (getenv('HELPDESK_DB_PORT') ?: 3306),
        'name'     => getenv('HELPDESK_DB_NAME') ?: 'helpdesk',
        'user'     => getenv('HELPDESK_DB_USER') ?: 'helpdesk',
        'password' => getenv('HELPDESK_DB_PASS') ?: 'byt-mig',
    ],

    // ---------------------------------------------------------
    // Inloggning
    // ---------------------------------------------------------
    'auth' => [
        // Tillåt inloggning med lokala konton (e-post + lösenord)
        'local_enabled' => true,
        // Minsta lösenordslängd för lokala konton
        'min_password_length' => 10,
        // Tillåt inloggning med passkeys (kräver HTTPS)
        'passkeys_enabled' => true,
        // Hur länge man förblir inloggad utan aktivitet (dagar). Cookien gäller tills webbläsaren stängs.
        'session_idle_days' => 7,
        // "Glömt lösenord" på inloggningssidan (bara lokala konton)
        'password_reset_enabled' => true,
        // Giltighetstid för länkar
        'reset_link_hours'  => 2,
        'invite_link_days'  => 7,
    ],

    // ---------------------------------------------------------
    // Microsoft 365 / Entra ID
    // Ställs helst in under Administration -> Microsoft 365, där klienthemligheten
    // lagras krypterad. Värden här används bara om inget är sparat där.
    // ---------------------------------------------------------
    'm365' => [
        'tenant_id'     => '00000000-0000-0000-0000-000000000000',
        'client_id'     => '00000000-0000-0000-0000-000000000000',
        'client_secret' => '',

        // Inloggning med M365 (OpenID Connect)
        'login_enabled' => false,
        // Skapa användaren automatiskt vid första inloggningen
        'auto_provision' => true,
        // Roll som nya M365-användare får
        'default_role'  => 'user',
    ],

    // ---------------------------------------------------------
    // SAML 2.0 (t.ex. ADFS, Okta, Google Workspace, Entra Enterprise App)
    // SP-metadata finns på: <base_url>/saml_metadata.php
    // ---------------------------------------------------------
    'saml' => [
        'enabled'        => false,
        // Text på inloggningsknappen
        'button_label'   => 'Logga in med SSO',
        // Från IdP:ns metadata
        'idp_entity_id'  => 'https://idp.example.se/saml',
        'idp_sso_url'    => 'https://idp.example.se/saml/sso',
        // IdP:ns signeringscertifikat (PEM eller ren base64)
        'idp_x509_cert'  => '',
        // Lämna tomt för standard: <base_url>/saml_metadata.php
        'sp_entity_id'   => '',
        // Attribut som innehåller e-post respektive namn (första som finns används)
        'attr_email'     => [
            'email',
            'mail',
            'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress',
            'urn:oid:0.9.2342.19200300.100.1.3',
        ],
        'attr_name'      => [
            'displayName',
            'http://schemas.microsoft.com/identity/claims/displayname',
            'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name',
            'urn:oid:2.16.840.1.113730.3.1.241',
        ],
        // Skapa användaren automatiskt vid första inloggningen
        'auto_provision' => true,
        'default_role'   => 'user',
        // Tillåt inloggning som startas från IdP:ns portal (utan AuthnRequest)
        'allow_idp_initiated' => false,
    ],

    // ---------------------------------------------------------
    // Hämtning av mail från en M365-brevlåda (Microsoft Graph)
    // Ställs helst in under Administration -> E-post.
    // ---------------------------------------------------------
    'mail_fetch' => [
        'enabled' => false,
        // Brevlådan som ärenden skickas till
        'mailbox' => 'support@example.se',
        // Flytta hanterade mail till denna mapp (lämna tomt för att bara markera som lästa)
        'processed_folder' => 'Helpdesk-hanterade',
        // Skapa användare automatiskt för okända avsändare
        'create_unknown_users' => true,
        // Max antal mail per körning
        'batch_size' => 25,
    ],

    // ---------------------------------------------------------
    // Utgående mail
    // driver: 'graph' (rekommenderas med M365), 'smtp' eller 'none'
    // Ställs helst in under Administration -> E-post, där SMTP-lösenordet lagras krypterat.
    // ---------------------------------------------------------
    'mail' => [
        'driver'     => 'graph',
        'from_email' => 'support@example.se',
        'from_name'  => 'Helpdesk',

        // Används bara när driver = 'smtp'
        'smtp' => [
            'host'       => 'smtp.office365.com',
            'port'       => 587,
            // 'tls' (STARTTLS), 'ssl' (port 465) eller '' (okrypterat)
            'encryption' => 'tls',
            'username'   => '',
            'password'   => '',
            'timeout'    => 20,
        ],

        // Skicka mailkön direkt efter varje sidanrop (utöver cron).
        // Bra för små installationer. Cron rekommenderas ändå.
        'send_on_request' => true,
    ],

    // ---------------------------------------------------------
    // Notiser
    // ---------------------------------------------------------
    'notify' => [
        // Mail till alla operatörer när ett nytt ärende kommer in
        'operators_on_new_ticket' => true,
        // Mail till beställaren som bekräftelse på nytt ärende
        'requester_on_new_ticket' => true,
    ],

    // ---------------------------------------------------------
    // Uppdatering från GitHub
    // ---------------------------------------------------------
    'update' => [
        'repo'          => 'pellle87/Helpdesk',
        // Maila administratörerna när en ny version finns
        'notify_admins' => true,
    ],

    // ---------------------------------------------------------
    // Bilagor
    // ---------------------------------------------------------
    'uploads' => [
        // Sökväg utanför webbroten
        'path'          => __DIR__ . '/storage/attachments',
        'max_size_mb'   => 15,
        'allowed_ext'   => [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp',
            'pdf', 'txt', 'log', 'csv',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
            'zip', '7z', 'msg', 'eml',
        ],
    ],
];
