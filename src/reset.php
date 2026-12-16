// starts a monitor's history over: deletes it and makes a new one with the same settings,
// notifying every active alert contact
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
if (!empty($set['blocked'])) {
    ur_fail($set['blocked'] . ' Nothing was changed. Reset this one on the UptimeRobot dashboard.');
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
unset($set['blocked']);
// read the contacts before deleting anything, so a failure here changes nothing
[$contacts, $err] = ur_contacts($cfg);
if ($err !== null) {
    ur_fail('Could not read your alert contacts: ' . $err);
}

// the settings are saved before the delete: if the new monitor can't be made now (a rate limit,
// UptimeRobot unreachable), turning the site on again makes it from them
$cfg['unfinished'][$domain] = $set;
ur_save($cfg);

$err = ur_delete($cfg, $id);
if ($err !== null) {
    unset($cfg['unfinished'][$domain]);
    ur_save($cfg);
    ur_fail('UptimeRobot could not delete the old monitor, nothing was changed: ' . $err);
}
unset($cfg['monitors'][$domain], $cfg['born'][$id]);
ur_save($cfg);

[$new, $err, $basic] = ur_create_patient($cfg, $set, $contacts);
if ($err !== null) {
    $why = $err === UR_LIMITED ? 'UptimeRobot is limiting requests from this account.' : $err;
    ur_fail('The old monitor was deleted, but the new one could not be made: ' . $why . ' Its settings are saved here: turn the site on again in a minute to make it.');
}
unset($cfg['unfinished'][$domain]);
$cfg['monitors'][$domain] = ['id' => $new, 'url' => $set['url'], 'adopted' => false, 'created' => gmdate('Y-m-d H:i')];
$cfg['born'][$new] = time();
ur_save($cfg);
ur_out(['domain' => $domain, 'old' => $id, 'id' => $new, 'basic' => $basic]);
