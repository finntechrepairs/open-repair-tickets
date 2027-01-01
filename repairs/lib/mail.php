<?php
/**
 * Sending email: through the web host's own mail, or through an SMTP
 * account. Messages are plain text.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

/** Send one email, perhaps with files: [name, type, contents]. Returns false, and keeps the reason for the Settings page, if it fails. */
function send_mail(string $to, string $subject, string $text, array $files = []): bool {
    $s = setting();
    $error = '';
    try {
        $from = email($s['mail_from']) ?: email($s['shop_email']);
        if (email($to) === '' || $from === '') {
            throw new RuntimeException(tr('An email address is missing.'));
        }
        $subject = line($subject, 200);
        $head = [
            'Date: ' . date(DATE_RFC2822),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr(strrchr($from, '@'), 1) . '>',
            'From: ' . mail_word($s['shop_name'], true) . ' <' . $from . '>',
            'Reply-To: ' . (email($s['shop_email']) ?: $from),
            'MIME-Version: 1.0',
            'Auto-Submitted: auto-generated',
        ];
        $type = ['Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64'];
        $body = chunk_split(base64_encode(str_replace("\n", "\r\n", $text)), 76, "\r\n");
        if ($files) {
            $b = 'ort-' . bin2hex(random_bytes(16));
            $body = "--$b\r\n" . implode("\r\n", $type) . "\r\n\r\n" . $body;
            foreach ($files as [$name, $kind, $data]) {
                // The app makes these names itself, out of plain letters and numbers.
                $body .=
                    "--$b\r\nContent-Type: $kind; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n" .
                    "Content-Disposition: attachment; filename=\"$name\"\r\n\r\n" .
                    chunk_split(base64_encode($data), 76, "\r\n");
            }
            $body .= "--$b--\r\n";
            $type = ["Content-Type: multipart/mixed; boundary=\"$b\""];
        }
        array_push($head, ...$type);
        if ($s['mail_how'] === 'smtp') {
            smtp_send(
                $s,
                $from,
                $to,
                implode("\r\n", array_merge($head, ['To: <' . $to . '>', 'Subject: ' . mail_word($subject)])) .
                    "\r\n\r\n" .
                    $body,
            );
        } else {
            // The sender is passed on only when it is made of ordinary characters, as it reaches a command line.
            $extra = preg_match('/^[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+$/D', $from) ? '-f' . $from : '';
            if (!function_exists('mail') || !@mail($to, mail_word($subject), $body, implode("\r\n", $head), $extra)) {
                throw new RuntimeException(tr('The web server did not accept the email. Try an SMTP account instead.'));
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        error_log(ORT_NAME . ' email: ' . $error);
    }
    try {
        ort_files()->write('mail-status.json', ['ts' => time(), 'error' => $error]);
    } catch (Throwable) {
        /* only for show */
    }
    return $error === '';
}
/** Text for a header line. Anything beyond plain letters is encoded. */
function mail_word(string $s, bool $name = false): string {
    if (preg_match('/^[\x20-\x7E]*$/D', $s) && strlen($s) < 70) {
        return $name ? '"' . addcslashes($s, '"\\') . '"' : $s;
    }
    $out = [];
    for ($i = 0; $i < strlen($s); $i += strlen($c)) {
        $c = mb_strcut($s, $i, 42, 'UTF-8');
        if ($c === '') {
            break;
        }
        $out[] = '=?UTF-8?B?' . base64_encode($c) . '?=';
    }
    return implode("\r\n ", $out);
}

/** Talk to an SMTP server. The connection must be encrypted with a valid
 *  certificate before the password is sent. */
function smtp_send(array $s, string $from, string $to, string $message): void {
    $host = $s['mail_host'];
    $port = (int) $s['mail_port'];
    $local = in_array($host, ['localhost', '127.0.0.1'], true);
    if ($host === '') {
        throw new RuntimeException(tr('Enter the SMTP server in Settings.'));
    }
    $ssl = [
        'ssl' =>
            ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true] +
            (getenv('ORT_CA') ? ['cafile' => getenv('ORT_CA')] : []),
    ];
    $c = @stream_socket_client(
        ($s['mail_secure'] === 'tls' ? 'tls' : 'tcp') . "://$host:$port",
        $no,
        $why,
        10,
        STREAM_CLIENT_CONNECT,
        stream_context_create($ssl),
    );
    if (!$c) {
        throw new RuntimeException(
            tr('Could not connect to {0} on port {1}. Check the server name, port and security setting.', $host, $port),
        );
    }
    stream_set_timeout($c, 15);
    try {
        $say = function (?string $cmd, array $want, string $what) use ($c): string {
            if ($cmd !== null) {
                fwrite($c, $cmd . "\r\n");
            }
            for ($all = ''; ; ) {
                $l = fgets($c, 2048);
                if ($l === false) {
                    throw new RuntimeException(tr('The email server stopped answering ({0}).', $what));
                }
                $all .= $l;
                if (strlen($l) < 4 || $l[3] !== '-') {
                    break;
                }
            }
            if (!in_array((int) substr($l, 0, 3), $want, true)) {
                throw new RuntimeException(tr('The email server refused {0}: {1}', $what, line($l, 200)));
            }
            return $all;
        };
        $me = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', (string) parse_url($s['url'], PHP_URL_HOST)) ?: 'localhost');
        $say(null, [220], tr('the connection'));
        $can = $say($me, [250], tr('the greeting'));
        if ($s['mail_secure'] === 'starttls') {
            $say('STARTTLS', [220], tr('encryption'));
            if (stream_get_meta_data($c)['unread_bytes'] > 0) {
                // Anything already waiting was not encrypted, so somebody in between may have added it.
                throw new RuntimeException(tr('The connection to the email server was interfered with, so nothing was sent.'));
            }
            if (
                !@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)
            ) {
                throw new RuntimeException(
                    tr('The email server\'s security certificate could not be checked, so nothing was sent.'),
                );
            }
            $can = $say($me, [250], tr('the greeting'));
        } elseif ($s['mail_secure'] === 'none' && !$local) {
            throw new RuntimeException(tr('An unencrypted connection is only allowed to a mail server on this same machine.'));
        }
        if ($s['mail_user'] !== '') {
            $wrong = tr('the login (check the user name and password; some email providers need an app password)');
            if (preg_match('/^250[ -]AUTH[ =].*\bPLAIN\b/mi', $can)) {
                $say('AUTH PLAIN ' . base64_encode("\0{$s['mail_user']}\0{$s['mail_pass']}"), [235], $wrong);
            } else {
                $say('AUTH LOGIN', [334], $wrong);
                $say(base64_encode($s['mail_user']), [334], $wrong);
                $say(base64_encode($s['mail_pass']), [235], $wrong);
            }
        }
        $say("MAIL FROM:<$from>", [250], tr('the sender address'));
        $say("RCPT TO:<$to>", [250, 251], tr('the recipient address'));
        $say('DATA', [354], tr('the message'));
        $say(preg_replace('/^\./m', '..', rtrim($message)) . "\r\n.", [250], tr('the message'));
        @fwrite($c, "QUIT\r\n");
    } finally {
        fclose($c);
    }
}

/* ---- what the emails say ------------------------------------------------- */

/** Tell a customer about their repair. $extra goes in the middle. */
function mail_customer(array $t, string $subject, array $extra, bool $greet = true, array $files = []): bool {
    if ($t['customer']['email'] === '') {
        return false;
    }
    $lines = [
        $greet && $t['customer']['name'] !== '' ? tr('Hello {0},', $t['customer']['name']) : tr('Hello,'),
        '',
        ...$extra,
        '',
        tr('See your repair, reply or send photos here:'),
        ort_url('?r=' . $t['id']),
        '',
        tr("You'll need your repair number ({0}) and this email address.", $t['id']),
        '',
        setting('shop_name'),
    ];
    return send_mail($t['customer']['email'], $subject, implode("\n", $lines), $files);
}
function mail_stage(array $t, string $note): bool {
    $dev = Tickets::device($t);
    $now = setting('labels')[$t['status']];
    $l = [
        $dev !== ''
            ? tr('Your repair {0} ({1}) is now: {2}', $t['id'], $dev, $now)
            : tr('Your repair {0} is now: {1}', $t['id'], $now),
    ];
    if ($note !== '') {
        array_push($l, '', $note);
    }
    if ($t['status'] === 'quote_sent' && $t['quote'] !== null) {
        array_push(
            $l,
            '',
            tr('Your quote: {0}', money(Tickets::total($t))),
            ...Tax::lines($t['price']['taxes'] ?? []),
            ...[tr('You can approve or decline it on the page below.')],
        );
    }
    return mail_customer($t, tr('Your repair {0}: {1}', $t['id'], $now), $l);
}
function mail_message(array $t, string $text): bool {
    return mail_customer($t, tr('Your repair {0}: new message', $t['id']), [$text]);
}
/** The number, after a ticket is made. When a stranger filled in the form,
 *  nothing they typed is sent on, so the form cannot be used to send spam. */
function mail_welcome(array $t, bool $fromForm, array $more = [], array $files = []): bool {
    $dev = Tickets::device($t);
    return mail_customer(
        $t,
        tr('Your repair number is {0}', $t['id']),
        [
            $fromForm
                ? tr('Thank you, we have your repair request. Your repair number is {0}.', $t['id'])
                : ($dev !== ''
                    ? tr('Your repair number is {0} ({1}).', $t['id'], $dev)
                    : tr('Your repair number is {0}.', $t['id'])),
            ...$more ? ['', ...$more] : [],
        ],
        !$fromForm,
        $files,
    );
}
function mail_shop(string $subject, string $text): bool {
    return send_mail(setting('shop_email'), $subject, $text . "\n\n" . tr('Ticket board:') . ' ' . ort_url('staff/'));
}
