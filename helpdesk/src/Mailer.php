<?php
/**
 * Utgående mail. Allt läggs i mail_queue och skickas av processQueue().
 */

class Mailer
{
    private const MAX_ATTEMPTS = 5;

    /**
     * Lägg ett mail i kön.
     */
    public static function queue(string $toEmail, string $toName, string $subject, string $html): void
    {
        if (config('mail.driver', 'none') === 'none') {
            return;
        }

        DB::insert('mail_queue', [
            'to_email'  => $toEmail,
            'to_name'   => $toName,
            'subject'   => $subject,
            'body_html' => $html,
        ]);
    }

    /**
     * Skicka väntande mail. Returnerar antal skickade.
     */
    public static function processQueue(int $limit = 50): int
    {
        // Lås så att cron och webbanrop inte skickar samma mail samtidigt
        $gotLock = (int) DB::value("SELECT GET_LOCK('helpdesk_mail_queue', 0)");

        if ($gotLock !== 1) {
            return 0;
        }

        $sent = 0;

        try {
            $rows = DB::all(
                "SELECT * FROM mail_queue WHERE status = 'pending' ORDER BY id LIMIT " . (int) $limit
            );

            foreach ($rows as $row) {
                try {
                    self::send($row['to_email'], (string) $row['to_name'], $row['subject'], $row['body_html']);

                    DB::update('mail_queue', [
                        'status'  => 'sent',
                        'sent_at' => date('Y-m-d H:i:s'),
                    ], 'id = :id', ['id' => $row['id']]);

                    $sent++;
                } catch (Throwable $e) {
                    $attempts = (int) $row['attempts'] + 1;

                    DB::update('mail_queue', [
                        'attempts'   => $attempts,
                        'last_error' => mb_substr($e->getMessage(), 0, 2000),
                        'status'     => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
                    ], 'id = :id', ['id' => $row['id']]);
                }
            }
        } finally {
            DB::value("SELECT RELEASE_LOCK('helpdesk_mail_queue')");
        }

        return $sent;
    }

    /**
     * Skicka ett mail direkt med vald driver.
     */
    public static function send(string $toEmail, string $toName, string $subject, string $html): void
    {
        $driver    = config('mail.driver', 'none');
        $fromEmail = config('mail.from_email');
        $fromName  = config('mail.from_name', config('app.name'));

        if ($driver === 'graph') {
            Graph::call('POST', '/users/' . rawurlencode($fromEmail) . '/sendMail', [
                'message' => [
                    'subject' => $subject,
                    'body'    => [
                        'contentType' => 'HTML',
                        'content'     => $html,
                    ],
                    'toRecipients' => [
                        ['emailAddress' => ['address' => $toEmail, 'name' => $toName]],
                    ],
                ],
                'saveToSentItems' => false,
            ]);

            return;
        }

        if ($driver === 'smtp') {
            $smtp = new SmtpClient(
                config('mail.smtp.host'),
                (int) config('mail.smtp.port', 587),
                (string) config('mail.smtp.encryption', 'tls'),
                (string) config('mail.smtp.username', ''),
                (string) config('mail.smtp.password', ''),
                (int) config('mail.smtp.timeout', 20)
            );

            $smtp->send($fromEmail, $fromName, $toEmail, $toName, $subject, $html);

            return;
        }

        throw new RuntimeException(t('Okänd maildriver: ') . $driver);
    }
}
