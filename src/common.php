// shared by every action, tools/build.py puts it in front of each one
// runs as php -r in the user's PHP container, $argv holds the params from actions.json in order
//
// Every action prints one JSON object and exits 0, errors included ({"ok": false, "error": "..."}).
// When an action exits non-zero the panel logs its whole command line, and connect has the API key on it
// (oauth_finish the sign-in code).
//
// Two ways in: "Connect with UptimeRobot" (OAuth, the monitors are then managed through UptimeRobot's
// MCP server, the only place their OAuth tokens work) or an API key (API v2).

const UR_DIR = '/var/www/html/.uptimerobot';
const UR_FILE = UR_DIR . '/config.json';
const UR_LOCK = UR_DIR . '/.lock';
const UR_API = 'https://api.uptimerobot.com/v2/';
const UR_API3 = 'https://api.uptimerobot.com/v3/';
const UR_OAUTH = 'https://mcp.uptimerobot.com/mcp/oauth/';
const UR_MCP = 'https://mcp.uptimerobot.com/mcp';
const UR_UA = 'OpenPanel-UptimeRobot-Plugin';
const UR_LIMITED = 'UptimeRobot is limiting requests from this account. Wait a minute and try again.';
const UR_TIMEOUT = 15;
const UR_DOMAIN_RE = '/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/';
const UR_KEY_RE = '/^[A-Za-z0-9_-]{10,128}$/';
const UR_STATUS = ['PAUSED' => 0, 'STARTED' => 1, 'UP' => 2, 'LOOKS_DOWN' => 8, 'DOWN' => 9];

// notices and deprecations would land in the output and break the JSON
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL);
$GLOBALS['ur_done'] = false;
$GLOBALS['ur_secrets'] = [];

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

// keys, tokens and codes never leave this process, not even inside an error message
function ur_secret($s) {
    if (is_string($s) && strlen($s) >= 8) {
        $GLOBALS['ur_secrets'][] = $s;
    }
}

function ur_redact($text) {
    $text = (string) $text;
    foreach ($GLOBALS['ur_secrets'] as $s) {
        $text = str_replace($s, '[secret]', $text);
    }
    return $text;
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
//
// {"auth": "oauth" or "key", "api_key": "...", "oauth": {client_id, client_secret, access_token, refresh_token, expires_at},
//  "pending": {state, verifier, redirect_uri, client_id, client_secret, created}, "email": "...", "monitors": {"example.com": {...}}}

function ur_check_paths() {
    foreach ([UR_DIR, UR_FILE, UR_LOCK] as $p) {
        if (is_link($p)) {
            ur_fail('Refusing to use ' . $p . ': it is a symlink.');
        }
    }
}

function ur_connected($cfg) {
    if (!$cfg) {
        return false;
    }
    if (($cfg['auth'] ?? '') === 'oauth') {
        return is_string($cfg['oauth']['refresh_token'] ?? null) && $cfg['oauth']['refresh_token'] !== '';
    }
    return ($cfg['auth'] ?? '') === 'key' && is_string($cfg['api_key'] ?? null) && preg_match(UR_KEY_RE, $cfg['api_key']);
}

// the saved config, null when there is none
function ur_load() {
    ur_check_paths();
    if (!is_file(UR_FILE)) {
        return null;
    }
    $cfg = json_decode((string) file_get_contents(UR_FILE), true);
    if (!is_array($cfg)) {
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
    $born = [];
    foreach ((array) ($cfg['born'] ?? []) as $id => $t) {
        if (is_numeric($id) && is_numeric($t)) {
            $born[(int) $id] = (int) $t;
        }
    }
    $cfg['born'] = $born;
    if (!is_array($cfg['incidents'] ?? null)) {
        unset($cfg['incidents']);
    }
    $unfinished = [];
    foreach ((array) ($cfg['unfinished'] ?? []) as $domain => $set) {
        if (is_string($domain) && preg_match(UR_DOMAIN_RE, $domain) && is_array($set) && is_string($set['url'] ?? null) && preg_match('#^https?://#i', $set['url'])) {
            $unfinished[$domain] = $set;
        }
    }
    $cfg['unfinished'] = $unfinished;
    foreach ([$cfg['api_key'] ?? '', $cfg['oauth']['access_token'] ?? '', $cfg['oauth']['refresh_token'] ?? '',
              $cfg['oauth']['client_secret'] ?? '', $cfg['pending']['client_secret'] ?? '', $cfg['pending']['verifier'] ?? ''] as $s) {
        ur_secret($s);
    }
    return $cfg;
}

function ur_need() {
    $cfg = ur_load();
    if (!ur_connected($cfg)) {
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

// one action at a time: they read, change and write the same file, and an OAuth refresh token works only once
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
    $out = [];
    // born: monitor id -> creation time; incidents: the last downtime list and when it was read;
    // unfinished: domain -> the settings of a monitor Reset deleted and could not make again
    foreach (['auth', 'api_key', 'oauth', 'pending', 'email', 'born', 'incidents', 'unfinished'] as $k) {
        if (isset($cfg[$k]) && $cfg[$k] !== '' && $cfg[$k] !== []) {
            $out[$k] = $cfg[$k];
        }
    }
    $monitors = $cfg['monitors'] ?? [];
    ksort($monitors);
    $out['monitors'] = (object) $monitors;
    $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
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

// ---- HTTP ----

// one HTTPS request, returns [http status, body] or fails with a message that never holds a secret
function ur_http($method, $url, $headers, $body) {
    $headers[] = 'User-Agent: ' . UR_UA; // UptimeRobot's Cloudflare refuses requests without one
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
        if ($resp === false && !empty($GLOBALS['ur_soft'])) {
            return [0, ''];
        }
        if ($resp === false) {
            ur_fail('Could not reach UptimeRobot: ' . curl_error($ch));
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $resp];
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
    if ($resp === false && !empty($GLOBALS['ur_soft'])) {
        return [0, ''];
    }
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

function ur_form($url, $fields) {
    [$status, $resp] = ur_http('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query($fields));
    $data = json_decode($resp, true);
    return [$status, is_array($data) ? $data : []];
}

// ---- API key: API v2 ----

// returns [data, error]; error is null when stat is ok
function ur_call($method, $fields, $key) {
    ur_secret($key);
    $body = http_build_query(array_merge(['api_key' => $key, 'format' => 'json'], $fields));
    [$status, $resp] = ur_http('POST', UR_API . $method, [
        'Content-Type: application/x-www-form-urlencoded',
        'Accept: application/json',
        'Cache-Control: no-cache',
    ], $body);
    if ($status === 429) {
        return [null, UR_LIMITED];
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
    ur_secret($key);
    $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    [$status, $resp] = ur_http($method, UR_API3 . $path, $headers, $json === null ? null : json_encode($json));
    $data = json_decode($resp, true);
    return [$status, is_array($data) ? $data : []];
}

// ---- OAuth ----

// a fresh access token, refreshed (and saved) when it runs out; the caller holds the lock
function ur_token(&$cfg, $force = false) {
    $o = $cfg['oauth'];
    if (!$force && ($o['expires_at'] ?? 0) > time() + 60 && ($o['access_token'] ?? '') !== '') {
        return $o['access_token'];
    }
    [$status, $t] = ur_form(UR_OAUTH . 'token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $o['refresh_token'],
        'client_id' => $o['client_id'],
        'client_secret' => $o['client_secret'],
    ]);
    if (empty($t['access_token'])) {
        if (($t['error'] ?? '') === 'invalid_grant') {
            ur_fail('UptimeRobot ended this connection (the password was changed or access was removed). Disconnect and connect again.');
        }
        ur_fail('Could not renew the UptimeRobot sign-in (HTTP ' . $status . '). Try again in a minute.');
    }
    ur_secret($t['access_token']);
    ur_secret($t['refresh_token'] ?? '');
    // refresh tokens work once: the new one has to be saved before anything else can fail
    $cfg['oauth']['access_token'] = $t['access_token'];
    $cfg['oauth']['refresh_token'] = $t['refresh_token'] ?? $o['refresh_token'];
    $cfg['oauth']['expires_at'] = time() + (int) ($t['expires_in'] ?? 3600);
    ur_save($cfg);
    return $t['access_token'];
}

// calls a tool on UptimeRobot's MCP server, returns [result, error]
function ur_mcp(&$cfg, $tool, $args, $retried = false) {
    $token = ur_token($cfg);
    $msg = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]];
    [$status, $resp] = ur_http('POST', UR_MCP, [
        'Content-Type: application/json',
        'Accept: application/json, text/event-stream',
        'MCP-Protocol-Version: 2025-06-18',
        'Authorization: Bearer ' . $token,
    ], json_encode($msg));
    if ($status === 401 && !$retried) {
        ur_token($cfg, true);
        return ur_mcp($cfg, $tool, $args, true);
    }
    if ($status === 429) {
        return [null, UR_LIMITED];
    }
    // the answer is plain JSON or a server-sent event with the JSON on a data: line
    $data = json_decode($resp, true);
    if (!is_array($data)) {
        foreach (preg_split('/\r?\n/', $resp) as $line) {
            if (strncmp($line, 'data:', 5) === 0) {
                $d = json_decode(trim(substr($line, 5)), true);
                if (is_array($d) && isset($d['jsonrpc'])) {
                    $data = $d;
                }
            }
        }
    }
    if (!is_array($data)) {
        return [null, 'UptimeRobot sent an unexpected answer (HTTP ' . $status . ').'];
    }
    if (isset($data['error'])) {
        return [null, ur_redact($data['error']['message'] ?? 'UptimeRobot refused the request.')];
    }
    $r = $data['result'] ?? [];
    $text = '';
    foreach ((array) ($r['content'] ?? []) as $c) {
        if (($c['type'] ?? '') === 'text') {
            $text .= $c['text'];
        }
    }
    if (!empty($r['isError'])) {
        if (stripos($text, 'rate limit') !== false) {
            return [null, UR_LIMITED];
        }
        // the tool errors are written for chat: drop the markdown
        $text = trim(preg_replace('/[*_`#]+|\x{26A0}\x{FE0F}?/u', '', $text));
        return [null, ur_redact($text !== '' ? $text : 'UptimeRobot refused the request.')];
    }
    $out = $r['structuredContent'] ?? json_decode($text, true);
    return [is_array($out) ? $out : [], null];
}

// ---- one interface for both ways in ----

// bars from v2 logs: type 1 is a down log, its duration in seconds (an open one has the time so far)
function ur_v2_bars($m) {
    $now = time();
    $down = [];
    foreach ((array) $m['logs'] as $l) {
        if ((int) ($l['type'] ?? 0) === 1 && isset($l['datetime'])) {
            $down[] = [(int) $l['datetime'], (int) $l['datetime'] + max(60, (int) ($l['duration'] ?? 0))];
        }
    }
    if (in_array((int) ($m['status'] ?? 0), [8, 9], true)) {
        $down[] = [$now - 60, $now];
    }
    return ur_bars($down, (int) ($m['create_datetime'] ?? 0), $now);
}

function ur_norm_v2($m) {
    $ratios = array_pad(explode('-', (string) ($m['custom_uptime_ratio'] ?? '')), 3, '');
    $num = fn($v) => is_numeric($v) ? (float) $v : null;
    return [
        'id' => (int) $m['id'],
        'url' => (string) ($m['url'] ?? ''),
        'name' => (string) ($m['friendly_name'] ?? ''),
        'status' => (int) ($m['status'] ?? 1),
        'uptime' => ['day' => $num($ratios[0]), 'week' => $num($ratios[1]), 'month' => $num($ratios[2]), 'all' => $num($m['all_time_uptime_ratio'] ?? null),
            'bars' => isset($m['logs']) ? ur_v2_bars($m) : null],
        'since' => '',
    ];
}

function ur_norm_mcp($m) {
    return [
        'id' => (int) $m['id'],
        'url' => (string) ($m['url'] ?? ''),
        'name' => (string) ($m['name'] ?? $m['friendlyName'] ?? ''),
        'status' => UR_STATUS[strtoupper((string) ($m['status'] ?? ''))] ?? 1,
        'uptime' => null, // the MCP server has no per-monitor uptime ratios
        'since' => (string) ($m['currentStateDuration'] ?? ''),
    ];
}

// [email, monitor limit, monitors used, error]
function ur_account(&$cfg) {
    if ($cfg['auth'] === 'oauth') {
        [$u, $err] = ur_mcp($cfg, 'get-user', []);
        if ($err !== null) {
            return [null, 0, 0, $err];
        }
        return [(string) ($u['email'] ?? ''), (int) ($u['monitorLimit'] ?? 0), (int) ($u['monitorsCount'] ?? 0), null];
    }
    [$data, $err] = ur_call('getAccountDetails', [], $cfg['api_key']);
    if ($err !== null) {
        return [null, 0, 0, $err];
    }
    $a = (array) ($data['account'] ?? []);
    return [(string) ($a['email'] ?? ''), (int) ($a['monitor_limit'] ?? 0),
        (int) ($a['up_monitors'] ?? 0) + (int) ($a['down_monitors'] ?? 0) + (int) ($a['paused_monitors'] ?? 0), null];
}

// our monitors as UptimeRobot has them, keyed by id: [found, error]; found is complete only when error is null
function ur_fetch(&$cfg, $ids) {
    $ids = array_values(array_unique($ids));
    $found = [];
    if (!$ids) {
        return [$found, null];
    }
    if ($cfg['auth'] === 'oauth') {
        // list-monitors can't filter by id, so walk every page (100 a page, stop after 2000 monitors)
        $want = array_flip($ids);
        $cursor = null;
        for ($page = 0; $page < 20; $page++) {
            [$r, $err] = ur_mcp($cfg, 'list-monitors', $cursor === null ? ['limit' => 100] : ['limit' => 100, 'cursor' => $cursor]);
            if ($err !== null) {
                return [null, $err];
            }
            foreach ((array) ($r['monitors'] ?? []) as $m) {
                if (isset($m['id'], $want[(int) $m['id']])) {
                    $found[(int) $m['id']] = ur_norm_mcp($m);
                }
            }
            if (empty($r['hasMore'])) {
                return [$found, null];
            }
            if (!is_numeric($r['nextCursor'] ?? null)) {
                return [null, 'UptimeRobot did not say how to load the rest of your monitors.'];
            }
            $cursor = (int) $r['nextCursor'];
        }
        return [null, 'This UptimeRobot account has too many monitors to list.'];
    }
    foreach (array_chunk($ids, 50) as $chunk) {
        [$data, $err] = ur_call('getMonitors', [
            'monitors' => implode('-', $chunk),
            'custom_uptime_ratios' => '1-7-30',
            'all_time_uptime_ratio' => '1',
            'limit' => '50',
        ], $cfg['api_key']);
        if ($err !== null) {
            return [null, $err];
        }
        foreach ((array) ($data['monitors'] ?? []) as $m) {
            if (isset($m['id'])) {
                $found[(int) $m['id']] = ur_norm_v2($m);
            }
        }
    }
    return [$found, null];
}

// every monitor on the account, normalized: [list, error]
function ur_fetch_all(&$cfg) {
    $all = [];
    if ($cfg['auth'] === 'oauth') {
        $cursor = null;
        for ($page = 0; $page < 20; $page++) {
            [$r, $err] = ur_mcp($cfg, 'list-monitors', $cursor === null ? ['limit' => 100] : ['limit' => 100, 'cursor' => $cursor]);
            if ($err !== null) {
                return [null, $err];
            }
            foreach ((array) ($r['monitors'] ?? []) as $m) {
                if (isset($m['id'])) {
                    $all[] = ur_norm_mcp($m);
                }
            }
            if (empty($r['hasMore'])) {
                return [$all, null];
            }
            if (!is_numeric($r['nextCursor'] ?? null)) {
                return [null, 'UptimeRobot did not say how to load the rest of your monitors.'];
            }
            $cursor = (int) $r['nextCursor'];
        }
        return [null, 'This UptimeRobot account has too many monitors to list.'];
    }
    for ($offset = 0; $offset < 2000; $offset += 50) {
        [$data, $err] = ur_call('getMonitors', [
            'custom_uptime_ratios' => '1-7-30',
            'all_time_uptime_ratio' => '1',
            'logs' => '1',
            'logs_start_date' => (string) (time() - 86400 - 3600),
            'logs_end_date' => (string) time(),
            'offset' => (string) $offset,
            'limit' => '50',
        ], $cfg['api_key']);
        if ($err !== null) {
            return [null, $err];
        }
        $got = array_filter((array) ($data['monitors'] ?? []), fn($m) => isset($m['id']));
        foreach ($got as $m) {
            $all[] = ur_norm_v2($m);
        }
        if (count($got) < 50 || $offset + 50 >= (int) ($data['pagination']['total'] ?? 0)) {
            return [$all, null];
        }
    }
    return [null, 'This UptimeRobot account has too many monitors to list.'];
}

// the host a monitor watches, lowercase and without www., to match it to a domain
function ur_host($url) {
    $h = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
    return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
}

// monitors whose URL or name contains the domain: [list, error]
function ur_search(&$cfg, $domain) {
    if ($cfg['auth'] === 'oauth') {
        [$r, $err] = ur_mcp($cfg, 'list-monitors', ['url' => $domain, 'limit' => 100]);
        return $err !== null ? [null, $err] : [array_map('ur_norm_mcp', array_filter((array) ($r['monitors'] ?? []), fn($m) => isset($m['id']))), null];
    }
    [$data, $err] = ur_call('getMonitors', ['search' => $domain, 'limit' => '50'], $cfg['api_key']);
    return $err !== null ? [null, $err] : [array_map('ur_norm_v2', array_filter((array) ($data['monitors'] ?? []), fn($m) => isset($m['id']))), null];
}

// ids of the account's active alert contacts: [ids, error]
// a monitor made on the dashboard notifies them by default; over the API nobody is notified
// unless the contacts are named, so the plugin names all active ones
function ur_contacts(&$cfg) {
    $ids = [];
    if ($cfg['auth'] === 'oauth') {
        [$r, $err] = ur_mcp($cfg, 'list-alert-contacts', ['limit' => 100]);
        if ($err !== null) {
            return [null, $err];
        }
        foreach ((array) ($r['alertContacts'] ?? []) as $c) {
            if (isset($c['id']) && strcasecmp((string) ($c['status'] ?? ''), 'Active') === 0) {
                $ids[] = (string) $c['id'];
            }
        }
        return [$ids, null];
    }
    [$data, $err] = ur_call('getAlertContacts', [], $cfg['api_key']);
    if ($err !== null) {
        return [null, $err];
    }
    foreach ((array) ($data['alert_contacts'] ?? []) as $c) {
        if (isset($c['id']) && (int) ($c['status'] ?? 0) === 2) {
            $ids[] = (string) $c['id'];
        }
    }
    return [$ids, null];
}

// the settings Reset copies to the new monitor: [settings, error]
// type, url, name, interval, timeout, the keyword fields and, with the sign-in, the method (GET or HEAD),
// redirects, SSL check, accepted status codes, tags and the expiry reminders.
// 'blocked' is set when the monitor has something that can't be read back (header values, a request body):
// such a monitor is not reset here.
function ur_settings(&$cfg, $id) {
    if ($cfg['auth'] === 'oauth') {
        [$d, $err] = ur_mcp($cfg, 'get-monitor-details', ['monitorId' => (int) $id]);
        if ($err !== null) {
            return [null, $err];
        }
        $method = strtoupper((string) ($d['httpMethodType'] ?? ''));
        $blocked = null;
        if (!empty($d['customHttpHeaderNames'])) {
            $blocked = 'This monitor sends custom HTTP headers, and their values can not be read back.';
        } elseif (!in_array(strtoupper((string) ($d['authType'] ?? 'NONE')), ['', 'NONE'], true)) {
            $blocked = 'This monitor signs in to the site, and its login can not be read back.';
        } elseif ($method !== '' && $method !== 'GET' && $method !== 'HEAD') {
            $blocked = 'This monitor sends a ' . $method . ' request, and its body can not be read back.';
        }
        $tags = [];
        foreach ((array) ($d['tags'] ?? []) as $t) {
            $t = is_array($t) ? ($t['name'] ?? '') : $t;
            if (is_string($t) && $t !== '') {
                $tags[] = $t;
            }
        }
        return [[
            'type' => strtoupper((string) ($d['type'] ?? '')),
            'url' => (string) ($d['url'] ?? ''),
            'name' => (string) ($d['name'] ?? ''),
            'interval' => (int) ($d['interval'] ?? 0),
            'timeout' => (int) ($d['timeout'] ?? 0),
            'keywordType' => (string) ($d['keywordType'] ?? ''),
            'keywordValue' => (string) ($d['keywordValue'] ?? ''),
            'keywordCaseType' => (int) ($d['keywordCaseType'] ?? 0),
            'method' => $method,
            'follow' => isset($d['followRedirections']) ? (bool) $d['followRedirections'] : null,
            'ssl' => isset($d['checkSSLErrors']) ? (bool) $d['checkSSLErrors'] : null,
            'codes' => array_values(array_filter((array) ($d['successHttpResponseCodes'] ?? []), 'is_string')),
            'tags' => $tags,
            'sslReminder' => !empty($d['sslExpirationReminder']),
            'domainReminder' => !empty($d['domainExpirationReminder']),
            'blocked' => $blocked,
        ], null];
    }
    [$data, $err] = ur_call('getMonitors', ['monitors' => (string) (int) $id, 'timeout' => '1', 'http_request_details' => 'true', 'custom_http_headers' => '1'], $cfg['api_key']);
    if ($err !== null) {
        return [null, $err];
    }
    $m = $data['monitors'][0] ?? null;
    if (!$m) {
        return [null, 'The monitor is not in UptimeRobot anymore.'];
    }
    $blocked = null;
    if (!empty($m['custom_http_headers'])) {
        $blocked = 'This monitor sends custom HTTP headers, which are not copied.';
    } elseif ((string) ($m['http_username'] ?? '') !== '') {
        $blocked = 'This monitor signs in with a username and password, which can not be read back.';
    } elseif ((int) ($m['http_method'] ?? 0) > 2) {
        $blocked = 'This monitor sends a request with a body, which is not copied.';
    }
    return [[
        'type' => ['1' => 'HTTP', '2' => 'KEYWORD'][(string) ($m['type'] ?? '')] ?? 'OTHER',
        'url' => (string) ($m['url'] ?? ''),
        'name' => (string) ($m['friendly_name'] ?? ''),
        'interval' => (int) ($m['interval'] ?? 0),
        'timeout' => (int) ($m['timeout'] ?? 0),
        'keywordType' => ['1' => 'ALERT_EXISTS', '2' => 'ALERT_NOT_EXISTS'][(string) ($m['keyword_type'] ?? '')] ?? '',
        'keywordValue' => (string) ($m['keyword_value'] ?? ''),
        'keywordCaseType' => (int) ($m['keyword_case_type'] ?? 0),
        'blocked' => $blocked,
    ], null];
}

// [new monitor id, error]; $set as from ur_settings, or just url and name for a plain HTTP monitor
// without an interval the account's default applies; every active alert contact is notified
// $basic leaves out the extra settings (method, redirects, SSL check, status codes, tags, reminders),
// for a second try when UptimeRobot refuses them on this plan
function ur_create(&$cfg, $set, $contacts = null, $basic = false) {
    if ($contacts === null) {
        [$contacts, $err] = ur_contacts($cfg);
        if ($err !== null) {
            return [0, 'Could not read your alert contacts: ' . $err];
        }
    }
    $type = ($set['type'] ?? 'HTTP') === 'KEYWORD' ? 'KEYWORD' : 'HTTP';
    $interval = (int) ($set['interval'] ?? 0);
    $timeout = (int) ($set['timeout'] ?? 0);
    if ($cfg['auth'] === 'oauth') {
        $args = ['friendlyName' => $set['name'], 'type' => $type, 'url' => $set['url']];
        if ($interval > 0) {
            $args['interval'] = $interval;
        }
        if ($timeout >= 1 && $timeout <= 60) {
            $args['timeout'] = $timeout;
        }
        if ($type === 'KEYWORD') {
            $args['keywordType'] = ($set['keywordType'] ?? '') === 'ALERT_EXISTS' ? 'ALERT_EXISTS' : 'ALERT_NOT_EXISTS';
            $args['keywordValue'] = (string) ($set['keywordValue'] ?? '');
            $args['keywordCaseType'] = !empty($set['keywordCaseType']) ? 1 : 0;
        }
        if (!$basic) {
            if (in_array($set['method'] ?? '', ['GET', 'HEAD'], true)) {
                $args['httpMethodType'] = $set['method'];
            }
            if (isset($set['follow'])) {
                $args['followRedirections'] = (bool) $set['follow'];
            }
            if (isset($set['ssl'])) {
                $args['checkSSLErrors'] = (bool) $set['ssl'];
            }
            if (!empty($set['codes']) && is_array($set['codes'])) {
                $args['successHttpResponseCodes'] = array_values(array_filter($set['codes'], 'is_string'));
            }
            if (!empty($set['tags']) && is_array($set['tags'])) {
                $args['tagNames'] = array_values(array_filter($set['tags'], 'is_string'));
            }
            if (!empty($set['sslReminder'])) {
                $args['sslExpirationReminder'] = true;
            }
            if (!empty($set['domainReminder'])) {
                $args['domainExpirationReminder'] = true;
            }
        }
        if ($contacts) {
            $args['assignedAlertContacts'] = array_map(fn($c) => ['alertContactId' => $c, 'threshold' => 0, 'recurrence' => 0], $contacts);
        }
        [$r, $err] = ur_mcp($cfg, 'create-monitor', $args);
        if ($err !== null) {
            return [0, $err];
        }
        return [(int) ($r['id'] ?? $r['monitor']['id'] ?? 0), null];
    }
    $args = ['type' => $type === 'KEYWORD' ? '2' : '1', 'url' => $set['url'], 'friendly_name' => $set['name']];
    if ($interval > 0) {
        $args['interval'] = (string) $interval;
    }
    if ($timeout >= 1 && $timeout <= 60) {
        $args['timeout'] = (string) $timeout;
    }
    if ($type === 'KEYWORD') {
        $args['keyword_type'] = ($set['keywordType'] ?? '') === 'ALERT_EXISTS' ? '1' : '2';
        $args['keyword_value'] = (string) ($set['keywordValue'] ?? '');
        $args['keyword_case_type'] = !empty($set['keywordCaseType']) ? '1' : '0';
    }
    if ($contacts) {
        $args['alert_contacts'] = implode('-', array_map(fn($c) => $c . '_0_0', $contacts));
    }
    [$data, $err] = ur_call('newMonitor', $args, $cfg['api_key']);
    return $err !== null ? [0, $err] : [(int) ($data['monitor']['id'] ?? 0), null];
}

// ur_create that waits out a rate limit (two waits of 20 seconds) and, when UptimeRobot refuses
// the extra settings, tries once more without them: [new id, error, true when the extras were left out]
function ur_create_patient(&$cfg, $set, $contacts) {
    if ($contacts === null) {
        [$contacts, $err] = ur_contacts($cfg);
        if ($err !== null) {
            return [0, 'Could not read your alert contacts: ' . $err, false];
        }
    }
    $basic = false;
    $waits = 0;
    while (true) {
        [$id, $err] = ur_create($cfg, $set, $contacts, $basic);
        if ($err === null && $id > 0) {
            return [$id, null, $basic];
        }
        if ($err === UR_LIMITED && $waits < 2) {
            $waits++;
            sleep(20);
            continue;
        }
        if ($err !== UR_LIMITED && !$basic && $cfg['auth'] === 'oauth') {
            $basic = true;
            continue;
        }
        return [0, $err ?? 'no monitor ID came back', $basic];
    }
}

// error or null
function ur_delete(&$cfg, $id) {
    if ($cfg['auth'] === 'oauth') {
        [, $err] = ur_mcp($cfg, 'delete-monitor', ['monitorId' => $id]);
        return $err;
    }
    [, $err] = ur_call('deleteMonitor', ['id' => (string) $id], $cfg['api_key']);
    return $err;
}

// the last 24 hours as 24 one-hour bars, oldest first, like the bars on the UptimeRobot dashboard:
// "n" no data (the monitor didn't exist yet), "d" down at some point in that hour, "u" up
// $down: list of [start, end] unix times; $born: creation time or 0 when not known
function ur_bars($down, $born, $now) {
    $bars = '';
    for ($i = 23; $i >= 0; $i--) {
        $to = $now - $i * 3600;
        $from = $to - 3600;
        if ($born && $to <= $born) {
            $bars .= 'n';
            continue;
        }
        $hit = false;
        foreach ($down as [$a, $b]) {
            if ($a < $to && $b > $from) {
                $hit = true;
                break;
            }
        }
        $bars .= $hit ? 'd' : 'u';
    }
    return $bars;
}

// "1d 2h 31m 45s" -> seconds
function ur_seconds($text) {
    $n = 0;
    preg_match_all('/([0-9]+)\s*([dhms])/', (string) $text, $mm, PREG_SET_ORDER);
    foreach ($mm as $x) {
        $n += (int) $x[1] * ['d' => 86400, 'h' => 3600, 'm' => 60, 's' => 1][$x[2]];
    }
    return $n;
}

// Uptime for 24 hours, 7 days and 30 days, for the sign-in, whose MCP server has no ratios.
// Worked out from the downtime incidents of the last 30 days, over the part of each window
// the monitor existed, as UptimeRobot does. A monitor whose creation date isn't known yet
// gets null (three dates are looked up per call, then kept). Changes $cfg; the caller saves.
// Returns monitor id -> ['day' => %, 'week' => %, 'month' => %, 'all' => null]
function ur_mcp_uptime(&$cfg, $ids) {
    $now = time();
    $inc = $cfg['incidents'] ?? null;
    if (!is_array($inc) || !isset($inc['at'], $inc['list']) || $now - (int) $inc['at'] > 60 || $inc['at'] > $now) {
        $list = [];
        $cursor = null;
        for ($page = 0; $page < 10; $page++) {
            $args = ['timeRange' => '30d', 'type' => 'Downtime', 'limit' => 100];
            if ($cursor !== null) {
                $args['cursor'] = $cursor;
            }
            [$r, $err] = ur_mcp($cfg, 'list-incidents', $args);
            if ($err !== null) {
                return [];
            }
            foreach ((array) ($r['incidents'] ?? []) as $i) {
                $start = strtotime((string) ($i['startedAt'] ?? ''));
                if (!isset($i['monitorId']) || !$start) {
                    continue;
                }
                // [monitor, start, seconds down, still going]
                $list[] = [(int) $i['monitorId'], $start, ur_seconds($i['duration'] ?? ''), strcasecmp((string) ($i['status'] ?? ''), 'Resolved') !== 0];
            }
            if (empty($r['hasMore']) || empty($r['nextCursor'])) {
                break;
            }
            $cursor = $r['nextCursor'];
        }
        $cfg['incidents'] = $inc = ['at' => $now, 'list' => $list];
    }

    $born = $cfg['born'] ?? [];
    $asked = 0;
    foreach ($ids as $id) {
        if (!isset($born[$id]) && $asked < 3) {
            $asked++;
            [$d, $err] = ur_mcp($cfg, 'get-monitor-details', ['monitorId' => (int) $id]);
            $t = $err === null ? strtotime((string) ($d['createDateTime'] ?? '')) : false;
            if ($t) {
                $born[$id] = $t;
            }
        }
    }
    $born = array_intersect_key($born, array_flip($ids)); // forget deleted monitors
    $cfg['born'] = $born;

    $out = [];
    foreach ($ids as $id) {
        if (!isset($born[$id])) {
            $out[$id] = null;
            continue;
        }
        $spans = [];
        foreach ($inc['list'] as [$mid, $start, $secs, $open]) {
            if ($mid === (int) $id) {
                $spans[] = [$start, $open ? $now : $start + $secs];
            }
        }
        $u = ['all' => null, 'bars' => ur_bars($spans, (int) $born[$id], $now)];
        foreach (['day' => 86400, 'week' => 604800, 'month' => 2592000] as $key => $len) {
            $from = max($now - $len, (int) $born[$id]);
            $span = $now - $from;
            if ($span < 60) {
                $u[$key] = null;
                continue;
            }
            $down = 0;
            foreach ($inc['list'] as [$mid, $start, $secs, $open]) {
                if ($mid !== (int) $id) {
                    continue;
                }
                $end = $open ? $now : $start + $secs;
                $down += max(0, min($end, $now) - max($start, $from));
            }
            $u[$key] = round(max(0, 100 * (1 - $down / $span)), 3);
        }
        $out[$id] = $u;
    }
    return $out;
}

function ur_dashboard($id) {
    return 'https://dashboard.uptimerobot.com/monitors/' . (int) $id;
}

function ur_same_url($a, $b) {
    return strcasecmp(rtrim((string) $a, '/'), rtrim((string) $b, '/')) === 0;
}

// ends an OAuth sign-in at UptimeRobot, true when both tokens were revoked
function ur_revoke($cfg) {
    $o = $cfg['oauth'] ?? [];
    $ok = true;
    $GLOBALS['ur_soft'] = true; // UptimeRobot being unreachable must not stop a disconnect
    foreach (['refresh_token', 'access_token'] as $kind) {
        if (!empty($o[$kind])) {
            [$status] = ur_form(UR_OAUTH . 'revoke', [
                'token' => $o[$kind],
                'token_type_hint' => $kind,
                'client_id' => $o['client_id'] ?? '',
                'client_secret' => $o['client_secret'] ?? '',
            ]);
            $ok = $ok && $status >= 200 && $status < 300;
        }
    }
    $GLOBALS['ur_soft'] = false;
    return $ok;
}
