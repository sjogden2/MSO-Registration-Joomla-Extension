<?php

/**
 * A scripted IMAP server over TLS for the ImapClient tests (tests/Unit/ImapClientTest.php). Not part of the package.
 *
 *   php server.php <spec.json>
 *
 * spec: {cert, user, password, folders: {name: {uidValidity, messages: [{uid, file, date, internalDate?}]}}, log, portFile, mode}
 * Writes the port it listens on to portFile, appends every command line to log (LOGIN's password replaced), and
 * The spec is read again for each connection (cert and portFile only at start), so a test can add messages between
 * runs. After each command it writes the \Seen flags of every message to log + '.seen' (a FETCH of BODY[] without PEEK sets
 * it, as a real server does). mode "stall" answers the greeting and then nothing; "pop" greets as a POP3 server
 * (Gmail's port 995); "unsorted" answers SEARCH in descending order. Serves connections one at a time until killed.
 */

$spec = json_decode(file_get_contents($argv[1]), true);
$ctx = stream_context_create(['ssl' => ['local_cert' => $spec['cert'], 'allow_self_signed' => true, 'verify_peer' => false]]);
$server = stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (!$server) {
    fwrite(STDERR, "listen: $errstr\n");
    exit(1);
}
file_put_contents($spec['portFile'], (string) parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT));

$seen = [];
$log = fn (string $line) => file_put_contents($spec['log'], $line . "\n", FILE_APPEND);
$writeSeen = function () use (&$seen, $spec) {
    file_put_contents($spec['log'] . '.seen', json_encode($seen));
};
$writeSeen();

while (true) {
    $conn = @stream_socket_accept($server, -1);
    if (!$conn) {
        continue;
    }
    $spec = json_decode(file_get_contents($argv[1]), true) + $spec;
    $send = fn (string $s) => fwrite($conn, $s);
    $send(($spec['mode'] ?? '') === 'pop' ? "+OK Gpop ready\r\n" : "* OK [CAPABILITY IMAP4rev1] Fake IMAP ready\r\n");
    if (($spec['mode'] ?? '') === 'stall') {
        while (($line = fgets($conn)) !== false) {
            $log(rtrim($line));
        }
        fclose($conn);
        continue;
    }
    $auth = false;
    $folder = null;
    while (($line = fgets($conn)) !== false) {
        $line = rtrim($line, "\r\n");
        if (!preg_match('/^(\S+) (\S+)(?: (.*))?$/', $line, $m)) {
            $send("* BAD unreadable\r\n");
            continue;
        }
        [, $tag, $cmd] = $m;
        $args = $m[3] ?? '';
        $cmd = strtoupper($cmd);
        $log($cmd === 'LOGIN' ? "$tag LOGIN <hidden>" : $line);
        if ($cmd === 'LOGOUT') {
            $send("* BYE bye\r\n$tag OK LOGOUT completed\r\n");
            break;
        }
        if ($cmd === 'CAPABILITY') {
            $send("* CAPABILITY IMAP4rev1\r\n$tag OK done\r\n");
            continue;
        }
        if ($cmd === 'LOGIN') {
            preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $args, $q);
            $vals = array_map('stripcslashes', $q[1]);
            if (($vals[0] ?? null) === $spec['user'] && ($vals[1] ?? null) === $spec['password']) {
                $auth = true;
                $send("$tag OK LOGIN completed\r\n");
            } else {
                $send("$tag NO [AUTHENTICATIONFAILED] Invalid credentials (Failure)\r\n");
            }
            continue;
        }
        if (!$auth) {
            $send("$tag BAD log in first\r\n");
            continue;
        }
        if ($cmd === 'EXAMINE' || $cmd === 'SELECT') {
            $name = stripcslashes(trim($args, '"'));
            if (!isset($spec['folders'][$name])) {
                $send("$tag NO [NONEXISTENT] Unknown Mailbox: $name (Failure)\r\n");
                continue;
            }
            $folder = $spec['folders'][$name];
            $uids = array_column($folder['messages'], 'uid');
            $send('* FLAGS (\\Answered \\Flagged \\Draft \\Deleted \\Seen)' . "\r\n"
                . '* OK [UIDVALIDITY ' . $folder['uidValidity'] . "] UIDs valid\r\n"
                . '* ' . count($uids) . " EXISTS\r\n"
                . '* OK [UIDNEXT ' . ((max($uids ?: [0])) + 1) . "] Predicted next UID\r\n"
                . "$tag OK [" . ($cmd === 'EXAMINE' ? 'READ-ONLY' : 'READ-WRITE') . "] $cmd completed\r\n");
            continue;
        }
        if ($folder === null) {
            $send("$tag BAD no folder\r\n");
            continue;
        }
        if ($cmd === 'UID' && preg_match('/^SEARCH (.+)$/i', $args, $s)) {
            $out = [];
            $max = max(array_column($folder['messages'], 'uid') ?: [0]);
            foreach ($folder['messages'] as $msg) {
                if (preg_match('/^UID (\d+):\*$/i', $s[1], $r)) {
                    // As RFC 3501: n:* includes the highest UID even when it is below n
                    $lo = min((int) $r[1], $max);
                    $hit = $msg['uid'] >= $lo;
                } elseif (preg_match('/^SINCE (\d{1,2}-[A-Za-z]{3}-\d{4})$/i', $s[1], $r)) {
                    $hit = strtotime($msg['date']) >= strtotime($r[1]);
                } else {
                    $send("$tag BAD unsupported search\r\n");
                    continue 2;
                }
                if ($hit) {
                    $out[] = $msg['uid'];
                }
            }
            if (($spec['mode'] ?? '') === 'unsorted') {
                rsort($out);
            }
            $send('* SEARCH' . ($out ? ' ' . implode(' ', $out) : '') . "\r\n$tag OK SEARCH completed\r\n");
            continue;
        }
        if ($cmd === 'UID' && preg_match('/^FETCH (\S+) \((.+)\)$/i', $args, $fm)) {
            $want = [];
            foreach (explode(',', $fm[1]) as $piece) {
                [$a, $b] = array_pad(explode(':', $piece), 2, null);
                $want = array_merge($want, $b === null ? [(int) $a] : range((int) $a, (int) $b));
            }
            $items = $fm[2];
            foreach ($folder['messages'] as $seq => $msg) {
                if (!in_array($msg['uid'], $want, true)) {
                    continue;
                }
                $raw = file_get_contents($msg['file']);
                $parts = ['UID ' . $msg['uid']];
                if (stripos($items, 'INTERNALDATE') !== false) {
                    // internalDate: the raw IMAP value (tests of other zones), else the day's midnight UTC
                    $parts[] = 'INTERNALDATE "' . ($msg['internalDate'] ?? gmdate('d-M-Y H:i:s', strtotime($msg['date'] . ' UTC')) . ' +0000') . '"';
                }
                if (stripos($items, 'RFC822.SIZE') !== false) {
                    $parts[] = 'RFC822.SIZE ' . strlen($raw);
                }
                if (preg_match('/BODY(\.PEEK)?\[(HEADER)?\]/i', $items, $bm)) {
                    $data = ($bm[2] ?? '') !== '' ? preg_split('/\r?\n\r?\n/', $raw, 2)[0] . "\r\n\r\n" : $raw;
                    $parts[] = 'BODY[' . ($bm[2] ?? '') . '] {' . strlen($data) . "}\r\n" . $data;
                    if (($bm[1] ?? '') === '') {
                        $seen[$msg['uid']] = true;
                    }
                }
                $send('* ' . ($seq + 1) . ' FETCH (' . implode(' ', $parts) . ")\r\n");
            }
            $writeSeen();
            $send("$tag OK FETCH completed\r\n");
            continue;
        }
        $send("$tag BAD command not supported by the fake server\r\n");
    }
    fclose($conn);
}
