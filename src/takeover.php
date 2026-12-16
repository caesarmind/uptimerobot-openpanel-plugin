// "Manage here": a monitor made on the UptimeRobot dashboard becomes managed by this page,
// unchanged; from then on turning the site off deletes it and Reset can start it over
// argv: domain, monitor_id
$domain = ur_domain($argv[1] ?? '');
$id = ur_monitor_id($argv[2] ?? '');
ur_lock();
$cfg = ur_need();
if (isset($cfg['monitors'][$domain]) && $cfg['monitors'][$domain]['id'] === $id) {
    // a monitor adopted by turning the site on: it is already listed, just not ours to delete
    $cfg['monitors'][$domain]['adopted'] = false;
    ur_save($cfg);
    ur_out(['domain' => $domain, 'id' => $id]);
}
if (isset($cfg['monitors'][$domain])) {
    ur_fail('This site already has a monitor managed here.');
}
if (in_array($id, array_column($cfg['monitors'], 'id'), true)) {
    ur_fail('This monitor is already managed here for another site.');
}
[$all, $err] = ur_fetch_all($cfg);
if ($err !== null) {
    ur_fail('Could not load your monitors: ' . $err);
}
$m = array_column($all, null, 'id')[$id] ?? null;
if (!$m) {
    ur_fail('This monitor is not in your UptimeRobot account.');
}
if (ur_host($m['url']) !== $domain) {
    ur_fail('This monitor does not watch ' . $domain . '.');
}
$cfg['monitors'][$domain] = ['id' => $id, 'url' => $m['url'], 'adopted' => false, 'created' => gmdate('Y-m-d H:i')];
ur_save($cfg);
ur_out(['domain' => $domain, 'id' => $id]);
