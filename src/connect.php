// checks the key with UptimeRobot and saves it only if it can create and delete monitors
// argv: api_key
$key = trim($argv[1] ?? '');
if (!preg_match(UR_KEY_RE, $key)) {
    ur_fail('That does not look like an UptimeRobot API key.');
}
$GLOBALS['ur_key'] = $key;
if (ur_load()) {
    ur_fail('An UptimeRobot account is already connected. Disconnect it first.');
}

// monitor-specific keys can't read the account, so they stop here
[$data, $err] = ur_call('getAccountDetails', [], $key);
if ($err !== null) {
    ur_fail('UptimeRobot did not accept this key: ' . $err);
}

// a read-only key reads the account fine, so try a change that can't do anything: editing monitor 0, which doesn't exist.
// UptimeRobot answers 003-001 (read-only key) or 000-006 (not allowed) before it looks for the monitor.
[$status, $body] = ur_call3('PATCH', 'monitors/0', $key, new stdClass());
$code = (string) ($body['code'] ?? '');
if ($code === '003-001' || $code === '000-006') {
    ur_fail('This is a read-only API key. Use the Main API key, it is needed to create and delete monitors.');
}

$a = (array) ($data['account'] ?? []);
ur_lock();
if (ur_load()) {
    ur_fail('An UptimeRobot account is already connected. Disconnect it first.');
}
ur_save(['api_key' => $key, 'email' => (string) ($a['email'] ?? ''), 'monitors' => []]);
ur_out(['connected' => true, 'email' => (string) ($a['email'] ?? '')]);
