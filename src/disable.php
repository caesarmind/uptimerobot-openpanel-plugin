// deletes a monitor this plugin created; one it adopted is only taken off the list and stays in UptimeRobot
// argv: monitor_id
$id = ur_monitor_id($argv[1] ?? '');
ur_lock();
$cfg = ur_need();
$domain = null;
foreach ($cfg['monitors'] as $d => $m) {
    if ($m['id'] === $id) {
        $domain = $d;
    }
}
if ($domain === null) {
    ur_fail('This monitor was not created here, so it is left alone.');
}

$deleted = false;
if (!$cfg['monitors'][$domain]['adopted']) {
    [, $err] = ur_call('deleteMonitor', ['id' => (string) $id], $cfg['api_key']);
    if ($err !== null) {
        // already gone from UptimeRobot is fine, anything else keeps it on the list
        [$found, $err2] = ur_fetch($cfg['api_key'], [$id]);
        if ($err2 !== null || isset($found[$id])) {
            ur_fail('UptimeRobot could not delete the monitor: ' . $err);
        }
    }
    $deleted = true;
}
unset($cfg['monitors'][$domain]);
ur_save($cfg);
ur_out(['domain' => $domain, 'id' => $id, 'deleted' => $deleted]);
