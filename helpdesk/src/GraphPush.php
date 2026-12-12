<?php
/**
 * Push från Microsoft 365: Graph meddelar helpdesken direkt när ett nytt mail
 * kommer till brevlådan (change notifications), så att det hämtas inom några
 * sekunder i stället för vid nästa schemalagda hämtning.
 *
 * Kräver att helpdesken nås från internet via https (app.base_url), eftersom
 * Microsoft anropar public/graph_notify.php. Prenumerationen gäller i högst
 * knappt tre dygn och förnyas automatiskt av bakgrundsjobben.
 */

class GraphPush
{
    /** Graph tillåter högst 4230 minuter för mail; lite marginal */
    private const LIFETIME_MINUTES = 4200;

    /** Förnya när mindre än så här mycket tid är kvar */
    private const RENEW_BEFORE = 24 * 3600;

    public static function wanted(): bool
    {
        return (bool) config('mail_fetch.push', false)
            && (bool) config('mail_fetch.enabled', false)
            && MailSources::method() === 'graph'
            && MailSources::graphAvailable();
    }

    /**
     * Varför push inte kan användas, eller null.
     */
    public static function problem(): ?string
    {
        if (!str_starts_with(self::notificationUrl(), 'https://')) {
            return t('Helpdeskens adress måste börja med https:// och nås från internet. Ange den som base_url under Administration → System.');
        }

        return null;
    }

    public static function notificationUrl(): string
    {
        return url('graph_notify.php');
    }

    public static function status(): array
    {
        return [
            'id'      => (string) DB::getSetting('graph_push_id'),
            'expires' => (int) DB::getSetting('graph_push_expires'),
            'last'    => (int) DB::getSetting('graph_push_last'),
            'error'   => (string) DB::getSetting('graph_push_error'),
        ];
    }

    /**
     * Skapa, förnya eller ta bort prenumerationen så att den stämmer med inställningarna.
     * Körs av bakgrundsjobben var 15:e minut och när inställningarna sparas.
     */
    public static function ensure(): ?string
    {
        $id      = (string) DB::getSetting('graph_push_id');
        $wanted  = self::wanted() && self::problem() === null;
        $mailbox = (string) config('mail_fetch.mailbox', '');
        $target  = $mailbox . '|' . self::notificationUrl();

        try {
            // Avstängt, eller brevlåda/adress ändrad: ta bort den gamla
            if ($id !== '' && (!$wanted || DB::getSetting('graph_push_target') !== $target)) {
                self::remove();
                $id = '';
            }

            if (!$wanted) {
                DB::setSetting('graph_push_error', self::wanted() ? self::problem() : null);

                return null;
            }

            $expires = (int) DB::getSetting('graph_push_expires');

            if ($id !== '' && $expires - time() > self::RENEW_BEFORE) {
                return null;
            }

            $newExpiry = gmdate('Y-m-d\TH:i:s\Z', time() + self::LIFETIME_MINUTES * 60);

            if ($id !== '') {
                try {
                    Graph::call('PATCH', '/subscriptions/' . rawurlencode($id), ['expirationDateTime' => $newExpiry]);
                    DB::setSetting('graph_push_expires', (string) strtotime($newExpiry));
                    DB::setSetting('graph_push_error', null);

                    return t('Förnyade prenumerationen på push från Microsoft 365.');
                } catch (RuntimeException $e) {
                    // Prenumerationen finns inte längre: skapa en ny nedan
                }
            }

            $secret = bin2hex(random_bytes(24));
            Secrets::setSetting('graph_push_secret', $secret);

            // Microsoft anropar graph_notify.php med en validationToken innan detta svarar
            $result = Graph::call('POST', '/subscriptions', [
                'changeType'         => 'created',
                'notificationUrl'    => self::notificationUrl(),
                'resource'           => "users/{$mailbox}/mailFolders('inbox')/messages",
                'expirationDateTime' => $newExpiry,
                'clientState'        => $secret,
            ]);

            DB::setSetting('graph_push_id', (string) ($result['id'] ?? ''));
            DB::setSetting('graph_push_expires', (string) strtotime((string) ($result['expirationDateTime'] ?? $newExpiry)));
            DB::setSetting('graph_push_target', $target);
            DB::setSetting('graph_push_error', null);

            return t('Startade push från Microsoft 365.');
        } catch (Throwable $e) {
            DB::setSetting('graph_push_error', mb_substr(date('Y-m-d H:i') . ' ' . $e->getMessage(), 0, 500));

            throw $e;
        }
    }

    /**
     * Ta bort prenumerationen hos Microsoft (om det går) och glöm den.
     */
    public static function remove(): void
    {
        $id = (string) DB::getSetting('graph_push_id');

        if ($id !== '') {
            try {
                Graph::call('DELETE', '/subscriptions/' . rawurlencode($id));
            } catch (Throwable $e) {
                // Den kan redan ha gått ut
            }
        }

        foreach (['graph_push_id', 'graph_push_expires', 'graph_push_target', 'graph_push_secret'] as $key) {
            DB::setSetting($key, null);
        }
    }

    /**
     * Hantera ett anrop från Microsoft. Returnerar true om något nytt mail har kommit.
     */
    public static function receive(array $payload): bool
    {
        $id     = (string) DB::getSetting('graph_push_id');
        $secret = (string) Secrets::getSetting('graph_push_secret');

        if ($id === '' || $secret === '') {
            return false;
        }

        foreach ($payload['value'] ?? [] as $notification) {
            if (!is_array($notification)) {
                continue;
            }

            // Bara meddelanden för vår prenumeration och med vår hemlighet räknas
            if (hash_equals($id, (string) ($notification['subscriptionId'] ?? ''))
                && hash_equals($secret, (string) ($notification['clientState'] ?? ''))) {
                DB::setSetting('mail_fetch_push_at', (string) time());
                DB::setSetting('graph_push_last', (string) time());

                return true;
            }
        }

        return false;
    }
}
