// shared by every action, tools/build.py puts it in front of each one
// runs as php -r in the user's PHP container, $argv holds the params from actions.json in order
//
// Every action prints one JSON object and exits 0, errors included ({"ok": false, "error": "..."}).
// When an action exits non-zero the panel logs its whole command line, and connect has the API key on it.

const UR_DIR = '/var/www/html/.uptimerobot';
const UR_FILE = UR_DIR . '/config.json';
const UR_LOCK = UR_DIR . '/.lock';
const UR_API = 'https://api.uptimerobot.com/v2/';
const UR_API3 = 'https://api.uptimerobot.com/v3/';
const UR_TIMEOUT = 15;
const UR_DOMAIN_RE = '/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/';
const UR_KEY_RE = '/^[A-Za-z0-9_-]{10,128}$/';

// notices and deprecations would land in the output and break the JSON
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL);
$GLOBALS['ur_done'] = false;
$GLOBALS['ur_key'] = '';

// a fatal error still answers in JSON and exits 0
register_shutdown_function(function () {
    if (!$GLOBALS['ur_done']) {
        $GLOBALS['ur_done'] = true;
        echo json_encode(['ok' => false, 'error' => 'The action stopped with an internal PHP error.']), "\n";
        exit(0);
    }
});

function ur_out($data) {
    $GLOBALS['ur_done'] = true;
    echo json_encode(array_merge(['ok' => true], $data), JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

function ur_fail($msg) {
    ur_out(['ok' => false, 'error' => ur_redact($msg)]);
}

// the key never leaves this process, not even inside an error message
function ur_redact($text) {
    $key = $GLOBALS['ur_key'];
    return $key === '' ? (string) $text : str_replace($key, '[API key]', (string) $text);
}

function ur_domain($d) {
    if (!preg_match(UR_DOMAIN_RE, $d) || strpos($d, '..') !== false || strpos($d, '.') === false) {
        ur_fail('Invalid domain.');
    }
    return $d;
}

function ur_monitor_id($id) {
    if (!preg_match('/^[0-9]{1,15}$/', $id)) {
        ur_fail('Invalid monitor ID.');
    }
    return (int) $id;
}

// ---- config: /var/www/html/.uptimerobot/config.json, outside every document root ----

function ur_check_paths() {
    foreach ([UR_DIR, UR_FILE, UR_LOCK] as $p) {
        if (is_link($p)) {
            ur_fail('Refusing to use ' . $p . ': it is a symlink.');
        }
    }
}

// null when no key is saved
function ur_load() {
    ur_check_paths();
    if (!is_file(UR_FILE)) {
        return null;
    }
    $cfg = json_decode((string) file_get_contents(UR_FILE), true);
    if (!is_array($cfg) || !is_string($cfg['api_key'] ?? null) || !preg_match(UR_KEY_RE, $cfg['api_key'])) {
        ur_fail('The saved settings in ' . UR_FILE . ' are damaged. Disconnect and connect again.');
    }
    $monitors = [];
    foreach ((array) ($cfg['monitors'] ?? []) as $domain => $m) {
        if (is_string($domain) && preg_match(UR_DOMAIN_RE, $domain) && is_array($m) && isset($m['id']) && is_numeric($m['id'])) {
            $monitors[$domain] = [
                'id' => (int) $m['id'],
                'url' => (string) ($m['url'] ?? ''),
                'adopted' => !empty($m['adopted']),
                'created' => (string) ($m['created'] ?? ''),
            ];
        }
    }
    $cfg['monitors'] = $monitors;
    $GLOBALS['ur_key'] = $cfg['api_key'];
    return $cfg;
}

function ur_need() {
    $cfg = ur_load();
    if (!$cfg) {
        ur_fail('Connect your UptimeRobot account first.');
    }
    return $cfg;
}

function ur_mkdir() {
    ur_check_paths();
    if (!is_dir(UR_DIR) && !@mkdir(UR_DIR, 0700, true)) {
        ur_fail('Could not create ' . UR_DIR . '.');
    }
    @chmod(UR_DIR, 0700);
}

// one change at a time: enable, disable and list all read, change and write the same file
function ur_lock() {
    ur_mkdir();
    $fh = @fopen(UR_LOCK, 'c');
    if (!$fh || !flock($fh, LOCK_EX)) {
        ur_fail('Could not lock ' . UR_LOCK . '.');
    }
    @chmod(UR_LOCK, 0600);
    $GLOBALS['ur_lock'] = $fh;
}

// writes through a new temp file and rename, so it never follows a symlink and is never half written
function ur_save($cfg) {
    ur_mkdir();
    ksort($cfg['monitors']);
    $json = json_encode([
        'api_key' => $cfg['api_key'],
        'email' => $cfg['email'] ?? '',
        'monitors' => (object) $cfg['monitors'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    $tmp = UR_DIR . '/.config.json.' . getmypid() . '.tmp';
    $old = umask(077);
    $fh = @fopen($tmp, 'x');
    umask($old);
    if (!$fh || fwrite($fh, $json) !== strlen($json) || !fclose($fh) || !chmod($tmp, 0600) || !rename($tmp, UR_FILE)) {
        @unlink($tmp);
        ur_fail('Could not write ' . UR_FILE . '.');
    }
}

function ur_forget_config() {
    ur_check_paths();
    if (is_file(UR_FILE) && !@unlink(UR_FILE)) {
        ur_fail('Could not delete ' . UR_FILE . '.');
    }
    @unlink(UR_LOCK);
    @rmdir(UR_DIR);
}

// ---- UptimeRobot API ----

// one HTTPS request, returns [http status, body] or fails with a message that never holds the key
function ur_http($method, $url, $headers, $body) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => UR_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        if ($resp === false) {
            ur_fail('Could not reach UptimeRobot: ' . curl_error($ch));
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [$status, (string) $resp];
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body ?? '',
            'timeout' => UR_TIMEOUT,
            'ignore_errors' => true,
            'follow_location' => 0,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) {
        $e = error_get_last();
        ur_fail('Could not reach UptimeRobot' . ($e ? ': ' . preg_replace('/^.*?: /', '', $e['message']) : '.'));
    }
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+([0-9][0-9][0-9])#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, (string) $resp];
}

// API v2 call, returns [data, error]; error is null when stat is ok
function ur_call($method, $fields, $key) {
    $GLOBALS['ur_key'] = $key;
    $body = http_build_query(array_merge(['api_key' => $key, 'format' => 'json'], $fields));
    [$status, $resp] = ur_http('POST', UR_API . $method, [
        'Content-Type: application/x-www-form-urlencoded',
        'Accept: application/json',
        'Cache-Control: no-cache',
    ], $body);
    if ($status === 429) {
        return [null, 'UptimeRobot is limiting requests from this account. Wait a minute and try again.'];
    }
    $data = json_decode($resp, true);
    if (!is_array($data)) {
        return [null, 'UptimeRobot sent an unexpected answer (HTTP ' . $status . ').'];
    }
    if (($data['stat'] ?? '') !== 'ok') {
        $e = $data['error'] ?? [];
        $msg = is_array($e) ? ($e['message'] ?? $e['type'] ?? '') : (string) $e;
        return [$data, ur_redact($msg !== '' ? $msg : 'UptimeRobot refused the request (HTTP ' . $status . ').')];
    }
    return [$data, null];
}

// API v3 call with the key as bearer token, returns [http status, decoded body]
function ur_call3($method, $path, $key, $json = null) {
    $GLOBALS['ur_key'] = $key;
    $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    [$status, $resp] = ur_http($method, UR_API3 . $path, $headers, $json === null ? null : json_encode($json));
    $data = json_decode($resp, true);
    return [$status, is_array($data) ? $data : []];
}

// our monitors as UptimeRobot has them, keyed by id; null when the request failed
function ur_fetch($key, $ids) {
    $found = [];
    foreach (array_chunk(array_values(array_unique($ids)), 50) as $chunk) {
        [$data, $err] = ur_call('getMonitors', [
            'monitors' => implode('-', $chunk),
            'custom_uptime_ratios' => '1-7-30',
            'all_time_uptime_ratio' => '1',
            'limit' => '50',
        ], $key);
        if ($err !== null) {
            return [null, $err];
        }
        foreach ((array) ($data['monitors'] ?? []) as $m) {
            if (isset($m['id'])) {
                $found[(int) $m['id']] = $m;
            }
        }
    }
    return [$found, null];
}

function ur_dashboard($id) {
    return 'https://dashboard.uptimerobot.com/monitors/' . (int) $id;
}

function ur_same_url($a, $b) {
    return strcasecmp(rtrim((string) $a, '/'), rtrim((string) $b, '/')) === 0;
}
