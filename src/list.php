// every monitor on the account: the ones this plugin created or adopted ("monitors"),
// and the rest ("others", with the host they watch) so the page can show domains that are
// already watched from the UptimeRobot dashboard
// saved ids that no longer exist in UptimeRobot (deleted on the dashboard) are dropped
ur_lock();
$cfg = ur_need();
[$all, $err] = ur_fetch_all($cfg);
if ($err !== null) {
    ur_fail('Could not load your monitors: ' . $err);
}
$found = array_column($all, null, 'id');

$out = [];
$mine = [];
$changed = false;
foreach ($cfg['monitors'] as $domain => $m) {
    $r = $found[$m['id']] ?? null;
    if (!$r) {
        unset($cfg['monitors'][$domain]);
        $changed = true;
        continue;
    }
    $mine[$m['id']] = true;
    $out[] = $r + [
        'domain' => $domain,
        'adopted' => $m['adopted'],
        'dashboard' => ur_dashboard($m['id']),
    ];
}
$others = [];
foreach ($all as $r) {
    if (!isset($mine[$r['id']]) && ($host = ur_host($r['url'])) !== '') {
        $others[] = $r + ['host' => $host, 'dashboard' => ur_dashboard($r['id'])];
    }
}
if ($cfg['auth'] === 'oauth') {
    // the MCP server has no uptime ratios: work them out from the incidents
    $up = ur_mcp_uptime($cfg, array_merge(array_column($out, 'id'), array_column($others, 'id')));
    $add = fn($row) => ['uptime' => $up[$row['id']] ?? null] + $row;
    $out = array_map($add, $out);
    $others = array_map($add, $others);
    $changed = true;
}
if ($changed) {
    ur_save($cfg);
}
ur_out(['monitors' => $out, 'others' => $others, 'uptime' => true, 'unfinished' => array_keys($cfg['unfinished'])]);
