<?php
include 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// Ambil nama instansi
$nama_instansi = 'RSUD PRINGSEWU';
$q_inst = mysqli_query($koneksi, "SELECT nama_instansi FROM setting LIMIT 1");
if ($q_inst && $r_inst = mysqli_fetch_assoc($q_inst)) {
    $nama_instansi = $r_inst['nama_instansi'];
}

// Daftar pilihan enum dari insiden_keselamatan
$jenis_options = ['KNC', 'KTC', 'KTD', 'Sentinel'];
$dampak_options = [
    '1. Tidak Signifikan',
    '2. Minor',
    '3. Moderat',
    '4. Mayor',
    '5. Katastropik'
];

$nama_bulan = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

// Ambil daftar tahun tersedia dari insiden_keselamatan_pasien
$tahun_list = [];
$q_thn = mysqli_query($koneksi, "SELECT DISTINCT YEAR(tgl_kejadian) AS thn FROM insiden_keselamatan_pasien WHERE LOWER(unit_terkait) LIKE '%farmasi%' ORDER BY thn DESC");
if ($q_thn) {
    while ($rt = mysqli_fetch_assoc($q_thn)) {
        if (!empty($rt['thn'])) {
            $tahun_list[] = (int)$rt['thn'];
        }
    }
}
$tahun_sekarang = (int)date('Y');
if (!in_array($tahun_sekarang, $tahun_list, true)) {
    array_unshift($tahun_list, $tahun_sekarang);
}
rsort($tahun_list);

// Parameter filter
$mode = (isset($_GET['mode']) && $_GET['mode'] === 'bulanan') ? 'bulanan' : 'tahunan';
$tahun = isset($_GET['tahun']) && (int)$_GET['tahun'] > 2000 ? (int)$_GET['tahun'] : $tahun_sekarang;
$bulan = isset($_GET['bulan']) && (int)$_GET['bulan'] >= 1 && (int)$_GET['bulan'] <= 12 ? (int)$_GET['bulan'] : (int)date('n');
$filter_jenis = isset($_GET['jenis_insiden']) && in_array($_GET['jenis_insiden'], $jenis_options, true) ? $_GET['jenis_insiden'] : '';
$filter_dampak = isset($_GET['dampak']) && in_array($_GET['dampak'], $dampak_options, true) ? $_GET['dampak'] : '';
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';

// Bangun WHERE query
$where = ["LOWER(ikp.unit_terkait) LIKE '%farmasi%'", "YEAR(ikp.tgl_kejadian) = ?"];
$params = [$tahun];
$types = 'i';

if ($mode === 'bulanan') {
    $where[] = "MONTH(ikp.tgl_kejadian) = ?";
    $params[] = $bulan;
    $types .= 'i';
}

if ($filter_jenis !== '') {
    $where[] = "ik.jenis_insiden = ?";
    $params[] = $filter_jenis;
    $types .= 's';
}

if ($filter_dampak !== '') {
    $where[] = "ik.dampak = ?";
    $params[] = $filter_dampak;
    $types .= 's';
}

if ($keyword !== '') {
    $kw = '%' . $keyword . '%';
    $where[] = "(ikp.no_rawat LIKE ? OR p.no_rkm_medis LIKE ? OR p.nm_pasien LIKE ? OR ik.nama_insiden LIKE ? OR ikp.unit_terkait LIKE ? OR ikp.lokasi LIKE ? OR ikp.kronologis LIKE ? OR ikp.rtl LIKE ?)";
    array_push($params, $kw, $kw, $kw, $kw, $kw, $kw, $kw, $kw);
    $types .= 'ssssssss';
}

$sql = "SELECT
            ikp.no_rawat,
            ikp.tgl_kejadian,
            ikp.jam_kejadian,
            ikp.tgl_lapor,
            ikp.jam_lapor,
            ikp.kode_insiden,
            ikp.nip,
            ikp.lokasi,
            ikp.kronologis,
            ikp.unit_terkait,
            ikp.akibat,
            ikp.tindakan_insiden,
            ikp.identifikasi_masalah,
            ikp.rtl,
            ik.nama_insiden,
            ik.jenis_insiden,
            ik.dampak,
            p.no_rkm_medis,
            p.nm_pasien,
            COALESCE(ptg.nama, ikp.nip) AS nama_pelapor
        FROM insiden_keselamatan_pasien ikp
        INNER JOIN insiden_keselamatan ik ON ikp.kode_insiden = ik.kode_insiden
        LEFT JOIN reg_periksa rp ON ikp.no_rawat = rp.no_rawat
        LEFT JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
        LEFT JOIN petugas ptg ON ikp.nip = ptg.nip
        WHERE " . implode(' AND ', $where) . "
        ORDER BY ikp.tgl_kejadian DESC, ikp.jam_kejadian DESC";

$rows = [];
$stmt = mysqli_prepare($koneksi, $sql);
if ($stmt) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($res) {
        while ($r = mysqli_fetch_assoc($res)) {
            $rows[] = $r;
        }
    }
    mysqli_stmt_close($stmt);
}

// Hitung statistik ringkasan
$total_insiden = count($rows);
$count_jenis = ['KNC' => 0, 'KTC' => 0, 'KTD' => 0, 'Sentinel' => 0];
$count_dampak = [
    '1. Tidak Signifikan' => 0,
    '2. Minor' => 0,
    '3. Moderat' => 0,
    '4. Mayor' => 0,
    '5. Katastropik' => 0
];

// Rekapitulasi per bulan (1..12) untuk mode tahunan
$rekap_bulanan = [];
for ($m = 1; $m <= 12; $m++) {
    $rekap_bulanan[$m] = [
        'total' => 0,
        'KNC' => 0,
        'KTC' => 0,
        'KTD' => 0,
        'Sentinel' => 0,
        '1. Tidak Signifikan' => 0,
        '2. Minor' => 0,
        '3. Moderat' => 0,
        '4. Mayor' => 0,
        '5. Katastropik' => 0
    ];
}

foreach ($rows as $row) {
    $j = $row['jenis_insiden'];
    $d = $row['dampak'];
    if (isset($count_jenis[$j])) $count_jenis[$j]++;
    if (isset($count_dampak[$d])) $count_dampak[$d]++;

    $m_num = (int)date('n', strtotime($row['tgl_kejadian']));
    if (isset($rekap_bulanan[$m_num])) {
        $rekap_bulanan[$m_num]['total']++;
        if (isset($rekap_bulanan[$m_num][$j])) $rekap_bulanan[$m_num][$j]++;
        if (isset($rekap_bulanan[$m_num][$d])) $rekap_bulanan[$m_num][$d]++;
    }
}

$periode_label = ($mode === 'bulanan')
    ? $nama_bulan[$bulan] . ' ' . $tahun
    : 'Tahun ' . $tahun . ' (Januari - Desember)';

// Handle Export Excel (.xls)
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    $filename = 'SPM_Unit_Farmasi_IKP_' . ($mode === 'bulanan' ? sprintf('%04d_%02d', $tahun, $bulan) : $tahun) . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    echo '<html><head><meta charset="UTF-8"><style>table{border-collapse:collapse;} th,td{border:1px solid #000;padding:6px;vertical-align:top;font-family:Arial;font-size:11px;} th{background:#d9edf7;}</style></head><body>';
    echo '<h3>SPM UNIT FARMASI - LAPORAN INSIDEN KESELAMATAN PASIEN (' . htmlspecialchars($nama_instansi) . ')</h3>';
    echo '<p>Periode: ' . htmlspecialchars($periode_label);
    if ($filter_jenis !== '') echo ' | Jenis Insiden: ' . htmlspecialchars($filter_jenis);
    if ($filter_dampak !== '') echo ' | Dampak: ' . htmlspecialchars($filter_dampak);
    echo '</p>';

    if ($mode === 'tahunan') {
        echo '<h4>Rekapitulasi Bulanan</h4><table><thead><tr><th>Bulan</th><th>KNC</th><th>KTC</th><th>KTD</th><th>Sentinel</th><th>1. Tidak Signifikan</th><th>2. Minor</th><th>3. Moderat</th><th>4. Mayor</th><th>5. Katastropik</th><th>Total</th></tr></thead><tbody>';
        for ($m = 1; $m <= 12; $m++) {
            $rb = $rekap_bulanan[$m];
            echo '<tr><td>' . $nama_bulan[$m] . '</td><td>' . $rb['KNC'] . '</td><td>' . $rb['KTC'] . '</td><td>' . $rb['KTD'] . '</td><td>' . $rb['Sentinel'] . '</td><td>' . $rb['1. Tidak Signifikan'] . '</td><td>' . $rb['2. Minor'] . '</td><td>' . $rb['3. Moderat'] . '</td><td>' . $rb['4. Mayor'] . '</td><td>' . $rb['5. Katastropik'] . '</td><td><strong>' . $rb['total'] . '</strong></td></tr>';
        }
        echo '<tr><th>TOTAL</th><th>' . $count_jenis['KNC'] . '</th><th>' . $count_jenis['KTC'] . '</th><th>' . $count_jenis['KTD'] . '</th><th>' . $count_jenis['Sentinel'] . '</th><th>' . $count_dampak['1. Tidak Signifikan'] . '</th><th>' . $count_dampak['2. Minor'] . '</th><th>' . $count_dampak['3. Moderat'] . '</th><th>' . $count_dampak['4. Mayor'] . '</th><th>' . $count_dampak['5. Katastropik'] . '</th><th>' . $total_insiden . '</th></tr>';
        echo '</tbody></table><br>';
    }

    echo '<h4>Detail Insiden Keselamatan Pasien (Unit Terkait: Farmasi)</h4>';
    echo '<table><thead><tr><th>No</th><th>Tgl Kejadian</th><th>Jam Kejadian</th><th>Tgl Lapor</th><th>No Rawat</th><th>No RM</th><th>Nama Pasien</th><th>Kode Insiden</th><th>Nama Insiden</th><th>Jenis Insiden</th><th>Dampak</th><th>Unit Terkait</th><th>Lokasi</th><th>Pelapor</th><th>Kronologis</th><th>Akibat</th><th>Tindakan Insiden</th><th>Identifikasi Masalah</th><th>RTL</th></tr></thead><tbody>';
    $no = 1;
    foreach ($rows as $r) {
        echo '<tr>'
            . '<td>' . $no++ . '</td>'
            . '<td>' . htmlspecialchars($r['tgl_kejadian']) . '</td>'
            . '<td>' . htmlspecialchars($r['jam_kejadian']) . '</td>'
            . '<td>' . htmlspecialchars($r['tgl_lapor']) . '</td>'
            . '<td>' . htmlspecialchars($r['no_rawat']) . '</td>'
            . '<td>' . htmlspecialchars($r['no_rkm_medis'] ?? '-') . '</td>'
            . '<td>' . htmlspecialchars($r['nm_pasien'] ?? '-') . '</td>'
            . '<td>' . htmlspecialchars($r['kode_insiden']) . '</td>'
            . '<td>' . htmlspecialchars($r['nama_insiden']) . '</td>'
            . '<td>' . htmlspecialchars($r['jenis_insiden']) . '</td>'
            . '<td>' . htmlspecialchars($r['dampak']) . '</td>'
            . '<td>' . htmlspecialchars($r['unit_terkait']) . '</td>'
            . '<td>' . htmlspecialchars($r['lokasi']) . '</td>'
            . '<td>' . htmlspecialchars($r['nama_pelapor']) . '</td>'
            . '<td>' . htmlspecialchars($r['kronologis']) . '</td>'
            . '<td>' . htmlspecialchars($r['akibat']) . '</td>'
            . '<td>' . htmlspecialchars($r['tindakan_insiden']) . '</td>'
            . '<td>' . htmlspecialchars($r['identifikasi_masalah']) . '</td>'
            . '<td>' . htmlspecialchars($r['rtl']) . '</td>'
            . '</tr>';
    }
    echo '</tbody></table></body></html>';
    mysqli_close($koneksi);
    exit;
}

function badgeJenisClass($jenis) {
    switch ($jenis) {
        case 'KNC': return 'badge-knc';
        case 'KTC': return 'badge-ktc';
        case 'KTD': return 'badge-ktd';
        case 'Sentinel': return 'badge-sentinel';
        default: return 'badge-default';
    }
}

function badgeDampakClass($dampak) {
    if (strpos($dampak, '1.') === 0) return 'badge-d1';
    if (strpos($dampak, '2.') === 0) return 'badge-d2';
    if (strpos($dampak, '3.') === 0) return 'badge-d3';
    if (strpos($dampak, '4.') === 0) return 'badge-d4';
    if (strpos($dampak, '5.') === 0) return 'badge-d5';
    return 'badge-default';
}

$export_params = http_build_query([
    'mode' => $mode,
    'tahun' => $tahun,
    'bulan' => $bulan,
    'jenis_insiden' => $filter_jenis,
    'dampak' => $filter_dampak,
    'keyword' => $keyword,
    'export' => 'excel'
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SPM Unit Farmasi - Laporan Insiden Keselamatan Pasien</title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            margin: 0;
            padding: 16px;
            background: linear-gradient(135deg, #065f46 0%, #0d9488 100%);
            min-height: 100vh;
            color: #1e293b;
        }
        .container {
            max-width: 1520px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.22);
            overflow: hidden;
        }
        .header {
            background: linear-gradient(45deg, #047857, #0d9488);
            color: white;
            padding: 22px 28px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .header h1 { margin: 0; font-size: 23px; }
        .header p { margin: 4px 0 0; opacity: 0.92; font-size: 13.5px; }
        .btn-back {
            background: rgba(255, 255, 255, 0.18);
            color: white;
            padding: 9px 16px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 700;
            font-size: 13px;
            border: 1px solid rgba(255, 255, 255, 0.35);
        }
        .btn-back:hover { background: rgba(255, 255, 255, 0.28); }
        .content { padding: 22px 26px; }

        /* Mode Toggle */
        .mode-tabs {
            display: flex;
            gap: 8px;
            margin-bottom: 16px;
            flex-wrap: wrap;
        }
        .mode-tab {
            padding: 10px 18px;
            border-radius: 999px;
            text-decoration: none;
            font-size: 13.5px;
            font-weight: 700;
            background: #f1f5f9;
            color: #475569;
            border: 1.5px solid #cbd5e1;
            transition: all 0.15s ease;
        }
        .mode-tab.active {
            background: #059669;
            color: white;
            border-color: #059669;
            box-shadow: 0 3px 10px rgba(5, 150, 105, 0.3);
        }

        /* Filter Box */
        .filter-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 18px;
            margin-bottom: 20px;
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
            border-color: #059669;
        }
        .filter-actions {
            margin-top: 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
        .btn-group { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn {
            padding: 9px 15px;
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
        .btn-primary { background: #059669; color: white; }
        .btn-secondary { background: #64748b; color: white; }
        .btn-info { background: #0284c7; color: white; }
        .btn-excel { background: #15803d; color: white; }
        .btn-print { background: #334155; color: white; }

        /* Stats Cards */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }
        .stat-card {
            padding: 15px 16px;
            border-radius: 10px;
            color: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .stat-total { background: linear-gradient(45deg, #059669, #047857); }
        .stat-knc { background: linear-gradient(45deg, #0284c7, #0369a1); }
        .stat-ktc { background: linear-gradient(45deg, #d97706, #b45309); }
        .stat-ktd { background: linear-gradient(45deg, #dc2626, #b91c1c); }
        .stat-sentinel { background: linear-gradient(45deg, #7f1d1d, #450a0a); }
        .stat-label { font-size: 12px; opacity: 0.92; }
        .stat-value { font-size: 26px; font-weight: 800; margin-top: 2px; }
        .stat-sub { font-size: 11px; opacity: 0.85; }

        /* Dampak Summary Strip */
        .dampak-strip {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 12px 16px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            font-size: 12.5px;
        }
        .dampak-pill {
            padding: 4px 10px;
            border-radius: 999px;
            font-weight: 700;
            font-size: 12px;
        }

        /* Section Titles */
        .section-title {
            font-size: 16px;
            font-weight: 800;
            color: #0f172a;
            margin: 22px 0 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }
        .period-badge {
            font-size: 12.5px;
            font-weight: 700;
            background: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
            padding: 4px 12px;
            border-radius: 999px;
        }

        /* Tables */
        .table-wrap {
            overflow-x: auto;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            margin-bottom: 22px;
        }
        table { width: 100%; border-collapse: collapse; font-size: 12.6px; }
        thead th {
            background: #1e293b;
            color: white;
            padding: 11px 10px;
            text-align: left;
            white-space: nowrap;
        }
        tbody td, tfoot th {
            padding: 10px;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: top;
        }
        tbody tr:nth-child(even) { background: #f8fafc; }
        tbody tr:hover { background: #ecfdf5; }
        tfoot th {
            background: #f1f5f9;
            color: #0f172a;
            font-weight: 800;
        }
        .num { text-align: center; font-weight: 700; }
        .no-data {
            text-align: center;
            padding: 36px 20px;
            color: #64748b;
            font-style: italic;
        }

        /* Badges */
        .badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 11.5px;
            font-weight: 700;
            white-space: nowrap;
        }
        .badge-knc { background: #dbeafe; color: #1d4ed8; }
        .badge-ktc { background: #fef3c7; color: #b45309; }
        .badge-ktd { background: #fee2e2; color: #b91c1c; }
        .badge-sentinel { background: #450a0a; color: #fecaca; }

        .badge-d1 { background: #dcfce7; color: #166534; }
        .badge-d2 { background: #e0f2fe; color: #075985; }
        .badge-d3 { background: #fef3c7; color: #92400e; }
        .badge-d4 { background: #ffedd5; color: #9a3412; }
        .badge-d5 { background: #fee2e2; color: #991b1b; }
        .badge-default { background: #e2e8f0; color: #334155; }

        .link-bulan {
            color: #0284c7;
            font-weight: 700;
            text-decoration: none;
        }
        .link-bulan:hover { text-decoration: underline; }

        .detail-sub { font-size: 11.5px; color: #64748b; margin-top: 3px; }
        .cell-wrap { min-width: 180px; max-width: 280px; line-height: 1.45; }

        @media print {
            body { background: #fff; padding: 0; }
            .container { box-shadow: none; border-radius: 0; }
            .btn-back, .mode-tabs, .filter-box, .no-print { display: none !important; }
            .header { background: #065f46 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            table { font-size: 10px; }
            th, td { padding: 5px; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h1>🛡️ SPM Unit Farmasi — Insiden Keselamatan Pasien (IKP)</h1>
            <p><?= htmlspecialchars($nama_instansi) ?> • Filter otomatis unit terkait mengandung kata <strong>"farmasi"</strong></p>
        </div>
        <a href="farmasi.php" class="btn-back">← Kembali ke Menu Farmasi</a>
    </div>

    <div class="content">
        <!-- Mode Laporan -->
        <div class="mode-tabs">
            <?php
            $base_q = [
                'tahun' => $tahun,
                'bulan' => $bulan,
                'jenis_insiden' => $filter_jenis,
                'dampak' => $filter_dampak,
                'keyword' => $keyword
            ];
            ?>
            <a href="spm_unit_farmasi.php?<?= http_build_query(array_merge($base_q, ['mode' => 'tahunan'])) ?>"
               class="mode-tab <?= $mode === 'tahunan' ? 'active' : '' ?>">
                📆 Laporan Per Tahun (Rekap 12 Bulan + Detail)
            </a>
            <a href="spm_unit_farmasi.php?<?= http_build_query(array_merge($base_q, ['mode' => 'bulanan'])) ?>"
               class="mode-tab <?= $mode === 'bulanan' ? 'active' : '' ?>">
                📅 Laporan Per Bulan
            </a>
        </div>

        <!-- Form Filter -->
        <form method="GET" class="filter-box">
            <input type="hidden" name="mode" value="<?= htmlspecialchars($mode) ?>">
            <div class="filter-grid">
                <?php if ($mode === 'bulanan'): ?>
                <div class="form-group">
                    <label for="bulan">📅 Bulan Kejadian</label>
                    <select id="bulan" name="bulan">
                        <?php foreach ($nama_bulan as $num => $nm): ?>
                            <option value="<?= $num ?>" <?= $bulan === $num ? 'selected' : '' ?>><?= $nm ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php else: ?>
                    <input type="hidden" name="bulan" value="<?= (int)$bulan ?>">
                <?php endif; ?>

                <div class="form-group">
                    <label for="tahun">🗓️ Tahun Kejadian</label>
                    <select id="tahun" name="tahun">
                        <?php foreach ($tahun_list as $th): ?>
                            <option value="<?= $th ?>" <?= $tahun === $th ? 'selected' : '' ?>><?= $th ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="jenis_insiden">🏷️ Jenis Insiden</label>
                    <select id="jenis_insiden" name="jenis_insiden">
                        <option value="">-- Semua Jenis Insiden --</option>
                        <?php foreach ($jenis_options as $jo): ?>
                            <option value="<?= htmlspecialchars($jo) ?>" <?= $filter_jenis === $jo ? 'selected' : '' ?>><?= htmlspecialchars($jo) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="dampak">⚠️ Dampak Insiden</label>
                    <select id="dampak" name="dampak">
                        <option value="">-- Semua Dampak --</option>
                        <?php foreach ($dampak_options as $do): ?>
                            <option value="<?= htmlspecialchars($do) ?>" <?= $filter_dampak === $do ? 'selected' : '' ?>><?= htmlspecialchars($do) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="keyword">🔎 Kata Kunci</label>
                    <input type="text" id="keyword" name="keyword" placeholder="Pasien, insiden, lokasi, kronologis..." value="<?= htmlspecialchars($keyword) ?>">
                </div>
            </div>

            <div class="filter-actions">
                <div class="btn-group">
                    <button type="submit" class="btn btn-primary">🔍 Tampilkan Laporan</button>
                    <a href="spm_unit_farmasi.php?mode=<?= htmlspecialchars($mode) ?>" class="btn btn-secondary">🔄 Reset Filter</a>
                </div>
                <div class="btn-group">
                    <button type="button" class="btn btn-info" onclick="copyDetailTable()">📋 Copy Tabel</button>
                    <a href="spm_unit_farmasi.php?<?= $export_params ?>" class="btn btn-excel">📊 Export Excel</a>
                    <button type="button" class="btn btn-print" onclick="window.print()">🖨️ Cetak</button>
                </div>
            </div>
        </form>

        <!-- Ringkasan Kartu KPI -->
        <div class="stats-grid">
            <div class="stat-card stat-total">
                <div>
                    <div class="stat-label">Total Insiden Farmasi</div>
                    <div class="stat-value"><?= number_format($total_insiden) ?></div>
                    <div class="stat-sub"><?= htmlspecialchars($periode_label) ?></div>
                </div>
                <div style="font-size:28px;">📊</div>
            </div>
            <div class="stat-card stat-knc">
                <div>
                    <div class="stat-label">KNC</div>
                    <div class="stat-value"><?= number_format($count_jenis['KNC']) ?></div>
                    <div class="stat-sub">Kejadian Nyaris Cedera</div>
                </div>
                <div style="font-size:26px;">🔵</div>
            </div>
            <div class="stat-card stat-ktc">
                <div>
                    <div class="stat-label">KTC</div>
                    <div class="stat-value"><?= number_format($count_jenis['KTC']) ?></div>
                    <div class="stat-sub">Kejadian Tidak Cedera</div>
                </div>
                <div style="font-size:26px;">🟠</div>
            </div>
            <div class="stat-card stat-ktd">
                <div>
                    <div class="stat-label">KTD</div>
                    <div class="stat-value"><?= number_format($count_jenis['KTD']) ?></div>
                    <div class="stat-sub">Kejadian Tidak Diharapkan</div>
                </div>
                <div style="font-size:26px;">🔴</div>
            </div>
            <div class="stat-card stat-sentinel">
                <div>
                    <div class="stat-label">Sentinel</div>
                    <div class="stat-value"><?= number_format($count_jenis['Sentinel']) ?></div>
                    <div class="stat-sub">Kejadian Sentinel</div>
                </div>
                <div style="font-size:26px;">🚨</div>
            </div>
        </div>

        <!-- Ringkasan Dampak -->
        <div class="dampak-strip">
            <strong>Sebaran Dampak:</strong>
            <?php foreach ($dampak_options as $do): ?>
                <span class="dampak-pill <?= badgeDampakClass($do) ?>">
                    <?= htmlspecialchars($do) ?>: <?= number_format($count_dampak[$do]) ?>
                </span>
            <?php endforeach; ?>
        </div>

        <!-- Rekapitulasi Bulanan (Mode Tahunan) -->
        <?php if ($mode === 'tahunan'): ?>
            <div class="section-title">
                <span>📈 Rekapitulasi Insiden Per Bulan — Tahun <?= $tahun ?></span>
                <span class="period-badge">
                    Unit: %farmasi%
                    <?= $filter_jenis !== '' ? ' • Jenis: ' . htmlspecialchars($filter_jenis) : '' ?>
                    <?= $filter_dampak !== '' ? ' • Dampak: ' . htmlspecialchars($filter_dampak) : '' ?>
                </span>
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Bulan</th>
                            <th style="text-align:center;">KNC</th>
                            <th style="text-align:center;">KTC</th>
                            <th style="text-align:center;">KTD</th>
                            <th style="text-align:center;">Sentinel</th>
                            <th style="text-align:center;">1. Tidak Signifikan</th>
                            <th style="text-align:center;">2. Minor</th>
                            <th style="text-align:center;">3. Moderat</th>
                            <th style="text-align:center;">4. Mayor</th>
                            <th style="text-align:center;">5. Katastropik</th>
                            <th style="text-align:center;">Total</th>
                            <th class="no-print" style="text-align:center;">Detail</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php for ($m = 1; $m <= 12; $m++):
                            $rb = $rekap_bulanan[$m];
                            $bulan_link = 'spm_unit_farmasi.php?' . http_build_query([
                                'mode' => 'bulanan',
                                'tahun' => $tahun,
                                'bulan' => $m,
                                'jenis_insiden' => $filter_jenis,
                                'dampak' => $filter_dampak,
                                'keyword' => $keyword
                            ]);
                        ?>
                        <tr>
                            <td><strong><?= $nama_bulan[$m] ?></strong></td>
                            <td class="num"><?= $rb['KNC'] ?: '-' ?></td>
                            <td class="num"><?= $rb['KTC'] ?: '-' ?></td>
                            <td class="num"><?= $rb['KTD'] ?: '-' ?></td>
                            <td class="num"><?= $rb['Sentinel'] ?: '-' ?></td>
                            <td class="num"><?= $rb['1. Tidak Signifikan'] ?: '-' ?></td>
                            <td class="num"><?= $rb['2. Minor'] ?: '-' ?></td>
                            <td class="num"><?= $rb['3. Moderat'] ?: '-' ?></td>
                            <td class="num"><?= $rb['4. Mayor'] ?: '-' ?></td>
                            <td class="num"><?= $rb['5. Katastropik'] ?: '-' ?></td>
                            <td class="num" style="color: <?= $rb['total'] > 0 ? '#059669' : '#94a3b8' ?>;"><?= $rb['total'] ?></td>
                            <td class="no-print" style="text-align:center;">
                                <a href="<?= htmlspecialchars($bulan_link) ?>" class="link-bulan">Lihat ➔</a>
                            </td>
                        </tr>
                        <?php endfor; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>TOTAL TAHUN <?= $tahun ?></th>
                            <th class="num"><?= $count_jenis['KNC'] ?></th>
                            <th class="num"><?= $count_jenis['KTC'] ?></th>
                            <th class="num"><?= $count_jenis['KTD'] ?></th>
                            <th class="num"><?= $count_jenis['Sentinel'] ?></th>
                            <th class="num"><?= $count_dampak['1. Tidak Signifikan'] ?></th>
                            <th class="num"><?= $count_dampak['2. Minor'] ?></th>
                            <th class="num"><?= $count_dampak['3. Moderat'] ?></th>
                            <th class="num"><?= $count_dampak['4. Mayor'] ?></th>
                            <th class="num"><?= $count_dampak['5. Katastropik'] ?></th>
                            <th class="num"><?= $total_insiden ?></th>
                            <th class="no-print"></th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>

        <!-- Detail Laporan Insiden -->
        <div class="section-title">
            <span>📋 Detail Laporan Insiden Keselamatan Pasien — <?= htmlspecialchars($periode_label) ?></span>
            <span class="period-badge"><?= number_format($total_insiden) ?> Insiden</span>
        </div>

        <div class="table-wrap">
            <table id="detailTable">
                <thead>
                    <tr>
                        <th style="text-align:center;">No</th>
                        <th>Waktu Kejadian / Lapor</th>
                        <th>Pasien & No. Rawat</th>
                        <th>Insiden</th>
                        <th>Jenis</th>
                        <th>Dampak</th>
                        <th>Unit Terkait & Lokasi</th>
                        <th>Pelapor</th>
                        <th>Kronologis</th>
                        <th>Akibat & Tindakan</th>
                        <th>Identifikasi Masalah & RTL</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="11" class="no-data">
                            Tidak ada data insiden keselamatan pasien terkait unit farmasi pada periode dan filter yang dipilih.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php $no = 1; foreach ($rows as $r): ?>
                    <tr>
                        <td style="text-align:center; font-weight:700;"><?= $no++ ?></td>
                        <td style="white-space:nowrap;">
                            <div><strong>Kejadian:</strong> <?= htmlspecialchars($r['tgl_kejadian']) ?></div>
                            <div class="detail-sub">Jam: <?= htmlspecialchars($r['jam_kejadian']) ?></div>
                            <div style="margin-top:4px;"><strong>Lapor:</strong> <?= htmlspecialchars($r['tgl_lapor']) ?></div>
                            <div class="detail-sub">Jam: <?= htmlspecialchars($r['jam_lapor']) ?></div>
                        </td>
                        <td style="white-space:nowrap;">
                            <strong><?= htmlspecialchars($r['nm_pasien'] ?: '-') ?></strong>
                            <div class="detail-sub" style="font-family:monospace; color:#0369a1;">RM: <?= htmlspecialchars($r['no_rkm_medis'] ?: '-') ?></div>
                            <div class="detail-sub" style="font-family:monospace;"><?= htmlspecialchars($r['no_rawat']) ?></div>
                        </td>
                        <td class="cell-wrap">
                            <strong><?= htmlspecialchars($r['nama_insiden']) ?></strong>
                            <div class="detail-sub">Kode: <?= htmlspecialchars($r['kode_insiden']) ?></div>
                        </td>
                        <td>
                            <span class="badge <?= badgeJenisClass($r['jenis_insiden']) ?>">
                                <?= htmlspecialchars($r['jenis_insiden']) ?>
                            </span>
                        </td>
                        <td>
                            <span class="badge <?= badgeDampakClass($r['dampak']) ?>">
                                <?= htmlspecialchars($r['dampak']) ?>
                            </span>
                        </td>
                        <td class="cell-wrap">
                            <div><strong><?= htmlspecialchars($r['unit_terkait']) ?></strong></div>
                            <div class="detail-sub">Lokasi: <?= htmlspecialchars($r['lokasi']) ?></div>
                        </td>
                        <td style="white-space:nowrap;">
                            <div><?= htmlspecialchars($r['nama_pelapor']) ?></div>
                            <div class="detail-sub"><?= htmlspecialchars($r['nip']) ?></div>
                        </td>
                        <td class="cell-wrap"><?= nl2br(htmlspecialchars($r['kronologis'])) ?></td>
                        <td class="cell-wrap">
                            <div><strong>Akibat:</strong> <?= htmlspecialchars($r['akibat']) ?></div>
                            <div style="margin-top:4px;"><strong>Tindakan:</strong> <?= htmlspecialchars($r['tindakan_insiden']) ?></div>
                        </td>
                        <td class="cell-wrap">
                            <div><strong>Masalah:</strong> <?= htmlspecialchars($r['identifikasi_masalah']) ?></div>
                            <div style="margin-top:4px;"><strong>RTL:</strong> <?= htmlspecialchars($r['rtl']) ?></div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function copyDetailTable() {
    const tbl = document.getElementById('detailTable');
    if (!tbl) return;
    const range = document.createRange();
    range.selectNode(tbl);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    try {
        document.execCommand('copy');
        alert('✅ Tabel laporan berhasil disalin ke clipboard!');
    } catch (e) {
        alert('❌ Browser tidak mendukung salin otomatis.');
    }
    window.getSelection().removeAllRanges();
}
</script>
</body>
</html>
<?php mysqli_close($koneksi); ?>
