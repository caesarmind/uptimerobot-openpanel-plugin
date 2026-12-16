// creates an HTTP(S) monitor for a domain, or adopts one that already watches the same URL
// argv: domain, scheme
$domain = ur_domain($argv[1] ?? '');
$scheme = $argv[2] ?? '';
if ($scheme !== 'https' && $scheme !== 'http') {
    ur_fail('Pick http or https.');
}
$url = $scheme . '://' . $domain;

ur_lock();
$cfg = ur_need();
if (isset($cfg['monitors'][$domain])) {
    ur_out(['domain' => $domain, 'id' => $cfg['monitors'][$domain]['id'], 'adopted' => $cfg['monitors'][$domain]['adopted']]);
}

// a monitor for this URL may exist already, made on the dashboard or before a disconnect
[$data, $err] = ur_call('getMonitors', ['search' => $domain, 'limit' => '50'], $cfg['api_key']);
if ($err !== null) {
    ur_fail('Could not check your existing monitors: ' . $err);
}
$taken = array_column($cfg['monitors'], 'id');
foreach ((array) ($data['monitors'] ?? []) as $m) {
    if (isset($m['id']) && ur_same_url($m['url'] ?? '', $url) && !in_array((int) $m['id'], $taken, true)) {
        $cfg['monitors'][$domain] = ['id' => (int) $m['id'], 'url' => $url, 'adopted' => true, 'created' => gmdate('Y-m-d H:i')];
        ur_save($cfg);
        ur_out(['domain' => $domain, 'id' => (int) $m['id'], 'adopted' => true]);
    }
}

// no interval: the account's default applies (5 minutes on the free plan)
[$data, $err] = ur_call('newMonitor', ['type' => '1', 'url' => $url, 'friendly_name' => $domain], $cfg['api_key']);
if ($err !== null) {
    ur_fail('UptimeRobot could not create the monitor: ' . $err);
}
$id = (int) ($data['monitor']['id'] ?? 0);
if ($id <= 0) {
    ur_fail('UptimeRobot did not return the new monitor ID.');
}
$cfg['monitors'][$domain] = ['id' => $id, 'url' => $url, 'adopted' => false, 'created' => gmdate('Y-m-d H:i')];
ur_save($cfg);
ur_out(['domain' => $domain, 'id' => $id, 'adopted' => false]);
