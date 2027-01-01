<?php
// The server to show. Visitors can't choose another one: that would let anyone use your web server
// to send packets to hosts of their choice.
const SERVER_HOST = '127.0.0.1';
const SERVER_PORT = 25565; // query.port in server.properties, which can differ from the game port

const TIMEOUT = 2;          // Seconds to wait for each reply
const ATTEMPTS = 2;         // UDP packets can get lost, so try again before giving up
const SHOW_PLUGINS = false; // Plugin names and versions help attackers find known holes

/**
 * Fetches the full status of a Minecraft server with the Query protocol.
 *
 * @return array motd, version, software, plugins, map, online, max and players
 * @throws RuntimeException if the server doesn't answer, or answers with something else
 */
function queryMinecraft($host, $port, $timeout = TIMEOUT, $attempts = ATTEMPTS) {
    // IPv6 addresses need brackets in front of the port.
    $address = strpos($host, ':') !== false ? '[' . trim($host, '[]') . ']' : $host;
    $socket = @stream_socket_client("udp://$address:$port", $errno, $error, $timeout);
    if (!$socket) {
        throw new RuntimeException("Could not open a connection to $host:$port. $error");
    }

    try {
        for ($attempt = 1; ; $attempt++) {
            try {
                // The server only uses the lower 4 bits of each byte in the session ID.
                $session = pack('N', random_int(0, 0x7FFFFFFF) & 0x0F0F0F0F);
                $token = (int) exchangePacket($socket, "\x09", $session, '', $timeout);
                // The four extra bytes ask for the full status, with player names.
                return parseStatus(exchangePacket($socket, "\x00", $session, pack('N', $token) . "\0\0\0\0", $timeout));
            } catch (RuntimeException $e) {
                if ($attempt >= $attempts) {
                    throw $e;
                }
            }
        }
    } finally {
        fclose($socket);
    }
}

// Sends one request and returns the reply without its header.
function exchangePacket($socket, $type, $session, $payload, $timeout) {
    @fwrite($socket, "\xFE\xFD" . $type . $session . $payload);

    $deadline = microtime(true) + $timeout;
    while (($left = $deadline - microtime(true)) > 0) {
        $read = [$socket];
        $write = $except = null;
        if (!@stream_select($read, $write, $except, (int) $left, (int) (fmod($left, 1) * 1000000))) {
            break;
        }
        $reply = @stream_socket_recvfrom($socket, 65535);
        if ($reply === false || $reply === '') {
            break; // The port is closed
        }
        // Skip late replies to an earlier attempt.
        if (strncmp($reply, $type . $session, 5) === 0) {
            return substr($reply, 5);
        }
    }
    throw new RuntimeException('The server did not answer. It may be offline, or Query may be turned off.');
}

function parseStatus($data) {
    // 11 bytes of padding, name/value pairs, an empty name, 10 bytes of padding, then the player names.
    $data = substr($data, 11);
    $info = [];
    // Minecraft cuts characters such as "─" down to a NUL byte, so the MOTD can contain the separator.
    // It ends where the next known field begins.
    $next = 'game ?type|game_id|version|plugins|map|numplayers|maxplayers|hostport|hostip';
    if (preg_match("/^hostname\\0(.*?)\\0(?=(?:$next)\\0)/s", $data, $match)) {
        $info['hostname'] = cleanText($match[1]);
        $data = substr($data, strlen($match[0]));
    }
    $parts = explode("\0", $data);
    for ($i = 0; isset($parts[$i + 1]) && $parts[$i] !== ''; $i += 2) {
        $info[$parts[$i]] = cleanText($parts[$i + 1]);
    }
    if (!isset($info['numplayers'], $info['maxplayers'])) {
        throw new RuntimeException('The server sent a reply that could not be read.');
    }
    $players = explode("\0", (string) substr(implode("\0", array_slice($parts, $i + 1)), 10));
    $info += ['hostname' => '', 'version' => '', 'plugins' => '', 'map' => ''];

    // Sent as "Paper on 1.21.4: PluginA 1.0; PluginB 2.3". Vanilla servers leave it empty.
    $software = explode(': ', $info['plugins'], 2);

    return [
        'motd' => $info['hostname'],
        'version' => $info['version'],
        'software' => $software[0],
        'plugins' => isset($software[1]) ? explode('; ', $software[1]) : [],
        'map' => $info['map'],
        'online' => (int) $info['numplayers'],
        'max' => (int) $info['maxplayers'],
        'players' => array_map('cleanText', array_values(array_filter($players, 'strlen'))),
    ];
}

// Converts to UTF-8 and removes colour codes such as "§a".
function cleanText($text) {
    if (!preg_match('//u', $text)) {
        // Minecraft sends Latin-1. Done by hand, as PHP's iconv and mbstring are optional.
        $text = preg_replace_callback('/[\x80-\xFF]/', function ($match) {
            $byte = ord($match[0]);
            return chr(0xC0 | $byte >> 6) . chr(0x80 | $byte & 0x3F);
        }, $text);
    }
    // The last part removes control characters, which could otherwise reach a terminal.
    return trim(preg_replace('/§.|[^\P{Cc}\n]/u', '', $text));
}

function html($text) {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

// On the command line: php minecraft-query.php [host] [port]
if (PHP_SAPI === 'cli') {
    try {
        $status = queryMinecraft($argv[1] ?? SERVER_HOST, (int) ($argv[2] ?? SERVER_PORT));
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    echo "MOTD:     {$status['motd']}\n";
    echo "Version:  {$status['version']}\n";
    echo "Software: {$status['software']}\n";
    echo "Plugins:  " . implode(', ', $status['plugins']) . "\n";
    echo "Map:      {$status['map']}\n";
    echo "Players:  {$status['online']}/{$status['max']}\n";
    foreach ($status['players'] as $player) {
        echo "  $player\n";
    }
    exit;
}

$status = null;
try {
    $status = queryMinecraft(SERVER_HOST, SERVER_PORT);
} catch (RuntimeException $e) {
    error_log('minecraft-query: ' . $e->getMessage());
}

header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'");
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Minecraft Server Status</title>
    <style>
        body { font-family: Arial, sans-serif; text-align: center; margin: 20px; }
        table { margin: 10px auto; border-collapse: collapse; text-align: left; }
        th, td { padding: 6px 12px; border-top: 1px solid #ccc; vertical-align: top; overflow-wrap: anywhere; }
        th { font-weight: normal; }
        ul { display: inline-block; text-align: left; margin: 10px 0; }
        .motd { white-space: pre-line; }
    </style>
</head>
<body>
    <h1>Minecraft Server Status</h1>

    <?php if ($status === null): ?>
        <p><strong>Offline</strong></p>
        <p>The server did not answer. Try again in a moment.</p>
    <?php else: ?>
        <p><strong>Online</strong></p>
        <p class="motd"><?= html($status['motd']) ?></p>
        <table>
            <tr><th>Players</th><td><?= $status['online'] ?> / <?= $status['max'] ?></td></tr>
            <tr><th>Version</th><td><?= html($status['version']) ?></td></tr>
            <?php if ($status['software'] !== ''): ?>
                <tr><th>Software</th><td><?= html($status['software']) ?></td></tr>
            <?php endif; ?>
            <tr><th>Map</th><td><?= html($status['map']) ?></td></tr>
            <?php if (SHOW_PLUGINS && $status['plugins']): ?>
                <tr><th>Plugins</th><td><?= html(implode(', ', $status['plugins'])) ?></td></tr>
            <?php endif; ?>
        </table>
        <?php if ($status['players']): ?>
            <h2>Online now</h2>
            <ul>
                <?php foreach ($status['players'] as $player): ?>
                    <li><?= html($player) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>
</body>
</html>
