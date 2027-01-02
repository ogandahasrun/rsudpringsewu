<?php
include 'koneksi.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pacs_helper.php';

// =========================================================================
// AJAX ENDPOINTS
// =========================================================================
if (isset($_REQUEST['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $ajax = $_REQUEST['ajax'];

    // 1. Preview payload 42 field sebelum dikirim
    if ($ajax === 'preview') {
        $noorder = $_GET['noorder'] ?? '';
        $kd_jenis_prw = $_GET['kd_jenis_prw'] ?? '';
        $attending_id = $_GET['attending_id'] ?? '';
        $modality = $_GET['modality'] ?? '';

        $payload = buildOrderPayload($koneksi, $noorder, $kd_jenis_prw, $attending_id, $modality);
        if (!$payload) {
            echo json_encode(['ok' => false, 'msg' => 'Data permintaan radiologi tidak ditemukan.']);
            exit;
        }

        // Hitung preview next ID
        $q_max = mysqli_query($koneksi, "SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM order_table");
        $next_id = ($q_max && $rm = mysqli_fetch_assoc($q_max)) ? (int)$rm['next_id'] : 1;

        echo json_encode(['ok' => true, 'next_id' => $next_id, 'payload' => $payload]);
        exit;
    }

    // 2. Kirim 1 item ke order_table
    if ($ajax === 'kirim_satu' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $noorder = $_POST['noorder'] ?? '';
        $kd_jenis_prw = $_POST['kd_jenis_prw'] ?? '';
        $attending_id = $_POST['attending_id'] ?? '';
        $modality = $_POST['modality'] ?? '';
        $accession = $_POST['accessionnumber'] ?? '';

        $payload = buildOrderPayload($koneksi, $noorder, $kd_jenis_prw, $attending_id, $modality, $accession);
        if (!$payload) {
            echo json_encode(['ok' => false, 'msg' => 'Data permintaan tidak ditemukan di database.']);
            exit;
        }
        $res = insertOrderToPacs($koneksi, $payload);
        echo json_encode($res);
        exit;
    }

    // 3. Kirim banyak (batch) ke order_table
    if ($ajax === 'kirim_batch' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $items_json = $_POST['items'] ?? '[]';
        $attending_id = $_POST['attending_id'] ?? '';
        $items = json_decode($items_json, true);

        if (!is_array($items) || count($items) === 0) {
            echo json_encode(['ok' => false, 'msg' => 'Tidak ada item yang dipilih.']);
            exit;
        }

        $berhasil = 0;
        $diperbarui = 0;
        $duplikat = 0;
        $gagal = 0;
        $errors = [];

        foreach ($items as $it) {
            $noorder = $it['noorder'] ?? '';
            $kd_jenis_prw = $it['kd_jenis_prw'] ?? '';
            $modality = $it['modality'] ?? '';
            if ($noorder === '' || $kd_jenis_prw === '') continue;

            $payload = buildOrderPayload($koneksi, $noorder, $kd_jenis_prw, $attending_id, $modality);
            if (!$payload) {
                $gagal++;
                $errors[] = "$noorder / $kd_jenis_prw: data tidak ditemukan";
                continue;
            }
            $res = insertOrderToPacs($koneksi, $payload);
            if ($res['ok']) {
                $act = $res['action'] ?? 'inserted';
                if ($act === 'updated' || $act === 'updated_reassigned') {
                    $diperbarui++;
                } else {
                    $berhasil++;
                }
            } elseif (!empty($res['duplicate'])) {
                $duplikat++;
            } else {
                $gagal++;
                $errors[] = "$noorder / $kd_jenis_prw: " . ($res['msg'] ?? 'error');
            }
        }

        echo json_encode([
            'ok' => true,
            'berhasil' => $berhasil,
            'diperbarui' => $diperbarui,
            'duplikat' => $duplikat,
            'gagal' => $gagal,
            'errors' => $errors
        ]);
        exit;
    }

    // 4. Detail baris di order_table
    if ($ajax === 'detail_order') {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $stmt = mysqli_prepare($koneksi, "SELECT * FROM order_table WHERE id = ? LIMIT 1");
        if (!$stmt) {
            echo json_encode(['ok' => false, 'msg' => mysqli_error($koneksi)]);
            exit;
        }
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);

        if (!$row) {
            echo json_encode(['ok' => false, 'msg' => 'Data order_table tidak ditemukan.']);
            exit;
        }
        echo json_encode(['ok' => true, 'data' => $row]);
        exit;
    }

    // 5. Hapus baris dari order_table
    if ($ajax === 'hapus_order' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $stmt = mysqli_prepare($koneksi, "DELETE FROM order_table WHERE id = ? LIMIT 1");
        if (!$stmt) {
            echo json_encode(['ok' => false, 'msg' => mysqli_error($koneksi)]);
            exit;
        }
        mysqli_stmt_bind_param($stmt, 'i', $id);
        $ok = mysqli_stmt_execute($stmt);
        $affected = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);

        echo json_encode([
            'ok' => ($ok && $affected > 0),
            'msg' => ($ok && $affected > 0) ? 'Data order berhasil dihapus.' : 'Data gagal dihapus atau sudah tidak ada.'
        ]);
        exit;
    }

    // 6. Simpan pengaturan Auto-Sync PACS (Order + Hasil Radiologi)
    if ($ajax === 'autosync_save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $ok = pacsSaveConfig([
            'enabled'                => !empty($_POST['enabled']),
            'trigger_mode'           => $_POST['trigger_mode'] ?? 'permintaan',
            'interval_seconds'       => isset($_POST['interval_seconds']) ? (int)$_POST['interval_seconds'] : 15,
            'lookback_days'          => isset($_POST['lookback_days']) ? (int)$_POST['lookback_days'] : 1,
            'cutoff_date'            => $_POST['cutoff_date'] ?? date('Y-m-d'),
            'report_sync_enabled'    => isset($_POST['report_sync_enabled']) ? !empty($_POST['report_sync_enabled']) : true,
            'report_status_filter'   => 'FN',
            'report_lookback_days'   => isset($_POST['report_lookback_days']) ? (int)$_POST['report_lookback_days'] : 14,
            'report_update_existing' => isset($_POST['report_update_existing']) ? !empty($_POST['report_update_existing']) : true,
        ]);
        echo json_encode([
            'ok'  => $ok,
            'msg' => $ok ? 'Pengaturan Auto-Sync (Order & Hasil Radiologi) berhasil disimpan.' : 'Gagal menyimpan pacs_sync_config.php (cek izin tulis).',
            'cfg' => pacsGetConfig(),
        ]);
        exit;
    }

    // 7. Jalankan 1 siklus Auto-Sync sekarang (Order -> PACS + Hasil FN -> hasil_radiologi)
    if ($ajax === 'autosync_run_now' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $cfg = pacsGetConfig();
        $res = pacsRunAutoSyncCycle($koneksi, $cfg, false);
        $rep = pacsRunReportSyncCycle($koneksi, $cfg, false);
        pacsLog(
            "WEB_SYNC ORDER[range={$res['start_date']}..{$res['end_date']} checked={$res['checked']} sent={$res['sent']} upd={$res['updated']} clean_nw={$res['cleaned_nw']} failed={$res['failed']}]"
            . " | REPORT[status={$rep['status_filter']} checked={$rep['checked']} ins={$rep['inserted']} upd={$rep['updated']} wait={$rep['waiting_periksa']} skip_manual={$rep['skipped_manual']} failed={$rep['failed']}]"
        );
        echo json_encode([
            'ok'     => !empty($res['ok']) && !empty($rep['ok']),
            'order'  => $res,
            'report' => $rep,
            // Kompatibilitas field lama
            'checked'    => $res['checked'],
            'sent'       => $res['sent'],
            'updated'    => $res['updated'],
            'cleaned_nw' => $res['cleaned_nw'],
            'failed'     => $res['failed'] + $rep['failed'],
            'errors'     => array_merge($res['errors'] ?? [], $rep['errors'] ?? []),
        ]);
        exit;
    }

    // 8. Tarik / Sync 1 hasil baca (status FN) dari order_table -> hasil_radiologi secara manual
    if ($ajax === 'sync_report_satu' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $force = !empty($_POST['force']);
        $res = pacsSyncSingleOrderReport($koneksi, $id, $force);
        echo json_encode($res);
        exit;
    }

    echo json_encode(['ok' => false, 'msg' => 'Aksi tidak dikenal.']);
    exit;
}

// Status & konfigurasi Auto-Sync PACS
$pacsCfg    = pacsGetConfig();
$pacsDaemon = pacsGetDaemonStatus();
$pacsLogs   = pacsReadRecentLogs(12);

// =========================================================================
// FILTER & DATA LOADING UNTUK HALAMAN UTAMA
// =========================================================================
$tgl_awal = isset($_GET['tgl_awal']) && $_GET['tgl_awal'] !== '' ? $_GET['tgl_awal'] : date('Y-m-d');
$tgl_akhir = isset($_GET['tgl_akhir']) && $_GET['tgl_akhir'] !== '' ? $_GET['tgl_akhir'] : date('Y-m-d');
$filter_status = isset($_GET['status']) ? $_GET['status'] : '';
$filter_kirim = isset($_GET['status_kirim']) ? $_GET['status_kirim'] : '';
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';
$active_tab = isset($_GET['tab']) && $_GET['tab'] === 'terkirim' ? 'terkirim' : 'permintaan';

$default_rad = getDefaultRadiologist($koneksi);
$selected_rad = isset($_GET['dokter_rad']) ? $_GET['dokter_rad'] : $default_rad['kd_dokter'];
$radiologist_list = getRadiologistList($koneksi);

// Query daftar permintaan radiologi
$where = ["pr.tgl_permintaan BETWEEN ? AND ?"];
$params = [$tgl_awal, $tgl_akhir];
$types = 'ss';

if ($filter_status === 'ralan' || $filter_status === 'ranap') {
    $where[] = "pr.status = ?";
    $params[] = $filter_status;
    $types .= 's';
}

if ($keyword !== '') {
    $kw = '%' . $keyword . '%';
    $where[] = "(pr.noorder LIKE ? OR pr.no_rawat LIKE ? OR p.no_rkm_medis LIKE ? OR p.nm_pasien LIKE ? OR jpr.nm_perawatan LIKE ?)";
    array_push($params, $kw, $kw, $kw, $kw, $kw);
    $types .= 'sssss';
}

$sql_list = "SELECT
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
                ot.id AS pacs_id,
                ot.accessionnumber AS pacs_accession,
                ot.status AS pacs_status,
                ot.modality AS pacs_modality,
                ot.approver AS pacs_approver,
                ot.url AS pacs_url,
                ot.publicurl AS pacs_publicurl,
                ot.report AS pacs_report,
                (
                    SELECT COUNT(*)
                    FROM periksa_radiologi per
                    WHERE per.no_rawat = pr.no_rawat AND per.kd_jenis_prw = ppr.kd_jenis_prw
                ) AS has_periksa_simrs,
                (
                    SELECT COUNT(*)
                    FROM periksa_radiologi per
                    INNER JOIN hasil_radiologi hr
                        ON hr.no_rawat = per.no_rawat AND hr.tgl_periksa = per.tgl_periksa AND hr.jam = per.jam
                    WHERE per.no_rawat = pr.no_rawat AND per.kd_jenis_prw = ppr.kd_jenis_prw
                      AND TRIM(hr.hasil) <> ''
                ) AS has_hasil_simrs
            FROM permintaan_radiologi pr
            INNER JOIN permintaan_pemeriksaan_radiologi ppr ON pr.noorder = ppr.noorder
            INNER JOIN jns_perawatan_radiologi jpr ON ppr.kd_jenis_prw = jpr.kd_jenis_prw
            INNER JOIN reg_periksa rp ON pr.no_rawat = rp.no_rawat
            INNER JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
            LEFT JOIN poliklinik pol ON rp.kd_poli = pol.kd_poli
            LEFT JOIN dokter d_ref ON pr.dokter_perujuk = d_ref.kd_dokter
            LEFT JOIN satu_sehat_mapping_radiologi ssmr ON ppr.kd_jenis_prw = ssmr.kd_jenis_prw
            LEFT JOIN mapping_modality_radiologi mmr ON ppr.kd_jenis_prw = mmr.kd_jenis_prw
            LEFT JOIN order_table ot ON ot.no_rawat = pr.no_rawat AND ot.`procedure` = ppr.kd_jenis_prw
            WHERE " . implode(' AND ', $where) . "
            ORDER BY pr.tgl_permintaan DESC, pr.jam_permintaan DESC, pr.noorder DESC
            LIMIT 500";

$permintaan_rows = [];
$stmt_list = mysqli_prepare($koneksi, $sql_list);
if ($stmt_list) {
    mysqli_stmt_bind_param($stmt_list, $types, ...$params);
    mysqli_stmt_execute($stmt_list);
    $res_list = mysqli_stmt_get_result($stmt_list);
    if ($res_list) {
        while ($r = mysqli_fetch_assoc($res_list)) {
            $is_sent = !empty($r['pacs_id']);
            if ($filter_kirim === 'belum' && $is_sent) continue;
            if ($filter_kirim === 'sudah' && !$is_sent) continue;
            $permintaan_rows[] = $r;
        }
    }
    mysqli_stmt_close($stmt_list);
}

$total_permintaan = count($permintaan_rows);
$total_sudah = 0;
$total_belum = 0;
foreach ($permintaan_rows as $pr_item) {
    if (!empty($pr_item['pacs_id'])) $total_sudah++;
    else $total_belum++;
}

// Query monitoring order_table
$ot_where = [];
$ot_params = [];
$ot_types = '';

$tgl_awal_ymd = formatYmd($tgl_awal) . '000000';
$tgl_akhir_ymd = formatYmd($tgl_akhir) . '235959';
$ot_where[] = "((effectivedate BETWEEN ? AND ?) OR (effectivedate IS NULL OR effectivedate = ''))";
$ot_params[] = $tgl_awal_ymd;
$ot_params[] = $tgl_akhir_ymd;
$ot_types .= 'ss';

if ($keyword !== '') {
    $kw = '%' . $keyword . '%';
    $ot_where[] = "(no_rawat LIKE ? OR pid LIKE ? OR name LIKE ? OR accessionnumber LIKE ? OR procedurename LIKE ?)";
    array_push($ot_params, $kw, $kw, $kw, $kw, $kw);
    $ot_types .= 'sssss';
}

$sql_ot = "SELECT ot.*,
               (
                   SELECT COUNT(*)
                   FROM periksa_radiologi per
                   WHERE per.no_rawat = ot.no_rawat AND per.kd_jenis_prw = ot.`procedure`
               ) AS has_periksa_simrs,
               (
                   SELECT COUNT(*)
                   FROM periksa_radiologi per
                   INNER JOIN hasil_radiologi hr
                       ON hr.no_rawat = per.no_rawat AND hr.tgl_periksa = per.tgl_periksa AND hr.jam = per.jam
                   WHERE per.no_rawat = ot.no_rawat AND per.kd_jenis_prw = ot.`procedure`
                     AND TRIM(hr.hasil) <> ''
               ) AS has_hasil_simrs,
               EXISTS(
                   SELECT 1
                   FROM permintaan_radiologi pr
                   INNER JOIN permintaan_pemeriksaan_radiologi ppr ON pr.noorder = ppr.noorder
                   INNER JOIN reg_periksa rp ON pr.no_rawat = rp.no_rawat
                   WHERE pr.no_rawat = ot.no_rawat
                     AND ppr.kd_jenis_prw = ot.`procedure`
                     AND rp.stts <> 'Batal'
               ) AS exists_in_permintaan,
               (
                   SELECT pr2.no_rawat
                   FROM permintaan_radiologi pr2
                   INNER JOIN permintaan_pemeriksaan_radiologi ppr2
                       ON pr2.noorder = ppr2.noorder AND ppr2.kd_jenis_prw = ot.`procedure`
                   INNER JOIN reg_periksa rp2 ON pr2.no_rawat = rp2.no_rawat
                   WHERE pr2.noorder = CONCAT('PR', LEFT(ot.accessionnumber, GREATEST(0, CHAR_LENGTH(ot.accessionnumber) - CHAR_LENGTH(ot.`procedure`))))
                     AND CONCAT(REPLACE(pr2.noorder, 'PR', ''), ppr2.kd_jenis_prw) = ot.accessionnumber
                     AND pr2.no_rawat <> ot.no_rawat
                     AND rp2.stts <> 'Batal'
                   LIMIT 1
               ) AS collision_other_nr
           FROM order_table ot WHERE " . implode(' AND ', $ot_where) . " ORDER BY ot.id DESC LIMIT 500";
$order_table_rows = [];
$total_orphan_ot = 0;
$stmt_ot = mysqli_prepare($koneksi, $sql_ot);
if ($stmt_ot) {
    mysqli_stmt_bind_param($stmt_ot, $ot_types, ...$ot_params);
    mysqli_stmt_execute($stmt_ot);
    $res_ot = mysqli_stmt_get_result($stmt_ot);
    if ($res_ot) {
        while ($r = mysqli_fetch_assoc($res_ot)) {
            $isOrph = (empty($r['exists_in_permintaan']) && empty($r['has_periksa_simrs']));
            if ($isOrph || !empty($r['collision_other_nr'])) {
                $total_orphan_ot++;
            }
            $order_table_rows[] = $r;
        }
    }
    mysqli_stmt_close($stmt_ot);
}

$modality_options = ['DX', 'CR', 'CT', 'US', 'MR', 'PX', 'MG', 'RF', 'XA', 'OT'];
if ($res_mod = @mysqli_query($koneksi, "SELECT DISTINCT UPPER(TRIM(modality)) AS m FROM mapping_modality_radiologi WHERE modality IS NOT NULL AND TRIM(modality) <> '' ORDER BY m ASC")) {
    while ($rm = mysqli_fetch_assoc($res_mod)) {
        if (!in_array($rm['m'], $modality_options, true)) {
            $modality_options[] = $rm['m'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kirim Order Radiologi ke PACS - RSUD Pringsewu</title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            margin: 0;
            padding: 16px;
            background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%);
            min-height: 100vh;
            color: #1e293b;
        }
        .container {
            max-width: 1500px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 12px 35px rgba(0,0,0,0.28);
            overflow: hidden;
        }
        .header {
            background: linear-gradient(45deg, #0284c7, #0369a1);
            color: white;
            padding: 22px 28px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .header h1 { margin: 0; font-size: 24px; }
        .header p { margin: 4px 0 0; opacity: 0.9; font-size: 13.5px; }
        .btn-back {
            background: rgba(255,255,255,0.18);
            color: white;
            padding: 9px 16px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            font-size: 13px;
            border: 1px solid rgba(255,255,255,0.3);
        }
        .btn-back:hover { background: rgba(255,255,255,0.28); }
        .content { padding: 22px 26px; }

        /* Summary Cards */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }
        .stat-card {
            padding: 16px 18px;
            border-radius: 10px;
            color: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .stat-total { background: linear-gradient(45deg, #2563eb, #1d4ed8); }
        .stat-belum { background: linear-gradient(45deg, #d97706, #b45309); }
        .stat-sudah { background: linear-gradient(45deg, #059669, #047857); }
        .stat-ot { background: linear-gradient(45deg, #4f46e5, #4338ca); }
        .stat-label { font-size: 12.5px; opacity: 0.92; }
        .stat-value { font-size: 26px; font-weight: 800; margin-top: 2px; }
        .stat-icon { font-size: 30px; opacity: 0.85; }

        /* Filter Bar */
        .filter-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 18px;
            margin-bottom: 18px;
        }
        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
            gap: 12px;
            align-items: end;
        }
        .form-group { display: flex; flex-direction: column; gap: 5px; }
        .form-group label { font-size: 12px; font-weight: 700; color: #334155; }
        .form-group input, .form-group select {
            padding: 9px 11px;
            border: 1.5px solid #cbd5e1;
            border-radius: 8px;
            font-size: 13px;
            background: #fff;
        }
        .form-group input:focus, .form-group select:focus {
            outline: none;
            border-color: #0284c7;
        }

        /* Tabs */
        .tabs {
            display: flex;
            gap: 8px;
            border-bottom: 2px solid #e2e8f0;
            margin-bottom: 16px;
        }
        .tab-btn {
            padding: 11px 20px;
            border: none;
            background: transparent;
            font-size: 14px;
            font-weight: 700;
            color: #64748b;
            cursor: pointer;
            border-bottom: 3px solid transparent;
            margin-bottom: -2px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .tab-btn.active {
            color: #0284c7;
            border-bottom-color: #0284c7;
        }
        .tab-badge {
            background: #e2e8f0;
            color: #334155;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 11.5px;
        }
        .tab-btn.active .tab-badge {
            background: #e0f2fe;
            color: #0369a1;
        }

        /* Toolbar */
        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 12px;
        }

        /* Buttons */
        .btn {
            padding: 9px 16px;
            border: none;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            text-decoration: none;
            transition: opacity 0.15s ease, transform 0.1s ease;
        }
        .btn:hover { opacity: 0.92; transform: translateY(-1px); }
        .btn:disabled { opacity: 0.55; cursor: not-allowed; transform: none; }
        .btn-primary { background: #0284c7; color: white; }
        .btn-success { background: #059669; color: white; }
        .btn-warning { background: #d97706; color: white; }
        .btn-danger { background: #dc2626; color: white; }
        .btn-secondary { background: #64748b; color: white; }
        .btn-outline { background: #fff; color: #0284c7; border: 1.5px solid #0284c7; }
        .btn-sm { padding: 6px 10px; font-size: 12px; }

        /* Table */
        .table-wrap {
            overflow-x: auto;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            max-height: 64vh;
            overflow-y: auto;
        }
        table { width: 100%; border-collapse: collapse; font-size: 12.8px; }
        thead th {
            position: sticky;
            top: 0;
            z-index: 5;
            background: #1e293b;
            color: white;
            padding: 11px 10px;
            text-align: left;
            white-space: nowrap;
        }
        tbody td {
            padding: 10px;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: middle;
        }
        tbody tr:nth-child(even) { background: #f8fafc; }
        tbody tr:hover { background: #eff6ff; }

        .badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }
        .badge-ralan { background: #dbeafe; color: #1d4ed8; }
        .badge-ranap { background: #fef3c7; color: #b45309; }
        .badge-igd { background: #fee2e2; color: #b91c1c; }
        .badge-vip { background: #f3e8ff; color: #7e22ce; }
        .badge-nw { background: #dcfce7; color: #15803d; }
        .badge-ap { background: #e0e7ff; color: #3730a3; }
        .badge-fn { background: #0d9488; color: #ffffff; }
        .badge-synced { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .badge-wait { background: #fef9c3; color: #854d0e; border: 1px solid #fde047; }
        .badge-pending { background: #ffedd5; color: #c2410c; }
        .badge-orphan { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .alert-orphan {
            background: #fef2f2;
            border: 1.5px solid #fca5a5;
            color: #991b1b;
            padding: 11px 14px;
            border-radius: 10px;
            margin-bottom: 12px;
            font-size: 12.8px;
            line-height: 1.5;
        }
        tr.row-orphan { background: #fef2f2 !important; }
        tr.row-orphan:hover { background: #fee2e2 !important; }

        .select-modality {
            padding: 5px 7px;
            border: 1.5px solid #94a3b8;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
            background: #fff;
        }
        .no-data {
            text-align: center;
            padding: 40px 20px;
            color: #64748b;
            font-style: italic;
        }

        /* Modal */
        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.65);
            z-index: 1000;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .modal-overlay.show { display: flex; }
        .modal-card {
            background: #fff;
            border-radius: 12px;
            width: 100%;
            max-width: 820px;
            max-height: 88vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 20px 50px rgba(0,0,0,0.35);
        }
        .modal-header {
            background: linear-gradient(45deg, #0284c7, #0369a1);
            color: white;
            padding: 15px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-header h3 { margin: 0; font-size: 16px; }
        .modal-close {
            background: transparent;
            border: none;
            color: white;
            font-size: 22px;
            cursor: pointer;
            line-height: 1;
        }
        .modal-body {
            padding: 18px 20px;
            overflow-y: auto;
        }
        .modal-footer {
            padding: 12px 20px;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }
        .kv-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        .kv-table th, .kv-table td { padding: 7px 10px; border: 1px solid #e2e8f0; text-align: left; }
        .kv-table th { background: #f1f5f9; color: #334155; width: 35%; }
        .kv-empty { color: #94a3b8; font-style: italic; }

        /* Toast */
        #toast {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 2000;
            padding: 13px 18px;
            border-radius: 10px;
            color: white;
            font-weight: 700;
            font-size: 13.5px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.25);
            display: none;
            max-width: 420px;
        }
        .autosync-bar {
            background: #f0f9ff;
            border: 1.5px solid #bae6fd;
            border-radius: 12px;
            padding: 14px 18px;
            margin-bottom: 18px;
        }
        .autosync-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
        .autosync-pills { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .as-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 11px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }
        .as-pill-on { background: #dcfce7; color: #166534; }
        .as-pill-off { background: #fee2e2; color: #991b1b; }
        .as-pill-warn { background: #fef3c7; color: #92400e; }
        .as-pill-info { background: #e0f2fe; color: #075985; }
        .autosync-cfg {
            display: none;
            margin-top: 12px;
            padding-top: 12px;
            border-top: 1px dashed #93c5fd;
        }
        .autosync-cfg.open { display: block; }
        .autosync-logbox {
            margin-top: 10px;
            background: #0f172a;
            color: #e2e8f0;
            font-family: Consolas, monospace;
            font-size: 11.5px;
            padding: 10px 12px;
            border-radius: 8px;
            max-height: 150px;
            overflow-y: auto;
            white-space: pre-wrap;
        }

        /* Pop-up Split-Screen Viewer Gambar PACS + Hasil Baca (Expertise) */
        .viewer-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(2, 6, 23, 0.82);
            z-index: 2500;
            align-items: center;
            justify-content: center;
            padding: 12px;
        }
        .viewer-overlay.show { display: flex; }
        .viewer-shell {
            width: 97vw;
            height: 94vh;
            background: #0f172a;
            border-radius: 12px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.55);
            border: 1px solid #334155;
        }
        .viewer-header {
            background: #1e293b;
            color: #f8fafc;
            padding: 10px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            border-bottom: 1px solid #334155;
        }
        .viewer-title-wrap { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; min-width: 0; }
        .viewer-title { font-size: 14.5px; font-weight: 700; color: #fff; }
        .viewer-sub { font-size: 12px; color: #cbd5e1; }
        .viewer-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .vbtn {
            border: 1px solid #475569;
            background: #334155;
            color: #f8fafc;
            padding: 6px 11px;
            border-radius: 7px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .vbtn:hover { background: #475569; }
        .vbtn-primary { background: #0284c7; border-color: #0284c7; }
        .vbtn-primary:hover { background: #0369a1; }
        .vbtn-close { background: #dc2626; border-color: #dc2626; }
        .vbtn-close:hover { background: #b91c1c; }
        .viewer-body {
            flex: 1;
            min-height: 0;
            display: flex;
            overflow: hidden;
        }
        .viewer-pane-img {
            flex: 1;
            min-width: 0;
            background: #020617;
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .viewer-pane-img iframe {
            width: 100%;
            height: 100%;
            border: none;
            background: #000;
        }
        .viewer-pane-empty {
            color: #94a3b8;
            text-align: center;
            padding: 24px;
            font-size: 13.5px;
        }
        .viewer-pane-exp {
            width: 390px;
            max-width: 42%;
            background: #ffffff;
            color: #0f172a;
            border-left: 2px solid #334155;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        .viewer-pane-exp.hidden { display: none; }
        .exp-head {
            background: #f1f5f9;
            padding: 12px 15px;
            border-bottom: 1px solid #cbd5e1;
        }
        .exp-head h4 { margin: 0; font-size: 14px; color: #0f172a; }
        .exp-meta {
            margin-top: 6px;
            font-size: 12px;
            color: #334155;
            line-height: 1.5;
        }
        .exp-content {
            flex: 1;
            overflow-y: auto;
            padding: 14px 15px;
            font-size: 13.5px;
            line-height: 1.6;
            color: #1e293b;
        }
        .exp-section-tag {
            display: inline-block;
            background: #e0f2fe;
            color: #0369a1;
            font-weight: 700;
            font-size: 12px;
            padding: 2px 8px;
            border-radius: 5px;
            margin: 8px 0 4px;
        }
        .exp-section-tag:first-child { margin-top: 0; }
        .exp-text-block {
            white-space: pre-wrap;
            word-break: break-word;
            margin-bottom: 6px;
        }
        .exp-empty {
            background: #fefce8;
            border: 1px solid #fde047;
            color: #854d0e;
            padding: 12px;
            border-radius: 8px;
            font-size: 12.5px;
            line-height: 1.5;
        }
        .exp-foot {
            padding: 10px 15px;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        @media (max-width: 900px) {
            .viewer-body { flex-direction: column; }
            .viewer-pane-exp { width: 100%; max-width: 100%; height: 42%; border-left: none; border-top: 2px solid #334155; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h1>📡 Bridge SIMRS ➔ PACS (order_table)</h1>
            <p>Kirim permintaan pemeriksaan radiologi dari SIMRS ke tabel jembatan <strong>order_table</strong> & pantau status dari PACS</p>
        </div>
        <a href="index.php" class="btn-back">← Kembali ke Menu Utama</a>
    </div>

    <div class="content">
        <!-- Panel Status & Kontrol Auto-Sync PACS -->
        <div class="autosync-bar">
            <div class="autosync-top">
                <div class="autosync-pills">
                    <strong style="color:#0c4a6e;font-size:13.5px;">🤖 Auto-Sync PACS:</strong>
                    <span class="as-pill <?= $pacsCfg['enabled'] ? 'as-pill-on' : 'as-pill-off' ?>">
                        Order: <?= $pacsCfg['enabled'] ? '● AKTIF' : '○ NONAKTIF' ?>
                    </span>
                    <span class="as-pill <?= !empty($pacsCfg['report_sync_enabled']) ? 'as-pill-on' : 'as-pill-off' ?>">
                        Hasil (FN → SIMRS): <?= !empty($pacsCfg['report_sync_enabled']) ? '● AKTIF' : '○ NONAKTIF' ?>
                    </span>
                    <span class="as-pill <?= $pacsDaemon['running'] ? 'as-pill-on' : 'as-pill-warn' ?>">
                        <?= $pacsDaemon['running']
                            ? '⚙️ Worker Berjalan (PID ' . htmlspecialchars((string)$pacsDaemon['pid']) . ')'
                            : '⚠️ Worker Background Belum Jalan' ?>
                    </span>
                    <span class="as-pill as-pill-info">
                        Pemicu Order: <?= $pacsCfg['trigger_mode'] === 'sampel' ? 'Setelah Terima Sampel' : 'Langsung Saat Permintaan' ?>
                    </span>
                    <span style="font-size:12px;color:#475569;">
                        Interval <?= (int)$pacsCfg['interval_seconds'] ?> dtk • Mulai <?= htmlspecialchars($pacsCfg['cutoff_date']) ?>
                        <?php if (!empty($pacsDaemon['updated_at'])): ?>
                            • Detak terakhir: <?= htmlspecialchars($pacsDaemon['updated_at']) ?>
                        <?php endif; ?>
                    </span>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="button" class="btn btn-primary" style="padding:7px 13px;font-size:12.5px;" id="btnRunAutoSyncNow" onclick="runAutoSyncNow()">
                        ⚡ Sync Sekarang
                    </button>
                    <button type="button" class="btn btn-secondary" style="padding:7px 13px;font-size:12.5px;" onclick="toggleAutoSyncPanel()">
                        ⚙️ Pengaturan & Log
                    </button>
                </div>
            </div>

            <div class="autosync-cfg" id="autoSyncCfgPanel">
                <div class="filter-grid" style="grid-template-columns: repeat(auto-fit, minmax(165px, 1fr));">
                    <div class="form-group">
                        <label for="as_enabled">Status Auto-Sync</label>
                        <select id="as_enabled">
                            <option value="1" <?= $pacsCfg['enabled'] ? 'selected' : '' ?>>Aktif (Kirim Otomatis)</option>
                            <option value="0" <?= !$pacsCfg['enabled'] ? 'selected' : '' ?>>Nonaktif (Manual Saja)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="as_trigger">Titik Pemicu Kirim</label>
                        <select id="as_trigger">
                            <option value="permintaan" <?= $pacsCfg['trigger_mode'] === 'permintaan' ? 'selected' : '' ?>>Langsung Saat Permintaan</option>
                            <option value="sampel" <?= $pacsCfg['trigger_mode'] === 'sampel' ? 'selected' : '' ?>>Setelah Terima Sampel (tgl_sampel)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="as_interval">Interval Cek (detik)</label>
                        <input type="number" id="as_interval" min="5" max="300" value="<?= (int)$pacsCfg['interval_seconds'] ?>">
                    </div>
                    <div class="form-group">
                        <label for="as_lookback">Rentang Hari Cek</label>
                        <input type="number" id="as_lookback" min="1" max="30" value="<?= (int)$pacsCfg['lookback_days'] ?>">
                    </div>
                    <div class="form-group">
                        <label for="as_cutoff">Batas Tanggal Mulai (Cut-off)</label>
                        <input type="date" id="as_cutoff" value="<?= htmlspecialchars($pacsCfg['cutoff_date']) ?>">
                    </div>
                    <div class="form-group">
                        <label for="as_report_enabled">Sync Hasil (FN → hasil_radiologi)</label>
                        <select id="as_report_enabled">
                            <option value="1" <?= !empty($pacsCfg['report_sync_enabled']) ? 'selected' : '' ?>>Aktif (Tarik Otomatis Status FN)</option>
                            <option value="0" <?= empty($pacsCfg['report_sync_enabled']) ? 'selected' : '' ?>>Nonaktif</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="as_report_lookback">Rentang Cek Hasil (hari)</label>
                        <input type="number" id="as_report_lookback" min="1" max="90" value="<?= (int)($pacsCfg['report_lookback_days'] ?? 14) ?>">
                    </div>
                    <div class="form-group">
                        <label for="as_report_update">Update Jika Revisi PACS</label>
                        <select id="as_report_update">
                            <option value="1" <?= !empty($pacsCfg['report_update_existing']) ? 'selected' : '' ?>>Ya (Auto-Update Revisi)</option>
                            <option value="0" <?= empty($pacsCfg['report_update_existing']) ? 'selected' : '' ?>>Tidak (Insert Baru Saja)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <button type="button" class="btn btn-success" onclick="saveAutoSyncCfg()">💾 Simpan Pengaturan</button>
                    </div>
                </div>
                <div class="autosync-logbox"><?= empty($pacsLogs) ? '(Belum ada log aktivitas auto-sync)' : htmlspecialchars(implode("\n", $pacsLogs)) ?></div>
            </div>
        </div>

        <!-- Ringkasan -->
        <div class="stats-grid">
            <div class="stat-card stat-total">
                <div>
                    <div class="stat-label">Total Permintaan (Filter)</div>
                    <div class="stat-value"><?= number_format($total_permintaan) ?></div>
                </div>
                <div class="stat-icon">📋</div>
            </div>
            <div class="stat-card stat-belum">
                <div>
                    <div class="stat-label">Belum Dikirim ke PACS</div>
                    <div class="stat-value"><?= number_format($total_belum) ?></div>
                </div>
                <div class="stat-icon">⏳</div>
            </div>
            <div class="stat-card stat-sudah">
                <div>
                    <div class="stat-label">Sudah Dikirim ke PACS</div>
                    <div class="stat-value"><?= number_format($total_sudah) ?></div>
                </div>
                <div class="stat-icon">✅</div>
            </div>
            <div class="stat-card stat-ot">
                <div>
                    <div class="stat-label">Data di order_table</div>
                    <div class="stat-value"><?= number_format(count($order_table_rows)) ?></div>
                </div>
                <div class="stat-icon">🗄️</div>
            </div>
        </div>

        <!-- Filter Form -->
        <form method="GET" class="filter-box" id="filterForm">
            <input type="hidden" name="tab" id="inputTab" value="<?= htmlspecialchars($active_tab) ?>">
            <div class="filter-grid">
                <div class="form-group">
                    <label for="tgl_awal">📅 Tanggal Awal</label>
                    <input type="date" id="tgl_awal" name="tgl_awal" value="<?= htmlspecialchars($tgl_awal) ?>">
                </div>
                <div class="form-group">
                    <label for="tgl_akhir">📅 Tanggal Akhir</label>
                    <input type="date" id="tgl_akhir" name="tgl_akhir" value="<?= htmlspecialchars($tgl_akhir) ?>">
                </div>
                <div class="form-group">
                    <label for="status">🏥 Rawat Jalan / Inap</label>
                    <select id="status" name="status">
                        <option value="">-- Semua --</option>
                        <option value="ralan" <?= $filter_status === 'ralan' ? 'selected' : '' ?>>Rawat Jalan (O)</option>
                        <option value="ranap" <?= $filter_status === 'ranap' ? 'selected' : '' ?>>Rawat Inap (I)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="status_kirim">📡 Status Kirim PACS</label>
                    <select id="status_kirim" name="status_kirim">
                        <option value="">-- Semua --</option>
                        <option value="belum" <?= $filter_kirim === 'belum' ? 'selected' : '' ?>>Belum Dikirim</option>
                        <option value="sudah" <?= $filter_kirim === 'sudah' ? 'selected' : '' ?>>Sudah Dikirim</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="keyword">🔎 Cari Pasien / Order / Tindakan</label>
                    <input type="text" id="keyword" name="keyword" placeholder="No.Order, No.Rawat, RM, Nama..." value="<?= htmlspecialchars($keyword) ?>">
                </div>
                <div class="form-group">
                    <label for="dokter_rad">👨‍⚕️ Dokter PJ Radiologi (Default)</label>
                    <select id="dokter_rad" name="dokter_rad">
                        <option value="">-- Otomatis (Setting PJ Rad) --</option>
                        <?php foreach ($radiologist_list as $doc): ?>
                            <option value="<?= htmlspecialchars($doc['kd_dokter']) ?>" <?= $selected_rad === $doc['kd_dokter'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($doc['kd_dokter'] . ' - ' . $doc['nm_dokter']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <button type="submit" class="btn btn-primary" style="justify-content:center;">🔍 Tampilkan</button>
                </div>
            </div>
        </form>

        <!-- Tabs -->
        <div class="tabs">
            <?php
            $q_base = http_build_query([
                'tgl_awal' => $tgl_awal,
                'tgl_akhir' => $tgl_akhir,
                'status' => $filter_status,
                'status_kirim' => $filter_kirim,
                'keyword' => $keyword,
                'dokter_rad' => $selected_rad
            ]);
            ?>
            <a href="kirim_ke_pacs.php?<?= $q_base ?>&tab=permintaan" class="tab-btn <?= $active_tab === 'permintaan' ? 'active' : '' ?>">
                📤 Permintaan Radiologi (Siap Kirim) <span class="tab-badge"><?= $total_permintaan ?></span>
            </a>
            <a href="kirim_ke_pacs.php?<?= $q_base ?>&tab=terkirim" class="tab-btn <?= $active_tab === 'terkirim' ? 'active' : '' ?>">
                🗄️ Monitoring order_table (PACS) <span class="tab-badge"><?= count($order_table_rows) ?></span>
            </a>
        </div>

        <!-- TAB 1: DAFTAR PERMINTAAN RADIOLOGI -->
        <?php if ($active_tab === 'permintaan'): ?>
            <div class="toolbar">
                <div style="font-size:13px; color:#475569;">
                    Centang baris yang belum dikirim lalu tekan <strong>Kirim Terpilih ke PACS</strong>, atau kirim satu per satu.
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="btn btn-success" id="btnKirimBatch" onclick="kirimTerpilih()">🚀 Kirim Terpilih ke PACS (<span id="selectedCount">0</span>)</button>
                </div>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th style="text-align:center; width:36px;">
                                <input type="checkbox" id="checkAll" title="Pilih semua yang belum dikirim">
                            </th>
                            <th>No. Order / Waktu</th>
                            <th>No. Rawat & Pasien</th>
                            <th>Kelas & Pengirim</th>
                            <th>Dokter Perujuk</th>
                            <th>Pemeriksaan & Klinis</th>
                            <th>Modality</th>
                            <th>Status PACS</th>
                            <th style="text-align:center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($permintaan_rows)): ?>
                        <tr><td colspan="9" class="no-data">Tidak ada data permintaan radiologi sesuai filter tanggal/kriteria.</td></tr>
                    <?php else: ?>
                        <?php foreach ($permintaan_rows as $r):
                            $is_sent = !empty($r['pacs_id']);
                            $is_ranap = (strtolower($r['status_permintaan']) === 'ranap' || strtolower($r['status_lanjut']) === 'ranap');
                            $entering_org = ($is_ranap && !empty($r['nm_bangsal_inap'])) ? $r['nm_bangsal_inap'] : ($r['nm_poli'] ?: $r['kd_poli']);
                            $poli_upper = strtoupper(($r['kd_poli'] ?? '') . ' ' . ($r['nm_poli'] ?? ''));
                            $is_igd = (strpos($poli_upper, 'IGD') !== false || strpos($poli_upper, 'UGD') !== false);
                            $is_vip = (strpos(strtoupper((string)($r['kelas_inap'] ?? '')), 'VIP') !== false);
                            $mapped_mod = strtoupper(trim((string)($r['mapped_modality'] ?? '')));
                            $is_from_mapping = ($mapped_mod !== '');
                            if (!empty($r['pacs_modality'])) {
                                $auto_mod = strtoupper(trim((string)$r['pacs_modality']));
                            } elseif ($is_from_mapping) {
                                $auto_mod = $mapped_mod;
                            } else {
                                $auto_mod = detectModality($r['nm_perawatan'], $r['english_display'] ?? '');
                            }
                            $row_key = htmlspecialchars($r['noorder'] . '|' . $r['kd_jenis_prw']);
                        ?>
                        <tr data-noorder="<?= htmlspecialchars($r['noorder']) ?>" data-kd="<?= htmlspecialchars($r['kd_jenis_prw']) ?>">
                            <td style="text-align:center;">
                                <?php if (!$is_sent): ?>
                                    <input type="checkbox" class="row-check" value="<?= $row_key ?>">
                                <?php else: ?>
                                    ✅
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;">
                                <strong><?= htmlspecialchars($r['noorder']) ?></strong><br>
                                <small style="color:#64748b;"><?= htmlspecialchars($r['tgl_permintaan'] . ' ' . $r['jam_permintaan']) ?></small>
                            </td>
                            <td>
                                <div style="font-weight:700; color:#0f172a;"><?= htmlspecialchars($r['nm_pasien']) ?></div>
                                <div style="font-size:12px; color:#0369a1; font-family:monospace;">
                                    RM: <?= htmlspecialchars($r['no_rkm_medis']) ?> | <?= htmlspecialchars($r['no_rawat']) ?>
                                </div>
                                <small style="color:#64748b;">
                                    <?= mapSex($r['jk']) ?> • Lahir: <?= htmlspecialchars($r['tgl_lahir']) ?>
                                    <?= !empty($r['no_tlp']) ? ' • HP: ' . htmlspecialchars($r['no_tlp']) : '' ?>
                                </small>
                            </td>
                            <td>
                                <span class="badge <?= $is_ranap ? 'badge-ranap' : 'badge-ralan' ?>">
                                    <?= $is_ranap ? 'I - Ranap' : 'O - Ralan' ?>
                                </span>
                                <?php if ($is_igd): ?>
                                    <span class="badge badge-igd">IGD (Y)</span>
                                <?php endif; ?>
                                <?php if ($is_vip): ?>
                                    <span class="badge badge-vip">VIP (Y)</span>
                                <?php endif; ?>
                                <div style="margin-top:4px; font-size:12px; color:#334155;">
                                    <?= htmlspecialchars($entering_org) ?>
                                </div>
                            </td>
                            <td>
                                <strong><?= htmlspecialchars($r['nm_dokter_perujuk'] ?: '-') ?></strong><br>
                                <small style="color:#64748b;">Kode: <?= htmlspecialchars($r['dokter_perujuk']) ?></small>
                            </td>
                            <td>
                                <strong><?= htmlspecialchars($r['nm_perawatan']) ?></strong>
                                <div style="font-size:11.5px; color:#64748b;">Kode: <?= htmlspecialchars($r['kd_jenis_prw']) ?></div>
                                <?php if (!empty($r['diagnosa_klinis']) || !empty($r['informasi_tambahan'])): ?>
                                    <div style="font-size:11.5px; color:#475569; margin-top:3px;">
                                        <em>Klinis: <?= htmlspecialchars(trim($r['diagnosa_klinis'] . ' ' . $r['informasi_tambahan'])) ?></em>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php
                                    $pst_mod = strtoupper(trim((string)($r['pacs_status'] ?? '')));
                                    $can_edit_mod = (!$is_sent || $pst_mod === 'NW');
                                ?>
                                <?php if ($can_edit_mod): ?>
                                    <select class="select-modality" data-row-mod>
                                        <?php foreach ($modality_options as $mo): ?>
                                            <option value="<?= htmlspecialchars($mo) ?>" <?= $auto_mod === $mo ? 'selected' : '' ?>><?= htmlspecialchars($mo) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div style="font-size:10.5px; margin-top:3px; color:<?= $is_from_mapping ? '#059669' : '#d97706' ?>;">
                                        <?= $is_from_mapping ? '✓ Mapping DB' : '⚠ Auto (belum dimap)' ?>
                                    </div>
                                <?php else: ?>
                                    <span class="badge badge-ap"><?= htmlspecialchars($auto_mod) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($is_sent): ?>
                                    <?php
                                        $pst = strtoupper(trim((string)($r['pacs_status'] ?? '')));
                                        $pBadge = ($pst === 'FN') ? 'badge-fn' : (($pst === 'AP') ? 'badge-ap' : 'badge-nw');
                                    ?>
                                    <span class="badge <?= $pBadge ?>">
                                        <?= htmlspecialchars($r['pacs_status'] ?: 'NW') ?> (ID #<?= (int)$r['pacs_id'] ?>)
                                    </span>
                                    <div style="font-size:11px; color:#475569; margin-top:3px;">Acc: <?= htmlspecialchars($r['pacs_accession']) ?></div>
                                    <?php if ($pst === 'FN' && trim((string)($r['pacs_report'] ?? '')) !== ''): ?>
                                        <div style="margin-top:3px;">
                                            <?php if (!empty($r['has_hasil_simrs'])): ?>
                                                <span class="badge badge-synced">✅ Masuk hasil_radiologi</span>
                                            <?php elseif (empty($r['has_periksa_simrs'])): ?>
                                                <span class="badge badge-wait" title="Menunggu petugas input tindakan di periksa_radiologi Khanza">⏳ Tunggu Input Periksa</span>
                                            <?php else: ?>
                                                <span class="badge badge-pending">📥 Siap Sync ke SIMRS</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="badge badge-pending">Belum Dikirim</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center; white-space:nowrap;">
                                <?php if (!$is_sent): ?>
                                    <button type="button" class="btn btn-outline btn-sm"
                                            onclick="previewOrder(this)"
                                            title="Lihat detail field yang akan dikirim">
                                        👁️ Preview
                                    </button>
                                    <button type="button" class="btn btn-success btn-sm"
                                            onclick="kirimSatu(this, false)">
                                        🚀 Kirim
                                    </button>
                                <?php else: ?>
                                    <?php
                                        $img_url = trim((string)($r['pacs_url'] ?? ''));
                                        $has_rep = trim((string)($r['pacs_report'] ?? '')) !== '';
                                        $is_still_nw = ($pst === 'NW');
                                    ?>
                                    <?php if ($is_still_nw): ?>
                                        <button type="button" class="btn btn-warning btn-sm"
                                                onclick="kirimSatu(this, true)"
                                                title="Status masih NW (belum ditarik PACS): klik untuk memperbarui data order dari SIMRS secara aman">
                                            🔄 Update NW
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($img_url !== '' || $has_rep): ?>
                                        <button type="button"
                                                class="btn btn-success btn-sm"
                                                onclick="bukaViewerPacs(<?= (int)$r['pacs_id'] ?>)"
                                                title="Buka gambar radiologi & hasil baca (expertise) dalam pop-up">
                                            <?= $has_rep ? '🖼️ Gambar & Hasil' : '🖼️ Gambar' ?>
                                        </button>
                                    <?php elseif (!$is_still_nw): ?>
                                        <button type="button" class="btn btn-outline btn-sm"
                                                disabled style="opacity:0.55; cursor:not-allowed;"
                                                title="Menunggu gambar/URL dari PACS">
                                            🖼️ Belum Ada
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-primary btn-sm"
                                            onclick="lihatOrderTable(<?= (int)$r['pacs_id'] ?>)"
                                            title="Lihat 42 field aktual di order_table">
                                        📄 Detail PACS
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <!-- TAB 2: MONITORING ORDER_TABLE -->
        <?php else: ?>
            <?php if ($total_orphan_ot > 0): ?>
                <div class="alert-orphan">
                    ⚠️ <strong>Terdeteksi <?= (int)$total_orphan_ot ?> baris Orphan / Bentrok Accession di <code>order_table</code></strong> pada rentang tanggal ini (permintaan sudah dihapus/batal di SIMRS Khanza atau nomor order terpakai ulang oleh pasien lain).
                    Order yang masih berstatus <strong>NW</strong> akan dibersihkan/diperbarui otomatis saat Auto-Sync berjalan; sedangkan order yang sudah ditarik PACS (status bukan <code>NW</code>) sengaja <strong>tidak diubah otomatis</strong> demi mencegah data pasien tertukar — pastikan radiografer memproses order pasien yang benar.
                </div>
            <?php endif; ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Status</th>
                            <th>Accession No.</th>
                            <th>No. Rawat & Pasien</th>
                            <th>Pemeriksaan & Modality</th>
                            <th>Pengirim & Dokter</th>
                            <th>Waktu Order</th>
                            <th>Balasan PACS (Study / Approve / URL)</th>
                            <th style="text-align:center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($order_table_rows)): ?>
                        <tr><td colspan="9" class="no-data">Belum ada data pada `order_table` untuk rentang tanggal ini.</td></tr>
                    <?php else: ?>
                        <?php foreach ($order_table_rows as $ot): ?>
                        <?php
                            $is_orphan_row = (empty($ot['exists_in_permintaan']) && empty($ot['has_periksa_simrs']));
                            $collision_nr  = trim((string)($ot['collision_other_nr'] ?? ''));
                            $is_flagged    = ($is_orphan_row || $collision_nr !== '');
                        ?>
                        <tr class="<?= $is_flagged ? 'row-orphan' : '' ?>">
                            <td><strong>#<?= (int)$ot['id'] ?></strong></td>
                            <td>
                                <?php
                                    $otSt = strtoupper(trim((string)($ot['status'] ?? '')));
                                    $otBadge = ($otSt === 'FN') ? 'badge-fn' : (($otSt === 'AP') ? 'badge-ap' : 'badge-nw');
                                ?>
                                <span class="badge <?= $otBadge ?>">
                                    <?= htmlspecialchars($ot['status'] ?: '-') ?>
                                </span>
                                <?php if ($is_orphan_row): ?>
                                    <div style="margin-top:4px;">
                                        <span class="badge badge-orphan" title="Permintaan (no_rawat + tindakan) ini sudah tidak ada / dibatalkan di SIMRS Khanza">⚠️ Orphan (Dihapus di SIMRS)</span>
                                    </div>
                                <?php endif; ?>
                                <?php if ($collision_nr !== ''): ?>
                                    <div style="margin-top:4px;">
                                        <span class="badge badge-orphan" title="Accession Number ini dipakai ulang oleh permintaan aktif milik <?= htmlspecialchars($collision_nr) ?>">⚠️ Bentrok Acc: <?= htmlspecialchars($collision_nr) ?></span>
                                    </div>
                                <?php endif; ?>
                                <?php if ($otSt === 'FN' && trim((string)($ot['report'] ?? '')) !== ''): ?>
                                    <div style="margin-top:4px;">
                                        <?php if (!empty($ot['has_hasil_simrs'])): ?>
                                            <span class="badge badge-synced">✅ Masuk SIMRS</span>
                                        <?php elseif (empty($ot['has_periksa_simrs'])): ?>
                                            <span class="badge badge-wait">⏳ Tunggu Periksa</span>
                                        <?php else: ?>
                                            <span class="badge badge-pending">📥 Siap Sync</span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="font-family:monospace; font-weight:700;"><?= htmlspecialchars($ot['accessionnumber']) ?></td>
                            <td>
                                <strong><?= htmlspecialchars($ot['name']) ?></strong><br>
                                <small style="color:#0369a1; font-family:monospace;">RM: <?= htmlspecialchars($ot['pid']) ?> | <?= htmlspecialchars($ot['no_rawat']) ?></small><br>
                                <small style="color:#64748b;"><?= htmlspecialchars($ot['sex']) ?> • <?= htmlspecialchars($ot['birthdate']) ?> • Class: <?= htmlspecialchars($ot['patientclass']) ?></small>
                            </td>
                            <td>
                                <strong><?= htmlspecialchars($ot['procedurename']) ?></strong><br>
                                <span class="badge badge-ap"><?= htmlspecialchars($ot['modality']) ?></span>
                                <small style="color:#64748b;">Kode: <?= htmlspecialchars($ot['procedure']) ?></small>
                            </td>
                            <td>
                                <div><small><strong>Ruang:</strong> <?= htmlspecialchars($ot['enteringoganization'] ?: '-') ?></small></div>
                                <div><small><strong>Perujuk:</strong> <?= htmlspecialchars($ot['referringdoctorname'] ?: '-') ?></small></div>
                                <div><small><strong>PJ Rad:</strong> <?= htmlspecialchars($ot['attendingdoctorname'] ?: '-') ?></small></div>
                            </td>
                            <td style="font-family:monospace; font-size:12px;">
                                <div>Eff: <?= htmlspecialchars($ot['effectivedate'] ?: '-') ?></div>
                                <div style="color:#64748b;">Adm: <?= htmlspecialchars($ot['admitdate'] ?: '-') ?></div>
                            </td>
                            <td>
                                <?php if (!empty($ot['approvedate']) || !empty($ot['approver']) || !empty($ot['report'])): ?>
                                    <div><small><strong>Approver:</strong> <?= htmlspecialchars($ot['approver'] ?: '-') ?> (<?= htmlspecialchars($ot['approvedate'] . ' ' . $ot['approvetime']) ?>)</small></div>
                                    <?php if (!empty($ot['publicurl'])): ?>
                                        <div><a href="<?= htmlspecialchars($ot['publicurl']) ?>" target="_blank" style="font-size:12px;">🔗 Public URL</a></div>
                                    <?php endif; ?>
                                    <?php if (!empty($ot['url'])): ?>
                                        <div><a href="<?= htmlspecialchars($ot['url']) ?>" target="_blank" style="font-size:12px;">🔗 URL Report</a></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span style="color:#94a3b8; font-size:12px; font-style:italic;">Menunggu respon PACS...</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center; white-space:nowrap;">
                                <?php
                                    $ot_has_url = !empty(trim((string)($ot['url'] ?? '')));
                                    $ot_has_rep = !empty(trim((string)($ot['report'] ?? '')));
                                ?>
                                <?php if ($ot_has_url || $ot_has_rep): ?>
                                    <button type="button"
                                            class="btn btn-success btn-sm"
                                            onclick="bukaViewerPacs(<?= (int)$ot['id'] ?>)"
                                            title="Buka gambar radiologi & hasil baca (expertise) dalam pop-up">
                                        <?= $ot_has_rep ? '🖼️ Gambar & Hasil' : '🖼️ Gambar' ?>
                                    </button>
                                <?php endif; ?>
                                <button type="button" class="btn btn-outline btn-sm" onclick="lihatOrderTable(<?= (int)$ot['id'] ?>)">👁️ 42 Field</button>
                                <button type="button" class="btn btn-danger btn-sm" onclick="hapusOrder(<?= (int)$ot['id'] ?>, '<?= htmlspecialchars($ot['accessionnumber'], ENT_QUOTES) ?>')">🗑️</button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Modal Preview / Detail -->
<div class="modal-overlay" id="detailModal">
    <div class="modal-card">
        <div class="modal-header">
            <h3 id="modalTitle">Detail Field order_table</h3>
            <button type="button" class="modal-close" onclick="closeModal()">&times;</button>
        </div>
        <div class="modal-body" id="modalBody">
            Memuat...
        </div>
        <div class="modal-footer" id="modalFooter">
            <button type="button" class="btn btn-secondary" onclick="closeModal()">Tutup</button>
        </div>
    </div>
</div>

<!-- Pop-up Split-Screen Viewer Gambar PACS + Hasil Baca Radiologi (Expertise) -->
<div class="viewer-overlay" id="pacsViewerModal">
    <div class="viewer-shell">
        <div class="viewer-header">
            <div class="viewer-title-wrap">
                <span class="viewer-title" id="pvTitle">🖼️ Viewer Radiologi PACS</span>
                <span class="viewer-sub" id="pvSub">Memuat data...</span>
            </div>
            <div class="viewer-actions">
                <button type="button" class="vbtn" id="pvBtnCopy" onclick="salinExpertise()" style="display:none;">📋 Salin Hasil Baca</button>
                <button type="button" class="vbtn" id="pvBtnToggleExp" onclick="toggleExpertisePanel()">◧ Sembunyikan Hasil</button>
                <a href="#" target="_blank" rel="noopener noreferrer" class="vbtn vbtn-primary" id="pvBtnNewTab" style="display:none;">↗️ Tab Baru</a>
                <button type="button" class="vbtn vbtn-close" onclick="tutupViewerPacs()">✕ Tutup</button>
            </div>
        </div>
        <div class="viewer-body">
            <div class="viewer-pane-img" id="pvImgPane">
                <div class="viewer-pane-empty">⏳ Memuat viewer gambar PACS...</div>
            </div>
            <div class="viewer-pane-exp" id="pvExpPane">
                <div class="exp-head">
                    <h4>📝 Hasil Baca Radiologi (Expertise)</h4>
                    <div class="exp-meta" id="pvExpMeta">Memuat...</div>
                </div>
                <div class="exp-content" id="pvExpContent">Memuat hasil baca...</div>
                <div class="exp-foot" id="pvExpFoot"></div>
            </div>
        </div>
    </div>
</div>

<div id="toast"></div>

<script>
function showToast(msg, isError = false) {
    const t = document.getElementById('toast');
    t.textContent = msg;
    t.style.background = isError ? '#dc2626' : '#059669';
    t.style.display = 'block';
    clearTimeout(window._toastTimer);
    window._toastTimer = setTimeout(() => { t.style.display = 'none'; }, 3800);
}

function escapeHtml(val) {
    if (val === null || val === undefined || val === '') return '<span class="kv-empty">(kosong / diisi PACS)</span>';
    return String(val)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function closeModal() {
    document.getElementById('detailModal').classList.remove('show');
}

document.getElementById('detailModal').addEventListener('click', function(e) {
    if (e.target === this) closeModal();
});

// Checkbox logic
const checkAll = document.getElementById('checkAll');
function updateSelectedCount() {
    const checked = document.querySelectorAll('.row-check:checked');
    const el = document.getElementById('selectedCount');
    if (el) el.textContent = checked.length;
}
if (checkAll) {
    checkAll.addEventListener('change', function() {
        document.querySelectorAll('.row-check').forEach(cb => cb.checked = checkAll.checked);
        updateSelectedCount();
    });
    document.querySelectorAll('.row-check').forEach(cb => {
        cb.addEventListener('change', updateSelectedCount);
    });
}

function getSelectedRadiologist() {
    const sel = document.getElementById('dokter_rad');
    return sel ? sel.value : '';
}

const fieldOrder = [
    ['id', '1. ID'],
    ['no_rawat', '2. NO_RAWAT'],
    ['pid', '3. PID (No. RM)'],
    ['name', '4. NAME'],
    ['accessionnumber', '5. ACCESSIONNUMBER'],
    ['namealias', '6. NAMEALIAS'],
    ['birthdate', '7. BIRTHDATE (YYYYMMDD)'],
    ['sex', '8. SEX'],
    ['patientclass', '9. PATIENTCLASS (O/I)'],
    ['attendingdoctorid', '10. ATTENDINGDOCTORID'],
    ['attendingdoctorname', '11. ATTENDINGDOCTORNAME'],
    ['referringdoctorid', '12. REFERRINGDOCTORID'],
    ['referringdoctorname', '13. REFERRINGDOCTORNAME'],
    ['ambulatorystatus', '14. AMBULATORYSTATUS (Y/N)'],
    ['vipindicator', '15. VIPINDICATOR (Y/N)'],
    ['admitdate', '16. ADMITDATE'],
    ['status', '17. STATUS'],
    ['effectivedate', '18. EFFECTIVEDATE'],
    ['relevantclinicalinfo', '19. RELEVANTCLINICALINFO'],
    ['procedure', '20. PROCEDURE'],
    ['procedurename', '21. PROCEDURENAME'],
    ['procedureenglishname', '22. PROCEDUREENGLISHNAME'],
    ['modality', '23. MODALITY'],
    ['report', '24. REPORT (PACS)'],
    ['assignedpatientlocation', '25. ASSIGNEDPATIENTLOCATION (PACS)'],
    ['enteringoganization', '26. ENTERINGOGANIZATION'],
    ['approvetime', '27. APPROVETIME (PACS)'],
    ['approver', '28. APPROVER (PACS)'],
    ['approvedate', '29. APPROVEDATE (PACS)'],
    ['publicurl', '30. PUBLICURL (PACS)'],
    ['url', '31. URL (PACS)'],
    ['jpegurl', '32. JPEGURL (PACS)'],
    ['publicjpegurl', '33. PUBLICJPEGURL (PACS)'],
    ['aetitle', '34. AETITLE (PACS)'],
    ['specifiedradiologistid', '35. SPECIFIEDRADIOLOGISTID'],
    ['specifiedradiologistname', '36. SPECIFIEDRADIOLOGISTNAME'],
    ['studydate', '37. STUDYDATE (PACS)'],
    ['studytime', '38. STUDYTIME (PACS)'],
    ['qrlink', '39. QRLINK (PACS)'],
    ['bodypart', '40. BODYPART (PACS)'],
    ['phonenumber', '41. PHONENUMBER'],
    ['servicerequest', '42. SERVICEREQUEST']
];

function renderKvTable(dataObj) {
    let html = '<table class="kv-table"><tbody>';
    fieldOrder.forEach(([key, label]) => {
        html += `<tr><th>${label}</th><td>${escapeHtml(dataObj[key])}</td></tr>`;
    });
    html += '</tbody></table>';
    return html;
}

function previewOrder(btn) {
    const tr = btn.closest('tr');
    const noorder = tr.dataset.noorder;
    const kd = tr.dataset.kd;
    const modSel = tr.querySelector('[data-row-mod]');
    const modality = modSel ? modSel.value : '';
    const rad = getSelectedRadiologist();

    document.getElementById('modalTitle').textContent = `Preview Mapping ke order_table (${noorder})`;
    document.getElementById('modalBody').innerHTML = 'Memuat data preview...';
    document.getElementById('modalFooter').innerHTML = '<button type="button" class="btn btn-secondary" onclick="closeModal()">Tutup</button>';
    document.getElementById('detailModal').classList.add('show');

    const qs = new URLSearchParams({ ajax: 'preview', noorder, kd_jenis_prw: kd, attending_id: rad, modality });
    fetch('kirim_ke_pacs.php?' + qs.toString())
        .then(r => r.json())
        .then(res => {
            if (!res.ok) {
                document.getElementById('modalBody').innerHTML = `<p style="color:#dc2626;">${escapeHtml(res.msg)}</p>`;
                return;
            }
            const data = Object.assign({ id: res.next_id + ' (otomatis)' }, res.payload);
            document.getElementById('modalBody').innerHTML = renderKvTable(data);
        })
        .catch(() => {
            document.getElementById('modalBody').innerHTML = '<p style="color:#dc2626;">Gagal memuat preview.</p>';
        });
}

function kirimSatu(btn, isUpdateNw = false) {
    const tr = btn.closest('tr');
    const noorder = tr.dataset.noorder;
    const kd = tr.dataset.kd;
    const modSel = tr.querySelector('[data-row-mod]');
    const modality = modSel ? modSel.value : '';
    const rad = getSelectedRadiologist();
    const defaultLabel = isUpdateNw ? '🔄 Update NW' : '🚀 Kirim';

    btn.disabled = true;
    btn.textContent = isUpdateNw ? '⏳ Memperbarui...' : '⏳ Mengirim...';

    const body = new URLSearchParams({
        ajax: 'kirim_satu',
        noorder,
        kd_jenis_prw: kd,
        attending_id: rad,
        modality
    });

    fetch('kirim_ke_pacs.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                if (res.action === 'updated' || res.action === 'updated_reassigned') {
                    showToast(`✅ ${res.msg || 'Order NW berhasil diperbarui'} (ID #${res.id}, Acc: ${res.accessionnumber})`);
                } else if (res.action === 'inserted_fallback_acc') {
                    showToast(`✅ Terkirim dengan Accession unik baru (ID #${res.id}, Acc: ${res.accessionnumber}) karena Acc lama sudah ditarik PACS.`);
                } else {
                    showToast(`✅ Berhasil dikirim ke order_table (ID #${res.id}, Acc: ${res.accessionnumber})`);
                }
                setTimeout(() => location.reload(), 900);
            } else {
                showToast('⚠️ ' + (res.msg || 'Gagal mengirim'), true);
                btn.disabled = false;
                btn.textContent = defaultLabel;
            }
        })
        .catch(() => {
            showToast('❌ Terjadi kesalahan koneksi.', true);
            btn.disabled = false;
            btn.textContent = defaultLabel;
        });
}

function kirimTerpilih() {
    const checked = document.querySelectorAll('.row-check:checked');
    if (checked.length === 0) {
        showToast('⚠️ Pilih minimal satu permintaan radiologi terlebih dahulu.', true);
        return;
    }
    if (!confirm(`Kirim ${checked.length} pemeriksaan terpilih ke tabel order_table (PACS)?`)) return;

    const items = [];
    checked.forEach(cb => {
        const tr = cb.closest('tr');
        const modSel = tr.querySelector('[data-row-mod]');
        items.push({
            noorder: tr.dataset.noorder,
            kd_jenis_prw: tr.dataset.kd,
            modality: modSel ? modSel.value : ''
        });
    });

    const btn = document.getElementById('btnKirimBatch');
    btn.disabled = true;

    const body = new URLSearchParams({
        ajax: 'kirim_batch',
        attending_id: getSelectedRadiologist(),
        items: JSON.stringify(items)
    });

    fetch('kirim_ke_pacs.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                const updPart = (res.diperbarui || 0) > 0 ? `, Update NW: ${res.diperbarui}` : '';
                showToast(`✅ Selesai! Terkirim: ${res.berhasil}${updPart}, Dilewati: ${res.duplikat}, Gagal: ${res.gagal}`, res.gagal > 0);
                setTimeout(() => location.reload(), 1200);
            } else {
                showToast('❌ ' + (res.msg || 'Gagal mengirim batch'), true);
                btn.disabled = false;
            }
        })
        .catch(() => {
            showToast('❌ Terjadi kesalahan koneksi.', true);
            btn.disabled = false;
        });
}

function lihatOrderTable(id) {
    document.getElementById('modalTitle').textContent = `Detail Data order_table (ID #${id})`;
    document.getElementById('modalBody').innerHTML = 'Memuat data...';
    document.getElementById('modalFooter').innerHTML = '<button type="button" class="btn btn-secondary" onclick="closeModal()">Tutup</button>';
    document.getElementById('detailModal').classList.add('show');

    fetch('kirim_ke_pacs.php?ajax=detail_order&id=' + encodeURIComponent(id))
        .then(r => r.json())
        .then(res => {
            if (!res.ok) {
                document.getElementById('modalBody').innerHTML = `<p style="color:#dc2626;">${escapeHtml(res.msg)}</p>`;
                return;
            }
            document.getElementById('modalBody').innerHTML = renderKvTable(res.data);
        })
        .catch(() => {
            document.getElementById('modalBody').innerHTML = '<p style="color:#dc2626;">Gagal memuat detail.</p>';
        });
}

function hapusOrder(id, acc) {
    if (!confirm(`Hapus order ID #${id} (Accession: ${acc}) dari order_table?`)) return;
    const body = new URLSearchParams({ ajax: 'hapus_order', id });
    fetch('kirim_ke_pacs.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                showToast('✅ ' + res.msg);
                setTimeout(() => location.reload(), 800);
            } else {
                showToast('❌ ' + (res.msg || 'Gagal menghapus'), true);
            }
        })
        .catch(() => showToast('❌ Terjadi kesalahan koneksi.', true));
}

function toggleAutoSyncPanel() {
    const el = document.getElementById('autoSyncCfgPanel');
    if (el) el.classList.toggle('open');
}

function saveAutoSyncCfg() {
    const body = new URLSearchParams({
        ajax: 'autosync_save',
        enabled: document.getElementById('as_enabled').value,
        trigger_mode: document.getElementById('as_trigger').value,
        interval_seconds: document.getElementById('as_interval').value,
        lookback_days: document.getElementById('as_lookback').value,
        cutoff_date: document.getElementById('as_cutoff').value,
        report_sync_enabled: document.getElementById('as_report_enabled').value,
        report_lookback_days: document.getElementById('as_report_lookback').value,
        report_update_existing: document.getElementById('as_report_update').value
    });
    fetch('kirim_ke_pacs.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                showToast('✅ ' + res.msg);
                setTimeout(() => location.reload(), 900);
            } else {
                showToast('❌ ' + (res.msg || 'Gagal menyimpan pengaturan'), true);
            }
        })
        .catch(() => showToast('❌ Gagal terhubung ke server.', true));
}

function runAutoSyncNow() {
    const btn = document.getElementById('btnRunAutoSyncNow');
    if (btn) { btn.disabled = true; btn.textContent = '⏳ Menyinkronkan...'; }
    const body = new URLSearchParams({ ajax: 'autosync_run_now' });
    fetch('kirim_ke_pacs.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                const o = res.order || {};
                const rp = res.report || {};
                const extraOrder = ((o.updated || 0) > 0 ? `, update NW: ${o.updated}` : '')
                    + ((o.cleaned_nw || 0) > 0 ? `, hapus NW orphan: ${o.cleaned_nw}` : '');
                const msg = `✅ Sync selesai! Order terkirim: ${o.sent || 0}${extraOrder} | Hasil FN masuk: ${rp.inserted || 0}, update: ${rp.updated || 0}`
                    + ((rp.waiting_periksa || 0) > 0 ? ` (tunggu periksa: ${rp.waiting_periksa})` : '');
                showToast(msg, (res.failed || 0) > 0);
                setTimeout(() => location.reload(), 1200);
            } else {
                showToast('❌ ' + ((res.errors && res.errors[0]) || 'Sync gagal'), true);
                if (btn) { btn.disabled = false; btn.textContent = '⚡ Sync Sekarang'; }
            }
        })
        .catch(() => {
            showToast('❌ Terjadi kesalahan koneksi.', true);
            if (btn) { btn.disabled = false; btn.textContent = '⚡ Sync Sekarang'; }
        });
}

function syncReportSatu(id, forceManual = false) {
    const body = new URLSearchParams({ ajax: 'sync_report_satu', id, force: forceManual ? '1' : '0' });
    fetch('kirim_ke_pacs.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok && res.action === 'skipped_manual' && !forceManual) {
                if (confirm((res.msg || 'Sudah terisi manual di Khanza.') + '\n\nApakah Anda ingin menimpanya dengan hasil baca PACS ini?')) {
                    syncReportSatu(id, true);
                }
                return;
            }
            if (res.ok) {
                showToast('✅ ' + (res.msg || 'Berhasil sinkron ke hasil_radiologi'));
            } else {
                showToast('⚠️ ' + (res.msg || 'Gagal sinkron ke hasil_radiologi'), true);
            }
        })
        .catch(() => showToast('❌ Gagal menghubungi server.', true));
}

// =========================================================================
// POP-UP VIEWER GAMBAR PACS + HASIL BACA RADIOLOGI (EXPERTISE)
// =========================================================================
let _currentReportRaw = '';

function fmtPacsDateTime(dStr, tStr) {
    const d = String(dStr || '').replace(/[^0-9]/g, '');
    const t = String(tStr || '').replace(/[^0-9]/g, '');
    if (d.length < 8) return '-';
    let out = `${d.slice(6, 8)}-${d.slice(4, 6)}-${d.slice(0, 4)}`;
    if (t.length >= 4) {
        out += ` ${t.slice(0, 2)}:${t.slice(2, 4)}` + (t.length >= 6 ? `:${t.slice(4, 6)}` : '');
    }
    return out;
}

function formatReportHtml(rawText) {
    const safe = String(rawText || '').trim();
    if (!safe) {
        return '<div class="exp-empty">⏳ <strong>Hasil baca radiologi (expertise) belum tersedia.</strong><br>Field <code>report</code> akan otomatis tampil di sini setelah Dokter Spesialis Radiologi melakukan verifikasi/approve di PACS.</div>';
    }
    const esc = s => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    const lines = safe.replace(/\r\n/g, '\n').split('\n');
    let html = '';
    let buf = [];
    const flush = () => {
        const joined = buf.join('\n').trim();
        if (joined) html += `<div class="exp-text-block">${esc(joined)}</div>`;
        buf = [];
    };
    lines.forEach(line => {
        const m = line.trim().match(/^\[([^\]]+)\]$/);
        if (m) {
            flush();
            html += `<div class="exp-section-tag">${esc(m[1])}</div>`;
        } else {
            buf.push(line);
        }
    });
    flush();
    return html || `<div class="exp-text-block">${esc(safe)}</div>`;
}

function bukaViewerPacs(id) {
    const modal = document.getElementById('pacsViewerModal');
    const imgPane = document.getElementById('pvImgPane');
    const expPane = document.getElementById('pvExpPane');
    const btnToggle = document.getElementById('pvBtnToggleExp');
    const btnNewTab = document.getElementById('pvBtnNewTab');
    const btnCopy = document.getElementById('pvBtnCopy');

    _currentReportRaw = '';
    expPane.classList.remove('hidden');
    btnToggle.textContent = '◧ Sembunyikan Hasil';
    btnNewTab.style.display = 'none';
    btnCopy.style.display = 'none';
    document.getElementById('pvTitle').textContent = `🖼️ Viewer Radiologi PACS (Order #${id})`;
    document.getElementById('pvSub').textContent = 'Memuat data dari order_table...';
    imgPane.innerHTML = '<div class="viewer-pane-empty">⏳ Memuat viewer gambar PACS...</div>';
    document.getElementById('pvExpMeta').innerHTML = 'Memuat...';
    document.getElementById('pvExpContent').innerHTML = 'Memuat hasil baca...';
    document.getElementById('pvExpFoot').innerHTML = '';

    modal.classList.add('show');
    document.body.style.overflow = 'hidden';

    fetch('kirim_ke_pacs.php?ajax=detail_order&id=' + encodeURIComponent(id))
        .then(r => r.json())
        .then(res => {
            if (!res.ok || !res.data) {
                imgPane.innerHTML = `<div class="viewer-pane-empty">❌ ${escapeHtml(res.msg || 'Data tidak ditemukan')}</div>`;
                document.getElementById('pvExpContent').innerHTML = '';
                return;
            }
            const d = res.data;
            const localUrl = (d.url || '').trim();
            const pubUrl = (d.publicurl || '').trim();
            // Jika halaman dibuka lewat HTTPS dan localUrl adalah HTTP, utamakan publicurl (HTTPS) agar tidak diblokir mixed-content
            const viewerUrl = (window.location.protocol === 'https:' && localUrl.startsWith('http://') && pubUrl.startsWith('https://'))
                ? pubUrl
                : (localUrl || pubUrl);

            document.getElementById('pvTitle').textContent = `🖼️ ${d.name || '-'} (${d.pid || '-'})`;
            document.getElementById('pvSub').textContent =
                `${d.procedurename || '-'} [${d.modality || '-'}] • Status: ${d.status || '-'} • Acc: ${d.accessionnumber || '-'}`;

            if (viewerUrl) {
                btnNewTab.href = viewerUrl;
                btnNewTab.style.display = 'inline-flex';
                imgPane.innerHTML = `<iframe src="${viewerUrl.replace(/"/g, '&quot;')}" allowfullscreen allow="fullscreen; clipboard-read; clipboard-write"></iframe>`;
            } else {
                imgPane.innerHTML = '<div class="viewer-pane-empty">🖼️ URL viewer gambar dari PACS belum tersedia untuk pemeriksaan ini.</div>';
            }

            // Panel Hasil Baca (Expertise)
            const approver = (d.approver || '').trim() || '-';
            const approveTime = fmtPacsDateTime(d.approvedate, d.approvetime);
            const studyTime = fmtPacsDateTime(d.studydate, d.studytime);
            const perujuk = (d.referringdoctorname || '').trim() || '-';
            const klinis = (d.relevantclinicalinfo || '').trim() || '-';

            document.getElementById('pvExpMeta').innerHTML =
                `<div><strong>Dokter Radiologi:</strong> ${escapeHtml(approver)}</div>` +
                `<div><strong>Waktu Approve:</strong> ${escapeHtml(approveTime)} &nbsp;|&nbsp; <strong>Study:</strong> ${escapeHtml(studyTime)}</div>` +
                `<div><strong>Perujuk:</strong> ${escapeHtml(perujuk)}</div>` +
                `<div><strong>Klinis:</strong> ${escapeHtml(klinis)}</div>`;

            _currentReportRaw = (d.report || '').trim();
            document.getElementById('pvExpContent').innerHTML = formatReportHtml(_currentReportRaw);
            if (_currentReportRaw !== '') {
                btnCopy.style.display = 'inline-flex';
            }

            let footHtml = `<span style="font-size:11.5px;color:#64748b;">No. Rawat: <code>${(d.no_rawat || '-').replace(/</g,'&lt;')}</code></span>`;
            const stUpper = String(d.status || '').trim().toUpperCase();
            if (stUpper === 'FN' && _currentReportRaw !== '') {
                footHtml += `<button type="button" class="btn btn-success btn-sm" onclick="syncReportSatu(${Number(d.id)})">📥 Sync ke Hasil Radiologi</button>`;
            }
            const jpegUrl = (d.jpegurl || d.publicjpegurl || '').trim();
            if (jpegUrl) {
                footHtml += `<a href="${jpegUrl.replace(/"/g, '&quot;')}" target="_blank" rel="noopener noreferrer" class="btn btn-outline btn-sm" style="text-decoration:none;">⬇️ Unduh JPEG</a>`;
            }
            document.getElementById('pvExpFoot').innerHTML = footHtml;
        })
        .catch(() => {
            imgPane.innerHTML = '<div class="viewer-pane-empty">❌ Gagal memuat data order dari server.</div>';
        });
}

function tutupViewerPacs() {
    const modal = document.getElementById('pacsViewerModal');
    modal.classList.remove('show');
    document.getElementById('pvImgPane').innerHTML = '';
    document.body.style.overflow = '';
}

function toggleExpertisePanel() {
    const pane = document.getElementById('pvExpPane');
    const btn = document.getElementById('pvBtnToggleExp');
    const hidden = pane.classList.toggle('hidden');
    btn.textContent = hidden ? '◨ Tampilkan Hasil' : '◧ Sembunyikan Hasil';
}

function salinExpertise() {
    if (!_currentReportRaw) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(_currentReportRaw)
            .then(() => showToast('✅ Teks hasil baca radiologi disalin ke clipboard.'))
            .catch(() => showToast('⚠️ Gagal menyalin teks.', true));
    } else {
        const ta = document.createElement('textarea');
        ta.value = _currentReportRaw;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        showToast('✅ Teks hasil baca radiologi disalin ke clipboard.');
    }
}

document.getElementById('pacsViewerModal').addEventListener('click', function(e) {
    if (e.target === this) tutupViewerPacs();
});

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        if (document.getElementById('pacsViewerModal').classList.contains('show')) {
            tutupViewerPacs();
        } else if (document.getElementById('detailModal').classList.contains('show')) {
            closeModal();
        }
    }
});
</script>
</body>
</html>
