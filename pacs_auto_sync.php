<?php
/**
 * Worker CLI Otomatis: Kirim Permintaan Radiologi SIMRS Khanza -> PACS (order_table)
 * Cross-Platform: berjalan identik di Windows (Task Scheduler) dan Ubuntu Linux (systemd / cron).
 *
 * Penggunaan:
 *   php pacs_auto_sync.php --once             (1 siklus lalu selesai; cocok untuk cron)
 *   php pacs_auto_sync.php --once --dry-run   (uji coba 1 siklus tanpa insert ke DB)
 *   php pacs_auto_sync.php --daemon           (berjalan terus-menerus; cocok untuk systemd / Windows Task Scheduler)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI only.');
}

date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pacs_helper.php';

$args = array_slice($argv ?? [], 1);
$modeDaemon = in_array('--daemon', $args, true);
$dryRun     = in_array('--dry-run', $args, true);
$modeLabel  = $modeDaemon ? 'daemon' : 'once';

pacsEnsureLogDir();

// Pengunci proses tunggal cross-platform (flock bekerja di Windows & Linux)
$lockFp = @fopen(PACS_LOCK_FILE, 'c+');
if (!$lockFp || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
    if ($lockFp) @fclose($lockFp);
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] Sudah ada proses pacs_auto_sync lain yang berjalan. Keluar.\n");
    exit(0);
}
ftruncate($lockFp, 0);
fwrite($lockFp, (string)getmypid());
fflush($lockFp);

function pacsOpenFreshDb() {
    $koneksi = null;
    ob_start();
    include __DIR__ . DIRECTORY_SEPARATOR . 'koneksi.php';
    ob_end_clean();
    if (!$koneksi || mysqli_connect_errno()) {
        return null;
    }
    return $koneksi;
}

if ($modeDaemon) {
    pacsLog("STARTED (PID=" . getmypid() . ", mode=daemon, os=" . PHP_OS_FAMILY . ")");
}

$db = null;

do {
    $cfg = pacsGetConfig();
    $interval = (int)$cfg['interval_seconds'];

    if (!$cfg['enabled'] && !$dryRun) {
        pacsWriteHeartbeat([
            'mode'      => $modeLabel,
            'enabled'   => false,
            'last_sent' => 0,
            'status'    => 'paused',
        ]);
        if (!$modeDaemon) {
            fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] Auto-sync sedang NONAKTIF (enabled=false di pacs_sync_config.php).\n");
            break;
        }
        sleep($interval);
        continue;
    }

    // Pastikan koneksi DB hidup (auto-reconnect jika idle lama di mode daemon)
    if (!$db || !@mysqli_ping($db)) {
        if ($db) @mysqli_close($db);
        $db = pacsOpenFreshDb();
    }

    if (!$db) {
        pacsLog("DB ERROR: Gagal terhubung ke database SIMRS.");
        pacsWriteHeartbeat([
            'mode'      => $modeLabel,
            'enabled'   => true,
            'last_sent' => 0,
            'status'    => 'db_error',
        ]);
        if (!$modeDaemon) {
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] Gagal terhubung ke database SIMRS.\n");
            break;
        }
        sleep(max(10, $interval));
        continue;
    }

    $res = pacsRunAutoSyncCycle($db, $cfg, $dryRun);

    pacsWriteHeartbeat([
        'mode'         => $modeLabel,
        'enabled'      => true,
        'trigger_mode' => $cfg['trigger_mode'],
        'last_checked' => $res['checked'],
        'last_sent'    => $res['sent'],
        'last_failed'  => $res['failed'],
        'status'       => $res['ok'] ? 'ok' : 'error',
    ]);

    if (!$modeDaemon) {
        $tag = $dryRun ? '[DRY-RUN] ' : '';
        $summary = "{$tag}range={$res['start_date']}..{$res['end_date']} mode={$res['trigger_mode']} checked={$res['checked']} sent={$res['sent']} dup={$res['duplicate']} failed={$res['failed']}";
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] {$summary}\n");
        if ($res['sent'] > 0 || $res['failed'] > 0) {
            pacsLog("ONCE {$summary}");
        }
        break;
    }

    // Di mode daemon, tidur per 1 detik agar responsif terhadap sinyal stop
    for ($s = 0; $s < $interval; $s++) {
        sleep(1);
    }
} while ($modeDaemon);

if ($db) @mysqli_close($db);
@flock($lockFp, LOCK_UN);
@fclose($lockFp);
