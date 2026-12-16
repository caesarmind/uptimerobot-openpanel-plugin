// takes a monitor off this page and leaves it in UptimeRobot (the Keep button for domains that are gone)
// argv: monitor_id
$id = ur_monitor_id($argv[1] ?? '');
ur_lock();
$cfg = ur_need();
foreach ($cfg['monitors'] as $d => $m) {
    if ($m['id'] === $id) {
        unset($cfg['monitors'][$d]);
        ur_save($cfg);
        ur_out(['domain' => $d, 'id' => $id]);
    }
}
ur_fail('This monitor is not on the list.');
