// the monitors this plugin created or adopted, with status and uptime
// saved ids that no longer exist in UptimeRobot (deleted on the dashboard) are dropped
ur_lock();
$cfg = ur_need();
if (!$cfg['monitors']) {
    ur_out(['monitors' => []]);
}
[$found, $err] = ur_fetch($cfg['api_key'], array_column($cfg['monitors'], 'id'));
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
    $ratios = array_pad(explode('-', (string) ($r['custom_uptime_ratio'] ?? '')), 3, '');
    $out[] = [
        'domain' => $domain,
        'id' => $m['id'],
        'url' => (string) ($r['url'] ?? $m['url']),
        'name' => (string) ($r['friendly_name'] ?? ''),
        'status' => (int) ($r['status'] ?? 1),
        'uptime' => [
            'day' => is_numeric($ratios[0]) ? (float) $ratios[0] : null,
            'week' => is_numeric($ratios[1]) ? (float) $ratios[1] : null,
            'month' => is_numeric($ratios[2]) ? (float) $ratios[2] : null,
            'all' => is_numeric($r['all_time_uptime_ratio'] ?? null) ? (float) $r['all_time_uptime_ratio'] : null,
        ],
        'adopted' => $m['adopted'],
        'dashboard' => ur_dashboard($m['id']),
    ];
}
if ($changed) {
    ur_save($cfg);
}
ur_out(['monitors' => $out, 'dropped' => $changed]);
