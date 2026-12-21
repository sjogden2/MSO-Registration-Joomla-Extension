<?php

use Joomla\Component\Regforms\Site\Exception\ImapException;
use Joomla\Component\Regforms\Site\Service\ImapClient;
use PHPUnit\Framework\TestCase;

/**
 * ImapClient against a scripted IMAP server over TLS (tests/fake-imap/server.php, a subprocess on a free port, with a
 * certificate made for the run). The server logs every command and tracks \Seen flags, so the tests can show the client
 * never changes the mailbox.
 */
class ImapClientTest extends TestCase
{
    private static string $dir;
    private static string $ca;
    /** @var array<string, array{proc: resource, port: int, log: string}> */
    private static array $servers = [];

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/regforms-imap-' . getmypid() . '-' . bin2hex(random_bytes(3));
        mkdir(self::$dir);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']), null, $key, 1, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents(self::$dir . '/server.pem', $pem . $keyPem);
        file_put_contents(self::$ca = self::$dir . '/ca.pem', $pem);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $s) {
            proc_terminate($s['proc']);
            proc_close($s['proc']);
        }
        self::$servers = [];
        array_map('unlink', glob(self::$dir . '/*') ?: []);
        @rmdir(self::$dir);
    }

    /** A server (started once per name): INBOX with messages at UIDs 3, 7, 12 */
    private static function server(string $name = 'default', string $mode = ''): array
    {
        if (isset(self::$servers[$name])) {
            return self::$servers[$name];
        }
        $fixtures = __DIR__ . '/fixtures/bounces/';
        $spec = [
            'cert' => self::$dir . '/server.pem', 'user' => 'bounces@example.org', 'password' => 'abcd efgh "ijk\\l', 'mode' => $mode,
            'log' => self::$dir . "/$name.log", 'portFile' => self::$dir . "/$name.port",
            'folders' => ['INBOX' => ['uidValidity' => 640, 'messages' => [
                ['uid' => 3, 'file' => $fixtures . 'not-a-report-reply.eml', 'date' => '2026-12-01'],
                ['uid' => 7, 'file' => $fixtures . 'google-failure-nxdomain.eml', 'date' => '2026-12-10', 'internalDate' => ' 9-Dec-2026 19:30:05 -0500'],
                ['uid' => 12, 'file' => $fixtures . 'remote-rfc3464-mailbox-full.eml', 'date' => '2026-12-18'],
            ]], 'Empty' => ['uidValidity' => 9, 'messages' => []]],
        ];
        file_put_contents(self::$dir . "/$name.json", json_encode($spec));
        $proc = proc_open([PHP_BINARY, dirname(__DIR__) . '/fake-imap/server.php', self::$dir . "/$name.json"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', self::$dir . "/$name.err", 'w']], $pipes);
        for ($i = 0; $i < 100 && !is_file($spec['portFile']); $i++) {
            usleep(50000);
        }
        $port = (int) @file_get_contents($spec['portFile']);
        if (!$port) {
            self::fail('fake IMAP server did not start: ' . @file_get_contents(self::$dir . "/$name.err"));
        }

        return self::$servers[$name] = ['proc' => $proc, 'port' => $port, 'log' => $spec['log'], 'password' => $spec['password']];
    }

    private static function client(array $server, int $timeout = 5): ImapClient
    {
        return new ImapClient('localhost', $server['port'], $timeout, ['cafile' => self::$ca]);
    }

    private static function commands(array $server): array
    {
        return array_map(fn ($l) => preg_replace('/^A\d+ /', '', $l), file($server['log'], FILE_IGNORE_NEW_LINES) ?: []);
    }

    public function testReadsTheFolderReadOnlyAndNeverMarksAnything(): void
    {
        $s = self::server();
        $c = self::client($s);
        $c->connect();
        $c->login('bounces@example.org', $s['password']);
        $this->assertSame(['uidValidity' => 640, 'uidNext' => 13, 'exists' => 3], $c->examine('INBOX'));

        $this->assertSame([3, 7, 12], $c->uidsFrom(1));
        $this->assertSame([7, 12], $c->uidsFrom(4));
        // n:* returns the last message even when its UID is below n: nothing new is nothing
        $this->assertSame([], $c->uidsFrom(13));
        $this->assertSame([7, 12], $c->uidsSince('2026-12-10'));

        $headers = $c->headers([7, 12, 99]);
        $this->assertSame([7, 12], array_keys($headers));
        $this->assertStringContainsString('X-Failed-Recipients: family@example.invalid', $headers[7]['header']);
        $this->assertStringNotContainsString('** Address not found **', $headers[7]['header']);
        $this->assertSame(filesize(__DIR__ . '/fixtures/bounces/google-failure-nxdomain.eml'), $headers[7]['size']);
        // When the mailbox received it (the server's INTERNALDATE), in UTC
        $this->assertSame('2026-12-10 00:30:05', $headers[7]['arrived']);
        $this->assertSame('2026-12-18 00:00:00', $headers[12]['arrived']);
        // The whole message, byte for byte (a literal with CRLFs inside)
        $this->assertSame(file_get_contents(__DIR__ . '/fixtures/bounces/google-failure-nxdomain.eml'), $c->message(7));
        $this->assertNull($c->message(99));
        $c->logout();

        $commands = self::commands($s);
        $this->assertSame(['LOGIN <hidden>', 'EXAMINE "INBOX"', 'UID SEARCH UID 1:*', 'UID SEARCH UID 4:*', 'UID SEARCH UID 13:*', 'UID SEARCH SINCE 10-Dec-2026',
            'UID FETCH 7,12,99 (INTERNALDATE RFC822.SIZE BODY.PEEK[HEADER])', 'UID FETCH 7 (BODY.PEEK[])', 'UID FETCH 99 (BODY.PEEK[])', 'LOGOUT'], $commands);
        $this->assertSame('[]', file_get_contents($s['log'] . '.seen'), 'a message was marked read');
    }

    public function testTheSourceSendsNoCommandThatChangesTheMailbox(): void
    {
        // Gate: a later edit must not add a writing command (SELECT opens read-write; STORE/EXPUNGE/COPY/MOVE/DELETE
        // change the mailbox; FETCH BODY[] without PEEK marks a message read)
        $src = file_get_contents(dirname(__DIR__, 2) . '/site/src/Service/ImapClient.php');
        $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $src);
        foreach (['SELECT', 'STORE', 'EXPUNGE', 'COPY', 'MOVE', 'DELETE', 'APPEND', 'RENAME', 'CREATE', "'BODY[", ' BODY['] as $verb) {
            $this->assertStringNotContainsString($verb, $code, "ImapClient sends $verb");
        }
    }

    public function testAWrongPasswordIsRefusedAndNeverRepeated(): void
    {
        $c = self::client(self::server());
        $c->connect();
        try {
            $c->login('bounces@example.org', 'wrong-secret-123');
            $this->fail('login accepted');
        } catch (ImapException $e) {
            $this->assertStringContainsString('Sign-in refused by localhost: [AUTHENTICATIONFAILED] Invalid credentials', $e->getMessage());
            $this->assertStringContainsString('app password', $e->getMessage());
            $this->assertStringNotContainsString('wrong-secret-123', $e->getMessage());
        }
        $c->logout();
    }

    public function testAnUnknownFolderSaysSo(): void
    {
        $s = self::server();
        $c = self::client($s);
        $c->connect();
        $c->login('bounces@example.org', $s['password']);
        try {
            $c->examine('Bounces');
            $this->fail('unknown folder opened');
        } catch (ImapException $e) {
            $this->assertStringContainsString('Could not open the folder "Bounces"', $e->getMessage());
        }
        $this->assertSame(['uidValidity' => 9, 'uidNext' => 1, 'exists' => 0], $c->examine('Empty'));
        $this->assertSame([], $c->uidsFrom(1));
        $this->assertSame([], $c->headers([]));
        $c->logout();
    }

    public function testACertificateThatCannotBeVerifiedIsRefused(): void
    {
        // The fake server's certificate is self-signed; without its CA the client must not connect
        $c = new ImapClient('localhost', self::server()['port'], 5);
        $this->expectException(ImapException::class);
        $this->expectExceptionMessage('its TLS certificate could not be verified');
        $c->connect();
    }

    public function testTurningVerificationOffIsIgnored(): void
    {
        $c = new ImapClient('localhost', self::server()['port'], 5, ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]);
        $this->expectException(ImapException::class);
        $this->expectExceptionMessage('its TLS certificate could not be verified');
        $c->connect();
    }

    public function testAServerThatStopsAnsweringTimesOut(): void
    {
        $c = self::client(self::server('stall', 'stall'), 1);
        $c->connect();
        $start = microtime(true);
        try {
            $c->login('bounces@example.org', 'x');
            $this->fail('no timeout');
        } catch (ImapException $e) {
            $this->assertSame('localhost did not answer within 1 seconds.', $e->getMessage());
        }
        $this->assertLessThan(4, microtime(true) - $start);
    }

    public function testAServerThatIsNotImapIsRefused(): void
    {
        $c = self::client(self::server('pop', 'pop'));
        $this->expectException(ImapException::class);
        $this->expectExceptionMessage('localhost did not greet as an IMAP server: +OK Gpop ready');
        $c->connect();
    }

    public function testUidsComeBackAscendingWhateverOrderTheServerUses(): void
    {
        $s = self::server('unsorted', 'unsorted');
        $c = self::client($s);
        $c->connect();
        $c->login('bounces@example.org', $s['password']);
        $c->examine('INBOX');
        $this->assertSame([3, 7, 12], $c->uidsFrom(1));
        $this->assertSame([7, 12], $c->uidsSince('2026-12-10'));
        $c->logout();
    }

    public function testNothingListensThere(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) parse_url('tcp://' . stream_socket_get_name($sock, false), PHP_URL_PORT);
        fclose($sock);
        $this->expectException(ImapException::class);
        $this->expectExceptionMessageMatches('/^Could not connect to localhost:' . $port . ' \(/');
        (new ImapClient('localhost', $port, 2, ['cafile' => self::$ca]))->connect();
    }

    public function testNonAsciiCredentialsAndFoldersAreRefusedBeforeSending(): void
    {
        $c = self::client(self::server());
        $c->connect();
        try {
            $c->login('bounces@example.org', "pässword");
            $this->fail('non-ASCII password sent');
        } catch (ImapException $e) {
            $this->assertStringContainsString('plain ASCII', $e->getMessage());
        }
        $s = self::server();
        $c->login('bounces@example.org', $s['password']);
        try {
            $c->examine('Unzustellbar-Bounces-ä');
            $this->fail('non-ASCII folder sent');
        } catch (ImapException $e) {
            $this->assertStringContainsString('folder name may only contain plain ASCII', $e->getMessage());
        }
        $c->logout();
        $this->assertStringNotContainsString('Unzustellbar', file_get_contents($s['log']));
    }
}
