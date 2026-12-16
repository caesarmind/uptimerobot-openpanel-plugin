// the monitors this plugin created or adopted, with status and (with an API key) uptime
// saved ids that no longer exist in UptimeRobot (deleted on the dashboard) are dropped
ur_lock();
$cfg = ur_need();
if (!$cfg['monitors']) {
    ur_out(['monitors' => [], 'uptime' => $cfg['auth'] === 'key']);
}
[$found, $err] = ur_fetch($cfg, array_column($cfg['monitors'], 'id'));
if ($err !== null) {
    ur_fail('Could not load your monitors: ' . $err);
}

$out = [];
$changed = false;
foreach ($cfg['monitors'] as $domain => $m) {
    $r = $found[$m['id']] ?? null;
    if (!$r) {
        unset($cfg['monitors'][$domain]);
        $changed = true;
        continue;
    }
    $out[] = $r + [
        'domain' => $domain,
        'adopted' => $m['adopted'],
        'dashboard' => ur_dashboard($m['id']),
    ];
}
if ($changed) {
    ur_save($cfg);
}
ur_out(['monitors' => $out, 'dropped' => $changed, 'uptime' => $cfg['auth'] === 'key']);
