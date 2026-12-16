// first half of "Connect with UptimeRobot": registers this panel as an OAuth client and returns the sign-in URL
// argv: redirect_uri (this page's own URL, UptimeRobot sends the user back to it with a code)
$redirect = $argv[1] ?? '';
if (!preg_match('#^https?://[A-Za-z0-9.-]{1,253}(:[0-9]{1,5})?/plugins/uptimerobot$#', $redirect)) {
    ur_fail('Invalid return address.');
}
ur_lock();
$cfg = ur_load() ?? ['monitors' => []];
if (ur_connected($cfg)) {
    ur_fail('An UptimeRobot account is already connected. Disconnect it first.');
}

// one client per return address, registered again only when the panel's address changed
$p = $cfg['pending'] ?? [];
if (($p['redirect_uri'] ?? '') !== $redirect || empty($p['client_id']) || empty($p['client_secret'])) {
    [$status, $reg] = ur_http('POST', UR_OAUTH . 'register', ['Content-Type: application/json', 'Accept: application/json'], json_encode([
        'client_name' => 'OpenPanel Monitoring',
        'redirect_uris' => [$redirect],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'client_secret_post',
        'scope' => 'mcp:full',
    ]));
    $reg = json_decode($reg, true);
    if (!is_array($reg) || empty($reg['client_id']) || empty($reg['client_secret'])) {
        ur_fail('UptimeRobot did not accept this panel as an app (HTTP ' . $status . '). Use an API key instead.');
    }
    ur_secret($reg['client_secret']);
    $p = ['client_id' => (string) $reg['client_id'], 'client_secret' => (string) $reg['client_secret'], 'redirect_uri' => $redirect];
}
$b64 = fn($bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
$p['state'] = $b64(random_bytes(24));
$p['verifier'] = $b64(random_bytes(48));
$p['created'] = time();
$cfg['pending'] = $p;
ur_save($cfg);

ur_out(['url' => UR_OAUTH . 'authorize?' . http_build_query([
    'response_type' => 'code',
    'client_id' => $p['client_id'],
    'redirect_uri' => $redirect,
    'scope' => 'mcp:full',
    'state' => $p['state'],
    'code_challenge' => $b64(hash('sha256', $p['verifier'], true)),
    'code_challenge_method' => 'S256',
    'resource' => UR_MCP,
], '', '&', PHP_QUERY_RFC3986)]);
