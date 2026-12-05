<?php
/**
 * Minimal SMTP-klient med STARTTLS/SSL och AUTH LOGIN.
 * Används när mail.driver = 'smtp'.
 */

class SmtpClient
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(
        private string $host,
        private int $port,
        private string $encryption,
        private string $username,
        private string $password,
        private int $timeout = 20
    ) {
    }

    public function send(string $fromEmail, string $fromName, string $toEmail, string $toName, string $subject, string $html): void
    {
        $this->connect();

        try {
            $this->command('MAIL FROM:<' . $fromEmail . '>', [250]);
            $this->command('RCPT TO:<' . $toEmail . '>', [250, 251]);
            $this->command('DATA', [354]);

            $message = $this->buildMessage($fromEmail, $fromName, $toEmail, $toName, $subject, $html);

            // Punkt-stuffing enligt RFC 5321
            $message = preg_replace('/^\./m', '..', $message);

            fwrite($this->socket, $message . "\r\n.\r\n");
            $this->expect([250]);

            $this->command('QUIT', [221]);
        } finally {
            fclose($this->socket);
            $this->socket = null;
        }
    }

    private function connect(): void
    {
        $remote = ($this->encryption === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;

        $socket = @stream_socket_client($remote, $errno, $errstr, $this->timeout);

        if (!$socket) {
            throw new RuntimeException("SMTP: kunde inte ansluta till {$remote}: {$errstr}");
        }

        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;

        $this->expect([220]);

        $hostname = gethostname() ?: 'localhost';
        $this->command('EHLO ' . $hostname, [250]);

        if ($this->encryption === 'tls') {
            $this->command('STARTTLS', [220]);

            $ok = stream_socket_enable_crypto(
                $this->socket,
                true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
            );

            if (!$ok) {
                throw new RuntimeException('SMTP: STARTTLS misslyckades');
            }

            $this->command('EHLO ' . $hostname, [250]);
        }

        if ($this->username !== '') {
            $this->command('AUTH LOGIN', [334]);
            $this->command(base64_encode($this->username), [334]);
            $this->command(base64_encode($this->password), [235]);
        }
    }

    private function command(string $line, array $expected): string
    {
        fwrite($this->socket, $line . "\r\n");

        return $this->expect($expected);
    }

    /**
     * Läs svar (kan vara flera rader) och kontrollera statuskoden.
     */
    private function expect(array $expected): string
    {
        $response = '';

        while (($line = fgets($this->socket, 1024)) !== false) {
            $response .= $line;

            // Sista raden har mellanslag efter koden, t.ex. "250 OK"
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }

        $code = (int) substr($response, 0, 3);

        if (!in_array($code, $expected, true)) {
            throw new RuntimeException('SMTP-fel: ' . trim($response));
        }

        return $response;
    }

    private function buildMessage(string $fromEmail, string $fromName, string $toEmail, string $toName, string $subject, string $html): string
    {
        $boundary = 'b' . bin2hex(random_bytes(12));
        $text     = trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", $html)), ENT_QUOTES, 'UTF-8'));
        $domain   = substr(strrchr($fromEmail, '@') ?: '@localhost', 1);

        $headers = [
            'Date: ' . date('r'),
            'From: ' . $this->encodeAddress($fromEmail, $fromName),
            'To: ' . $this->encodeAddress($toEmail, $toName),
            'Subject: ' . $this->encodeHeader($subject),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Auto-Submitted: auto-generated',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $body  = '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($text)) . "\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($html)) . "\r\n";
        $body .= '--' . $boundary . '--';

        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    private function encodeHeader(string $value): string
    {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    private function encodeAddress(string $email, string $name): string
    {
        return $name === '' ? '<' . $email . '>' : $this->encodeHeader($name) . ' <' . $email . '>';
    }
}
