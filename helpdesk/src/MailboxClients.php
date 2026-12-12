<?php
/**
 * Minimala klienter för IMAP och POP3, med SSL/TLS eller STARTTLS/STLS.
 * Certifikatet kontrolleras alltid.
 */

abstract class MailboxSocket
{
    /** @var resource|null */
    protected $socket = null;

    public function __construct(
        protected string $host,
        protected int $port,
        protected string $encryption,
        protected string $username,
        protected string $password,
        protected int $timeout = 30
    ) {
    }

    protected function open(): void
    {
        if (!preg_match('/^[A-Za-z0-9.-]{1,253}$/', $this->host)) {
            throw new RuntimeException(t('Ogiltig serveradress.'));
        }

        $remote  = ($this->encryption === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $context = stream_context_create(['ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'peer_name'        => $this->host,
        ]]);

        $socket = @stream_socket_client($remote, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context);

        if (!$socket) {
            throw new RuntimeException(t('Kunde inte ansluta till {server}: {error}', [
                'server' => $this->host . ':' . $this->port,
                'error'  => $errstr ?: ('fel ' . $errno),
            ]));
        }

        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;
    }

    protected function startTls(): void
    {
        $ok = @stream_socket_enable_crypto(
            $this->socket,
            true,
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
        );

        if (!$ok) {
            throw new RuntimeException(t('Krypteringen (STARTTLS) misslyckades. Kontrollera certifikatet på servern.'));
        }
    }

    protected function readLine(): string
    {
        $line = fgets($this->socket);

        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);

            throw new RuntimeException(!empty($meta['timed_out']) ? t('Servern svarade inte i tid.') : t('Servern stängde anslutningen.'));
        }

        return $line;
    }

    protected function readBytes(int $length): string
    {
        $data = '';

        while (strlen($data) < $length) {
            $chunk = fread($this->socket, min(65536, $length - strlen($data)));

            if ($chunk === false || $chunk === '') {
                throw new RuntimeException(t('Servern stängde anslutningen.'));
            }

            $data .= $chunk;
        }

        return $data;
    }

    protected function write(string $line): void
    {
        // Radbrytningar i t.ex. ett lösenord skulle kunna bli egna kommandon
        if (strpbrk($line, "\r\n\0") !== false) {
            throw new RuntimeException(t('Ogiltiga tecken i användarnamn, lösenord eller mappnamn.'));
        }

        fwrite($this->socket, $line . "\r\n");
    }

    public function close(): void
    {
        if ($this->socket) {
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}

/**
 * IMAP (RFC 3501). Använder UID genomgående.
 */
class ImapClient extends MailboxSocket
{
    private int $tag = 0;
    private array $capabilities = [];

    public function connect(string $folder): void
    {
        $this->open();
        $this->readLine();

        if ($this->encryption === 'tls') {
            $this->command('STARTTLS');
            $this->startTls();
        }

        $this->command('LOGIN ' . self::quote($this->username) . ' ' . self::quote($this->password), t('Inloggningen till brevlådan misslyckades. Kontrollera användarnamn och lösenord.'));

        $caps = $this->command('CAPABILITY');

        foreach ($caps as $line) {
            if (str_starts_with($line, '* CAPABILITY')) {
                $this->capabilities = array_map('strtoupper', explode(' ', trim(substr($line, 13))));
            }
        }

        $this->command('SELECT ' . self::quote($folder), t('Mappen {folder} finns inte.', ['folder' => $folder]));
    }

    /**
     * UID för olästa mail, äldst först.
     */
    public function unseen(int $limit): array
    {
        $uids = [];

        foreach ($this->command('UID SEARCH UNSEEN') as $line) {
            if (str_starts_with($line, '* SEARCH')) {
                foreach (preg_split('/\s+/', trim(substr($line, 8))) as $uid) {
                    if (ctype_digit($uid)) {
                        $uids[] = (int) $uid;
                    }
                }
            }
        }

        sort($uids);

        return array_slice($uids, 0, $limit);
    }

    /**
     * Hela mailet, utan att markera det som läst.
     */
    public function fetch(int $uid): string
    {
        $tag = $this->nextTag();
        $this->write($tag . ' UID FETCH ' . $uid . ' BODY.PEEK[]');

        $raw = '';

        while (true) {
            $line = $this->readLine();

            if (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
                // Skydd mot orimligt stora mail (minnet)
                if ((int) $m[1] > 60 * 1024 * 1024) {
                    throw new RuntimeException(t('Mailet är för stort för att hämtas.'));
                }

                $raw .= $this->readBytes((int) $m[1]);
                continue;
            }

            if (str_starts_with($line, $tag . ' ')) {
                if (!str_starts_with($line, $tag . ' OK')) {
                    throw new RuntimeException(t('Kunde inte hämta mailet: {error}', ['error' => trim($line)]));
                }

                break;
            }
        }

        return $raw;
    }

    public function markSeen(int $uid): void
    {
        $this->command('UID STORE ' . $uid . ' +FLAGS (\\Seen)');
    }

    /**
     * Flytta till mappen. Mappen skapas om den saknas.
     */
    public function move(int $uid, string $folder): void
    {
        try {
            $this->command('CREATE ' . self::quote($folder));
        } catch (RuntimeException $e) {
            // Finns redan
        }

        if (in_array('MOVE', $this->capabilities, true)) {
            $this->command('UID MOVE ' . $uid . ' ' . self::quote($folder));
            return;
        }

        $this->command('UID COPY ' . $uid . ' ' . self::quote($folder));
        $this->command('UID STORE ' . $uid . ' +FLAGS (\\Deleted)');

        // UID EXPUNGE rör bara detta mail. Utan UIDPLUS rensas mappen från alla borttagna.
        $this->command(in_array('UIDPLUS', $this->capabilities, true) ? 'UID EXPUNGE ' . $uid : 'EXPUNGE');
    }

    public function logout(): void
    {
        if ($this->socket) {
            try {
                $this->command('LOGOUT');
            } catch (Throwable $e) {
                // Ingen åtgärd
            }
        }

        $this->close();
    }

    /**
     * Skicka ett kommando och läs tills taggat svar. Returnerar otaggade rader.
     */
    private function command(string $command, ?string $error = null): array
    {
        $tag = $this->nextTag();
        $this->write($tag . ' ' . $command);

        $lines = [];

        while (true) {
            $line = $this->readLine();

            // Literaler i otaggade svar läses och hoppas över
            if (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
                $line .= $this->readBytes((int) $m[1]);
            }

            if (str_starts_with($line, $tag . ' ')) {
                if (!str_starts_with($line, $tag . ' OK')) {
                    throw new RuntimeException($error ?? t('Servern svarade: {error}', ['error' => trim(substr($line, strlen($tag) + 1))]));
                }

                return $lines;
            }

            $lines[] = rtrim($line);
        }
    }

    private function nextTag(): string
    {
        return 'A' . str_pad((string) ++$this->tag, 4, '0', STR_PAD_LEFT);
    }

    private static function quote(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
}

/**
 * POP3 (RFC 1939). Har inga mappar eller lästa-flaggor: hämtade mail
 * tas bort från servern, eller känns igen på Message-ID nästa gång.
 */
class Pop3Client extends MailboxSocket
{
    public function connect(): void
    {
        $this->open();
        $this->expectOk($this->readLine());

        if ($this->encryption === 'tls') {
            $this->command('STLS');
            $this->startTls();
        }

        $this->command('USER ' . $this->username, t('Inloggningen till brevlådan misslyckades. Kontrollera användarnamn och lösenord.'));
        $this->command('PASS ' . $this->password, t('Inloggningen till brevlådan misslyckades. Kontrollera användarnamn och lösenord.'));
    }

    /**
     * Meddelandenummer => unikt id, äldst först.
     */
    public function list(int $limit): array
    {
        $this->command('UIDL');

        $result = [];

        while (($line = rtrim($this->readLine())) !== '.') {
            [$number, $uid] = array_pad(explode(' ', $line, 2), 2, '');

            if (ctype_digit($number)) {
                $result[(int) $number] = $uid;
            }
        }

        ksort($result);

        return array_slice($result, 0, $limit, true);
    }

    public function retrieve(int $number): string
    {
        $this->command('RETR ' . $number);

        $raw = '';

        while (true) {
            $line = $this->readLine();

            if (rtrim($line, "\r\n") === '.') {
                break;
            }

            // Punkt-stuffing
            if (str_starts_with($line, '..')) {
                $line = substr($line, 1);
            }

            $raw .= $line;
        }

        return $raw;
    }

    public function delete(int $number): void
    {
        $this->command('DELE ' . $number);
    }

    /**
     * QUIT verkställer borttagningar.
     */
    public function quit(): void
    {
        if ($this->socket) {
            try {
                $this->command('QUIT');
            } catch (Throwable $e) {
                // Ingen åtgärd
            }
        }

        $this->close();
    }

    private function command(string $command, ?string $error = null): string
    {
        $this->write($command);

        return $this->expectOk($this->readLine(), $error);
    }

    private function expectOk(string $line, ?string $error = null): string
    {
        if (!str_starts_with($line, '+OK')) {
            throw new RuntimeException($error ?? t('Servern svarade: {error}', ['error' => trim($line)]));
        }

        return $line;
    }
}
