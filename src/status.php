// is an account connected, and which one; keys and tokens are never printed
ur_check_paths();
if (!is_file(UR_FILE)) {
    ur_out(['connected' => false]); // nothing saved, and nothing created just by opening the page
}
ur_lock();
$cfg = ur_load();
if (!ur_connected($cfg)) {
    ur_out(['connected' => false]);
}
$out = ['connected' => true, 'auth' => $cfg['auth'], 'email' => $cfg['email'] ?? '', 'mine' => count($cfg['monitors'])];
[$email, $limit, $used, $err] = ur_account($cfg);
if ($err !== null) {
    // still connected, the page shows why the account can't be read (key regenerated, rate limit...)
    $out['account_error'] = $err;
    ur_out($out);
}
$out['email'] = $email ?: $out['email'];
$out['monitor_limit'] = $limit;
$out['monitors_used'] = $used;
ur_out($out);
