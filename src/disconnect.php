// deletes the saved key and monitor list; the monitors themselves stay in UptimeRobot
ur_lock();
$cfg = ur_load();
ur_forget_config();
ur_out(['connected' => false, 'left' => $cfg ? count($cfg['monitors']) : 0]);
