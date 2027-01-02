<?php
/**
 * Helper bersama untuk Integrasi SIMRS Khanza -> PACS (order_table)
 * Dipakai oleh kirim_ke_pacs.php (web manual) dan pacs_auto_sync.php (CLI otomatis).
 * 100% Cross-Platform (Windows & Linux/Ubuntu).
 */

date_default_timezone_set('Asia/Jakarta');

if (!defined('PACS_BASE_DIR')) {
    define('PACS_BASE_DIR', __DIR__);
}
if (!defined('PACS_LOG_DIR')) {
    define('PACS_LOG_DIR', PACS_BASE_DIR . DIRECTORY_SEPARATOR . 'logs');
}
if (!defined('PACS_CONFIG_FILE')) {
    define('PACS_CONFIG_FILE', PACS_BASE_DIR . DIRECTORY_SEPARATOR . 'pacs_sync_config.php');
}
if (!defined('PACS_LOCK_FILE')) {
    define('PACS_LOCK_FILE', PACS_LOG_DIR . DIRECTORY_SEPARATOR . 'pacs_auto_sync.lock');
}
if (!defined('PACS_LOG_FILE')) {
    define('PACS_LOG_FILE', PACS_LOG_DIR . DIRECTORY_SEPARATOR . 'pacs_auto_sync.log');
}
if (!defined('PACS_HEARTBEAT_FILE')) {
    define('PACS_HEARTBEAT_FILE', PACS_LOG_DIR . DIRECTORY_SEPARATOR . 'pacs_auto_sync_heartbeat.json');
}
if (!defined('PACS_REPORT_STATE_FILE')) {
    define('PACS_REPORT_STATE_FILE', PACS_LOG_DIR . DIRECTORY_SEPARATOR . 'pacs_report_sync_state.json');
}

// =========================================================================
// KONFIGURASI, LOGGING, & STATUS DAEMON (CROSS-PLATFORM)
// =========================================================================

function pacsEnsureLogDir() {
    if (!is_dir(PACS_LOG_DIR)) {
        @mkdir(PACS_LOG_DIR, 0775, true);
    }
    $htaccess = PACS_LOG_DIR . DIRECTORY_SEPARATOR . '.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, "Order allow,deny\nDeny from all\n");
    }
}

function pacsLog($message) {
    pacsEnsureLogDir();
    $line = '[' . date('Y-m-d H:i:s') . ' WIB] ' . $message . PHP_EOL;
    @file_put_contents(PACS_LOG_FILE, $line, FILE_APPEND | LOCK_EX);
}

function pacsGetConfig() {
    $defaults = [
        'enabled'                => true,
        'trigger_mode'           => 'permintaan',
        'interval_seconds'       => 15,
        'lookback_days'          => 1,
        'cutoff_date'            => date('Y-m-d'),
        'attending_doctor_id'    => '',
        'max_batch_per_cycle'    => 50,
        'report_sync_enabled'    => true,
        'report_status_filter'   => 'FN',
        'report_lookback_days'   => 14,
        'report_update_existing' => true,
    ];
    if (file_exists(PACS_CONFIG_FILE)) {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(PACS_CONFIG_FILE, true);
        }
        $loaded = include PACS_CONFIG_FILE;
        if (is_array($loaded)) {
            $defaults = array_merge($defaults, $loaded);
        }
    }
    $defaults['enabled'] = !empty($defaults['enabled']);
    $defaults['trigger_mode'] = ($defaults['trigger_mode'] === 'sampel') ? 'sampel' : 'permintaan';
    $defaults['interval_seconds'] = max(5, min(300, (int)$defaults['interval_seconds']));
    $defaults['lookback_days'] = max(1, min(30, (int)$defaults['lookback_days']));
    $defaults['max_batch_per_cycle'] = max(1, min(500, (int)$defaults['max_batch_per_cycle']));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$defaults['cutoff_date'])) {
        $defaults['cutoff_date'] = date('Y-m-d');
    }
    $defaults['attending_doctor_id'] = trim((string)$defaults['attending_doctor_id']);
    $defaults['report_sync_enabled'] = !empty($defaults['report_sync_enabled']);
    $stFilter = strtoupper(trim((string)($defaults['report_status_filter'] ?? 'FN')));
    $defaults['report_status_filter'] = ($stFilter !== '') ? $stFilter : 'FN';
    $defaults['report_lookback_days'] = max(1, min(90, (int)($defaults['report_lookback_days'] ?? 14)));
    $defaults['report_update_existing'] = !empty($defaults['report_update_existing']);
    return $defaults;
}

function pacsSaveConfig(array $newCfg) {
    $cur = pacsGetConfig();
    $cfg = array_merge($cur, $newCfg);
    $cfg['enabled'] = !empty($cfg['enabled']);
    $cfg['trigger_mode'] = ($cfg['trigger_mode'] === 'sampel') ? 'sampel' : 'permintaan';
    $cfg['interval_seconds'] = max(5, min(300, (int)$cfg['interval_seconds']));
    $cfg['lookback_days'] = max(1, min(30, (int)$cfg['lookback_days']));
    $cfg['max_batch_per_cycle'] = max(1, min(500, (int)$cfg['max_batch_per_cycle']));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$cfg['cutoff_date'])) {
        $cfg['cutoff_date'] = $cur['cutoff_date'];
    }
    $cfg['attending_doctor_id'] = trim((string)$cfg['attending_doctor_id']);
    $cfg['report_sync_enabled'] = !empty($cfg['report_sync_enabled']);
    $stFilter = strtoupper(trim((string)($cfg['report_status_filter'] ?? 'FN')));
    $cfg['report_status_filter'] = ($stFilter !== '') ? $stFilter : 'FN';
    $cfg['report_lookback_days'] = max(1, min(90, (int)($cfg['report_lookback_days'] ?? 14)));
    $cfg['report_update_existing'] = !empty($cfg['report_update_existing']);

    $export = var_export($cfg, true);
    $php = "<?php\n/**\n * Konfigurasi Auto-Sync Permintaan Radiologi <-> PACS (order_table & hasil_radiologi)\n * Diperbarui: " . date('Y-m-d H:i:s') . " WIB\n */\nreturn " . $export . ";\n";
    $ok = @file_put_contents(PACS_CONFIG_FILE, $php, LOCK_EX) !== false;
    if ($ok && function_exists('opcache_invalidate')) {
        @opcache_invalidate(PACS_CONFIG_FILE, true);
    }
    return $ok;
}

function pacsWriteHeartbeat(array $info) {
    pacsEnsureLogDir();
    $payload = array_merge([
        'updated_at' => date('Y-m-d H:i:s'),
        'ts'         => time(),
        'pid'        => getmypid(),
        'os'         => PHP_OS_FAMILY,
    ], $info);
    @file_put_contents(PACS_HEARTBEAT_FILE, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function pacsGetDaemonStatus() {
    $status = [
        'running'           => false,
        'pid'               => null,
        'updated_at'        => null,
        'mode'              => null,
        'last_sent'         => 0,
        'last_report_saved' => 0,
        'os'                => null,
    ];
    if (file_exists(PACS_LOCK_FILE)) {
        $fp = @fopen(PACS_LOCK_FILE, 'r+');
        if ($fp) {
            if (!@flock($fp, LOCK_EX | LOCK_NB)) {
                $status['running'] = true;
            } else {
                @flock($fp, LOCK_UN);
            }
            @fclose($fp);
        }
    }
    if (file_exists(PACS_HEARTBEAT_FILE)) {
        $hb = @json_decode((string)@file_get_contents(PACS_HEARTBEAT_FILE), true);
        if (is_array($hb)) {
            $status['pid'] = $hb['pid'] ?? null;
            $status['updated_at'] = $hb['updated_at'] ?? null;
            $status['mode'] = $hb['mode'] ?? null;
            $status['last_sent'] = (int)($hb['last_sent'] ?? 0);
            $status['last_report_saved'] = (int)($hb['last_report_saved'] ?? 0);
            $status['os'] = $hb['os'] ?? null;
            // Fallback deteksi hidup untuk cron/daemon jika heartbeat segar (< 90 detik)
            if (!$status['running'] && isset($hb['ts']) && (time() - (int)$hb['ts']) <= 90) {
                $status['running'] = true;
            }
        }
    }
    return $status;
}

function pacsReadRecentLogs($limit = 20) {
    if (!file_exists(PACS_LOG_FILE)) return [];
    $lines = @file(PACS_LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) return [];
    return array_reverse(array_slice($lines, -$limit));
}

// =========================================================================
// HELPER PEMETAAN FIELD SIMRS -> order_table PACS
// =========================================================================

function formatYmd($date) {
    if (empty($date) || $date === '0000-00-00') return '';
    return preg_replace('/[^0-9]/', '', substr($date, 0, 10));
}

function formatYmdHis($date, $time) {
    $d = formatYmd($date);
    if ($d === '') return '';
    $t = (!empty($time) && $time !== '00:00:00') ? preg_replace('/[^0-9]/', '', substr($time, 0, 8)) : '000000';
    $t = str_pad(substr($t, 0, 6), 6, '0');
    return $d . $t;
}

function mapSex($jk) {
    $jk = strtoupper(trim((string)$jk));
    if ($jk === 'L') return 'M';
    if ($jk === 'P') return 'F';
    return 'O';
}

function mapPatientClass($status) {
    $s = strtolower(trim((string)$status));
    return ($s === 'ranap') ? 'I' : 'O';
}

function detectModality($nm_perawatan, $english_name = '') {
    $text = strtoupper($nm_perawatan . ' ' . $english_name);
    if (preg_match('/\b(MSCT|CTSCAN|CT\s*SCAN|CT)\b/', $text) || strpos($text, 'CT-') !== false) {
        return 'CT';
    }
    if (preg_match('/\b(USG|ULTRASONO|DOPPLER|ECHO|US)\b/', $text)) {
        return 'US';
    }
    if (preg_match('/\b(MRI|MRA|MR)\b/', $text)) {
        return 'MR';
    }
    if (preg_match('/\b(PANORAMIC|CEPHALO|DENTAL)\b/', $text)) {
        return 'PX';
    }
    if (strpos($text, 'MAMMO') !== false) {
        return 'MG';
    }
    if (preg_match('/\b(FLUORO|C-ARM|IVP|BNO\s*IVP|HSG)\b/', $text)) {
        return 'RF';
    }
    return 'CR';
}

function cleanPhone($phone) {
    $p = preg_replace('/[^0-9+]/', '', (string)$phone);
    return substr($p, 0, 20);
}

function cutStr($str, $len) {
    return mb_substr(trim((string)$str), 0, $len, 'UTF-8');
}

function buildAccessionNumber($noorder, $kd_jenis_prw) {
    $clean_order = preg_replace('/^PR/i', '', trim((string)$noorder));
    return $clean_order . trim((string)$kd_jenis_prw);
}

/**
 * Menghasilkan Accession Number alternatif yang unik di order_table dan tetap <= 16 karakter
 * (batas standar DICOM VR SH) apabila accession standar sudah dipakai pasien lain yang
 * order-nya terlanjur ditarik oleh PACS (status <> 'NW').
 */
function buildUniqueFallbackAccession($koneksi, $baseAcc) {
    $base = preg_replace('/\s+/', '', trim((string)$baseAcc));
    if ($base === '') {
        $base = date('ymdHis');
    }

    $suffixes = [];
    for ($i = 2; $i <= 9; $i++) {
        $suffixes[] = 'R' . $i;
    }
    foreach (range('A', 'Z') as $ch) {
        for ($i = 1; $i <= 9; $i++) {
            $suffixes[] = $ch . $i;
        }
    }

    $chk = mysqli_prepare($koneksi, "SELECT 1 FROM order_table WHERE accessionnumber = ? LIMIT 1");
    foreach ($suffixes as $suf) {
        $sufLen = strlen($suf);
        if (strlen($base) + $sufLen <= 16) {
            $cand = $base . $suf;
        } elseif (strpos($base, '20') === 0 && (strlen($base) - 2 + $sufLen) <= 16) {
            // Contoh: 2027010100524088 (16) -> 27010100524088R2 (16)
            $cand = substr($base, 2) . $suf;
        } else {
            $cand = substr($base, 0, max(1, 16 - $sufLen)) . $suf;
        }

        if (!$chk) {
            return $cand;
        }
        mysqli_stmt_bind_param($chk, 's', $cand);
        mysqli_stmt_execute($chk);
        $res = mysqli_stmt_get_result($chk);
        $exists = ($res && mysqli_fetch_row($res));
        if (!$exists) {
            mysqli_stmt_close($chk);
            return $cand;
        }
    }
    if ($chk) {
        mysqli_stmt_close($chk);
    }

    return substr($base, 0, 12) . strtoupper(substr(md5(uniqid((string)mt_rand(), true)), 0, 4));
}

/**
 * Cek apakah pasangan (no_rawat, procedure) masih aktif di permintaan_radiologi atau periksa_radiologi.
 */
function pacsOrderStillActiveInSimrs($koneksi, $noRawat, $kdJenisPrw) {
    $sql = "SELECT 1
            FROM permintaan_radiologi pr
            INNER JOIN permintaan_pemeriksaan_radiologi ppr ON pr.noorder = ppr.noorder
            INNER JOIN reg_periksa rp ON pr.no_rawat = rp.no_rawat
            WHERE pr.no_rawat = ?
              AND ppr.kd_jenis_prw = ?
              AND rp.stts <> 'Batal'
            LIMIT 1";
    $stmt = mysqli_prepare($koneksi, $sql);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'ss', $noRawat, $kdJenisPrw);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $found = ($res && mysqli_fetch_row($res));
        mysqli_stmt_close($stmt);
        if ($found) {
            return true;
        }
    }

    $stmt2 = mysqli_prepare($koneksi, "SELECT 1 FROM periksa_radiologi WHERE no_rawat = ? AND kd_jenis_prw = ? LIMIT 1");
    if ($stmt2) {
        mysqli_stmt_bind_param($stmt2, 'ss', $noRawat, $kdJenisPrw);
        mysqli_stmt_execute($stmt2);
        $res2 = mysqli_stmt_get_result($stmt2);
        $found2 = ($res2 && mysqli_fetch_row($res2));
        mysqli_stmt_close($stmt2);
        if ($found2) {
            return true;
        }
    }

    return false;
}

/**
 * Bandingkan field milik SIMRS antara baris order_table yang sudah ada (status NW) dengan payload baru.
 */
function pacsPayloadDiffersFromOrderRow(array $existing, array $payload) {
    $fields = [
        'no_rawat',
        'pid',
        'name',
        'accessionnumber',
        'namealias',
        'birthdate',
        'sex',
        'patientclass',
        'attendingdoctorid',
        'attendingdoctorname',
        'referringdoctorid',
        'referringdoctorname',
        'ambulatorystatus',
        'vipindicator',
        'admitdate',
        'effectivedate',
        'relevantclinicalinfo',
        'procedure',
        'procedurename',
        'procedureenglishname',
        'modality',
        'enteringoganization',
        'specifiedradiologistid',
        'specifiedradiologistname',
        'phonenumber',
    ];

    foreach ($fields as $f) {
        $oldVal = trim((string)($existing[$f] ?? ''));
        $newVal = trim((string)($payload[$f] ?? ''));
        if ($oldVal !== $newVal) {
            return true;
        }
    }
    return false;
}

/**
 * Update baris order_table secara atomik HANYA jika status masih 'NW' (belum ditarik PACS).
 * Mengembalikan jumlah baris terpengaruh (1 jika berhasil, 0 jika status sudah berubah/ditarik PACS).
 */
function pacsAtomicUpdateNwOrder($koneksi, $orderId, array $payload) {
    $sql = "UPDATE order_table SET
                no_rawat = ?,
                pid = ?,
                name = ?,
                accessionnumber = ?,
                namealias = ?,
                birthdate = ?,
                sex = ?,
                patientclass = ?,
                attendingdoctorid = ?,
                attendingdoctorname = ?,
                referringdoctorid = ?,
                referringdoctorname = ?,
                ambulatorystatus = ?,
                vipindicator = ?,
                admitdate = ?,
                effectivedate = ?,
                relevantclinicalinfo = ?,
                `procedure` = ?,
                procedurename = ?,
                procedureenglishname = ?,
                modality = ?,
                enteringoganization = ?,
                specifiedradiologistid = ?,
                specifiedradiologistname = ?,
                phonenumber = ?
            WHERE id = ?
              AND UPPER(TRIM(COALESCE(status, ''))) = 'NW'
            LIMIT 1";

    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) {
        return ['ok' => false, 'affected' => 0, 'msg' => 'Gagal prepare update order NW: ' . mysqli_error($koneksi)];
    }

    $idInt = (int)$orderId;
    $types = str_repeat('s', 25) . 'i';
    mysqli_stmt_bind_param(
        $stmt,
        $types,
        $payload['no_rawat'],
        $payload['pid'],
        $payload['name'],
        $payload['accessionnumber'],
        $payload['namealias'],
        $payload['birthdate'],
        $payload['sex'],
        $payload['patientclass'],
        $payload['attendingdoctorid'],
        $payload['attendingdoctorname'],
        $payload['referringdoctorid'],
        $payload['referringdoctorname'],
        $payload['ambulatorystatus'],
        $payload['vipindicator'],
        $payload['admitdate'],
        $payload['effectivedate'],
        $payload['relevantclinicalinfo'],
        $payload['procedure'],
        $payload['procedurename'],
        $payload['procedureenglishname'],
        $payload['modality'],
        $payload['enteringoganization'],
        $payload['specifiedradiologistid'],
        $payload['specifiedradiologistname'],
        $payload['phonenumber'],
        $idInt
    );

    if (!mysqli_stmt_execute($stmt)) {
        $err = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        return ['ok' => false, 'affected' => 0, 'msg' => 'Gagal update order NW: ' . $err];
    }

    $affected = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);

    return ['ok' => true, 'affected' => $affected];
}

function getDefaultRadiologist($koneksi) {
    $res = mysqli_query($koneksi, "SELECT s.kd_dokterrad AS kd_dokter, d.nm_dokter FROM set_pjlab s LEFT JOIN dokter d ON s.kd_dokterrad = d.kd_dokter LIMIT 1");
    if ($res && $row = mysqli_fetch_assoc($res)) {
        return [
            'kd_dokter' => $row['kd_dokter'] ?? '',
            'nm_dokter' => $row['nm_dokter'] ?? ''
        ];
    }
    return ['kd_dokter' => '', 'nm_dokter' => ''];
}

function getRadiologistList($koneksi) {
    $list = [];
    $sql = "SELECT kd_dokter, nm_dokter FROM dokter
            WHERE status = '1'
            ORDER BY (CASE WHEN nm_dokter LIKE '%Sp.Rad%' OR nm_dokter LIKE '%Rad%' THEN 0 ELSE 1 END), nm_dokter ASC";
    $res = mysqli_query($koneksi, $sql);
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $list[] = $row;
        }
    }
    return $list;
}

// Ambil detail lengkap satu permintaan radiologi untuk dipetakan ke order_table
function buildOrderPayload($koneksi, $noorder, $kd_jenis_prw, $attending_id = '', $modality_override = '', $accession_override = '') {
    $sql = "SELECT
                pr.noorder,
                pr.no_rawat,
                pr.tgl_permintaan,
                pr.jam_permintaan,
                pr.dokter_perujuk,
                pr.status AS status_permintaan,
                pr.informasi_tambahan,
                pr.diagnosa_klinis,
                ppr.kd_jenis_prw,
                jpr.nm_perawatan,
                rp.tgl_registrasi,
                rp.jam_reg,
                rp.kd_poli,
                rp.status_lanjut,
                pol.nm_poli,
                p.no_rkm_medis,
                p.nm_pasien,
                p.tgl_lahir,
                p.jk,
                p.no_tlp,
                d_ref.nm_dokter AS nm_dokter_perujuk,
                ssmr.display AS english_display,
                mmr.modality AS mapped_modality,
                (
                    SELECT b.nm_bangsal
                    FROM kamar_inap ki
                    INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                    INNER JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
                    WHERE ki.no_rawat = pr.no_rawat
                    ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                    LIMIT 1
                ) AS nm_bangsal_inap,
                (
                    SELECT k.kelas
                    FROM kamar_inap ki
                    INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                    WHERE ki.no_rawat = pr.no_rawat
                    ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                    LIMIT 1
                ) AS kelas_inap,
                (
                    SELECT COUNT(*)
                    FROM permintaan_pemeriksaan_radiologi ppr2
                    WHERE ppr2.noorder = pr.noorder
                ) AS jml_item_order,
                (
                    SELECT COUNT(*)
                    FROM permintaan_pemeriksaan_radiologi ppr3
                    WHERE ppr3.noorder = pr.noorder AND ppr3.kd_jenis_prw <= ppr.kd_jenis_prw
                ) AS urut_item_order,
                (
                    SELECT per.kd_dokter
                    FROM periksa_radiologi per
                    WHERE per.no_rawat = pr.no_rawat AND per.kd_jenis_prw = ppr.kd_jenis_prw
                    ORDER BY per.tgl_periksa DESC, per.jam DESC
                    LIMIT 1
                ) AS kd_dokter_periksa
            FROM permintaan_radiologi pr
            INNER JOIN permintaan_pemeriksaan_radiologi ppr ON pr.noorder = ppr.noorder
            INNER JOIN jns_perawatan_radiologi jpr ON ppr.kd_jenis_prw = jpr.kd_jenis_prw
            INNER JOIN reg_periksa rp ON pr.no_rawat = rp.no_rawat
            INNER JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
            LEFT JOIN poliklinik pol ON rp.kd_poli = pol.kd_poli
            LEFT JOIN dokter d_ref ON pr.dokter_perujuk = d_ref.kd_dokter
            LEFT JOIN satu_sehat_mapping_radiologi ssmr ON ppr.kd_jenis_prw = ssmr.kd_jenis_prw
            LEFT JOIN mapping_modality_radiologi mmr ON ppr.kd_jenis_prw = mmr.kd_jenis_prw
            WHERE pr.noorder = ? AND ppr.kd_jenis_prw = ?
            LIMIT 1";

    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) return null;
    mysqli_stmt_bind_param($stmt, 'ss', $noorder, $kd_jenis_prw);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    if (!$row) return null;

    // Tentukan dokter penanggung jawab radiologi
    $doc_id = trim((string)$attending_id);
    if ($doc_id === '' && !empty($row['kd_dokter_periksa']) && $row['kd_dokter_periksa'] !== '-') {
        $doc_id = $row['kd_dokter_periksa'];
    }
    $doc_name = '';
    if ($doc_id === '') {
        $def = getDefaultRadiologist($koneksi);
        $doc_id = $def['kd_dokter'];
        $doc_name = $def['nm_dokter'];
    } else {
        $sd = mysqli_prepare($koneksi, "SELECT nm_dokter FROM dokter WHERE kd_dokter = ? LIMIT 1");
        if ($sd) {
            mysqli_stmt_bind_param($sd, 's', $doc_id);
            mysqli_stmt_execute($sd);
            $rd = mysqli_stmt_get_result($sd);
            if ($rd && $dr = mysqli_fetch_assoc($rd)) {
                $doc_name = $dr['nm_dokter'];
            }
            mysqli_stmt_close($sd);
        }
    }

    // Accession number: noorder tanpa awalan "PR" + kd_jenis_prw
    if (trim((string)$accession_override) !== '') {
        $accession = trim((string)$accession_override);
    } else {
        $accession = buildAccessionNumber($row['noorder'], $row['kd_jenis_prw']);
    }

    // Patient class & organisasi pengirim
    $is_ranap = (strtolower($row['status_permintaan']) === 'ranap' || strtolower($row['status_lanjut']) === 'ranap');
    $patient_class = $is_ranap ? 'I' : 'O';
    $entering_org = ($is_ranap && !empty($row['nm_bangsal_inap']))
        ? $row['nm_bangsal_inap']
        : ($row['nm_poli'] ?: $row['kd_poli']);

    // Ambulatory status (Emergency Y/N)
    $poli_upper = strtoupper(($row['kd_poli'] ?? '') . ' ' . ($row['nm_poli'] ?? ''));
    $ambulatory = (strpos($poli_upper, 'IGD') !== false || strpos($poli_upper, 'UGD') !== false) ? 'Y' : 'N';

    // VIP Indicator (Y/N)
    $kelas_upper = strtoupper((string)($row['kelas_inap'] ?? ''));
    $vip = (strpos($kelas_upper, 'VIP') !== false) ? 'Y' : 'N';

    // Relevant clinical info
    $clinical_parts = [];
    if (!empty(trim((string)$row['diagnosa_klinis'])) && trim((string)$row['diagnosa_klinis']) !== '-') {
        $clinical_parts[] = trim($row['diagnosa_klinis']);
    }
    if (!empty(trim((string)$row['informasi_tambahan'])) && trim((string)$row['informasi_tambahan']) !== '-') {
        $clinical_parts[] = trim($row['informasi_tambahan']);
    }
    $relevant_clinical = implode(' - ', $clinical_parts);

    // Procedure English name & Modality (prioritas: override -> mapping_modality_radiologi -> detectModality)
    $proc_name = trim((string)$row['nm_perawatan']);
    $proc_eng = !empty($row['english_display']) ? trim((string)$row['english_display']) : $proc_name;
    $mapped_mod = strtoupper(trim((string)($row['mapped_modality'] ?? '')));
    if (trim((string)$modality_override) !== '') {
        $modality = strtoupper(trim((string)$modality_override));
    } elseif ($mapped_mod !== '') {
        $modality = $mapped_mod;
    } else {
        $modality = detectModality($proc_name, $proc_eng);
    }

    return [
        'no_rawat'                 => cutStr($row['no_rawat'], 17),
        'pid'                      => cutStr($row['no_rkm_medis'], 10),
        'name'                     => cutStr($row['nm_pasien'], 100),
        'accessionnumber'          => cutStr($accession, 225),
        'namealias'                => cutStr($row['nm_pasien'], 100),
        'birthdate'                => cutStr(formatYmd($row['tgl_lahir']), 15),
        'sex'                      => mapSex($row['jk']),
        'patientclass'             => $patient_class,
        'attendingdoctorid'        => cutStr($doc_id, 11),
        'attendingdoctorname'      => cutStr($doc_name, 50),
        'referringdoctorid'        => cutStr($row['dokter_perujuk'], 11),
        'referringdoctorname'      => cutStr($row['nm_dokter_perujuk'] ?: $row['dokter_perujuk'], 100),
        'ambulatorystatus'         => $ambulatory,
        'vipindicator'             => $vip,
        'admitdate'                => formatYmdHis($row['tgl_registrasi'], $row['jam_reg']),
        'status'                   => 'NW',
        'effectivedate'            => formatYmdHis($row['tgl_permintaan'], $row['jam_permintaan']),
        'relevantclinicalinfo'     => cutStr($relevant_clinical, 2048),
        'procedure'                => cutStr($row['kd_jenis_prw'], 50),
        'procedurename'            => cutStr($proc_name, 1024),
        'procedureenglishname'     => cutStr($proc_eng, 1024),
        'modality'                 => cutStr($modality, 50),
        'enteringoganization'      => cutStr($entering_org, 100),
        'specifiedradiologistid'   => $doc_id !== '' ? cutStr($doc_id, 11) : null,
        'specifiedradiologistname' => $doc_name !== '' ? cutStr($doc_name, 100) : null,
        'phonenumber'              => cleanPhone($row['no_tlp']),
        'servicerequest'           => 1
    ];
}

function insertOrderToPacs($koneksi, $payload) {
    // =========================================================================
    // LOGIKA 4 KONDISI ANTI-BENTROK & ANTI-CORRUPT BERBASIS STATUS PACS ('NW')
    //   1. Belum ada di order_table                         -> INSERT (status = 'NW')
    //   2. Sudah ada & status = 'NW' + data berubah         -> UPDATE atomik WHERE status = 'NW'
    //   3. Sudah ada & status <> 'NW' + no_rawat SAMA       -> JANGAN SENTUH (sudah ditarik PACS)
    //   4. Sudah ada & status <> 'NW' + no_rawat BEDA (reuse noorder)
    //      -> JANGAN ubah baris lama; INSERT baris baru dengan Accession Number unik (<= 16 char)
    // =========================================================================

    // Cek Kondisi A: apakah pasangan (no_rawat, procedure) sudah ada di order_table?
    $chkSame = mysqli_prepare($koneksi, "SELECT * FROM order_table WHERE no_rawat = ? AND `procedure` = ? ORDER BY id DESC LIMIT 1");
    if (!$chkSame) {
        return ['ok' => false, 'msg' => 'Gagal prepare cek order eksisting: ' . mysqli_error($koneksi)];
    }
    mysqli_stmt_bind_param($chkSame, 'ss', $payload['no_rawat'], $payload['procedure']);
    mysqli_stmt_execute($chkSame);
    $resSame = mysqli_stmt_get_result($chkSame);
    $sameRow = $resSame ? mysqli_fetch_assoc($resSame) : null;
    mysqli_stmt_close($chkSame);

    if ($sameRow) {
        $curStatus = strtoupper(trim((string)($sameRow['status'] ?? '')));
        if ($curStatus !== 'NW') {
            // Kondisi 3: sudah ditarik / diproses PACS -> JANGAN diubah
            return [
                'ok'              => false,
                'duplicate'       => true,
                'locked_by_pacs'  => true,
                'id'              => (int)$sameRow['id'],
                'status'          => $sameRow['status'],
                'accessionnumber' => $sameRow['accessionnumber'],
                'msg'             => "Sudah ditarik/diproses PACS (ID #{$sameRow['id']}, Accession: {$sameRow['accessionnumber']}, Status: {$sameRow['status']}), data tidak diubah."
            ];
        }

        // Kondisi 2: status masih NW -> pastikan accession tidak menabrak baris lain (id berbeda)
        $targetAcc = $payload['accessionnumber'];
        if ($targetAcc !== (string)$sameRow['accessionnumber']) {
            $chkAccOther = mysqli_prepare($koneksi, "SELECT id FROM order_table WHERE accessionnumber = ? AND id <> ? LIMIT 1");
            if ($chkAccOther) {
                $sameId = (int)$sameRow['id'];
                mysqli_stmt_bind_param($chkAccOther, 'si', $targetAcc, $sameId);
                mysqli_stmt_execute($chkAccOther);
                $rAO = mysqli_stmt_get_result($chkAccOther);
                if ($rAO && mysqli_fetch_row($rAO)) {
                    // Accession baru bentrok dengan baris lain; pertahankan accession lama milik baris NW ini
                    $payload['accessionnumber'] = (string)$sameRow['accessionnumber'];
                }
                mysqli_stmt_close($chkAccOther);
            }
        }

        if (!pacsPayloadDiffersFromOrderRow($sameRow, $payload)) {
            return [
                'ok'              => false,
                'duplicate'       => true,
                'unchanged'       => true,
                'id'              => (int)$sameRow['id'],
                'accessionnumber' => $sameRow['accessionnumber'],
                'msg'             => "Sudah pernah dikirim (ID #{$sameRow['id']}, Accession: {$sameRow['accessionnumber']}, Status: NW) dan data masih sama."
            ];
        }

        $upd = pacsAtomicUpdateNwOrder($koneksi, (int)$sameRow['id'], $payload);
        if (!$upd['ok']) {
            return ['ok' => false, 'msg' => $upd['msg']];
        }
        if ($upd['affected'] > 0) {
            return [
                'ok'              => true,
                'action'          => 'updated',
                'id'              => (int)$sameRow['id'],
                'accessionnumber' => $payload['accessionnumber'],
                'msg'             => "Order status NW (ID #{$sameRow['id']}) berhasil diperbarui sesuai data terbaru SIMRS."
            ];
        }

        // Affected = 0 padahal field berbeda -> berarti PACS baru saja menarik order tepat saat update berjalan
        return [
            'ok'              => false,
            'duplicate'       => true,
            'locked_by_pacs'  => true,
            'id'              => (int)$sameRow['id'],
            'accessionnumber' => $sameRow['accessionnumber'],
            'msg'             => "Order ID #{$sameRow['id']} baru saja ditarik PACS (status berubah dari NW), update dibatalkan otomatis."
        ];
    }

    // Cek Kondisi B: pasangan (no_rawat, procedure) belum ada, cek apakah accessionnumber dipakai baris lain!
    $usedFallbackAcc = false;
    $chkAcc = mysqli_prepare($koneksi, "SELECT * FROM order_table WHERE accessionnumber = ? ORDER BY id DESC LIMIT 1");
    if (!$chkAcc) {
        return ['ok' => false, 'msg' => 'Gagal prepare cek accessionnumber: ' . mysqli_error($koneksi)];
    }
    mysqli_stmt_bind_param($chkAcc, 's', $payload['accessionnumber']);
    mysqli_stmt_execute($chkAcc);
    $resAcc = mysqli_stmt_get_result($chkAcc);
    $accRow = $resAcc ? mysqli_fetch_assoc($resAcc) : null;
    mysqli_stmt_close($chkAcc);

    if ($accRow) {
        $accStatus = strtoupper(trim((string)($accRow['status'] ?? '')));
        $oldStillActive = pacsOrderStillActiveInSimrs($koneksi, (string)$accRow['no_rawat'], (string)$accRow['procedure']);

        if ($accStatus === 'NW' && !$oldStillActive) {
            // Kondisi 2 (Reassign): baris lama masih NW dan permintaan lamanya sudah dihapus di SIMRS (noorder reuse).
            // Update atomik WHERE status = 'NW' agar langsung menjadi data pasien baru dengan accession standar!
            $updReassign = pacsAtomicUpdateNwOrder($koneksi, (int)$accRow['id'], $payload);
            if ($updReassign['ok'] && $updReassign['affected'] > 0) {
                return [
                    'ok'              => true,
                    'action'          => 'updated_reassigned',
                    'id'              => (int)$accRow['id'],
                    'old_no_rawat'    => $accRow['no_rawat'],
                    'accessionnumber' => $payload['accessionnumber'],
                    'msg'             => "Order NW orphan (ID #{$accRow['id']}, eks {$accRow['no_rawat']}) diperbarui untuk {$payload['no_rawat']}."
                ];
            }
            // Jika affected == 0 (PACS baru saja menarik order lama tsb), jatuh ke Kondisi 4 di bawah!
        }

        // Kondisi 4: baris lama sudah ditarik PACS (status <> 'NW') ATAU masih aktif untuk pasien lain.
        // JANGAN ubah baris lama! Buat Accession Number baru yang unik (<= 16 karakter) lalu INSERT baris baru.
        $payload['accessionnumber'] = buildUniqueFallbackAccession($koneksi, $payload['accessionnumber']);
        $usedFallbackAcc = true;
    }

    // Kondisi 1 (atau Kondisi 4 setelah fallback accession): INSERT baris baru dengan status = 'NW'
    mysqli_begin_transaction($koneksi);
    try {
        // Generate ID urut berikutnya secara aman
        $q_max = mysqli_query($koneksi, "SELECT COALESCE(MAX(id), 0) AS max_id FROM order_table FOR UPDATE");
        if (!$q_max) {
            throw new Exception('Gagal mengambil ID terakhir: ' . mysqli_error($koneksi));
        }
        $r_max = mysqli_fetch_assoc($q_max);
        $next_id = ((int)$r_max['max_id']) + 1;

        $sql_ins = "INSERT INTO order_table (
                        id,
                        no_rawat,
                        pid,
                        name,
                        accessionnumber,
                        namealias,
                        birthdate,
                        sex,
                        patientclass,
                        attendingdoctorid,
                        attendingdoctorname,
                        referringdoctorid,
                        referringdoctorname,
                        ambulatorystatus,
                        vipindicator,
                        admitdate,
                        status,
                        effectivedate,
                        relevantclinicalinfo,
                        `procedure`,
                        procedurename,
                        procedureenglishname,
                        modality,
                        enteringoganization,
                        specifiedradiologistid,
                        specifiedradiologistname,
                        phonenumber,
                        servicerequest
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $stmt = mysqli_prepare($koneksi, $sql_ins);
        if (!$stmt) {
            throw new Exception('Gagal prepare insert: ' . mysqli_error($koneksi));
        }

        $types = 'i' . str_repeat('s', 26) . 'i';
        mysqli_stmt_bind_param(
            $stmt,
            $types,
            $next_id,
            $payload['no_rawat'],
            $payload['pid'],
            $payload['name'],
            $payload['accessionnumber'],
            $payload['namealias'],
            $payload['birthdate'],
            $payload['sex'],
            $payload['patientclass'],
            $payload['attendingdoctorid'],
            $payload['attendingdoctorname'],
            $payload['referringdoctorid'],
            $payload['referringdoctorname'],
            $payload['ambulatorystatus'],
            $payload['vipindicator'],
            $payload['admitdate'],
            $payload['status'],
            $payload['effectivedate'],
            $payload['relevantclinicalinfo'],
            $payload['procedure'],
            $payload['procedurename'],
            $payload['procedureenglishname'],
            $payload['modality'],
            $payload['enteringoganization'],
            $payload['specifiedradiologistid'],
            $payload['specifiedradiologistname'],
            $payload['phonenumber'],
            $payload['servicerequest']
        );

        if (!mysqli_stmt_execute($stmt)) {
            $err = mysqli_stmt_error($stmt);
            mysqli_stmt_close($stmt);
            throw new Exception('Gagal menyimpan ke order_table: ' . $err);
        }
        mysqli_stmt_close($stmt);
        mysqli_commit($koneksi);

        return [
            'ok'              => true,
            'action'          => $usedFallbackAcc ? 'inserted_fallback_acc' : 'inserted',
            'id'              => $next_id,
            'accessionnumber' => $payload['accessionnumber'],
            'fallback_acc'    => $usedFallbackAcc
        ];
    } catch (Exception $e) {
        mysqli_rollback($koneksi);
        return ['ok' => false, 'msg' => $e->getMessage()];
    }
}

/**
 * Bersihkan baris order_table yang statusnya MASIH 'NW' (belum ditarik PACS, belum ada URL/report)
 * tetapi permintaannya sudah dihapus / dibatalkan di SIMRS Khanza.
 * Hapus dijalankan secara atomik dengan syarat `AND UPPER(TRIM(status)) = 'NW'`.
 */
function pacsCleanupOrphanNwOrders($koneksi, $startDate, $dryRun = false) {
    $startEff = formatYmd($startDate) . '000000';
    $out = [
        'checked' => 0,
        'deleted' => 0,
        'items'   => [],
        'errors'  => [],
    ];

    $sql = "SELECT ot.id, ot.no_rawat, ot.name, ot.`procedure`, ot.accessionnumber, ot.effectivedate
            FROM order_table ot
            WHERE UPPER(TRIM(COALESCE(ot.status, ''))) = 'NW'
              AND (ot.url IS NULL OR TRIM(ot.url) = '')
              AND (ot.publicurl IS NULL OR TRIM(ot.publicurl) = '')
              AND (ot.report IS NULL OR TRIM(ot.report) = '')
              AND ot.effectivedate >= ?
              AND NOT EXISTS (
                  SELECT 1
                  FROM permintaan_radiologi pr
                  INNER JOIN permintaan_pemeriksaan_radiologi ppr ON pr.noorder = ppr.noorder
                  INNER JOIN reg_periksa rp ON pr.no_rawat = rp.no_rawat
                  WHERE pr.no_rawat = ot.no_rawat
                    AND ppr.kd_jenis_prw = ot.`procedure`
                    AND rp.stts <> 'Batal'
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM periksa_radiologi per
                  WHERE per.no_rawat = ot.no_rawat
                    AND per.kd_jenis_prw = ot.`procedure`
              )
            ORDER BY ot.id ASC
            LIMIT 100";

    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) {
        $out['errors'][] = 'Prepare cleanup orphan NW gagal: ' . mysqli_error($koneksi);
        return $out;
    }
    mysqli_stmt_bind_param($stmt, 's', $startEff);
    if (!mysqli_stmt_execute($stmt)) {
        $out['errors'][] = 'Execute cleanup orphan NW gagal: ' . mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        return $out;
    }
    $res = mysqli_stmt_get_result($stmt);
    $orphans = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $orphans[] = $row;
        }
    }
    mysqli_stmt_close($stmt);

    $out['checked'] = count($orphans);
    if ($out['checked'] === 0) {
        return $out;
    }

    $delStmt = $dryRun ? null : mysqli_prepare(
        $koneksi,
        "DELETE FROM order_table WHERE id = ? AND UPPER(TRIM(COALESCE(status, ''))) = 'NW' LIMIT 1"
    );

    foreach ($orphans as $o) {
        $oid = (int)$o['id'];
        if ($dryRun) {
            $out['deleted']++;
            $out['items'][] = [
                'id'        => $oid,
                'no_rawat'  => $o['no_rawat'],
                'procedure' => $o['procedure'],
                'accession' => $o['accessionnumber'],
                'dry_run'   => true,
            ];
            continue;
        }
        if (!$delStmt) {
            $out['errors'][] = 'Prepare delete orphan NW gagal: ' . mysqli_error($koneksi);
            break;
        }
        mysqli_stmt_bind_param($delStmt, 'i', $oid);
        if (mysqli_stmt_execute($delStmt) && mysqli_stmt_affected_rows($delStmt) > 0) {
            $out['deleted']++;
            $out['items'][] = [
                'id'        => $oid,
                'no_rawat'  => $o['no_rawat'],
                'procedure' => $o['procedure'],
                'accession' => $o['accessionnumber'],
            ];
            pacsLog("CLEAN_NW ID=#{$oid} | {$o['no_rawat']} | {$o['procedure']} | Acc={$o['accessionnumber']} (permintaan dihapus/batal di SIMRS)");
        }
    }
    if ($delStmt) {
        mysqli_stmt_close($delStmt);
    }

    return $out;
}

// =========================================================================
// ENGINE AUTO-SYNC (DIPANGGIL CLI WORKER MAUPUN TOMBOL MANUAL DI WEB)
// =========================================================================

function pacsRunAutoSyncCycle($koneksi, array $cfg = null, $dryRun = false) {
    if ($cfg === null) {
        $cfg = pacsGetConfig();
    }
    $today = date('Y-m-d');
    $lookbackDays = max(1, (int)$cfg['lookback_days']);
    $startLookback = date('Y-m-d', strtotime('-' . ($lookbackDays - 1) . ' days'));
    $cutoffDate = (string)$cfg['cutoff_date'];
    $startDate = ($cutoffDate > $startLookback) ? $cutoffDate : $startLookback;
    $limit = max(1, (int)$cfg['max_batch_per_cycle']);
    $triggerMode = $cfg['trigger_mode'];
    $attendingId = (string)$cfg['attending_doctor_id'];

    $extraWhere = '';
    if ($triggerMode === 'sampel') {
        $extraWhere = " AND pr.tgl_sampel IS NOT NULL AND pr.tgl_sampel <> '0000-00-00' ";
    }

    $result = [
        'ok'           => true,
        'dry_run'      => (bool)$dryRun,
        'start_date'   => $startDate,
        'end_date'     => $today,
        'trigger_mode' => $triggerMode,
        'checked'      => 0,
        'sent'         => 0,
        'updated'      => 0,
        'cleaned_nw'   => 0,
        'duplicate'    => 0,
        'failed'       => 0,
        'items'        => [],
        'errors'       => [],
    ];

    // Langkah 1: Bersihkan order status 'NW' yang permintaannya sudah dihapus/batal di SIMRS
    $cleanRes = pacsCleanupOrphanNwOrders($koneksi, $startDate, $dryRun);
    $result['cleaned_nw'] = (int)$cleanRes['deleted'];
    if (!empty($cleanRes['errors'])) {
        $result['errors'] = array_merge($result['errors'], $cleanRes['errors']);
    }

    // Langkah 2: Cari permintaan radiologi yang belum masuk order_table ATAU masih berstatus 'NW'.
    // Cocokkan hanya pada (no_rawat, procedure) — JANGAN OR accessionnumber agar pasien berbeda yang
    // mendapat reuse noorder tidak pernah tersembunyi/terblokir.
    $sql = "SELECT pr.noorder, pr.no_rawat, pr.tgl_permintaan, pr.jam_permintaan,
                   ppr.kd_jenis_prw, jpr.nm_perawatan, p.nm_pasien,
                   ot.id AS existing_ot_id, ot.status AS existing_ot_status
            FROM permintaan_radiologi pr
            INNER JOIN permintaan_pemeriksaan_radiologi ppr ON pr.noorder = ppr.noorder
            INNER JOIN jns_perawatan_radiologi jpr ON ppr.kd_jenis_prw = jpr.kd_jenis_prw
            INNER JOIN reg_periksa rp ON pr.no_rawat = rp.no_rawat
            INNER JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
            LEFT JOIN order_table ot
                ON ot.no_rawat = pr.no_rawat AND ot.`procedure` = ppr.kd_jenis_prw
            WHERE pr.tgl_permintaan >= ?
              AND pr.tgl_permintaan <= ?
              AND rp.stts <> 'Batal'
              AND (ot.id IS NULL OR UPPER(TRIM(COALESCE(ot.status, ''))) = 'NW')
              {$extraWhere}
            ORDER BY pr.tgl_permintaan ASC, pr.jam_permintaan ASC, pr.noorder ASC, ppr.kd_jenis_prw ASC
            LIMIT {$limit}";

    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) {
        $result['ok'] = false;
        $result['errors'][] = 'Prepare query gagal: ' . mysqli_error($koneksi);
        return $result;
    }
    mysqli_stmt_bind_param($stmt, 'ss', $startDate, $today);
    if (!mysqli_stmt_execute($stmt)) {
        $err = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        $result['ok'] = false;
        $result['errors'][] = 'Execute query gagal: ' . $err;
        return $result;
    }
    $res = mysqli_stmt_get_result($stmt);
    $pending = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $pending[] = $row;
        }
    }
    mysqli_stmt_close($stmt);

    $result['checked'] = count($pending);
    foreach ($pending as $row) {
        $payload = buildOrderPayload($koneksi, $row['noorder'], $row['kd_jenis_prw'], $attendingId);
        if (!$payload) {
            $result['failed']++;
            $msg = "{$row['noorder']} / {$row['kd_jenis_prw']}: gagal menyusun payload";
            $result['errors'][] = $msg;
            pacsLog("ERR {$msg}");
            continue;
        }

        if ($dryRun) {
            if (!empty($row['existing_ot_id'])) {
                $qEx = mysqli_prepare($koneksi, "SELECT * FROM order_table WHERE id = ? LIMIT 1");
                $exRow = null;
                if ($qEx) {
                    $exId = (int)$row['existing_ot_id'];
                    mysqli_stmt_bind_param($qEx, 'i', $exId);
                    mysqli_stmt_execute($qEx);
                    $rEx = mysqli_stmt_get_result($qEx);
                    $exRow = $rEx ? mysqli_fetch_assoc($rEx) : null;
                    mysqli_stmt_close($qEx);
                }
                if ($exRow && pacsPayloadDiffersFromOrderRow($exRow, $payload)) {
                    $result['updated']++;
                    $result['items'][] = [
                        'action'     => 'would_update_nw',
                        'id'         => (int)$row['existing_ot_id'],
                        'noorder'    => $row['noorder'],
                        'no_rawat'   => $payload['no_rawat'],
                        'procedure'  => $payload['procedure'],
                        'modality'   => $payload['modality'],
                        'accession'  => $payload['accessionnumber'],
                        'dry_run'    => true,
                    ];
                } else {
                    $result['duplicate']++;
                }
            } else {
                $result['sent']++;
                $result['items'][] = [
                    'action'     => 'would_insert',
                    'noorder'    => $row['noorder'],
                    'no_rawat'   => $payload['no_rawat'],
                    'procedure'  => $payload['procedure'],
                    'modality'   => $payload['modality'],
                    'accession'  => $payload['accessionnumber'],
                    'dry_run'    => true,
                ];
            }
            continue;
        }

        $ins = insertOrderToPacs($koneksi, $payload);
        if (!empty($ins['ok'])) {
            $action = $ins['action'] ?? 'inserted';
            if ($action === 'updated' || $action === 'updated_reassigned') {
                $result['updated']++;
                $result['items'][] = [
                    'action'    => $action,
                    'id'        => $ins['id'],
                    'noorder'   => $row['noorder'],
                    'no_rawat'  => $payload['no_rawat'],
                    'procedure' => $payload['procedure'],
                    'modality'  => $payload['modality'],
                    'accession' => $ins['accessionnumber'],
                ];
                $tagLog = ($action === 'updated_reassigned') ? 'UPD_REASSIGN' : 'UPD_NW';
                pacsLog("{$tagLog} ID=#{$ins['id']} | {$row['noorder']} | {$payload['no_rawat']} | {$payload['procedure']} ({$payload['modality']}) | Acc={$ins['accessionnumber']}");
            } else {
                $result['sent']++;
                $result['items'][] = [
                    'action'    => $action,
                    'id'        => $ins['id'],
                    'noorder'   => $row['noorder'],
                    'no_rawat'  => $payload['no_rawat'],
                    'procedure' => $payload['procedure'],
                    'modality'  => $payload['modality'],
                    'accession' => $ins['accessionnumber'],
                ];
                $fbNote = !empty($ins['fallback_acc']) ? ' [FALLBACK_ACC]' : '';
                pacsLog("SENT ID=#{$ins['id']} | {$row['noorder']} | {$payload['no_rawat']} | {$payload['procedure']} ({$payload['modality']}) | Acc={$ins['accessionnumber']}{$fbNote}");
            }
        } elseif (!empty($ins['duplicate'])) {
            $result['duplicate']++;
        } else {
            $result['failed']++;
            $errMsg = "{$row['noorder']} / {$payload['procedure']}: " . ($ins['msg'] ?? 'error');
            $result['errors'][] = $errMsg;
            pacsLog("ERR {$errMsg}");
        }
    }

    return $result;
}

// =========================================================================
// ENGINE SYNC HASIL BACA (EXPERTISE): order_table.report (status=FN) -> hasil_radiologi.hasil
// =========================================================================

function pacsLoadReportSyncState() {
    if (!file_exists(PACS_REPORT_STATE_FILE)) {
        return [];
    }
    $decoded = @json_decode((string)@file_get_contents(PACS_REPORT_STATE_FILE), true);
    return is_array($decoded) ? $decoded : [];
}

function pacsSaveReportSyncState(array $state) {
    pacsEnsureLogDir();
    // Jaga ukuran file state tetap ringkas (simpan maks 5000 entri terbaru)
    if (count($state) > 5000) {
        uasort($state, function ($a, $b) {
            return strcmp((string)($b['synced_at'] ?? ''), (string)($a['synced_at'] ?? ''));
        });
        $state = array_slice($state, 0, 5000, true);
    }
    @file_put_contents(
        PACS_REPORT_STATE_FILE,
        json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
}

/**
 * Cari pasangan (tgl_periksa, jam) pada periksa_radiologi yang cocok untuk 1 baris order_table.
 * Wajib cocok dengan periksa_radiologi agar tampil di UI & cetakan Hasil Radiologi SIMRS Khanza.
 */
function pacsResolvePeriksaKey($koneksi, array $otRow) {
    $noRawat = trim((string)($otRow['no_rawat'] ?? ''));
    $kdPrw   = trim((string)($otRow['procedure'] ?? ''));
    $acc     = trim((string)($otRow['accessionnumber'] ?? ''));
    if ($noRawat === '' || $kdPrw === '') {
        return null;
    }

    // 1. Cek apakah ada permintaan_radiologi dengan tgl_hasil/jam_hasil yang cocok dengan accessionnumber
    $noOrderMatch = null;
    if ($acc !== '') {
        $sqlPr = "SELECT pr.noorder, pr.tgl_hasil, pr.jam_hasil
                  FROM permintaan_radiologi pr
                  WHERE pr.no_rawat = ?
                    AND (CONCAT(REPLACE(pr.noorder, 'PR', ''), ?) = ? OR pr.noorder = ?)
                  ORDER BY pr.tgl_permintaan DESC, pr.jam_permintaan DESC
                  LIMIT 1";
        if ($stPr = mysqli_prepare($koneksi, $sqlPr)) {
            mysqli_stmt_bind_param($stPr, 'ssss', $noRawat, $kdPrw, $acc, $acc);
            mysqli_stmt_execute($stPr);
            $rPr = mysqli_stmt_get_result($stPr);
            if ($rPr && ($prRow = mysqli_fetch_assoc($rPr))) {
                $noOrderMatch = $prRow['noorder'];
                if (!empty($prRow['tgl_hasil']) && $prRow['tgl_hasil'] !== '0000-00-00'
                    && !empty($prRow['jam_hasil']) && $prRow['jam_hasil'] !== '00:00:00') {
                    // Verifikasi bahwa kunci ini benar ada di periksa_radiologi
                    $stChk = mysqli_prepare($koneksi, "SELECT tgl_periksa, jam FROM periksa_radiologi WHERE no_rawat = ? AND kd_jenis_prw = ? AND tgl_periksa = ? AND jam = ? LIMIT 1");
                    if ($stChk) {
                        mysqli_stmt_bind_param($stChk, 'ssss', $noRawat, $kdPrw, $prRow['tgl_hasil'], $prRow['jam_hasil']);
                        mysqli_stmt_execute($stChk);
                        $rChk = mysqli_stmt_get_result($stChk);
                        if ($rChk && ($hit = mysqli_fetch_assoc($rChk))) {
                            mysqli_stmt_close($stChk);
                            mysqli_stmt_close($stPr);
                            return [
                                'no_rawat'    => $noRawat,
                                'tgl_periksa' => $hit['tgl_periksa'],
                                'jam'         => $hit['jam'],
                                'noorder'     => $noOrderMatch,
                            ];
                        }
                        mysqli_stmt_close($stChk);
                    }
                }
            }
            mysqli_stmt_close($stPr);
        }
    }

    // 2. Cari langsung di periksa_radiologi berdasarkan (no_rawat, kd_jenis_prw) terbaru
    $sqlPer = "SELECT tgl_periksa, jam
               FROM periksa_radiologi
               WHERE no_rawat = ? AND kd_jenis_prw = ?
               ORDER BY tgl_periksa DESC, jam DESC
               LIMIT 1";
    if ($stPer = mysqli_prepare($koneksi, $sqlPer)) {
        mysqli_stmt_bind_param($stPer, 'ss', $noRawat, $kdPrw);
        mysqli_stmt_execute($stPer);
        $rPer = mysqli_stmt_get_result($stPer);
        if ($rPer && ($perRow = mysqli_fetch_assoc($rPer))) {
            mysqli_stmt_close($stPer);
            return [
                'no_rawat'    => $noRawat,
                'tgl_periksa' => $perRow['tgl_periksa'],
                'jam'         => $perRow['jam'],
                'noorder'     => $noOrderMatch,
            ];
        }
        mysqli_stmt_close($stPer);
    }

    return null;
}

/**
 * Sinkronisasi 1 baris order_table (by ID) ke hasil_radiologi secara manual dari tombol UI
 */
function pacsSyncSingleOrderReport($koneksi, $orderId, $forceOverwriteManual = false) {
    $cfg = pacsGetConfig();
    $statusReq = strtoupper(trim((string)$cfg['report_status_filter']));
    if ($statusReq === '') $statusReq = 'FN';

    $stmt = mysqli_prepare($koneksi, "SELECT id, no_rawat, accessionnumber, `procedure`, procedurename, status, report, approvedate, approvetime, approver FROM order_table WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return ['ok' => false, 'msg' => 'Gagal query order_table: ' . mysqli_error($koneksi)];
    }
    mysqli_stmt_bind_param($stmt, 'i', $orderId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $ot = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    if (!$ot) {
        return ['ok' => false, 'msg' => 'Data order_table tidak ditemukan.'];
    }
    $otStatus = strtoupper(trim((string)($ot['status'] ?? '')));
    if ($otStatus !== $statusReq) {
        return ['ok' => false, 'msg' => "Status PACS masih '{$otStatus}' (wajib '{$statusReq}' agar hasil final)."];
    }
    $reportRaw = (string)($ot['report'] ?? '');
    if (trim($reportRaw) === '') {
        return ['ok' => false, 'msg' => 'Field report di order_table masih kosong.'];
    }

    $key = pacsResolvePeriksaKey($koneksi, $ot);
    if (!$key) {
        return ['ok' => false, 'msg' => "Data periksa_radiologi belum diinput petugas di SIMRS Khanza untuk No. Rawat {$ot['no_rawat']} ({$ot['procedure']}). Input tindakan radiologi di Khanza terlebih dahulu."];
    }

    return pacsApplyReportToHasilRadiologi($koneksi, $key, [$ot], $forceOverwriteManual, true, false);
}

/**
 * Tulis atau update hasil_radiologi untuk satu kunci (no_rawat, tgl_periksa, jam).
 * Format isi: Opsi A — persis isi field order_table.report apa adanya.
 * Bila beberapa order_table FN berbagi (no_rawat, tgl_periksa, jam) yang persis sama, digabung dengan pemisah baris kosong.
 */
function pacsApplyReportToHasilRadiologi($koneksi, array $key, array $otRows, $forceOverwriteManual = false, $allowUpdate = true, $dryRun = false) {
    $noRawat    = $key['no_rawat'];
    $tglPeriksa = $key['tgl_periksa'];
    $jam        = $key['jam'];
    $noorder    = $key['noorder'] ?? null;

    // Susun isi report apa adanya (Opsi A)
    $parts = [];
    $orderIds = [];
    foreach ($otRows as $r) {
        $rep = (string)($r['report'] ?? '');
        if (trim($rep) !== '') {
            $parts[] = $rep;
            $orderIds[] = (int)$r['id'];
        }
    }
    if (empty($parts)) {
        return ['ok' => false, 'action' => 'empty', 'msg' => 'Report kosong.'];
    }
    $finalReport = (count($parts) === 1) ? $parts[0] : implode("\n\n", $parts);
    $newHash = md5($finalReport);
    $stateKey = "{$noRawat}|{$tglPeriksa}|{$jam}";

    // Cek apakah sudah ada baris di hasil_radiologi
    $existingExists = false;
    $existingHasil  = '';
    $stChk = mysqli_prepare($koneksi, "SELECT hasil FROM hasil_radiologi WHERE no_rawat = ? AND tgl_periksa = ? AND jam = ? LIMIT 1");
    if (!$stChk) {
        return ['ok' => false, 'action' => 'error', 'msg' => 'Prepare cek hasil_radiologi gagal: ' . mysqli_error($koneksi)];
    }
    mysqli_stmt_bind_param($stChk, 'sss', $noRawat, $tglPeriksa, $jam);
    mysqli_stmt_execute($stChk);
    $rChk = mysqli_stmt_get_result($stChk);
    if ($rChk && ($hrRow = mysqli_fetch_assoc($rChk))) {
        $existingExists = true;
        $existingHasil = (string)$hrRow['hasil'];
    }
    mysqli_stmt_close($stChk);

    $state = pacsLoadReportSyncState();
    $tracked = isset($state[$stateKey]) && is_array($state[$stateKey]) ? $state[$stateKey] : null;

    // Jika sudah persis sama -> tidak perlu tulis ulang
    if ($existingExists && $existingHasil === $finalReport) {
        if (!$dryRun && (!$tracked || ($tracked['hash'] ?? '') !== $newHash)) {
            $state[$stateKey] = [
                'hash'      => $newHash,
                'order_ids' => $orderIds,
                'synced_at' => date('Y-m-d H:i:s'),
            ];
            pacsSaveReportSyncState($state);
        }
        return ['ok' => true, 'action' => 'unchanged', 'msg' => 'Sudah sinkron (isi identik).'];
    }

    // Jika sudah ada isi di hasil_radiologi tapi berbeda
    if ($existingExists) {
        if (!$allowUpdate && trim($existingHasil) !== '') {
            return ['ok' => true, 'action' => 'skipped_existing', 'msg' => 'Sudah ada hasil dan mode update nonaktif.'];
        }
        $isManagedByPacs = ($tracked !== null) || (trim($existingHasil) === '');
        if (!$isManagedByPacs && !$forceOverwriteManual) {
            return [
                'ok'     => true,
                'action' => 'skipped_manual',
                'msg'    => "Sudah terisi manual di Khanza untuk {$noRawat} ({$tglPeriksa} {$jam}); dilewati agar tidak menimpa ketikan manual.",
            ];
        }

        if ($dryRun) {
            return ['ok' => true, 'action' => 'updated', 'msg' => '[DRY-RUN] Akan meng-update hasil_radiologi (revisi/addendum PACS).'];
        }

        $stUpd = mysqli_prepare($koneksi, "UPDATE hasil_radiologi SET hasil = ? WHERE no_rawat = ? AND tgl_periksa = ? AND jam = ?");
        if (!$stUpd) {
            return ['ok' => false, 'action' => 'error', 'msg' => 'Prepare UPDATE hasil_radiologi gagal: ' . mysqli_error($koneksi)];
        }
        mysqli_stmt_bind_param($stUpd, 'ssss', $finalReport, $noRawat, $tglPeriksa, $jam);
        $ok = mysqli_stmt_execute($stUpd);
        $err = mysqli_stmt_error($stUpd);
        mysqli_stmt_close($stUpd);
        if (!$ok) {
            return ['ok' => false, 'action' => 'error', 'msg' => 'Gagal UPDATE hasil_radiologi: ' . $err];
        }

        $state[$stateKey] = [
            'hash'      => $newHash,
            'order_ids' => $orderIds,
            'synced_at' => date('Y-m-d H:i:s'),
        ];
        pacsSaveReportSyncState($state);

        $idTag = implode(',', $orderIds);
        pacsLog("REPORT_UPD Order=#{$idTag} | {$noRawat} | {$tglPeriksa} {$jam} | len=" . strlen($finalReport));
        return ['ok' => true, 'action' => 'updated', 'msg' => "Hasil radiologi berhasil diperbarui (revisi PACS) untuk {$noRawat} ({$tglPeriksa} {$jam})."];
    }

    // Kasus INSERT baru ke hasil_radiologi
    if ($dryRun) {
        return ['ok' => true, 'action' => 'inserted', 'msg' => '[DRY-RUN] Akan menyimpan hasil baru ke hasil_radiologi.'];
    }

    $stIns = mysqli_prepare($koneksi, "INSERT INTO hasil_radiologi (no_rawat, tgl_periksa, jam, hasil) VALUES (?, ?, ?, ?)");
    if (!$stIns) {
        return ['ok' => false, 'action' => 'error', 'msg' => 'Prepare INSERT hasil_radiologi gagal: ' . mysqli_error($koneksi)];
    }
    mysqli_stmt_bind_param($stIns, 'ssss', $noRawat, $tglPeriksa, $jam, $finalReport);
    $ok = mysqli_stmt_execute($stIns);
    $err = mysqli_stmt_error($stIns);
    mysqli_stmt_close($stIns);
    if (!$ok) {
        return ['ok' => false, 'action' => 'error', 'msg' => 'Gagal INSERT hasil_radiologi: ' . $err];
    }

    // Perbarui tgl_hasil & jam_hasil di permintaan_radiologi jika masih kosong (0000-00-00)
    if (!empty($noorder)) {
        if ($stPrUpd = mysqli_prepare($koneksi, "UPDATE permintaan_radiologi SET tgl_hasil = ?, jam_hasil = ? WHERE noorder = ? AND (tgl_hasil IS NULL OR tgl_hasil = '0000-00-00')")) {
            mysqli_stmt_bind_param($stPrUpd, 'sss', $tglPeriksa, $jam, $noorder);
            @mysqli_stmt_execute($stPrUpd);
            mysqli_stmt_close($stPrUpd);
        }
    }

    $state[$stateKey] = [
        'hash'      => $newHash,
        'order_ids' => $orderIds,
        'synced_at' => date('Y-m-d H:i:s'),
    ];
    pacsSaveReportSyncState($state);

    $idTag = implode(',', $orderIds);
    pacsLog("REPORT_INS Order=#{$idTag} | {$noRawat} | {$tglPeriksa} {$jam} | len=" . strlen($finalReport));
    return ['ok' => true, 'action' => 'inserted', 'msg' => "Hasil radiologi berhasil disimpan ke SIMRS untuk {$noRawat} ({$tglPeriksa} {$jam})."];
}

/**
 * Siklus Auto-Sync Fase 2: Tarik hasil baca PACS (order_table.status = 'FN' & report tidak kosong)
 * dan kirim otomatis ke tabel hasil_radiologi.hasil (insert baru + update bila ada revisi/addendum).
 */
function pacsRunReportSyncCycle($koneksi, array $cfg = null, $dryRun = false) {
    if ($cfg === null) {
        $cfg = pacsGetConfig();
    }

    $statusReq    = strtoupper(trim((string)($cfg['report_status_filter'] ?? 'FN')));
    if ($statusReq === '') $statusReq = 'FN';
    $lookbackDays = max(1, (int)($cfg['report_lookback_days'] ?? 14));
    $allowUpdate  = !empty($cfg['report_update_existing']);
    $startDate    = date('Y-m-d', strtotime('-' . ($lookbackDays - 1) . ' days'));
    $startYmd     = formatYmd($startDate);
    $startYmdHis  = $startYmd . '000000';

    $result = [
        'ok'              => true,
        'dry_run'         => (bool)$dryRun,
        'status_filter'   => $statusReq,
        'start_date'      => $startDate,
        'checked'         => 0,
        'inserted'        => 0,
        'updated'         => 0,
        'unchanged'       => 0,
        'waiting_periksa' => 0,
        'skipped_manual'  => 0,
        'failed'          => 0,
        'items'           => [],
        'errors'          => [],
    ];

    $sql = "SELECT id, no_rawat, accessionnumber, `procedure`, procedurename, status, report,
                   effectivedate, approvedate, approvetime, approver
            FROM order_table
            WHERE UPPER(TRIM(status)) = ?
              AND report IS NOT NULL
              AND TRIM(report) <> ''
              AND no_rawat IS NOT NULL
              AND TRIM(no_rawat) <> ''
              AND (
                  (approvedate IS NOT NULL AND TRIM(approvedate) <> '' AND LEFT(approvedate, 8) >= ?)
                  OR (effectivedate IS NOT NULL AND TRIM(effectivedate) <> '' AND effectivedate >= ?)
                  OR ((approvedate IS NULL OR TRIM(approvedate) = '') AND (effectivedate IS NULL OR TRIM(effectivedate) = ''))
              )
            ORDER BY id ASC
            LIMIT 300";

    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) {
        $result['ok'] = false;
        $result['errors'][] = 'Prepare query sync hasil gagal: ' . mysqli_error($koneksi);
        return $result;
    }
    mysqli_stmt_bind_param($stmt, 'sss', $statusReq, $startYmd, $startYmdHis);
    if (!mysqli_stmt_execute($stmt)) {
        $err = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        $result['ok'] = false;
        $result['errors'][] = 'Execute query sync hasil gagal: ' . $err;
        return $result;
    }

    $res = mysqli_stmt_get_result($stmt);
    $candidates = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $candidates[] = $row;
        }
    }
    mysqli_stmt_close($stmt);

    $result['checked'] = count($candidates);
    if (empty($candidates)) {
        return $result;
    }

    // Kelompokkan berdasarkan kunci (no_rawat, tgl_periksa, jam) agar multi-item di jam sama tidak saling menimpa
    $grouped = [];
    foreach ($candidates as $ot) {
        $key = pacsResolvePeriksaKey($koneksi, $ot);
        if (!$key) {
            $result['waiting_periksa']++;
            continue;
        }
        $gk = $key['no_rawat'] . '|' . $key['tgl_periksa'] . '|' . $key['jam'];
        if (!isset($grouped[$gk])) {
            $grouped[$gk] = [
                'key'  => $key,
                'rows' => [],
            ];
        }
        $grouped[$gk]['rows'][] = $ot;
    }

    foreach ($grouped as $grp) {
        $apply = pacsApplyReportToHasilRadiologi($koneksi, $grp['key'], $grp['rows'], false, $allowUpdate, $dryRun);
        if (empty($apply['ok'])) {
            $result['failed']++;
            $errMsg = "{$grp['key']['no_rawat']} ({$grp['key']['tgl_periksa']} {$grp['key']['jam']}): " . ($apply['msg'] ?? 'error');
            $result['errors'][] = $errMsg;
            pacsLog("REPORT_ERR {$errMsg}");
            continue;
        }

        $act = $apply['action'] ?? '';
        if ($act === 'inserted') {
            $result['inserted']++;
            $result['items'][] = [
                'action'      => 'inserted',
                'no_rawat'    => $grp['key']['no_rawat'],
                'tgl_periksa' => $grp['key']['tgl_periksa'],
                'jam'         => $grp['key']['jam'],
            ];
        } elseif ($act === 'updated') {
            $result['updated']++;
            $result['items'][] = [
                'action'      => 'updated',
                'no_rawat'    => $grp['key']['no_rawat'],
                'tgl_periksa' => $grp['key']['tgl_periksa'],
                'jam'         => $grp['key']['jam'],
            ];
        } elseif ($act === 'skipped_manual') {
            $result['skipped_manual']++;
        } else {
            $result['unchanged']++;
        }
    }

    return $result;
}
