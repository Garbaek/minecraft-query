<?php
// The server to show. Visitors can't choose another one: that would let anyone use your web server
// to send packets to hosts of their choice.
const SERVER_HOST = '127.0.0.1';
const SERVER_PORT = 25565; // query.port in server.properties, which can differ from the game port

const TIMEOUT = 2;          // Seconds to wait for each reply
const ATTEMPTS = 2;         // UDP packets can get lost, so try again before giving up
const SHOW_PLUGINS = true;  // Set to false to keep plugin names and versions off the page

// Query doesn't report uptime, so the script remembers how long it has seen the server online.
// Your web server must be able to write this file.
const STATE_FILE = __DIR__ . '/minecraft-query-state.json';
const MAX_GAP = 300;        // Seconds without a check before the uptime starts over

/**
 * Fetches the full status of a Minecraft server with the Query protocol.
 *
 * @return array motd, version, software, plugins, map, online, max, players, gametype, game, ip, port,
 *               ping (milliseconds) and extra (other fields, which some servers add)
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
                $start = microtime(true);
                $reply = exchangePacket($socket, "\x00", $session, pack('N', $token) . "\0\0\0\0", $timeout);
                $ping = (microtime(true) - $start) * 1000;
                return parseStatus($reply) + ['ping' => $ping];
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
    // Some servers write "game type" with a space.
    $info += [
        'hostname' => '', 'version' => '', 'plugins' => '', 'map' => '', 'game_id' => '', 'hostip' => '', 'hostport' => '',
        'gametype' => isset($info['game type']) ? $info['game type'] : '',
    ];
    $known = ['hostname', 'version', 'plugins', 'map', 'numplayers', 'maxplayers', 'game_id', 'hostip', 'hostport', 'gametype', 'game type'];

    // Sent as "Paper on 1.21.4: PluginA 1.0; PluginB 2.3". Vanilla servers leave it empty.
    $software = explode(': ', $info['plugins'], 2);

    return [
        'motd' => $info['hostname'],
        'version' => $info['version'],
        'software' => rtrim($software[0], ':'),
        'plugins' => isset($software[1]) ? explode('; ', $software[1]) : [],
        'map' => $info['map'],
        'online' => (int) $info['numplayers'],
        'max' => (int) $info['maxplayers'],
        'players' => array_map('cleanText', array_values(array_filter($players, 'strlen'))),
        'gametype' => $info['gametype'],
        'game' => $info['game_id'],
        'ip' => $info['hostip'],
        'port' => $info['hostport'],
        'extra' => array_diff_key($info, array_flip($known)),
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

/**
 * Records the result of a check and returns what is known about the server over time.
 *
 * @param array|null $status The status, or null if the server didn't answer
 * @return array|null since, seen and peak, or null if the file can't be used
 */
function trackServer($status) {
    $file = @fopen(STATE_FILE, 'c+');
    if (!$file || !flock($file, LOCK_EX)) {
        error_log('minecraft-query: can\'t write ' . STATE_FILE . ', so uptime is not shown');
        return null;
    }
    $now = time();
    $server = md5(SERVER_HOST . ':' . SERVER_PORT); // Start over if the script is pointed at another server
    $state = json_decode(stream_get_contents($file), true);
    if (!isset($state['server']) || $state['server'] !== $server) {
        $state = ['server' => $server, 'since' => null, 'seen' => null, 'peak' => 0];
    }

    if ($status === null) {
        $state['since'] = null;
    } else {
        // After a long gap the server could have been down without anyone noticing.
        if ($state['since'] === null || $now - $state['seen'] > MAX_GAP) {
            $state['since'] = $now;
        }
        $state['seen'] = $now;
        $state['peak'] = max($state['peak'], $status['online']);
    }

    rewind($file);
    ftruncate($file, 0);
    fwrite($file, json_encode($state));
    fclose($file);
    return $state;
}

// Turns seconds into for example "2 days, 3 hours".
function duration($seconds) {
    $parts = [];
    foreach (['day' => 86400, 'hour' => 3600, 'minute' => 60] as $unit => $length) {
        $count = (int) ($seconds / $length);
        $seconds %= $length;
        if ($count > 0) {
            $parts[] = "$count $unit" . ($count === 1 ? '' : 's');
        }
    }
    return $parts ? implode(', ', array_slice($parts, 0, 2)) : 'less than a minute';
}

// Everything to list about the server, as label => value.
function describe($status, $state) {
    $uptime = '';
    if ($state) {
        $seconds = time() - $state['since'];
        $uptime = $seconds < 60 ? 'Counting from now' : 'At least ' . duration($seconds);
    }
    $editions = ['MINECRAFT' => 'Java', 'MINECRAFTPE' => 'Bedrock'];
    $rows = [
        'Players' => "{$status['online']} / {$status['max']}",
        'Most players seen' => $state ? (string) $state['peak'] : '',
        'Uptime' => $uptime,
        'Response time' => max(1, (int) round($status['ping'])) . ' ms',
        'Version' => $status['version'],
        'Edition' => isset($editions[$status['game']]) ? $editions[$status['game']] : $status['game'],
        'Software' => $status['software'],
        'Map' => $status['map'],
        'Game type' => $status['gametype'],
        'Game port' => $status['port'],
    ];
    foreach ($status['extra'] as $name => $value) {
        $rows[ucfirst(str_replace('_', ' ', cleanText((string) $name)))] = $value;
    }
    return array_filter($rows, 'strlen');
}

function html($text) {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

$cli = PHP_SAPI === 'cli';
// On the command line: php minecraft-query.php [host] [port]
$host = $cli && isset($argv[1]) ? $argv[1] : SERVER_HOST;
$port = $cli && isset($argv[2]) ? (int) $argv[2] : SERVER_PORT;

$status = null;
$error = '';
try {
    $status = queryMinecraft($host, $port);
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}
// Only the server set above is tracked.
$state = $host === SERVER_HOST && $port === SERVER_PORT ? trackServer($status) : null;
$lastSeen = $status === null && $state && $state['seen'] ? 'Last seen online ' . duration(time() - $state['seen']) . ' ago.' : '';

if ($cli) {
    if ($status === null) {
        fwrite(STDERR, rtrim("$error $lastSeen") . "\n");
        exit(1);
    }
    echo $status['motd'] . "\n\n";
    foreach (describe($status, $state) + ['Server address' => $status['ip']] as $label => $value) {
        echo str_pad("$label:", 19) . "$value\n";
    }
    foreach (['Plugins' => $status['plugins'], 'Online now' => $status['players']] as $label => $names) {
        echo $names ? "\n$label:\n  " . implode("\n  ", $names) . "\n" : '';
    }
    exit;
}

if ($status === null) {
    error_log("minecraft-query: $error");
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
        <p>The server did not answer. <?= html($lastSeen) ?></p>
    <?php else: ?>
        <p><strong>Online</strong></p>
        <p class="motd"><?= html($status['motd']) ?></p>
        <table>
            <?php foreach (describe($status, $state) as $label => $value): ?>
                <tr><th><?= html($label) ?></th><td><?= html($value) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php foreach (['Online now' => $status['players'], 'Plugins' => SHOW_PLUGINS ? $status['plugins'] : []] as $label => $names): ?>
            <?php if ($names): ?>
                <h2><?= $label ?></h2>
                <ul>
                    <?php foreach ($names as $name): ?>
                        <li><?= html($name) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endforeach; ?>
    <?php endif; ?>
</body>
</html>
