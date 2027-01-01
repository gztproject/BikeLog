<?php

/*
 * A mail server for one conversation, on this machine only. It says on which
 * port it listens, and afterwards prints what it was given.
 *
 *     php fake-smtp.php accept|login|sender|silent|plain
 */

$mode = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0', $number, $message) or exit($message);
echo explode(':', stream_socket_get_name($server, false))[1], "\n";

$client = @stream_socket_accept($server, 20) or exit;
if ($mode === 'silent') {
    fclose($client);
    exit;
}

$say = static fn (string $line) => fwrite($client, $line."\r\n");
$say('220 fake.test ESMTP');
$inMessage = false;
while (($line = fgets($client)) !== false) {
    echo $line;
    $line = rtrim($line);
    if ($inMessage) {
        if ($line === '.') {
            $inMessage = false;
            $say('250 Queued');
        }
        continue;
    }
    $word = strtoupper(strtok($line, ' :'));
    match (true) {
        $word === 'EHLO' => $say("250-fake.test\r\n250 ".($mode === 'plain' ? 'HELP' : 'AUTH LOGIN PLAIN')),
        $word === 'AUTH' && str_contains($line, 'PLAIN') => $say($mode === 'login' ? '535 5.7.8 Bad credentials' : '235 OK'),
        $word === 'AUTH' => $say('334 VXNlcm5hbWU6'),
        $word === 'MAIL' && $mode === 'sender' => $say('550 5.7.1 Sender address rejected: not owned by rider-post'),
        $word === 'DATA' => [$say('354 Go on'), $inMessage = true],
        $word === 'QUIT' => $say('221 Bye'),
        in_array($word, ['MAIL', 'RCPT', 'RSET', 'NOOP'], true) => $say('250 OK'),
        default => $say($mode === 'login' ? '535 5.7.8 Bad credentials' : '235 OK'),
    };
}
