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

// a Reset that deleted the old monitor and could not make the new one left its settings here
if (isset($cfg['unfinished'][$domain])) {
    $set = $cfg['unfinished'][$domain];
    [$id, $err, $basic] = ur_create_patient($cfg, $set, null);
    if ($err !== null) {
        ur_fail('UptimeRobot could not make the monitor again: ' . $err);
    }
    unset($cfg['unfinished'][$domain]);
    $cfg['monitors'][$domain] = ['id' => $id, 'url' => $set['url'], 'adopted' => false, 'created' => gmdate('Y-m-d H:i')];
    $cfg['born'][$id] = time();
    ur_save($cfg);
    ur_out(['domain' => $domain, 'id' => $id, 'adopted' => false, 'restored' => true, 'basic' => $basic]);
}

// a monitor for this URL may exist already, made on the dashboard or before a disconnect
[$existing, $err] = ur_search($cfg, $domain);
if ($err !== null) {
    ur_fail('Could not check your existing monitors: ' . $err);
}
$taken = array_column($cfg['monitors'], 'id');
foreach ($existing as $m) {
    if (ur_same_url($m['url'], $url) && !in_array($m['id'], $taken, true)) {
        $cfg['monitors'][$domain] = ['id' => $m['id'], 'url' => $url, 'adopted' => true, 'created' => gmdate('Y-m-d H:i')];
        ur_save($cfg);
        ur_out(['domain' => $domain, 'id' => $m['id'], 'adopted' => true]);
    }
}

[$id, $err] = ur_create($cfg, ['url' => $url, 'name' => $domain]);
if ($err !== null) {
    ur_fail('UptimeRobot could not create the monitor: ' . $err);
}
if ($id <= 0) {
    ur_fail('UptimeRobot did not return the new monitor ID.');
}
$cfg['monitors'][$domain] = ['id' => $id, 'url' => $url, 'adopted' => false, 'created' => gmdate('Y-m-d H:i')];
$cfg['born'][$id] = time();
ur_save($cfg);
ur_out(['domain' => $domain, 'id' => $id, 'adopted' => false]);
