<?php
require_once 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// Helper function: Generate no_permintaan format ASO + YYYYMMDD + 3-digit sequence (e.g. ASO20261125001)
function generateNoPermintaanASO($koneksi, $tanggalStr) {
    $ts = strtotime($tanggalStr);
    if ($ts === false) {
        $ts = time();
    }
    $datePart = date('Ymd', $ts);
    $prefix = 'ASO' . $datePart;

    $sql = "SELECT MAX(CAST(SUBSTRING(no_permintaan, 12) AS UNSIGNED)) AS max_urut
            FROM konsultasi_perawat
            WHERE no_permintaan LIKE ?";
    $stmt = mysqli_prepare($koneksi, $sql);
    $likeParam = $prefix . '%';
    mysqli_stmt_bind_param($stmt, 's', $likeParam);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($res);

    $nextUrut = 1;
    if ($row && $row['max_urut'] !== null) {
        $nextUrut = intval($row['max_urut']) + 1;
    }

    return $prefix . sprintf('%03d', $nextUrut);
}

// AJAX endpoint: Generate nomor permintaan ASO berdasarkan tanggal
if (isset($_GET['action']) && $_GET['action'] === 'get_no_permintaan') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $tanggal = isset($_GET['tanggal']) ? $_GET['tanggal'] : date('Y-m-d H:i:s');
    $no_permintaan = generateNoPermintaanASO($koneksi, $tanggal);
    echo json_encode([
        'success' => true,
        'no_permintaan' => $no_permintaan
    ]);
    exit;
}

// AJAX endpoint: Ambil riwayat pemberian obat ASO per no_rawat
if (isset($_GET['action']) && $_GET['action'] === 'get_riwayat_obat') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $no_rawat  = trim($_GET['no_rawat'] ?? '');
    $kode_brng = trim($_GET['kode_brng'] ?? '');
    $start     = trim($_GET['start'] ?? '');
    $end       = trim($_GET['end'] ?? '');

    if ($no_rawat === '') {
        echo json_encode([
            'success' => false,
            'message' => 'No. Rawat tidak valid.'
        ]);
        exit;
    }

    $sqlRiwayat = "SELECT d.tgl_perawatan,
                          d.jam,
                          d.kode_brng,
                          b.nama_brng,
                          b.kode_sat,
                          d.jml,
                          d.status,
                          aso.lama AS batas_lama
                   FROM detail_pemberian_obat d
                   INNER JOIN automatic_stop_order_farmasi aso ON d.kode_brng = aso.kode_brng
                   INNER JOIN databarang b ON d.kode_brng = b.kode_brng
                   WHERE d.no_rawat = ?";

    $params = [$no_rawat];
    $types  = "s";

    if ($kode_brng !== '') {
        $sqlRiwayat .= " AND d.kode_brng = ?";
        $params[] = $kode_brng;
        $types   .= "s";
    }

    if ($start !== '' && $end !== '') {
        $sqlRiwayat .= " AND d.tgl_perawatan BETWEEN ? AND ?";
        $params[] = $start;
        $params[] = $end;
        $types   .= "ss";
    }

    $sqlRiwayat .= " ORDER BY d.tgl_perawatan ASC, d.jam ASC, b.nama_brng ASC";

    $stmtRw = mysqli_prepare($koneksi, $sqlRiwayat);
    if (!$stmtRw) {
        echo json_encode([
            'success' => false,
            'message' => 'Gagal menyiapkan query: ' . mysqli_error($koneksi)
        ]);
        exit;
    }

    mysqli_stmt_bind_param($stmtRw, $types, ...$params);
    mysqli_stmt_execute($stmtRw);
    $resRw = mysqli_stmt_get_result($stmtRw);

    $items = [];
    while ($rw = mysqli_fetch_assoc($resRw)) {
        $items[] = $rw;
    }

    echo json_encode([
        'success' => true,
        'items'   => $items,
        'data'    => $items
    ]);
    exit;
}

// AJAX endpoint: Ambil data konsultasi ASO yang sudah terkirim beserta jawaban dokter
if (isset($_GET['action']) && $_GET['action'] === 'get_data_terkirim_aso') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $filterStart   = trim($_GET['start'] ?? '');
    $filterEnd     = trim($_GET['end'] ?? '');
    $filterStatus  = trim($_GET['status'] ?? '');
    $filterKeyword = trim($_GET['keyword'] ?? '');

    $where = ["kp.no_permintaan LIKE 'ASO%'"];
    $params = [];
    $types = "";

    if ($filterStart !== '' && $filterEnd !== '') {
        $where[] = "DATE(kp.tanggal) BETWEEN ? AND ?";
        $params[] = $filterStart;
        $params[] = $filterEnd;
        $types .= "ss";
    }

    if ($filterStatus === 'SUDAH') {
        $where[] = "j.no_permintaan IS NOT NULL";
    } elseif ($filterStatus === 'BELUM') {
        $where[] = "j.no_permintaan IS NULL";
    }

    if ($filterKeyword !== '') {
        $kwLike = '%' . $filterKeyword . '%';
        $where[] = "(kp.no_permintaan LIKE ? OR kp.no_rawat LIKE ? OR r.no_rkm_medis LIKE ? OR p.nm_pasien LIKE ? OR d.nm_dokter LIKE ? OR pt.nama LIKE ? OR kp.situation LIKE ?)";
        for ($i = 0; $i < 7; $i++) {
            $params[] = $kwLike;
            $types .= "s";
        }
    }

    $whereClause = implode(" AND ", $where);

    $sqlAso = "SELECT 
                    kp.no_permintaan,
                    kp.no_rawat,
                    kp.tanggal AS tgl_konsultasi,
                    kp.nip,
                    COALESCE(pt.nama, kp.nip) AS nama_petugas,
                    kp.kd_dokter_dikonsuli,
                    COALESCE(d.nm_dokter, kp.kd_dokter_dikonsuli) AS nm_dokter,
                    r.no_rkm_medis,
                    p.nm_pasien,
                    b.nm_bangsal,
                    kp.situation,
                    kp.background,
                    kp.assessment,
                    kp.recomendation,
                    j.tanggal AS tgl_jawaban,
                    j.respon,
                    j.instruksi,
                    j.rencana,
                    CASE WHEN j.no_permintaan IS NOT NULL THEN 'SUDAH' ELSE 'BELUM' END AS status_jawaban
                FROM konsultasi_perawat kp
                INNER JOIN reg_periksa r ON kp.no_rawat = r.no_rawat
                INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
                LEFT JOIN (
                    SELECT ki.no_rawat, b.nm_bangsal
                    FROM kamar_inap ki
                    INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                    INNER JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
                    ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                ) b ON kp.no_rawat = b.no_rawat
                LEFT JOIN petugas pt ON kp.nip = pt.nip
                LEFT JOIN dokter d ON kp.kd_dokter_dikonsuli = d.kd_dokter
                LEFT JOIN jawaban_konsultasi_perawat j ON kp.no_permintaan = j.no_permintaan
                WHERE $whereClause
                GROUP BY kp.no_permintaan
                ORDER BY kp.tanggal DESC";

    $stmtAso = mysqli_prepare($koneksi, $sqlAso);
    if (!$stmtAso) {
        echo json_encode(['success' => false, 'message' => mysqli_error($koneksi)]);
        exit;
    }

    if (!empty($params)) {
        mysqli_stmt_bind_param($stmtAso, $types, ...$params);
    }

    mysqli_stmt_execute($stmtAso);
    $resAso = mysqli_stmt_get_result($stmtAso);

    $items = [];
    $countSudah = 0;
    $countBelum = 0;
    while ($row = mysqli_fetch_assoc($resAso)) {
        if ($row['status_jawaban'] === 'SUDAH') {
            $countSudah++;
        } else {
            $countBelum++;
        }
        $items[] = $row;
    }

    echo json_encode([
        'success'       => true,
        'total'         => count($items),
        'sudah_dijawab' => $countSudah,
        'belum_dijawab' => $countBelum,
        'items'         => $items,
        'data'          => $items
    ]);
    exit;
}

// AJAX endpoint: Simpan data konsultasi perawat / farmasi ke dokter
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'simpan_konsultasi') {
    header('Content-Type: application/json');

    $no_permintaan       = trim($_POST['no_permintaan'] ?? '');
    $no_rawat            = trim($_POST['no_rawat'] ?? '');
    $tanggal_input       = trim($_POST['tanggal'] ?? '');
    $nip                 = trim($_POST['nip'] ?? '');
    $kd_dokter_dikonsuli = trim($_POST['kd_dokter_dikonsuli'] ?? '');
    $situation           = trim($_POST['situation'] ?? '');
    $background          = trim($_POST['background'] ?? '');
    $assessment          = trim($_POST['assessment'] ?? '');
    $recomendation       = trim($_POST['recomendation'] ?? '');

    if ($no_rawat === '' || $nip === '' || $kd_dokter_dikonsuli === '') {
        echo json_encode([
            'success' => false,
            'message' => 'No. Rawat, Petugas Farmasi (NIP), dan Dokter Dikonsuli wajib diisi.'
        ]);
        exit;
    }

    $ts = strtotime($tanggal_input);
    $tanggal = ($ts !== false) ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');

    if ($no_permintaan === '') {
        $no_permintaan = generateNoPermintaanASO($koneksi, $tanggal);
    } else {
        $chk = mysqli_prepare($koneksi, "SELECT no_permintaan FROM konsultasi_perawat WHERE no_permintaan = ?");
        mysqli_stmt_bind_param($chk, 's', $no_permintaan);
        mysqli_stmt_execute($chk);
        $chkRes = mysqli_stmt_get_result($chk);
        if ($chkRes && mysqli_num_rows($chkRes) > 0) {
            $no_permintaan = generateNoPermintaanASO($koneksi, $tanggal);
        }
    }

    $insSql = "INSERT INTO konsultasi_perawat (
                    no_permintaan,
                    no_rawat,
                    tanggal,
                    nip,
                    kd_dokter_dikonsuli,
                    situation,
                    background,
                    assessment,
                    recomendation
               ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";

    $stmtIns = mysqli_prepare($koneksi, $insSql);
    if (!$stmtIns) {
        echo json_encode([
            'success' => false,
            'message' => 'Gagal menyiapkan query: ' . mysqli_error($koneksi)
        ]);
        exit;
    }

    mysqli_stmt_bind_param(
        $stmtIns,
        'sssssssss',
        $no_permintaan,
        $no_rawat,
        $tanggal,
        $nip,
        $kd_dokter_dikonsuli,
        $situation,
        $background,
        $assessment,
        $recomendation
    );

    if (mysqli_stmt_execute($stmtIns)) {
        echo json_encode([
            'success' => true,
            'message' => 'Konsultasi Automatic Stop Order berhasil dikirim ke dokter dengan No. Permintaan: ' . $no_permintaan,
            'no_permintaan' => $no_permintaan
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Gagal menyimpan data: ' . mysqli_stmt_error($stmtIns)
        ]);
    }
    exit;
}

// -------------------------------------------------------------
// FILTER & QUERY TABEL UTAMA AUTOMATIC STOP ORDER
// -------------------------------------------------------------
$start         = isset($_GET['start']) ? $_GET['start'] : date('Y-m-d', strtotime('-30 days'));
$end           = isset($_GET['end']) ? $_GET['end'] : date('Y-m-d');
$filterBatas   = isset($_GET['status_batas']) ? $_GET['status_batas'] : 'gte'; // gte, gt, eq, all
$filterObat    = isset($_GET['obat']) ? trim($_GET['obat']) : '';
$filterKonsul  = isset($_GET['status_konsul']) ? trim($_GET['status_konsul']) : 'all'; // all, sudah, belum

// Fetch list of registered ASO medicines for dropdown filter
$asoDrugsList = [];
$resAsoDrugs = mysqli_query($koneksi, "SELECT a.kode_brng, b.nama_brng, a.lama 
                                      FROM automatic_stop_order_farmasi a 
                                      LEFT JOIN databarang b ON a.kode_brng = b.kode_brng 
                                      ORDER BY b.nama_brng ASC");
if ($resAsoDrugs) {
    while ($dr = mysqli_fetch_assoc($resAsoDrugs)) {
        $asoDrugsList[] = $dr;
    }
}

// Build HAVING condition based on $filterBatas
$havingCondition = "COUNT(DISTINCT d.tgl_perawatan) >= aso.lama"; // default gte
if ($filterBatas === 'gt') {
    $havingCondition = "COUNT(DISTINCT d.tgl_perawatan) > aso.lama";
} elseif ($filterBatas === 'eq') {
    $havingCondition = "COUNT(DISTINCT d.tgl_perawatan) = aso.lama";
} elseif ($filterBatas === 'all') {
    $havingCondition = "COUNT(DISTINCT d.tgl_perawatan) >= 1";
}

// Main query
$queryMain = "SELECT d.no_rawat,
                     r.no_rkm_medis,
                     p.nm_pasien,
                     COALESCE(
                         (SELECT dp.kd_dokter FROM dpjp_ranap dp WHERE dp.no_rawat = d.no_rawat LIMIT 1),
                         r.kd_dokter
                     ) AS kd_dokter_default,
                     COALESCE(
                         (SELECT d2.nm_dokter FROM dpjp_ranap dp2 INNER JOIN dokter d2 ON dp2.kd_dokter = d2.kd_dokter WHERE dp2.no_rawat = d.no_rawat LIMIT 1),
                         (SELECT d3.nm_dokter FROM dokter d3 WHERE d3.kd_dokter = r.kd_dokter)
                     ) AS nm_dokter_default,
                     COALESCE(
                         (SELECT b2.nm_bangsal 
                          FROM kamar_inap ki 
                          INNER JOIN kamar k2 ON ki.kd_kamar = k2.kd_kamar 
                          INNER JOIN bangsal b2 ON k2.kd_bangsal = b2.kd_bangsal 
                          WHERE ki.no_rawat = d.no_rawat 
                          ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC LIMIT 1),
                         '-'
                     ) AS nm_bangsal,
                     d.kode_brng,
                     b.nama_brng,
                     b.kode_sat,
                     aso.lama AS batas_lama,
                     MIN(d.tgl_perawatan) AS start_date,
                     MAX(d.tgl_perawatan) AS end_date,
                     COUNT(DISTINCT d.tgl_perawatan) AS days,
                     SUM(d.jml) AS total_jml,
                     (SELECT kp.no_permintaan
                      FROM konsultasi_perawat kp
                      WHERE kp.no_rawat = d.no_rawat 
                        AND kp.no_permintaan LIKE 'ASO%'
                      ORDER BY kp.tanggal DESC LIMIT 1) AS last_aso_no
              FROM detail_pemberian_obat d
              INNER JOIN automatic_stop_order_farmasi aso ON d.kode_brng = aso.kode_brng
              INNER JOIN databarang b ON d.kode_brng = b.kode_brng
              INNER JOIN reg_periksa r ON d.no_rawat = r.no_rawat
              INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
              WHERE r.status_lanjut = 'Ranap'
                AND d.tgl_perawatan BETWEEN ? AND ?";

$queryParams = [$start, $end];
$queryTypes  = "ss";

if ($filterObat !== '') {
    $queryMain .= " AND d.kode_brng = ?";
    $queryParams[] = $filterObat;
    $queryTypes   .= "s";
}

$queryMain .= " GROUP BY d.no_rawat, d.kode_brng, aso.lama, r.no_rkm_medis, p.nm_pasien, b.nama_brng, b.kode_sat, r.kd_dokter
                HAVING $havingCondition
                ORDER BY (COUNT(DISTINCT d.tgl_perawatan) - aso.lama) DESC, COUNT(DISTINCT d.tgl_perawatan) DESC, d.no_rawat DESC";

$stmtMain = mysqli_prepare($koneksi, $queryMain);
if ($stmtMain) {
    mysqli_stmt_bind_param($stmtMain, $queryTypes, ...$queryParams);
    mysqli_stmt_execute($stmtMain);
    $resultMain = mysqli_stmt_get_result($stmtMain);
} else {
    $resultMain = false;
}

$rows = [];
$totalRows = 0;
$totalMelebihi = 0;
$totalTepat = 0;
$totalTerkirim = 0;

if ($resultMain) {
    while ($r = mysqli_fetch_assoc($resultMain)) {
        $hasConsult = !empty($r['last_aso_no']);

        // Filter by konsultasi status if requested
        if ($filterKonsul === 'sudah' && !$hasConsult) {
            continue;
        }
        if ($filterKonsul === 'belum' && $hasConsult) {
            continue;
        }

        $daysNum = intval($r['days']);
        $limitNum = intval($r['batas_lama']);

        if ($daysNum > $limitNum) {
            $totalMelebihi++;
        } elseif ($daysNum === $limitNum) {
            $totalTepat++;
        }

        if ($hasConsult) {
            $totalTerkirim++;
        }

        $rows[] = $r;
    }
}
$totalRows = count($rows);
$totalBelumTerkirim = $totalRows - $totalTerkirim;

// Fetch active petugas for dropdown
$petugasList = [];
$resPetugas = mysqli_query($koneksi, "SELECT nip, nama FROM petugas WHERE status = '1' ORDER BY nama ASC");
if ($resPetugas) {
    while ($p = mysqli_fetch_assoc($resPetugas)) {
        $petugasList[] = $p;
    }
}

// Fetch active dokter for dropdown
$dokterList = [];
$resDokter = mysqli_query($koneksi, "SELECT kd_dokter, nm_dokter FROM dokter WHERE status = '1' ORDER BY nm_dokter ASC");
if ($resDokter) {
    while ($dk = mysqli_fetch_assoc($resDokter)) {
        $dokterList[] = $dk;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kontrol Automatic Stop Order (ASO) Farmasi - RSUD Pringsewu</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --primary:       #4f46e5;
            --primary-light: #6366f1;
            --primary-dark:  #3730a3;
            --secondary:     #0284c7;
            --info:          #0891b2;
            --success:       #16a34a;
            --warning:       #d97706;
            --danger:        #dc2626;
            --card-bg:       #ffffff;
            --text:          #1e293b;
            --text-muted:    #64748b;
            --border:        #e2e8f0;
            --shadow:        0 4px 24px rgba(79, 70, 229, 0.09);
        }
        * { box-sizing: border-box; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            margin: 0;
            padding-bottom: 50px;
            background: linear-gradient(135deg, #f5f3ff 0%, #eff6ff 60%, #f8fafc 100%);
            min-height: 100vh;
            color: var(--text);
        }

        /* HEADER */
        .page-header {
            background: linear-gradient(135deg, #312e81 0%, #4338ca 45%, #6366f1 100%);
            padding: 28px 24px;
            text-align: center;
            color: #fff;
            position: relative;
            overflow: hidden;
            box-shadow: 0 4px 20px rgba(67, 56, 202, 0.28);
        }
        .page-header::before {
            content: '';
            position: absolute;
            top: -50px; right: -40px;
            width: 220px; height: 220px;
            background: rgba(255, 255, 255, 0.08);
            border-radius: 50%;
        }
        .page-header::after {
            content: '';
            position: absolute;
            bottom: -70px; left: -30px;
            width: 260px; height: 260px;
            background: rgba(255, 255, 255, 0.05);
            border-radius: 50%;
        }
        .page-header h1 {
            margin: 0;
            font-size: 1.7rem;
            font-weight: 700;
            position: relative;
            z-index: 1;
            display: inline-flex;
            align-items: center;
            gap: 12px;
        }
        .page-header .subtitle {
            margin: 6px 0 0;
            font-size: 0.9rem;
            color: rgba(255, 255, 255, 0.88);
            position: relative;
            z-index: 1;
        }

        /* CONTAINER */
        .container {
            max-width: 1420px;
            margin: 22px auto 0;
            padding: 0 22px;
        }

        /* FILTER CARD */
        .filter-card {
            background: var(--card-bg);
            border-radius: 14px;
            padding: 18px 22px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            margin-bottom: 20px;
        }
        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 14px;
        }
        .filter-form {
            display: flex;
            align-items: flex-end;
            gap: 12px;
            flex-wrap: wrap;
            margin: 0;
        }
        .filter-field {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }
        .filter-field label {
            font-size: 0.74rem;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        .filter-field input[type="date"],
        .filter-field select,
        .filter-field input[type="text"] {
            padding: 8px 12px;
            border: 1.5px solid var(--border);
            border-radius: 8px;
            font-size: 0.86rem;
            font-family: inherit;
            color: var(--text);
            background: #f8fafc;
            transition: border-color 0.2s, box-shadow 0.2s, background 0.2s;
        }
        .filter-field input[type="date"]:focus,
        .filter-field select:focus,
        .filter-field input[type="text"]:focus {
            outline: none;
            border-color: var(--primary-light);
            background: #fff;
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.14);
        }
        .toolbar-actions {
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }

        /* BUTTONS */
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 0.84rem;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            border: none;
            text-decoration: none;
            transition: all 0.2s ease;
            line-height: 1.4;
            white-space: nowrap;
        }
        .btn-primary {
            background: linear-gradient(135deg, var(--primary), var(--primary-light));
            color: #fff;
            box-shadow: 0 2px 8px rgba(79, 70, 229, 0.25);
        }
        .btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 14px rgba(79, 70, 229, 0.35);
        }
        .btn-secondary {
            background: #f1f5f9;
            color: var(--text);
            border: 1px solid var(--border);
        }
        .btn-secondary:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        .btn-success {
            background: linear-gradient(135deg, #15803d, #16a34a);
            color: #fff;
            box-shadow: 0 2px 8px rgba(22, 163, 74, 0.25);
        }
        .btn-success:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 14px rgba(22, 163, 74, 0.35);
        }
        .btn-info {
            background: linear-gradient(135deg, #0284c7, #0ea5e9);
            color: #fff;
            box-shadow: 0 2px 8px rgba(14, 165, 233, 0.25);
        }
        .btn-info:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 14px rgba(14, 165, 233, 0.35);
        }
        .btn-danger {
            background: linear-gradient(135deg, #dc2626, #ef4444);
            color: #fff;
            box-shadow: 0 2px 8px rgba(220, 38, 38, 0.25);
        }
        .btn-purple {
            background: linear-gradient(135deg, #7c3aed, #a855f7);
            color: #fff;
            box-shadow: 0 2px 8px rgba(124, 58, 237, 0.25);
        }
        .btn-purple:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 14px rgba(124, 58, 237, 0.35);
        }
        .btn-sm {
            padding: 5px 10px;
            font-size: 0.77rem;
            border-radius: 6px;
        }

        /* STATS CARDS */
        .stats-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }
        .stat-card {
            background: var(--card-bg);
            border-radius: 12px;
            padding: 16px 18px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            gap: 4px;
            border-left: 5px solid #94a3b8;
            transition: transform 0.18s, box-shadow 0.18s;
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(0, 0, 0, 0.08);
        }
        .stat-card.indigo { border-left-color: var(--primary); }
        .stat-card.red    { border-left-color: var(--danger); }
        .stat-card.amber  { border-left-color: var(--warning); }
        .stat-card.green  { border-left-color: var(--success); }
        .stat-card.blue   { border-left-color: var(--secondary); }
        .stat-label {
            font-size: 0.76rem;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }
        .stat-value {
            font-size: 1.65rem;
            font-weight: 700;
            color: var(--text);
            line-height: 1.2;
        }
        .stat-subtext {
            font-size: 0.72rem;
            color: var(--text-muted);
            margin-top: 2px;
        }

        /* MAIN CONTENT CARD */
        .content-card {
            background: var(--card-bg);
            border-radius: 14px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            overflow: hidden;
        }
        .card-header-bar {
            padding: 14px 20px;
            background: #faf5ff;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
        .card-title {
            font-size: 0.96rem;
            font-weight: 700;
            color: #312e81;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .table-scroll {
            overflow-x: auto;
            max-height: 68vh;
        }
        table.aso-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.835rem;
            text-align: left;
        }
        table.aso-table thead th {
            background: #3730a3;
            color: #fff;
            padding: 11px 12px;
            font-weight: 600;
            font-size: 0.76rem;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            position: sticky;
            top: 0;
            z-index: 2;
            white-space: nowrap;
            border: none;
        }
        table.aso-table tbody tr {
            border-bottom: 1px solid var(--border);
            transition: background 0.15s;
        }
        table.aso-table tbody tr:nth-child(even) { background: #fafbff; }
        table.aso-table tbody tr:hover { background: #f5f3ff; }
        table.aso-table td {
            padding: 10px 12px;
            vertical-align: top;
            color: var(--text);
            border: none;
        }
        .td-mono {
            font-family: 'Consolas', monospace;
            font-size: 0.81rem;
            color: #334155;
            white-space: nowrap;
        }
        .badge-status {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.02em;
            white-space: nowrap;
        }
        .badge-melebihi {
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fca5a5;
        }
        .badge-tepat {
            background: #fef3c7;
            color: #b45309;
            border: 1px solid #fcd34d;
        }
        .badge-kurang {
            background: #e0f2fe;
            color: #0369a1;
            border: 1px solid #bae6fd;
        }
        .badge-terkirim {
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #86efac;
        }
        .badge-belum {
            background: #f1f5f9;
            color: #64748b;
            border: 1px solid #cbd5e1;
        }
        .action-cell {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 130px;
        }
        .empty-state {
            text-align: center;
            padding: 50px 20px;
            color: var(--text-muted);
        }
        .empty-state i {
            font-size: 2.8rem;
            color: #cbd5e1;
            margin-bottom: 12px;
        }

        /* MODALS */
        .modal-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(15, 23, 42, 0.6);
            backdrop-filter: blur(3px);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 999;
            opacity: 0;
            visibility: hidden;
            transition: opacity 0.2s, visibility 0.2s;
            padding: 16px;
        }
        .modal-overlay.active,
        .modal-overlay[style*="display: flex"] {
            opacity: 1;
            visibility: visible;
        }
        .modal-card {
            background: #fff;
            border-radius: 14px;
            width: 100%;
            max-width: 720px;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 20px 45px rgba(15, 23, 42, 0.25);
            display: flex;
            flex-direction: column;
        }
        .modal-card-wide {
            max-width: 860px;
        }
        .modal-card-aso {
            max-width: 1380px;
            width: 96%;
            max-height: 92vh;
        }
        .modal-header {
            padding: 14px 20px;
            background: linear-gradient(135deg, #3730a3, #4f46e5);
            color: #fff;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-header h3 {
            margin: 0;
            font-size: 1.05rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .modal-close {
            background: transparent;
            border: none;
            color: #fff;
            font-size: 22px;
            cursor: pointer;
            width: 30px;
            height: 30px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 6px;
        }
        .modal-close:hover { background: rgba(255, 255, 255, 0.2); }
        .modal-body {
            padding: 18px 20px;
            overflow-y: auto;
        }
        .modal-footer {
            padding: 12px 20px;
            background: #f8fafc;
            border-top: 1px solid var(--border);
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }

        /* FORM ELEMENTS IN MODAL */
        .patient-summary {
            background: #eef2ff;
            border: 1px solid #c7d2fe;
            border-left: 4px solid var(--primary);
            border-radius: 8px;
            padding: 11px 14px;
            margin-bottom: 14px;
            font-size: 0.84rem;
            line-height: 1.55;
        }
        .form-group { margin-bottom: 12px; }
        .form-group label {
            display: block;
            font-weight: 600;
            font-size: 0.8rem;
            color: var(--text);
            margin-bottom: 5px;
        }
        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 8px 10px;
            border: 1.5px solid var(--border);
            border-radius: 8px;
            font-size: 0.84rem;
            font-family: inherit;
            color: var(--text);
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: var(--primary-light);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.15);
        }
        .form-group input[readonly] {
            background-color: #f1f5f9;
            color: var(--text-muted);
        }
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }
        .char-hint {
            font-size: 0.72rem;
            color: var(--text-muted);
            float: right;
            font-weight: normal;
        }

        /* SBAR & JAWABAN STYLES IN MODAL LIST */
        .aso-filter-toolbar {
            background: #f8fafc;
            border-bottom: 1px solid var(--border);
            padding: 12px 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .aso-filter-inputs {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .filter-field-inline {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.8rem;
            font-weight: 600;
            color: var(--text-muted);
        }
        .filter-field-inline input,
        .filter-field-inline select {
            padding: 6px 10px;
            border: 1.5px solid var(--border);
            border-radius: 6px;
            font-size: 0.82rem;
            background: #fff;
        }
        .aso-stats-bar {
            background: #fff;
            padding: 9px 18px;
            border-bottom: 1px solid var(--border);
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        .aso-stat-pill {
            padding: 4px 12px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 600;
        }
        .aso-stat-pill.indigo { background: #e0e7ff; color: #3730a3; }
        .aso-stat-pill.green  { background: #dcfce7; color: #15803d; }
        .aso-stat-pill.amber  { background: #fef3c7; color: #b45309; }

        .sbar-cell {
            display: flex;
            flex-direction: column;
            gap: 5px;
            font-size: 0.79rem;
            line-height: 1.4;
        }
        .sbar-row {
            display: flex;
            gap: 6px;
            align-items: flex-start;
        }
        .sbar-tag {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 17px;
            height: 17px;
            border-radius: 4px;
            font-size: 0.68rem;
            font-weight: 800;
            color: #fff;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .sbar-s { background: #0284c7; }
        .sbar-b { background: #6366f1; }
        .sbar-a { background: #d97706; }
        .sbar-r { background: #16a34a; }
        .sbar-text { flex: 1; word-break: break-word; }

        .jawaban-cell.sudah-dijawab {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-left: 3px solid #16a34a;
            border-radius: 6px;
            padding: 8px 10px;
            font-size: 0.79rem;
            line-height: 1.45;
        }
        .jawaban-cell.belum-dijawab {
            background: #fffbeb;
            border: 1px dashed #fde68a;
            border-radius: 6px;
            padding: 8px 10px;
            color: #92400e;
            font-style: italic;
            font-size: 0.78rem;
        }
        .jawaban-meta {
            font-size: 0.71rem;
            color: #15803d;
            font-weight: 600;
            margin-bottom: 4px;
            padding-bottom: 4px;
            border-bottom: 1px dashed #bbf7d0;
        }
        .jawaban-lbl {
            font-weight: 700;
            color: #166534;
            font-size: 0.74rem;
            display: inline-block;
            min-width: 62px;
        }

        /* RIWAYAT TABLE */
        .riwayat-table-wrap {
            max-height: 420px;
            overflow-y: auto;
            border: 1px solid var(--border);
            border-radius: 8px;
        }
        .riwayat-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.83rem;
        }
        .riwayat-table th,
        .riwayat-table td {
            border-bottom: 1px solid var(--border);
            padding: 8px 11px;
            text-align: left;
        }
        .riwayat-table th {
            background: #f1f5f9;
            color: var(--text);
            font-weight: 600;
            font-size: 0.76rem;
            text-transform: uppercase;
            position: sticky;
            top: 0;
            z-index: 1;
        }
        .riwayat-table tbody tr:hover { background: #f8fafc; }
        .riwayat-table td.text-right,
        .riwayat-table th.text-right { text-align: right; }
        .riwayat-table td.text-center,
        .riwayat-table th.text-center { text-align: center; }
        .riwayat-table tfoot td {
            background: #eef2ff;
            color: var(--primary-dark);
            font-weight: 700;
            border-top: 2px solid #c7d2fe;
        }

        @media (max-width: 900px) {
            .form-row { grid-template-columns: 1fr; }
            .toolbar { flex-direction: column; align-items: stretch; }
            .toolbar-actions { justify-content: flex-start; }
        }
    </style>
</head>
<body>

<div class="page-header">
    <h1><i class="fa-solid fa-hourglass-end"></i> Kontrol Automatic Stop Order (ASO) Farmasi</h1>
    <p class="subtitle">Monitoring Penggunaan Obat Rawat Inap Sesuai Batasan Lama Hari</p>
</div>

<div class="container">
    <!-- FILTER FORM CARD -->
    <div class="filter-card">
        <div class="toolbar">
            <form method="GET" class="filter-form">
                <div class="filter-field">
                    <label for="filter-start"><i class="fa-regular fa-calendar"></i> Tanggal Mulai</label>
                    <input type="date" id="filter-start" name="start" value="<?php echo htmlspecialchars($start); ?>" required>
                </div>
                <div class="filter-field">
                    <label for="filter-end"><i class="fa-regular fa-calendar-check"></i> Tanggal Akhir</label>
                    <input type="date" id="filter-end" name="end" value="<?php echo htmlspecialchars($end); ?>" required>
                </div>
                <div class="filter-field">
                    <label for="status_batas"><i class="fa-solid fa-scale-balanced"></i> Kriteria Batas ASO</label>
                    <select name="status_batas" id="status_batas">
                        <option value="gte" <?php echo ($filterBatas === 'gte') ? 'selected' : ''; ?>>&ge; Batas ASO (Default Terpantau)</option>
                        <option value="gt"  <?php echo ($filterBatas === 'gt')  ? 'selected' : ''; ?>>&gt; Melebihi Batas ASO Saja</option>
                        <option value="eq"  <?php echo ($filterBatas === 'eq')  ? 'selected' : ''; ?>>= Tepat Batas ASO</option>
                        <option value="all" <?php echo ($filterBatas === 'all') ? 'selected' : ''; ?>>Semua Terapi ASO (&ge; 1 Hari)</option>
                    </select>
                </div>
                <div class="filter-field">
                    <label for="obat"><i class="fa-solid fa-pills"></i> Jenis Obat ASO</label>
                    <select name="obat" id="obat" style="max-width:240px;">
                        <option value="">Semua Obat Terdaftar</option>
                        <?php foreach ($asoDrugsList as $ad): ?>
                            <option value="<?php echo htmlspecialchars($ad['kode_brng']); ?>" <?php echo ($filterObat === $ad['kode_brng']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($ad['nama_brng'] . ' (Maks: ' . intval($ad['lama']) . ' hr)'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-field">
                    <label for="status_konsul"><i class="fa-solid fa-paper-plane"></i> Status Konsultasi</label>
                    <select name="status_konsul" id="status_konsul">
                        <option value="all"   <?php echo ($filterKonsul === 'all') ? 'selected' : ''; ?>>Semua Status</option>
                        <option value="belum" <?php echo ($filterKonsul === 'belum') ? 'selected' : ''; ?>>Belum Dikonsulkan</option>
                        <option value="sudah" <?php echo ($filterKonsul === 'sudah') ? 'selected' : ''; ?>>Sudah Terkirim ASO</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-magnifying-glass"></i> Tampilkan
                </button>
            </form>

            <div class="toolbar-actions">
                <button type="button" class="btn btn-purple" onclick="openModalAsoList()">
                    <i class="fa-solid fa-clipboard-check"></i> Data Terkirim ASO &amp; Jawaban (<?php echo $totalTerkirim; ?>)
                </button>
                <?php if ($totalRows > 0): ?>
                <button type="button" id="copy-table-btn" class="btn btn-success" title="Salin seluruh baris tabel ke clipboard">
                    <i class="fa-regular fa-copy"></i> Salin Tabel
                </button>
                <button type="button" id="export-excel-btn" class="btn btn-secondary" title="Unduh ke format Excel / Spreadsheet">
                    <i class="fa-solid fa-file-excel" style="color:#16a34a;"></i> Export Excel
                </button>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- SUMMARY STATS -->
    <div class="stats-row">
        <div class="stat-card indigo">
            <span class="stat-label">Total Kasus Terdeteksi</span>
            <span class="stat-value"><?php echo $totalRows; ?></span>
            <span class="stat-subtext">Pasien Ranap Terapi Obat ASO</span>
        </div>
        <div class="stat-card red">
            <span class="stat-label">Melebihi Batas ASO</span>
            <span class="stat-value"><?php echo $totalMelebihi; ?></span>
            <span class="stat-subtext">Perlu evaluasi penghentian segera</span>
        </div>
        <div class="stat-card amber">
            <span class="stat-label">Tepat Batas ASO</span>
            <span class="stat-value"><?php echo $totalTepat; ?></span>
            <span class="stat-subtext">Hari terakhir sebelum stop order</span>
        </div>
        <div class="stat-card green" style="cursor:pointer;" onclick="openModalAsoList()" title="Klik untuk membuka data konsultasi &amp; jawaban dokter">
            <span class="stat-label">Sudah Dikonsulkan <i class="fa-solid fa-arrow-up-right-from-square" style="float:right; opacity:0.8;"></i></span>
            <span class="stat-value"><?php echo $totalTerkirim; ?></span>
            <span class="stat-subtext">Konsultasi SBAR ke DPJP</span>
        </div>
        <div class="stat-card blue">
            <span class="stat-label">Belum Dikonsulkan</span>
            <span class="stat-value"><?php echo $totalBelumTerkirim; ?></span>
            <span class="stat-subtext">Menunggu tindak lanjut farmasi</span>
        </div>
    </div>

    <!-- MAIN TABLE CARD -->
    <div class="content-card">
        <div class="card-header-bar">
            <div class="card-title">
                <i class="fa-solid fa-list-check"></i>
                Daftar Pasien Ranap Mencapai / Melebihi Batasan Automatic Stop Order
            </div>
            <div style="font-size:0.8rem; color:var(--text-muted); display:flex; align-items:center; gap:12px;">
                <input type="text" id="filter-table-input" placeholder="Cari dalam tabel..." style="padding:4px 10px; border:1px solid var(--border); border-radius:6px; font-size:0.8rem;">
                <span>Total: <b><?php echo $totalRows; ?></b> data</span>
            </div>
        </div>

        <?php if ($totalRows > 0): ?>
        <div class="table-scroll">
            <table class="aso-table" id="main-aso-table">
                <thead>
                    <tr>
                        <th style="width:35px; text-align:center;">No</th>
                        <th>No. Rawat &amp; No. RM</th>
                        <th>Nama Pasien &amp; Ruangan</th>
                        <th>Dokter DPJP</th>
                        <th>Nama Obat ASO</th>
                        <th style="text-align:center;">Batas ASO</th>
                        <th style="text-align:center;">Riil Hari</th>
                        <th style="text-align:center;">Status Evaluasi</th>
                        <th>Periode Pemberian</th>
                        <th style="text-align:center;">Konsultasi</th>
                        <th style="text-align:center; min-width:130px;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                <?php 
                $no = 1;
                foreach ($rows as $row): 
                    $daysNum  = intval($row['days']);
                    $limitNum = intval($row['batas_lama']);
                    $diff     = $daysNum - $limitNum;

                    if ($diff > 0) {
                        $badgeClass = 'badge-melebihi';
                        $statusText = '<i class="fa-solid fa-triangle-exclamation"></i> Melebihi (+' . $diff . ' hari)';
                    } elseif ($diff === 0) {
                        $badgeClass = 'badge-tepat';
                        $statusText = '<i class="fa-solid fa-clock"></i> Tepat Batas (' . $limitNum . ' hari)';
                    } else {
                        $badgeClass = 'badge-kurang';
                        $statusText = '<i class="fa-solid fa-check"></i> Sisa ' . abs($diff) . ' hari';
                    }

                    $hasAso = !empty($row['last_aso_no']);
                ?>
                    <tr>
                        <td style="text-align:center; font-weight:600; color:var(--text-muted);"><?php echo $no++; ?></td>
                        <td>
                            <div class="td-mono" style="font-weight:700; color:#3730a3;"><?php echo htmlspecialchars($row['no_rawat']); ?></div>
                            <div style="font-size:0.75rem; color:var(--text-muted); margin-top:2px;">RM: <?php echo htmlspecialchars($row['no_rkm_medis']); ?></div>
                        </td>
                        <td>
                            <div style="font-weight:700; color:var(--text);"><?php echo htmlspecialchars($row['nm_pasien']); ?></div>
                            <div style="font-size:0.75rem; color:#4338ca; margin-top:2px;">
                                <i class="fa-solid fa-bed"></i> <?php echo htmlspecialchars($row['nm_bangsal']); ?>
                            </div>
                        </td>
                        <td>
                            <div style="font-size:0.81rem; font-weight:600; color:var(--text);"><?php echo htmlspecialchars($row['nm_dokter_default'] ?: '-'); ?></div>
                            <div style="font-size:0.73rem; color:var(--text-muted);"><?php echo htmlspecialchars($row['kd_dokter_default'] ?: '-'); ?></div>
                        </td>
                        <td>
                            <div style="font-weight:700; color:#1e1b4b;"><?php echo htmlspecialchars($row['nama_brng']); ?></div>
                            <div class="td-mono" style="font-size:0.73rem; color:var(--text-muted);"><?php echo htmlspecialchars($row['kode_brng']); ?> &bull; Total: <?php echo htmlspecialchars(floatval($row['total_jml']) . ' ' . $row['kode_sat']); ?></div>
                        </td>
                        <td style="text-align:center;">
                            <span style="font-size:0.88rem; font-weight:700; color:#475569;"><?php echo $limitNum; ?> Hari</span>
                        </td>
                        <td style="text-align:center;">
                            <span style="font-size:1.05rem; font-weight:800; color:<?php echo ($diff > 0 ? '#b91c1c' : ($diff === 0 ? '#b45309' : '#0369a1')); ?>;">
                                <?php echo $daysNum; ?>
                            </span>
                            <span style="font-size:0.75rem; color:var(--text-muted);">Hari</span>
                        </td>
                        <td style="text-align:center;">
                            <span class="badge-status <?php echo $badgeClass; ?>"><?php echo $statusText; ?></span>
                        </td>
                        <td style="white-space:nowrap; font-size:0.79rem;">
                            <div><b>Mulai:</b> <?php echo htmlspecialchars($row['start_date']); ?></div>
                            <div><b>Akhir:</b> <?php echo htmlspecialchars($row['end_date']); ?></div>
                        </td>
                        <td style="text-align:center;">
                            <?php if ($hasAso): ?>
                                <span class="badge-status badge-terkirim" title="Terkirim dengan No. <?php echo htmlspecialchars($row['last_aso_no']); ?>">
                                    <i class="fa-solid fa-circle-check"></i> Terkirim
                                </span>
                                <div style="font-size:0.7rem; font-family:monospace; color:#15803d; margin-top:2px;">
                                    <?php echo htmlspecialchars($row['last_aso_no']); ?>
                                </div>
                            <?php else: ?>
                                <span class="badge-status badge-belum">
                                    <i class="fa-regular fa-clock"></i> Belum
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="action-cell">
                                <button type="button" class="btn btn-sm btn-info riwayat-btn"
                                        data-row="<?php echo htmlspecialchars(json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT)); ?>"
                                        title="Lihat rincian tanggal &amp; jam pemberian obat">
                                    <i class="fa-solid fa-clock-rotate-left"></i> Riwayat
                                </button>
                                <button type="button" class="btn btn-sm btn-primary kirim-dokter-btn"
                                        data-row="<?php echo htmlspecialchars(json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT)); ?>"
                                        title="Kirim konsultasi SBAR penghentian obat ke DPJP">
                                    <i class="fa-solid fa-paper-plane"></i> Konsultasi DPJP
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="empty-state">
            <i class="fa-regular fa-folder-open"></i>
            <h3>Tidak ada data yang memenuhi kriteria</h3>
            <p>Tidak ditemukan pemberian obat yang mencapai atau melebihi batas Automatic Stop Order pada rentang tanggal ini.</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ========================================== -->
<!-- MODAL KONSULTASI SBAR KE DPJP -->
<!-- ========================================== -->
<div id="konsultasi-modal" class="modal-overlay" aria-hidden="true">
    <div class="modal-card">
        <div class="modal-header">
            <h3><i class="fa-solid fa-paper-plane"></i> Konsultasi Automatic Stop Order ke Dokter</h3>
            <button type="button" class="modal-close" id="close-modal-btn" title="Tutup">&times;</button>
        </div>
        <form id="form-konsultasi">
            <div class="modal-body">
                <div id="patient-summary" class="patient-summary"></div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="no_permintaan">No. Permintaan (Format: ASOYYYYMMDD001)</label>
                        <input type="text" id="no_permintaan" name="no_permintaan" maxlength="20" readonly required>
                    </div>
                    <div class="form-group">
                        <label for="no_rawat">No. Rawat</label>
                        <input type="text" id="no_rawat" name="no_rawat" maxlength="17" readonly required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="tanggal">Tanggal &amp; Jam Laporan</label>
                    <input type="datetime-local" id="tanggal" name="tanggal" step="1" required>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="nip">Petugas Farmasi / Perawat (NIP)</label>
                        <select id="nip" name="nip" required>
                            <option value="">-- Pilih Petugas --</option>
                            <?php foreach ($petugasList as $ptg): ?>
                                <option value="<?php echo htmlspecialchars($ptg['nip']); ?>">
                                    <?php echo htmlspecialchars($ptg['nip'] . ' - ' . $ptg['nama']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="kd_dokter_dikonsuli">Dokter DPJP Dikonsuli</label>
                        <select id="kd_dokter_dikonsuli" name="kd_dokter_dikonsuli" required>
                            <option value="">-- Pilih Dokter DPJP --</option>
                            <?php foreach ($dokterList as $dk): ?>
                                <option value="<?php echo htmlspecialchars($dk['kd_dokter']); ?>">
                                    <?php echo htmlspecialchars($dk['kd_dokter'] . ' - ' . $dk['nm_dokter']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label for="situation">Situation <span class="char-hint">Maks. 500 karakter</span></label>
                    <textarea id="situation" name="situation" rows="2" maxlength="500" required></textarea>
                </div>

                <div class="form-group">
                    <label for="background">Background <span class="char-hint">Maks. 500 karakter</span></label>
                    <textarea id="background" name="background" rows="2" maxlength="500" required></textarea>
                </div>

                <div class="form-group">
                    <label for="assessment">Assessment <span class="char-hint">Maks. 500 karakter</span></label>
                    <textarea id="assessment" name="assessment" rows="2" maxlength="500" required></textarea>
                </div>

                <div class="form-group">
                    <label for="recomendation">Recommendation <span class="char-hint">Maks. 500 karakter</span></label>
                    <textarea id="recomendation" name="recomendation" rows="2" maxlength="500" required></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="cancel-modal-btn">Batal</button>
                <button type="submit" class="btn btn-primary" id="submit-konsultasi-btn">
                    <i class="fa-solid fa-paper-plane"></i> Kirim ke Dokter
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================== -->
<!-- MODAL RIWAYAT PEMBERIAN OBAT -->
<!-- ========================================== -->
<div id="riwayat-modal" class="modal-overlay" aria-hidden="true">
    <div class="modal-card modal-card-wide">
        <div class="modal-header" style="background: linear-gradient(135deg, #0284c7, #0369a1);">
            <h3><i class="fa-solid fa-clock-rotate-left"></i> Riwayat Pemberian Obat Pasien</h3>
            <button type="button" class="modal-close" id="close-riwayat-btn" title="Tutup">&times;</button>
        </div>
        <div class="modal-body">
            <div id="riwayat-patient-summary" class="patient-summary" style="border-left-color: #0284c7; background: #f0f9ff;"></div>
            <div id="riwayat-content"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" id="tutup-riwayat-btn">Tutup</button>
        </div>
    </div>
</div>

<!-- ========================================== -->
<!-- MODAL DATA TERKIRIM ASO & JAWABAN DOKTER -->
<!-- ========================================== -->
<div id="modal-aso-list" class="modal-overlay" aria-hidden="true" style="display:none;">
    <div class="modal-card modal-card-aso">
        <div class="modal-header" style="background: linear-gradient(135deg, #312e81 0%, #4338ca 50%, #6366f1 100%);">
            <div>
                <h3 style="margin:0; font-size:1.1rem; display:flex; align-items:center; gap:8px;">
                    <i class="fa-solid fa-clipboard-check"></i> Data Terkirim ASO &amp; Jawaban Dokter
                </h3>
                <div style="font-size:0.75rem; opacity:0.9; margin-top:3px;">
                    Daftar konsultasi farmasi terkait Automatic Stop Order dan respon instruksi dari DPJP
                </div>
            </div>
            <button type="button" class="modal-close" id="close-modal-aso-btn" title="Tutup">&times;</button>
        </div>

        <!-- Filter Toolbar dalam Modal -->
        <div class="aso-filter-toolbar">
            <div class="aso-filter-inputs">
                <div class="filter-field-inline">
                    <label for="aso-filter-start"><i class="fa-regular fa-calendar"></i> Dari:</label>
                    <input type="date" id="aso-filter-start" value="">
                </div>
                <div class="filter-field-inline">
                    <label for="aso-filter-end">Sampai:</label>
                    <input type="date" id="aso-filter-end" value="">
                </div>
                <div class="filter-field-inline">
                    <label for="aso-filter-status"><i class="fa-solid fa-filter"></i> Status:</label>
                    <select id="aso-filter-status">
                        <option value="">Semua Status</option>
                        <option value="SUDAH">Sudah Dijawab</option>
                        <option value="BELUM">Belum Dijawab (Menunggu)</option>
                    </select>
                </div>
                <div class="filter-field-inline">
                    <input type="text" id="aso-filter-keyword" placeholder="Cari No. Rawat / Pasien / Dokter / Permintaan..." style="min-width:240px;">
                </div>
            </div>
            <div style="display:flex; gap:6px;">
                <button type="button" class="btn btn-primary btn-sm" id="aso-apply-filter-btn" title="Terapkan Filter">
                    <i class="fa-solid fa-filter"></i> Filter
                </button>
                <button type="button" class="btn btn-secondary btn-sm" id="aso-reset-filter-btn" title="Reset Filter">
                    <i class="fa-solid fa-rotate-left"></i> Reset
                </button>
                <button type="button" class="btn btn-secondary btn-sm" id="aso-copy-btn" title="Salin Data ke Clipboard">
                    <i class="fa-regular fa-copy"></i> Salin Data
                </button>
                <button type="button" class="btn btn-secondary btn-sm" id="aso-print-btn" title="Cetak Tabel Rekapitulasi">
                    <i class="fa-solid fa-print"></i> Cetak
                </button>
            </div>
        </div>

        <!-- Stats Bar -->
        <div class="aso-stats-bar">
            <span class="aso-stat-pill indigo" id="aso-stat-total"><i class="fa-solid fa-list-check"></i> Total: 0</span>
            <span class="aso-stat-pill green" id="aso-stat-sudah"><i class="fa-solid fa-circle-check"></i> Sudah Dijawab: 0</span>
            <span class="aso-stat-pill amber" id="aso-stat-belum"><i class="fa-solid fa-clock"></i> Menunggu Jawaban: 0</span>
        </div>

        <!-- Body Table -->
        <div class="modal-body" style="padding:16px 20px;">
            <div style="overflow-x:auto; border:1px solid var(--border); border-radius:8px;">
                <table class="aso-table" id="aso-main-modal-table">
                    <thead>
                        <tr>
                            <th style="width:40px; text-align:center;">No</th>
                            <th style="width:140px;">No. Permintaan &amp; Tgl</th>
                            <th style="width:180px;">Pasien &amp; Ruangan</th>
                            <th style="width:170px;">Dokter DPJP &amp; Pengirim</th>
                            <th style="min-width:300px;">Isian Konsultasi SBAR</th>
                            <th style="min-width:290px;">Jawaban &amp; Instruksi DPJP</th>
                        </tr>
                    </thead>
                    <tbody id="aso-table-tbody">
                        <tr>
                            <td colspan="6" style="text-align:center; padding:30px; color:var(--text-muted);">
                                <i class="fa-solid fa-spinner fa-spin"></i> Memuat data konsultasi ASO...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" id="tutup-modal-aso-btn">Tutup</button>
        </div>
    </div>
</div>

<script>
    // Helper: Copy text to clipboard
    function copyTextToClipboard(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        } else {
            return new Promise(function(resolve, reject) {
                const textArea = document.createElement('textarea');
                textArea.value = text;
                textArea.style.position = 'fixed';
                textArea.style.left = '-9999px';
                textArea.style.top = '0';
                document.body.appendChild(textArea);
                textArea.focus();
                textArea.select();
                try {
                    const successful = document.execCommand('copy');
                    document.body.removeChild(textArea);
                    if (successful) resolve();
                    else reject(new Error('Gagal menyalin'));
                } catch (err) {
                    document.body.removeChild(textArea);
                    reject(err);
                }
            });
        }
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function formatNumber(val) {
        const num = parseFloat(val);
        if (isNaN(num)) return '0';
        return num.toLocaleString('id-ID');
    }

    function getLocalDateTimeString() {
        const now = new Date();
        const year = now.getFullYear();
        const month = String(now.getMonth() + 1).padStart(2, '0');
        const day = String(now.getDate()).padStart(2, '0');
        const hours = String(now.getHours()).padStart(2, '0');
        const minutes = String(now.getMinutes()).padStart(2, '0');
        const seconds = String(now.getSeconds()).padStart(2, '0');
        return `${year}-${month}-${day}T${hours}:${minutes}:${seconds}`;
    }

    // ==========================================
    // FILTER CLIENT-SIDE PADA TABEL UTAMA
    // ==========================================
    const filterTableInput = document.getElementById('filter-table-input');
    if (filterTableInput) {
        filterTableInput.addEventListener('keyup', function() {
            const query = this.value.toLowerCase();
            const table = document.getElementById('main-aso-table');
            if (!table) return;
            const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
            for (let i = 0; i < rows.length; i++) {
                const text = rows[i].textContent.toLowerCase();
                rows[i].style.display = (text.indexOf(query) > -1) ? '' : 'none';
            }
        });
    }

    // ==========================================
    // MODAL KONSULTASI SBAR KE DPJP
    // ==========================================
    const modalKonsultasi = document.getElementById('konsultasi-modal');
    const formKonsultasi = document.getElementById('form-konsultasi');
    const closeModalBtn = document.getElementById('close-modal-btn');
    const cancelModalBtn = document.getElementById('cancel-modal-btn');
    const patientSummary = document.getElementById('patient-summary');

    const inputNoPermintaan = document.getElementById('no_permintaan');
    const inputNoRawat = document.getElementById('no_rawat');
    const inputTanggal = document.getElementById('tanggal');
    const selectNip = document.getElementById('nip');
    const selectDokter = document.getElementById('kd_dokter_dikonsuli');
    const inputSituation = document.getElementById('situation');
    const inputBackground = document.getElementById('background');
    const inputAssessment = document.getElementById('assessment');
    const inputRecomendation = document.getElementById('recomendation');
    const submitBtn = document.getElementById('submit-konsultasi-btn');

    let activeRowButton = null;

    function updateNoPermintaan(tgl) {
        fetch('automatic_stop_order_farmasi.php?action=get_no_permintaan&tanggal=' + encodeURIComponent(tgl))
            .then(res => res.json())
            .then(data => {
                if (data && data.no_permintaan) {
                    inputNoPermintaan.value = data.no_permintaan;
                }
            })
            .catch(err => console.error('Gagal mengambil no_permintaan:', err));
    }

    if (inputTanggal) {
        inputTanggal.addEventListener('change', function() {
            if (this.value) {
                updateNoPermintaan(this.value.replace('T', ' '));
            }
        });
    }

    function openModalForAsoRow(rowData, btnElement) {
        activeRowButton = btnElement;
        const nowLocal = getLocalDateTimeString();

        inputNoRawat.value = rowData.no_rawat || '';
        inputTanggal.value = nowLocal;
        updateNoPermintaan(nowLocal.replace('T', ' '));

        if (rowData.kd_dokter_default) {
            selectDokter.value = rowData.kd_dokter_default;
        } else {
            selectDokter.value = '';
        }

        const daysNum  = parseInt(rowData.days) || 0;
        const limitNum = parseInt(rowData.batas_lama) || 0;
        const diff     = daysNum - limitNum;
        let diffText   = '';
        if (diff > 0) {
            diffText = 'melebihi batas toleransi sebanyak +' + diff + ' hari';
        } else if (diff === 0) {
            diffText = 'telah tepat mencapai batas waktu maksimal (' + limitNum + ' hari)';
        } else {
            diffText = 'telah mencapai ' + daysNum + ' hari (dari batas ' + limitNum + ' hari)';
        }

        // Automatic template tailored for Automatic Stop Order
        inputSituation.value = 'Pasien ' + (rowData.nm_pasien || '') + ' (RM: ' + (rowData.no_rkm_medis || '') + ') di ruang ' + (rowData.nm_bangsal || '-') + ' mendapatkan terapi ' + (rowData.nama_brng || '') + ' selama ' + daysNum + ' hari (Batas ASO: ' + limitNum + ' hari).';
        inputBackground.value = 'Periode pemberian obat: ' + (rowData.start_date || '') + ' s/d ' + (rowData.end_date || '') + ' (Kode: ' + (rowData.kode_brng || '') + '). Total obat yang telah diberikan: ' + (rowData.total_jml || '0') + ' ' + (rowData.kode_sat || '') + '.';
        inputAssessment.value = 'Penggunaan obat ' + (rowData.nama_brng || '') + ' ' + diffText + ' sesuai pedoman Automatic Stop Order Rumah Sakit.';
        inputRecomendation.value = 'Mohon evaluasi DPJP terkait instruksi kelanjutan terapi: apakah obat dihentikan (Stop Order), dialihkan ke terapi oral, atau dilanjutkan dengan persetujuan khusus.';

        patientSummary.innerHTML =
            '<strong>Pasien:</strong> ' + escapeHtml(rowData.nm_pasien || '-') + ' (No. RM: ' + escapeHtml(rowData.no_rkm_medis || '-') + ') | Ruang: <b>' + escapeHtml(rowData.nm_bangsal || '-') + '</b><br>' +
            '<strong>Obat ASO:</strong> ' + escapeHtml(rowData.nama_brng || '-') + ' &bull; <b>Riil: ' + daysNum + ' Hari</b> (Batas Maksimal: ' + limitNum + ' Hari)';

        modalKonsultasi.classList.add('active');
        modalKonsultasi.style.display = 'flex';
        modalKonsultasi.setAttribute('aria-hidden', 'false');
    }

    function closeKonsultasiModal() {
        modalKonsultasi.classList.remove('active');
        modalKonsultasi.style.display = 'none';
        modalKonsultasi.setAttribute('aria-hidden', 'true');
        activeRowButton = null;
    }

    document.querySelectorAll('.kirim-dokter-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const rowData = JSON.parse(this.getAttribute('data-row'));
            openModalForAsoRow(rowData, this);
        });
    });

    if (closeModalBtn) closeModalBtn.addEventListener('click', closeKonsultasiModal);
    if (cancelModalBtn) cancelModalBtn.addEventListener('click', closeKonsultasiModal);
    if (modalKonsultasi) {
        modalKonsultasi.addEventListener('click', function(e) {
            if (e.target === modalKonsultasi) closeKonsultasiModal();
        });
    }

    if (formKonsultasi) {
        formKonsultasi.addEventListener('submit', function(e) {
            e.preventDefault();

            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Menyimpan...';

            const formData = new FormData(formKonsultasi);
            formData.append('action', 'simpan_konsultasi');

            fetch('automatic_stop_order_farmasi.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Kirim ke Dokter';

                if (data.success) {
                    alert('Sukses! ' + (data.message || 'Konsultasi berhasil disimpan.'));
                    closeKonsultasiModal();

                    if (activeRowButton) {
                        const tr = activeRowButton.closest('tr');
                        if (tr) {
                            const tdKonsul = tr.children[9];
                            if (tdKonsul) {
                                tdKonsul.innerHTML = '<span class="badge-status badge-terkirim"><i class="fa-solid fa-circle-check"></i> Terkirim</span>' +
                                    '<div style="font-size:0.7rem; font-family:monospace; color:#15803d; margin-top:2px;">' + escapeHtml(data.no_permintaan) + '</div>';
                            }
                        }
                    }
                } else {
                    alert('Gagal: ' + (data.message || 'Terjadi kesalahan'));
                }
            })
            .catch(err => {
                console.error(err);
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Kirim ke Dokter';
                alert('Terjadi kesalahan jaringan atau server saat menyimpan data.');
            });
        });
    }

    // ==========================================
    // MODAL RIWAYAT PEMBERIAN OBAT
    // ==========================================
    const riwayatModal = document.getElementById('riwayat-modal');
    const closeRiwayatBtn = document.getElementById('close-riwayat-btn');
    const tutupRiwayatBtn = document.getElementById('tutup-riwayat-btn');
    const riwayatPatientSummary = document.getElementById('riwayat-patient-summary');
    const riwayatContent = document.getElementById('riwayat-content');

    function openRiwayatModal(rowData) {
        riwayatPatientSummary.innerHTML =
            '<strong>Pasien:</strong> ' + escapeHtml(rowData.nm_pasien || '-') + ' (' + escapeHtml(rowData.no_rkm_medis || '-') + ') &bull; No. Rawat: <b>' + escapeHtml(rowData.no_rawat || '-') + '</b><br>' +
            '<strong>Obat:</strong> ' + escapeHtml(rowData.nama_brng || '-') + ' (' + escapeHtml(rowData.kode_brng || '-') + ') &bull; Batas ASO: <b>' + (rowData.batas_lama || '-') + ' Hari</b>';

        riwayatContent.innerHTML = '<p style="text-align:center; padding:25px; color:var(--text-muted);"><i class="fa-solid fa-spinner fa-spin"></i> Memuat rincian pemberian obat...</p>';
        riwayatModal.classList.add('active');
        riwayatModal.style.display = 'flex';
        riwayatModal.setAttribute('aria-hidden', 'false');

        const params = new URLSearchParams();
        params.append('action', 'get_riwayat_obat');
        params.append('no_rawat', rowData.no_rawat || '');
        if (rowData.kode_brng) params.append('kode_brng', rowData.kode_brng);
        params.append('start', '<?php echo htmlspecialchars($start); ?>');
        params.append('end', '<?php echo htmlspecialchars($end); ?>');

        fetch('automatic_stop_order_farmasi.php?' + params.toString())
            .then(res => res.json())
            .then(data => {
                if (!data.success) {
                    riwayatContent.innerHTML = '<p style="color:#dc2626;">' + escapeHtml(data.message || 'Gagal mengambil data') + '</p>';
                    return;
                }
                const items = data.items || [];
                if (items.length === 0) {
                    riwayatContent.innerHTML = '<p style="text-align:center; padding:20px; color:var(--text-muted);">Tidak ada rincian pemberian obat yang ditemukan.</p>';
                    return;
                }

                let totalJml = 0;
                let html = '<div class="riwayat-table-wrap"><table class="riwayat-table"><thead><tr>' +
                    '<th class="text-center" style="width:35px;">No</th>' +
                    '<th>Tanggal Perawatan</th>' +
                    '<th>Jam</th>' +
                    '<th>Kode Barang</th>' +
                    '<th>Nama Barang</th>' +
                    '<th class="text-right">Jumlah</th>' +
                    '<th class="text-center">Satuan</th>' +
                    '<th class="text-center">Status</th>' +
                    '</tr></thead><tbody>';

                items.forEach((item, idx) => {
                    const jmlNum = Number(item.jml) || 0;
                    totalJml += jmlNum;
                    html += '<tr>' +
                        '<td class="text-center">' + (idx + 1) + '</td>' +
                        '<td>' + escapeHtml(item.tgl_perawatan) + '</td>' +
                        '<td>' + escapeHtml(item.jam) + '</td>' +
                        '<td>' + escapeHtml(item.kode_brng) + '</td>' +
                        '<td>' + escapeHtml(item.nama_brng) + '</td>' +
                        '<td class="text-right">' + formatNumber(item.jml) + '</td>' +
                        '<td class="text-center">' + escapeHtml(item.kode_sat || '-') + '</td>' +
                        '<td class="text-center">' + escapeHtml(item.status || '-') + '</td>' +
                        '</tr>';
                });

                html += '</tbody><tfoot><tr>' +
                    '<td colspan="5" class="text-right">Total Pemberian (' + items.length + ' kali):</td>' +
                    '<td class="text-right">' + formatNumber(totalJml) + '</td>' +
                    '<td colspan="2"></td>' +
                    '</tr></tfoot></table></div>';

                riwayatContent.innerHTML = html;
            })
            .catch(err => {
                console.error(err);
                riwayatContent.innerHTML = '<p style="color:#dc2626;">Terjadi kesalahan saat memuat data riwayat.</p>';
            });
    }

    function closeRiwayatModal() {
        riwayatModal.classList.remove('active');
        riwayatModal.style.display = 'none';
        riwayatModal.setAttribute('aria-hidden', 'true');
    }

    document.querySelectorAll('.riwayat-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const rowData = JSON.parse(this.getAttribute('data-row'));
            openRiwayatModal(rowData);
        });
    });

    if (closeRiwayatBtn) closeRiwayatBtn.addEventListener('click', closeRiwayatModal);
    if (tutupRiwayatBtn) tutupRiwayatBtn.addEventListener('click', closeRiwayatModal);
    if (riwayatModal) {
        riwayatModal.addEventListener('click', function(e) {
            if (e.target === riwayatModal) closeRiwayatModal();
        });
    }

    // ==========================================
    // MODAL DATA TERKIRIM ASO & JAWABAN DOKTER
    // ==========================================
    const modalAsoList = document.getElementById('modal-aso-list');
    const closeAsoListBtn = document.getElementById('close-modal-aso-btn');
    const tutupAsoListBtn = document.getElementById('tutup-modal-aso-btn');
    const asoTableTbody = document.getElementById('aso-table-tbody');
    const asoFilterStart = document.getElementById('aso-filter-start');
    const asoFilterEnd = document.getElementById('aso-filter-end');
    const asoFilterStatus = document.getElementById('aso-filter-status');
    const asoFilterKeyword = document.getElementById('aso-filter-keyword');
    const asoApplyFilterBtn = document.getElementById('aso-apply-filter-btn');
    const asoResetFilterBtn = document.getElementById('aso-reset-filter-btn');
    const asoCopyBtn = document.getElementById('aso-copy-btn');
    const asoPrintBtn = document.getElementById('aso-print-btn');
    const asoStatTotal = document.getElementById('aso-stat-total');
    const asoStatSudah = document.getElementById('aso-stat-sudah');
    const asoStatBelum = document.getElementById('aso-stat-belum');

    let rawAsoData = [];

    function openModalAsoList() {
        if (!modalAsoList) return;
        modalAsoList.style.display = 'flex';
        modalAsoList.setAttribute('aria-hidden', 'false');
        loadDataAsoList();
    }

    function closeModalAsoList() {
        if (!modalAsoList) return;
        modalAsoList.style.display = 'none';
        modalAsoList.setAttribute('aria-hidden', 'true');
    }

    function loadDataAsoList() {
        if (!asoTableTbody) return;
        asoTableTbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:35px; color:var(--text-muted);">' +
            '<i class="fa-solid fa-spinner fa-spin" style="font-size:1.5rem; color:var(--primary); margin-bottom:8px; display:block;"></i>' +
            'Memuat data konsultasi ASO...</td></tr>';

        const start = asoFilterStart ? asoFilterStart.value : '';
        const end = asoFilterEnd ? asoFilterEnd.value : '';
        const status = asoFilterStatus ? asoFilterStatus.value : '';
        const keyword = asoFilterKeyword ? asoFilterKeyword.value : '';

        const params = new URLSearchParams();
        params.append('action', 'get_data_terkirim_aso');
        if (start) params.append('start', start);
        if (end) params.append('end', end);
        if (status) params.append('status', status);
        if (keyword) params.append('keyword', keyword);

        fetch('automatic_stop_order_farmasi.php?' + params.toString())
            .then(res => res.json())
            .then(data => {
                if (!data.success) {
                    throw new Error(data.message || 'Gagal memuat data');
                }
                rawAsoData = data.items || data.data || [];
                renderAsoTable(rawAsoData);
            })
            .catch(err => {
                console.error('Error memuat data ASO:', err);
                asoTableTbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:30px; color:#dc2626;">' +
                    '<i class="fa-solid fa-triangle-exclamation" style="font-size:1.4rem; margin-bottom:6px; display:block;"></i>' +
                    'Terjadi kesalahan saat memuat data: ' + escapeHtml(err.message) + '</td></tr>';
            });
    }

    function renderAsoTable(items) {
        let total = items.length;
        let sudah = 0;
        let belum = 0;

        if (total === 0) {
            asoTableTbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:40px; color:var(--text-muted);">' +
                '<i class="fa-regular fa-folder-open" style="font-size:2rem; opacity:0.4; margin-bottom:8px; display:block;"></i>' +
                'Tidak ditemukan data konsultasi ASO yang sesuai filter.</td></tr>';
            if (asoStatTotal) asoStatTotal.innerHTML = '<i class="fa-solid fa-list-check"></i> Total: 0';
            if (asoStatSudah) asoStatSudah.innerHTML = '<i class="fa-solid fa-circle-check"></i> Sudah Dijawab: 0';
            if (asoStatBelum) asoStatBelum.innerHTML = '<i class="fa-solid fa-clock"></i> Menunggu Jawaban: 0';
            return;
        }

        let html = '';
        items.forEach((item, idx) => {
            const isSudah = (item.status_jawaban === 'SUDAH');
            if (isSudah) sudah++; else belum++;

            let jawabanHtml = '';
            if (isSudah) {
                jawabanHtml = '<div class="jawaban-cell sudah-dijawab">' +
                    '<div class="jawaban-meta">' +
                        '<span style="color:#15803d; font-weight:700;"><i class="fa-solid fa-circle-check"></i> SUDAH DIJAWAB</span> &bull; ' +
                        '<span>' + escapeHtml(item.tgl_jawaban || '-') + '</span>' +
                    '</div>' +
                    (item.respon ? '<div style="margin-bottom:3px;"><span class="jawaban-lbl">Respon:</span> ' + escapeHtml(item.respon) + '</div>' : '') +
                    (item.instruksi ? '<div style="margin-bottom:3px;"><span class="jawaban-lbl">Instruksi:</span> ' + escapeHtml(item.instruksi) + '</div>' : '') +
                    (item.rencana ? '<div><span class="jawaban-lbl">Rencana:</span> ' + escapeHtml(item.rencana) + '</div>' : '') +
                '</div>';
            } else {
                jawabanHtml = '<div class="jawaban-cell belum-dijawab">' +
                    '<span style="color:#b45309; font-weight:700;"><i class="fa-regular fa-clock"></i> MENUNGGU JAWABAN</span>' +
                    '<div style="margin-top:4px;">Belum ada jawaban / instruksi dari DPJP dikonsuli.</div>' +
                '</div>';
            }

            html += '<tr>' +
                '<td style="text-align:center; font-weight:600; color:var(--text-muted);">' + (idx + 1) + '</td>' +
                '<td>' +
                    '<div style="font-weight:700; color:#3730a3; font-family:monospace; font-size:0.83rem;">' + escapeHtml(item.no_permintaan) + '</div>' +
                    '<div style="font-size:0.75rem; color:var(--text-muted); margin-top:3px;"><i class="fa-regular fa-calendar"></i> ' + escapeHtml(item.tgl_konsultasi || '-') + '</div>' +
                '</td>' +
                '<td>' +
                    '<div style="font-weight:700; color:var(--text);">' + escapeHtml(item.nm_pasien || '-') + '</div>' +
                    '<div style="font-size:0.75rem; color:var(--text-muted); margin-top:2px;">' +
                        '<span>No. Rawat: <b>' + escapeHtml(item.no_rawat || '-') + '</b></span>' +
                        (item.no_rkm_medis ? ' &bull; <span>RM: ' + escapeHtml(item.no_rkm_medis) + '</span>' : '') +
                    '</div>' +
                    (item.nm_bangsal ? '<div style="margin-top:3px;"><span style="background:#e0e7ff; color:#3730a3; padding:1px 6px; border-radius:4px; font-size:0.71rem; font-weight:600;"><i class="fa-solid fa-bed"></i> ' + escapeHtml(item.nm_bangsal) + '</span></div>' : '') +
                '</td>' +
                '<td>' +
                    '<div style="font-size:0.74rem; color:var(--text-muted);">Dokter DPJP:</div>' +
                    '<div style="font-weight:600; color:var(--text); font-size:0.81rem;">' + escapeHtml(item.nm_dokter || '-') + '</div>' +
                    '<div style="font-size:0.72rem; color:var(--text-muted); margin-top:4px;">Pengirim: ' + escapeHtml(item.nama_petugas || item.nip || '-') + '</div>' +
                '</td>' +
                '<td>' +
                    '<div class="sbar-cell">' +
                        '<div class="sbar-row"><span class="sbar-tag sbar-s" title="Situation">S</span><div class="sbar-text"><b>S:</b> ' + escapeHtml(item.situation || '-') + '</div></div>' +
                        '<div class="sbar-row"><span class="sbar-tag sbar-b" title="Background">B</span><div class="sbar-text"><b>B:</b> ' + escapeHtml(item.background || '-') + '</div></div>' +
                        '<div class="sbar-row"><span class="sbar-tag sbar-a" title="Assessment">A</span><div class="sbar-text"><b>A:</b> ' + escapeHtml(item.assessment || '-') + '</div></div>' +
                        '<div class="sbar-row"><span class="sbar-tag sbar-r" title="Recommendation">R</span><div class="sbar-text"><b>R:</b> ' + escapeHtml(item.recomendation || '-') + '</div></div>' +
                    '</div>' +
                '</td>' +
                '<td>' + jawabanHtml + '</td>' +
            '</tr>';
        });

        asoTableTbody.innerHTML = html;
        if (asoStatTotal) asoStatTotal.innerHTML = '<i class="fa-solid fa-list-check"></i> Total: ' + total;
        if (asoStatSudah) asoStatSudah.innerHTML = '<i class="fa-solid fa-circle-check"></i> Sudah Dijawab: ' + sudah;
        if (asoStatBelum) asoStatBelum.innerHTML = '<i class="fa-solid fa-clock"></i> Menunggu: ' + belum;
    }

    function copyAsoData() {
        if (!rawAsoData || rawAsoData.length === 0) {
            alert('Tidak ada data ASO untuk disalin.');
            return;
        }
        let tsv = ['No\tNo Permintaan\tTgl Konsultasi\tNo Rawat\tNo RM\tPasien\tRuangan\tDokter DPJP\tPengirim\tSituation\tBackground\tAssessment\tRecommendation\tStatus Jawaban\tTgl Jawaban\tRespon Dokter\tInstruksi Dokter\tRencana Dokter'];
        rawAsoData.forEach((row, idx) => {
            const clean = v => (v || '').replace(/[\r\n\t]+/g, ' ').trim();
            tsv.push([
                idx + 1,
                clean(row.no_permintaan),
                clean(row.tgl_konsultasi),
                clean(row.no_rawat),
                clean(row.no_rkm_medis),
                clean(row.nm_pasien),
                clean(row.nm_bangsal),
                clean(row.nm_dokter),
                clean(row.nama_petugas),
                clean(row.situation),
                clean(row.background),
                clean(row.assessment),
                clean(row.recomendation),
                clean(row.status_jawaban),
                clean(row.tgl_jawaban),
                clean(row.respon),
                clean(row.instruksi),
                clean(row.rencana)
            ].join('\t'));
        });

        copyTextToClipboard(tsv.join('\n'))
            .then(() => alert('Data ASO (' + rawAsoData.length + ' baris) berhasil disalin ke clipboard!'))
            .catch(() => alert('Gagal menyalin data ke clipboard.'));
    }

    function printAsoData() {
        if (!rawAsoData || rawAsoData.length === 0) {
            alert('Tidak ada data untuk dicetak.');
            return;
        }
        const printWindow = window.open('', '_blank');
        if (!printWindow) {
            alert('Popup diblokir! Izinkan popup untuk mencetak laporan.');
            return;
        }

        let rowsHtml = '';
        rawAsoData.forEach((r, idx) => {
            rowsHtml += '<tr>' +
                '<td style="text-align:center;">' + (idx + 1) + '</td>' +
                '<td><b>' + escapeHtml(r.no_permintaan) + '</b><br><small>' + escapeHtml(r.tgl_konsultasi) + '</small></td>' +
                '<td><b>' + escapeHtml(r.nm_pasien) + '</b><br><small>RM: ' + escapeHtml(r.no_rkm_medis || '-') + ' | Rawat: ' + escapeHtml(r.no_rawat) + '<br>Ruang: ' + escapeHtml(r.nm_bangsal || '-') + '</small></td>' +
                '<td><b>' + escapeHtml(r.nm_dokter || '-') + '</b><br><small>Oleh: ' + escapeHtml(r.nama_petugas || '-') + '</small></td>' +
                '<td>' +
                    '<b>S:</b> ' + escapeHtml(r.situation || '-') + '<br>' +
                    '<b>B:</b> ' + escapeHtml(r.background || '-') + '<br>' +
                    '<b>A:</b> ' + escapeHtml(r.assessment || '-') + '<br>' +
                    '<b>R:</b> ' + escapeHtml(r.recomendation || '-') +
                '</td>' +
                '<td>' +
                    (r.status_jawaban === 'SUDAH'
                        ? '<span style="color:green; font-weight:bold;">SUDAH DIJAWAB (' + escapeHtml(r.tgl_jawaban || '-') + ')</span><br>' +
                          (r.respon ? '<b>Respon:</b> ' + escapeHtml(r.respon) + '<br>' : '') +
                          (r.instruksi ? '<b>Instruksi:</b> ' + escapeHtml(r.instruksi) + '<br>' : '') +
                          (r.rencana ? '<b>Rencana:</b> ' + escapeHtml(r.rencana) : '')
                        : '<span style="color:#d97706; font-style:italic;">MENUNGGU JAWABAN DOKTER</span>') +
                '</td>' +
            '</tr>';
        });

        printWindow.document.write('<!DOCTYPE html><html><head><title>Data Konsultasi Automatic Stop Order</title>' +
            '<style>' +
            'body { font-family: Arial, sans-serif; font-size: 11px; padding: 15px; color: #111; }' +
            'h2 { margin: 0 0 4px 0; font-size: 16px; }' +
            'p.sub { margin: 0 0 12px 0; color: #555; font-size: 11px; }' +
            'table { width: 100%; border-collapse: collapse; margin-top: 10px; }' +
            'th, td { border: 1px solid #999; padding: 6px 8px; vertical-align: top; }' +
            'th { background: #eee; font-size: 10.5px; text-transform: uppercase; }' +
            '@media print { @page { size: landscape; margin: 10mm; } }' +
            '</style></head><body>' +
            '<h2>RSUD PRINGSEWU - REKAPITULASI KONSULTASI AUTOMATIC STOP ORDER (ASO)</h2>' +
            '<p class="sub">Dicetak pada: ' + new Date().toLocaleString('id-ID') + ' | Total: ' + rawAsoData.length + ' konsultasi</p>' +
            '<table>' +
            '<thead><tr><th>No</th><th>No Permintaan & Tgl</th><th>Pasien & Bangsal</th><th>Dokter DPJP</th><th>Isian SBAR</th><th>Jawaban / Respon DPJP</th></tr></thead>' +
            '<tbody>' + rowsHtml + '</tbody>' +
            '</table>' +
            '</body></html>');
        printWindow.document.close();
        printWindow.focus();
        setTimeout(() => printWindow.print(), 400);
    }

    if (closeAsoListBtn) closeAsoListBtn.addEventListener('click', closeModalAsoList);
    if (tutupAsoListBtn) tutupAsoListBtn.addEventListener('click', closeModalAsoList);
    if (modalAsoList) {
        modalAsoList.addEventListener('click', function(e) {
            if (e.target === modalAsoList) closeModalAsoList();
        });
    }
    if (asoApplyFilterBtn) asoApplyFilterBtn.addEventListener('click', loadDataAsoList);
    if (asoResetFilterBtn) {
        asoResetFilterBtn.addEventListener('click', function() {
            if (asoFilterStart) asoFilterStart.value = '';
            if (asoFilterEnd) asoFilterEnd.value = '';
            if (asoFilterStatus) asoFilterStatus.value = '';
            if (asoFilterKeyword) asoFilterKeyword.value = '';
            loadDataAsoList();
        });
    }
    if (asoFilterKeyword) {
        asoFilterKeyword.addEventListener('keyup', function(e) {
            if (e.key === 'Enter') loadDataAsoList();
        });
    }
    if (asoCopyBtn) asoCopyBtn.addEventListener('click', copyAsoData);
    if (asoPrintBtn) asoPrintBtn.addEventListener('click', printAsoData);

    // ==========================================
    // COPY TABLE UTAMA KE CLIPBOARD & EXCEL
    // ==========================================
    const copyTableBtn = document.getElementById('copy-table-btn');
    if (copyTableBtn) {
        copyTableBtn.addEventListener('click', function() {
            const table = document.getElementById('main-aso-table');
            if (!table) return;

            const rows = table.querySelectorAll('tr');
            let tsv = [];
            rows.forEach(tr => {
                const cols = tr.querySelectorAll('th, td');
                let rowData = [];
                // Exclude last column (Aksi)
                for (let i = 0; i < cols.length - 1; i++) {
                    let text = cols[i].innerText.replace(/[\r\n\t]+/g, ' ').trim();
                    rowData.push(text);
                }
                tsv.push(rowData.join('\t'));
            });

            copyTextToClipboard(tsv.join('\n'))
                .then(() => alert('Tabel data Automatic Stop Order berhasil disalin ke clipboard!'))
                .catch(() => alert('Gagal menyalin tabel ke clipboard.'));
        });
    }

    const exportExcelBtn = document.getElementById('export-excel-btn');
    if (exportExcelBtn) {
        exportExcelBtn.addEventListener('click', function() {
            const table = document.getElementById('main-aso-table');
            if (!table) return;

            let html = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">' +
                '<head><meta charset="UTF-8"><!--[if gte mso 9]><xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet><x:Name>Automatic Stop Order</x:Name><x:WorksheetOptions><x:DisplayGridlines/></x:WorksheetOptions></x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml><![endif]--></head>' +
                '<body>' + table.outerHTML + '</body></html>';

            const blob = new Blob([html], { type: 'application/vnd.ms-excel' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'Data_Automatic_Stop_Order_' + '<?php echo $start; ?>_sd_<?php echo $end; ?>' + '.xls';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
        });
    }

    // Escape key to close any active modal
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            if (modalKonsultasi && modalKonsultasi.classList.contains('active')) closeKonsultasiModal();
            if (riwayatModal && riwayatModal.classList.contains('active')) closeRiwayatModal();
            if (modalAsoList && modalAsoList.style.display === 'flex') closeModalAsoList();
        }
    });
</script>
</body>
</html>
