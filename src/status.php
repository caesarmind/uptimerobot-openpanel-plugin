// is a key saved, and the account it belongs to; the key itself is never printed
$cfg = ur_load();
if (!$cfg) {
    ur_out(['connected' => false]);
}
$out = ['connected' => true, 'email' => $cfg['email'] ?? '', 'mine' => count($cfg['monitors'])];
[$data, $err] = ur_call('getAccountDetails', [], $cfg['api_key']);
if ($err !== null) {
    // still connected, the page shows why the account can't be read (key regenerated, rate limit...)
    $out['account_error'] = $err;
    ur_out($out);
}
$a = (array) ($data['account'] ?? []);
$out['email'] = (string) ($a['email'] ?? $out['email']);
$out['monitor_limit'] = (int) ($a['monitor_limit'] ?? 0);
$out['monitors_used'] = (int) ($a['up_monitors'] ?? 0) + (int) ($a['down_monitors'] ?? 0) + (int) ($a['paused_monitors'] ?? 0);
ur_out($out);
