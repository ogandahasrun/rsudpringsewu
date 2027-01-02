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
    $orderEnabled  = !empty($cfg['enabled']);
    $reportEnabled = !empty($cfg['report_sync_enabled']);

    if (!$orderEnabled && !$reportEnabled && !$dryRun) {
        pacsWriteHeartbeat([
            'mode'                => $modeLabel,
            'enabled'             => false,
            'report_sync_enabled' => false,
            'last_sent'           => 0,
            'last_report_saved'   => 0,
            'status'              => 'paused',
        ]);
        if (!$modeDaemon) {
            fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] Auto-sync Order & Hasil sedang NONAKTIF di pacs_sync_config.php.\n");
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
            'mode'                => $modeLabel,
            'enabled'             => $orderEnabled,
            'report_sync_enabled' => $reportEnabled,
            'last_sent'           => 0,
            'last_report_saved'   => 0,
            'status'              => 'db_error',
        ]);
        if (!$modeDaemon) {
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] Gagal terhubung ke database SIMRS.\n");
            break;
        }
        sleep(max(10, $interval));
        continue;
    }

    // Fase 1: Kirim Order baru SIMRS (permintaan_radiologi) -> PACS (order_table)
    if ($orderEnabled || $dryRun) {
        $res = pacsRunAutoSyncCycle($db, $cfg, $dryRun);
    } else {
        $res = [
            'ok' => true, 'start_date' => '-', 'end_date' => '-', 'trigger_mode' => $cfg['trigger_mode'],
            'checked' => 0, 'sent' => 0, 'updated' => 0, 'cleaned_nw' => 0, 'duplicate' => 0, 'failed' => 0,
        ];
    }

    // Fase 2: Tarik Hasil Baca PACS (order_table status=FN & report) -> SIMRS (hasil_radiologi.hasil)
    if ($reportEnabled || $dryRun) {
        $rep = pacsRunReportSyncCycle($db, $cfg, $dryRun);
    } else {
        $rep = [
            'ok' => true, 'status_filter' => $cfg['report_status_filter'], 'start_date' => '-',
            'checked' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0,
            'waiting_periksa' => 0, 'skipped_manual' => 0, 'failed' => 0,
        ];
    }

    $repSaved = (int)$rep['inserted'] + (int)$rep['updated'];
    $allOk = !empty($res['ok']) && !empty($rep['ok']);

    pacsWriteHeartbeat([
        'mode'                => $modeLabel,
        'enabled'             => $orderEnabled,
        'report_sync_enabled' => $reportEnabled,
        'trigger_mode'        => $cfg['trigger_mode'],
        'last_checked'        => $res['checked'],
        'last_sent'           => $res['sent'],
        'last_updated'        => $res['updated'] ?? 0,
        'last_cleaned_nw'     => $res['cleaned_nw'] ?? 0,
        'last_failed'         => $res['failed'],
        'last_report_checked' => $rep['checked'],
        'last_report_saved'   => $repSaved,
        'last_report_waiting' => $rep['waiting_periksa'],
        'last_report_failed'  => $rep['failed'],
        'status'              => $allOk ? 'ok' : 'error',
    ]);

    if (!$modeDaemon) {
        $tag = $dryRun ? '[DRY-RUN] ' : '';
        $updCnt = (int)($res['updated'] ?? 0);
        $clnCnt = (int)($res['cleaned_nw'] ?? 0);
        $orderSum = "ORDER[range={$res['start_date']}..{$res['end_date']} mode={$res['trigger_mode']} checked={$res['checked']} sent={$res['sent']} upd={$updCnt} clean_nw={$clnCnt} dup={$res['duplicate']} failed={$res['failed']}]";
        $repSum   = "REPORT[status={$rep['status_filter']} since={$rep['start_date']} checked={$rep['checked']} ins={$rep['inserted']} upd={$rep['updated']} same={$rep['unchanged']} wait_periksa={$rep['waiting_periksa']} skip_manual={$rep['skipped_manual']} failed={$rep['failed']}]";
        $summary  = "{$tag}{$orderSum} | {$repSum}";
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] {$summary}\n");
        if ($res['sent'] > 0 || $updCnt > 0 || $clnCnt > 0 || $res['failed'] > 0 || $repSaved > 0 || $rep['failed'] > 0) {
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
