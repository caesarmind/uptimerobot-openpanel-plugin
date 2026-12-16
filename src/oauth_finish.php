// second half of "Connect with UptimeRobot": swaps the code UptimeRobot sent back for tokens
// argv: code, state
$code = $argv[1] ?? '';
$state = $argv[2] ?? '';
ur_secret($code);
ur_lock();
$cfg = ur_load();
if (ur_connected($cfg)) {
    ur_out(['connected' => true, 'email' => $cfg['email'] ?? '']); // a reload of the return page
}
$p = $cfg['pending'] ?? [];
if (empty($p['state']) || !is_string($state) || !hash_equals((string) $p['state'], $state)) {
    ur_fail('This sign-in link is not the one this page started. Click Connect with UptimeRobot again.');
}
if (time() - (int) ($p['created'] ?? 0) > 900) {
    ur_fail('The sign-in took too long. Click Connect with UptimeRobot again.');
}

[$status, $t] = ur_form(UR_OAUTH . 'token', [
    'grant_type' => 'authorization_code',
    'code' => $code,
    'redirect_uri' => $p['redirect_uri'],
    'client_id' => $p['client_id'],
    'client_secret' => $p['client_secret'],
    'code_verifier' => $p['verifier'],
    'resource' => UR_MCP,
]);
if (empty($t['access_token']) || empty($t['refresh_token'])) {
    unset($cfg['pending']['state'], $cfg['pending']['verifier']);
    ur_save($cfg);
    ur_fail('UptimeRobot did not finish the sign-in (' . ($t['error_description'] ?? $t['error'] ?? 'HTTP ' . $status) . '). Click Connect with UptimeRobot again.');
}
ur_secret($t['access_token']);
ur_secret($t['refresh_token']);
$cfg['auth'] = 'oauth';
$cfg['oauth'] = [
    'client_id' => $p['client_id'],
    'client_secret' => $p['client_secret'],
    'access_token' => $t['access_token'],
    'refresh_token' => $t['refresh_token'],
    'expires_at' => time() + (int) ($t['expires_in'] ?? 3600),
];
unset($cfg['pending']);
ur_save($cfg);

// creating and deleting monitors needs "Full access" on the consent screen
// the token answer names the scope it was given; the account says the same when it can be read
$scope = ' ' . (string) ($t['scope'] ?? '') . ' ';
$readonly = strpos($scope, ' mcp:read ') !== false && strpos($scope, ' mcp:full ') === false;
[$u, $err] = ur_mcp($cfg, 'get-user', []);
$level = $u['account']['accessLevel'] ?? 'full';
if ($readonly || ($err === null && $level !== 'full')) {
    ur_revoke($cfg);
    ur_forget_config();
    ur_fail('You picked Read-only on the UptimeRobot screen. Connect again and choose Full access, it is needed to create and delete monitors.');
}
$cfg['email'] = (string) ($u['email'] ?? '');
ur_save($cfg);
ur_out(['connected' => true, 'email' => $cfg['email']]);
