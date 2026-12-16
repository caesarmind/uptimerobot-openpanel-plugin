// forgets the account: an OAuth sign-in is revoked at UptimeRobot, a key is only deleted here
// the monitors stay in UptimeRobot
ur_lock();
$cfg = ur_load();
$revoked = null;
if ($cfg && ($cfg['auth'] ?? '') === 'oauth' && !empty($cfg['oauth'])) {
    $revoked = ur_revoke($cfg);
}
ur_forget_config();
ur_out(['connected' => false, 'left' => $cfg ? count($cfg['monitors']) : 0, 'revoked' => $revoked]);
