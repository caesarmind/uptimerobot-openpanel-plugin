// starts a monitor's history over: deletes it and makes a new one with the same address,
// type, keyword, interval and timeout, notifying every active alert contact
// only for monitors this page manages (made here, or handed over with Manage here)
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
    ur_fail('This monitor is not managed here, so it is left alone.');
}
if ($cfg['monitors'][$domain]['adopted']) {
    ur_fail('This monitor was made on the UptimeRobot dashboard. Click Manage here first.');
}
[$set, $err] = ur_settings($cfg, $id);
if ($err !== null) {
    ur_fail('Could not read the monitor settings: ' . $err);
}
if ($set['type'] !== 'HTTP' && $set['type'] !== 'KEYWORD') {
    ur_fail('Only HTTP and keyword monitors can be reset here. Reset this one on the UptimeRobot dashboard.');
}
if ($set['type'] === 'KEYWORD' && $set['keywordValue'] === '') {
    ur_fail('This keyword monitor has no keyword, so it can not be made again here.');
}
if (!preg_match('#^https?://#i', $set['url'])) {
    ur_fail('The monitor address could not be read.');
}
if ($set['name'] === '') {
    $set['name'] = $domain;
}
// read the contacts before deleting anything, so a failure here changes nothing
[$contacts, $err] = ur_contacts($cfg);
if ($err !== null) {
    ur_fail('Could not read your alert contacts: ' . $err);
}

$err = ur_delete($cfg, $id);
if ($err !== null) {
    ur_fail('UptimeRobot could not delete the old monitor: ' . $err);
}
unset($cfg['monitors'][$domain], $cfg['born'][$id]);
ur_save($cfg);

[$new, $err] = ur_create($cfg, $set, $contacts);
if ($err !== null || $new <= 0) {
    ur_fail('The old monitor was deleted, but UptimeRobot did not make the new one: ' . ($err ?? 'no monitor ID came back') . ' Turn the site on again to make a new monitor.');
}
$cfg['monitors'][$domain] = ['id' => $new, 'url' => $set['url'], 'adopted' => false, 'created' => gmdate('Y-m-d H:i')];
$cfg['born'][$new] = time();
ur_save($cfg);
ur_out(['domain' => $domain, 'old' => $id, 'id' => $new]);
