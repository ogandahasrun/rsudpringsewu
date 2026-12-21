<?php
require_once 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// =========================================================================
// PARAMETER FILTER
// =========================================================================
$start      = isset($_GET['start']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['start']) ? $_GET['start'] : date('Y-m-01', strtotime('-2 months'));
$end        = isset($_GET['end'])   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['end'])   ? $_GET['end']   : date('Y-m-d');
$basis_tgl  = (isset($_GET['basis_tgl']) && $_GET['basis_tgl'] === 'audit') ? 'audit' : 'ab';
$kd_bangsal = trim($_GET['kd_bangsal'] ?? '');
$kd_sps     = trim($_GET['kd_sps'] ?? '');
$jenis      = trim($_GET['jenis_terapi'] ?? '');
$aware      = trim($_GET['aware'] ?? '');
$export     = $_GET['export'] ?? '';

// Referensi Filter
$bangsalList = [];
$rBg = mysqli_query($koneksi, "SELECT DISTINCT b.kd_bangsal, b.nm_bangsal FROM bangsal b INNER JOIN kamar k ON b.kd_bangsal = k.kd_bangsal WHERE b.status='1' ORDER BY b.nm_bangsal");
while ($r = mysqli_fetch_assoc($rBg)) { $bangsalList[] = $r; }

$spsList = [];
$rSp = mysqli_query($koneksi, "SELECT kd_sps, nm_sps FROM spesialis WHERE kd_sps <> '-' ORDER BY nm_sps");
while ($r = mysqli_fetch_assoc($rSp)) { $spsList[] = $r; }

// Deskripsi Resmi Kategori Gyssens (Permenkes No. 8 Tahun 2015)
$katMeta = [
    '0'    => ['label' => 'Kategori 0',    'desc' => 'Penggunaan antibiotik tepat dan rasional (bijak)',          'color' => '#198754'],
    'I'    => ['label' => 'Kategori I',    'desc' => 'Tidak tepat waktu pemberian (timing)',                     'color' => '#0dcaf0'],
    'IIa'  => ['label' => 'Kategori IIa',  'desc' => 'Tidak tepat dosis pemberian',                              'color' => '#0d6efd'],
    'IIb'  => ['label' => 'Kategori IIb',  'desc' => 'Tidak tepat interval pemberian',                           'color' => '#3b82f6'],
    'IIc'  => ['label' => 'Kategori IIc',  'desc' => 'Tidak tepat rute pemberian',                               'color' => '#6366f1'],
    'IIIa' => ['label' => 'Kategori IIIa', 'desc' => 'Pemberian antibiotik terlalu lama',                        'color' => '#f59e0b'],
    'IIIb' => ['label' => 'Kategori IIIb', 'desc' => 'Pemberian antibiotik terlalu singkat',                     'color' => '#fbbf24'],
    'IVa'  => ['label' => 'Kategori IVa',  'desc' => 'Ada antibiotik lain yang lebih efektif',                   'color' => '#fd7e14'],
    'IVb'  => ['label' => 'Kategori IVb',  'desc' => 'Ada antibiotik lain yang kurang toksik / lebih aman',      'color' => '#ea580c'],
    'IVc'  => ['label' => 'Kategori IVc',  'desc' => 'Ada antibiotik lain yang lebih murah',                     'color' => '#fb923c'],
    'IVd'  => ['label' => 'Kategori IVd',  'desc' => 'Ada antibiotik lain yang berspektrum lebih sempit',        'color' => '#d97706'],
    'V'    => ['label' => 'Kategori V',    'desc' => 'Tidak ada indikasi penggunaan antibiotik',                 'color' => '#dc3545'],
    'VI'   => ['label' => 'Kategori VI',   'desc' => 'Data rekam medis tidak lengkap (tidak dapat dievaluasi)',  'color' => '#6c757d'],
];

// =========================================================================
// QUERY DATA AUDIT SESUAI FILTER
// =========================================================================
$dateCol = ($basis_tgl === 'audit') ? "DATE(g.tgl_audit)" : "g.tgl_mulai_ab";
$sql = "SELECT
            g.*,
            ps.nm_pasien,
            a.nama_generik,
            a.kategori_aware,
            COALESCE(bg.nm_bangsal, '-') AS nm_bangsal,
            COALESCE(sp.nm_sps, 'Lainnya') AS nm_sps,
            COALESCE(dk.nm_dokter, '-') AS nm_dokter
        FROM ppra_audit_gyssens g
        INNER JOIN ppra_master_atc_ddd a ON g.kode_atc = a.kode_atc AND g.rute = a.rute
        LEFT JOIN pasien ps ON g.no_rkm_medis = ps.no_rkm_medis
        LEFT JOIN bangsal bg ON g.kd_bangsal = bg.kd_bangsal
        LEFT JOIN spesialis sp ON g.kd_sps = sp.kd_sps
        LEFT JOIN dokter dk ON g.kd_dokter_dpjp = dk.kd_dokter
        WHERE $dateCol BETWEEN ? AND ?";
$types = 'ss';
$params = [$start, $end];

if ($kd_bangsal !== '') { $sql .= " AND g.kd_bangsal = ?";      $types .= 's'; $params[] = $kd_bangsal; }
if ($kd_sps !== '')     { $sql .= " AND g.kd_sps = ?";          $types .= 's'; $params[] = $kd_sps; }
if ($jenis !== '')      { $sql .= " AND g.jenis_terapi = ?";    $types .= 's'; $params[] = $jenis; }
if ($aware !== '')      { $sql .= " AND a.kategori_aware = ?";  $types .= 's'; $params[] = $aware; }

$sql .= " ORDER BY g.tgl_audit DESC";

$stmt = mysqli_prepare($koneksi, $sql);
mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);

$rows = [];
$katCounts = array_fill_keys(array_keys($katMeta), 0);
$cntRasional = 0;
$cntTidakRasional = 0;
$cntTidakLengkap = 0;
$byKsm = [];
$byBangsal = [];
$byAb = [];

while ($r = mysqli_fetch_assoc($res)) {
    $rows[] = $r;
    $k = $r['kategori_utama'];
    if (isset($katCounts[$k])) $katCounts[$k]++;

    if ($r['kesimpulan'] === 'Rasional') $cntRasional++;
    elseif ($r['kesimpulan'] === 'Data Tidak Lengkap') $cntTidakLengkap++;
    else $cntTidakRasional++;

    // Agregasi per KSM
    $ksm = $r['nm_sps'];
    if (!isset($byKsm[$ksm])) $byKsm[$ksm] = ['total' => 0, 'kat0' => 0, 'bad' => 0, 'inc' => 0];
    $byKsm[$ksm]['total']++;
    if ($r['kesimpulan'] === 'Rasional') $byKsm[$ksm]['kat0']++;
    elseif ($r['kesimpulan'] === 'Data Tidak Lengkap') $byKsm[$ksm]['inc']++;
    else $byKsm[$ksm]['bad']++;

    // Agregasi per Bangsal
    $bgName = $r['nm_bangsal'];
    if (!isset($byBangsal[$bgName])) $byBangsal[$bgName] = ['total' => 0, 'kat0' => 0, 'bad' => 0, 'inc' => 0];
    $byBangsal[$bgName]['total']++;
    if ($r['kesimpulan'] === 'Rasional') $byBangsal[$bgName]['kat0']++;
    elseif ($r['kesimpulan'] === 'Data Tidak Lengkap') $byBangsal[$bgName]['inc']++;
    else $byBangsal[$bgName]['bad']++;

    // Agregasi per Antibiotik
    $abKey = $r['kode_atc'] . '|' . $r['rute'];
    if (!isset($byAb[$abKey])) {
        $byAb[$abKey] = [
            'kode_atc' => $r['kode_atc'], 'rute' => $r['rute'],
            'nama_generik' => $r['nama_generik'], 'kategori_aware' => $r['kategori_aware'],
            'total' => 0, 'kat0' => 0, 'bad' => 0, 'inc' => 0
        ];
    }
    $byAb[$abKey]['total']++;
    if ($r['kesimpulan'] === 'Rasional') $byAb[$abKey]['kat0']++;
    elseif ($r['kesimpulan'] === 'Data Tidak Lengkap') $byAb[$abKey]['inc']++;
    else $byAb[$abKey]['bad']++;
}

$totalAudit = count($rows);
$pctRasional      = $totalAudit > 0 ? round(($cntRasional / $totalAudit) * 100, 1) : 0;
$pctTidakRasional = $totalAudit > 0 ? round(($cntTidakRasional / $totalAudit) * 100, 1) : 0;
$pctTidakLengkap  = $totalAudit > 0 ? round(($cntTidakLengkap / $totalAudit) * 100, 1) : 0;

uasort($byKsm,     function($a,$b){ return $b['total'] <=> $a['total']; });
uasort($byBangsal, function($a,$b){ return $b['total'] <=> $a['total']; });
uasort($byAb,      function($a,$b){ return $b['total'] <=> $a['total']; });

// =========================================================================
// EXPORT EXCEL (.XLS)
// =========================================================================
if ($export === 'excel') {
    $filename = "Laporan_PPRA_Gyssens_{$start}_sd_{$end}.xls";
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    echo "\xEF\xBB\xBF";
    ?>
    <html><head><meta charset="UTF-8"><style>
        table { border-collapse: collapse; width: 100%; font-family: Arial, sans-serif; font-size: 11pt; }
        th, td { border: 1px solid #444; padding: 6px; }
        th { background: #1a3b5d; color: #fff; }
        .num { text-align: right; }
    </style></head><body>
    <h2>LAPORAN AUDIT KUALITATIF PPRA — METODE GYSSENS</h2>
    <p>RSUD Pringsewu | Periode: <?= htmlspecialchars($start) ?> s/d <?= htmlspecialchars($end) ?> | Total Diaudit: <b><?= $totalAudit ?> regimen</b></p>
    <p>Rasional (Kat 0): <b><?= $cntRasional ?> (<?= $pctRasional ?>%)</b> | Tidak Rasional (Kat I–V): <b><?= $cntTidakRasional ?> (<?= $pctTidakRasional ?>%)</b> | Data Tidak Lengkap (Kat VI): <b><?= $cntTidakLengkap ?> (<?= $pctTidakLengkap ?>%)</b></p>

    <h3>1. Distribusi Kategori Gyssens (0 – VI)</h3>
    <table>
        <thead><tr><th>Kategori</th><th>Keterangan</th><th>Jumlah</th><th>Persentase</th></tr></thead>
        <tbody>
            <?php foreach ($katMeta as $k => $meta): $c = $katCounts[$k]; $p = $totalAudit > 0 ? round(($c/$totalAudit)*100,1) : 0; ?>
            <tr><td><b><?= $meta['label'] ?></b></td><td><?= htmlspecialchars($meta['desc']) ?></td><td class="num"><?= $c ?></td><td class="num"><?= $p ?>%</td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h3>2. Rekap Rasionalitas per KSM / Spesialis</h3>
    <table>
        <thead><tr><th>KSM</th><th>Total Audit</th><th>Rasional (Kat 0)</th><th>Tidak Rasional (I–V)</th><th>Tidak Lengkap (VI)</th><th>% Rasional</th></tr></thead>
        <tbody>
            <?php foreach ($byKsm as $nm => $d): $pr = $d['total'] > 0 ? round(($d['kat0']/$d['total'])*100,1) : 0; ?>
            <tr><td><?= htmlspecialchars($nm) ?></td><td class="num"><?= $d['total'] ?></td><td class="num"><?= $d['kat0'] ?></td><td class="num"><?= $d['bad'] ?></td><td class="num"><?= $d['inc'] ?></td><td class="num"><b><?= $pr ?>%</b></td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h3>3. Daftar Rinci Hasil Audit Gyssens</h3>
    <table>
        <thead><tr><th>No</th><th>Tgl Audit</th><th>No. Rawat</th><th>No. RM</th><th>Pasien</th><th>Bangsal</th><th>KSM / DPJP</th><th>Antibiotik (ATC/Rute)</th><th>Jenis Terapi</th><th>Diagnosa</th><th>Kategori Utama</th><th>Semua Kategori</th><th>Kesimpulan</th><th>Rekomendasi</th><th>Reviewer</th></tr></thead>
        <tbody>
            <?php foreach ($rows as $i => $r): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= htmlspecialchars($r['tgl_audit']) ?></td>
                <td><?= htmlspecialchars($r['no_rawat']) ?></td>
                <td><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                <td><?= htmlspecialchars($r['nm_pasien']) ?></td>
                <td><?= htmlspecialchars($r['nm_bangsal']) ?></td>
                <td><?= htmlspecialchars($r['nm_sps'] . ' / ' . $r['nm_dokter']) ?></td>
                <td><?= htmlspecialchars($r['nama_generik'] . ' (' . $r['kode_atc'] . '/' . $r['rute'] . ')') ?></td>
                <td><?= htmlspecialchars($r['jenis_terapi']) ?></td>
                <td><?= htmlspecialchars($r['diagnosa_utama']) ?></td>
                <td><b><?= htmlspecialchars($r['kategori_utama']) ?></b></td>
                <td><?= htmlspecialchars($r['kategori_semua']) ?></td>
                <td><?= htmlspecialchars($r['kesimpulan']) ?></td>
                <td><?= htmlspecialchars($r['rekomendasi_ppra']) ?></td>
                <td><?= htmlspecialchars($r['nama_reviewer']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </body></html>
    <?php
    exit;
}

$qsExport = http_build_query([
    'start' => $start, 'end' => $end, 'basis_tgl' => $basis_tgl,
    'kd_bangsal' => $kd_bangsal, 'kd_sps' => $kd_sps, 'jenis_terapi' => $jenis, 'aware' => $aware, 'export' => 'excel'
]);

$ksmChartLabels = [];
$ksmChartPct0   = [];
foreach (array_slice($byKsm, 0, 10, true) as $nm => $d) {
    $ksmChartLabels[] = $nm;
    $ksmChartPct0[]   = $d['total'] > 0 ? round(($d['kat0'] / $d['total']) * 100, 1) : 0;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Audit Kualitatif PPRA — Metode Gyssens | RSUD Pringsewu</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <style>
        :root {
            --primary: #0d6efd; --primary-dark: #0a58ca; --navy: #1a3b5d;
            --success: #198754; --warning: #fd7e14; --danger: #dc3545;
            --border: #dee2e6; --bg: #f4f6f9;
        }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', Arial, sans-serif; margin: 0; padding: 20px 26px; color: #212529; background: var(--bg); }
        .container { max-width: 1400px; margin: 0 auto; }

        .header {
            background: #fff; border: 1px solid var(--border); border-radius: 8px;
            padding: 18px 24px; margin-bottom: 16px;
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px;
        }
        .header h1 { margin: 0 0 4px 0; font-size: 21px; color: var(--navy); }
        .header p  { margin: 0; font-size: 13px; color: #555; }

        .btn {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 7px 13px; font-size: 13px; font-weight: 600;
            border-radius: 5px; border: 1px solid transparent; cursor: pointer; text-decoration: none;
        }
        .btn-primary { background: var(--primary); color: #fff; }
        .btn-success { background: var(--success); color: #fff; }
        .btn-navy    { background: var(--navy); color: #fff; }
        .btn-outline { background: #fff; border-color: #6c757d; color: #333; }
        .btn-sm { padding: 4px 9px; font-size: 12px; }

        .filter-card { background: #fff; border: 1px solid var(--border); border-radius: 8px; padding: 14px 20px; margin-bottom: 16px; }
        .filter-form { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; margin: 0; }
        .fg { display: flex; flex-direction: column; gap: 4px; }
        .fg label { font-size: 12px; font-weight: 600; color: #495057; }
        .fg input, .fg select { padding: 6px 10px; border: 1px solid #ced4da; border-radius: 5px; font-size: 13px; background: #fff; }

        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 14px; margin-bottom: 18px; }
        .kpi-card { background: #fff; border: 1px solid var(--border); border-left: 4px solid var(--navy); border-radius: 8px; padding: 15px 18px; }
        .kpi-card.k-ok   { border-left-color: var(--success); }
        .kpi-card.k-bad  { border-left-color: var(--danger); }
        .kpi-card.k-inc  { border-left-color: #6c757d; }
        .kpi-label { font-size: 12px; font-weight: 600; color: #6c757d; text-transform: uppercase; }
        .kpi-val   { font-size: 26px; font-weight: 700; color: var(--navy); margin: 4px 0; }
        .kpi-sub   { font-size: 12.5px; color: #555; }

        .charts-grid { display: grid; grid-template-columns: 1.35fr 1fr; gap: 16px; margin-bottom: 18px; }
        .two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
        @media (max-width: 960px) { .charts-grid, .two-col { grid-template-columns: 1fr; } }

        .card { background: #fff; border: 1px solid var(--border); border-radius: 8px; padding: 18px 20px; margin-bottom: 18px; }
        .card h2 { margin: 0 0 4px 0; font-size: 16px; color: var(--navy); }
        .card .desc { margin: 0 0 12px 0; font-size: 12.5px; color: #6c757d; }

        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { border-bottom: 1px solid #e9ecef; padding: 8px 10px; text-align: left; }
        th { background: #f1f5f9; color: var(--navy); font-weight: 700; font-size: 12px; text-transform: uppercase; }
        tbody tr:hover { background: #f8fafc; }
        .num { text-align: right; font-variant-numeric: tabular-nums; }
        .center { text-align: center; }

        .badge { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: 700; }
        .b-ok   { background: #d1e7dd; color: #0f5132; }
        .b-bad  { background: #ffe5d0; color: #984c0c; }
        .b-v    { background: #f8d7da; color: #842029; }
        .b-inc  { background: #e2e3e5; color: #41464b; }
        .b-acc  { background: #d1e7dd; color: #0f5132; }
        .b-wat  { background: #ffe5d0; color: #984c0c; }
        .b-res  { background: #f8d7da; color: #842029; }

        @media print {
            body { background: #fff; padding: 0; }
            .no-print { display: none !important; }
            .card, .kpi-card { break-inside: avoid; }
        }
    </style>
</head>
<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Dashboard &amp; Laporan Audit Kualitatif PPRA — Metode Gyssens</h1>
            <p>RSUD Pringsewu &bull; Standar Permenkes No. 8 Tahun 2015 &bull; Periode <b><?= htmlspecialchars($start) ?></b> s/d <b><?= htmlspecialchars($end) ?></b></p>
        </div>
        <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="farmasi.php" class="btn btn-outline">&larr; Menu Farmasi</a>
            <a href="audit_ppra_gyssens.php" class="btn btn-primary">+ Mulai Audit Gyssens</a>
            <a href="laporan_ppra_ddd.php" class="btn btn-navy">Laporan DDD</a>
            <a href="?<?= htmlspecialchars($qsExport) ?>" class="btn btn-success">Export Excel</a>
            <button type="button" onclick="window.print()" class="btn btn-outline">Cetak / PDF</button>
        </div>
    </div>

    <div class="filter-card no-print">
        <form method="GET" class="filter-form">
            <div class="fg"><label>Tgl Awal</label><input type="date" name="start" value="<?= htmlspecialchars($start) ?>"></div>
            <div class="fg"><label>Tgl Akhir</label><input type="date" name="end" value="<?= htmlspecialchars($end) ?>"></div>
            <div class="fg">
                <label>Dasar Tanggal</label>
                <select name="basis_tgl">
                    <option value="ab"    <?= $basis_tgl === 'ab'    ? 'selected' : '' ?>>Tgl Mulai Antibiotik</option>
                    <option value="audit" <?= $basis_tgl === 'audit' ? 'selected' : '' ?>>Tgl Pelaksanaan Audit</option>
                </select>
            </div>
            <div class="fg">
                <label>Bangsal</label>
                <select name="kd_bangsal">
                    <option value="">Semua Bangsal</option>
                    <?php foreach ($bangsalList as $b): ?>
                        <option value="<?= htmlspecialchars($b['kd_bangsal']) ?>" <?= $kd_bangsal === $b['kd_bangsal'] ? 'selected' : '' ?>><?= htmlspecialchars($b['nm_bangsal']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fg">
                <label>KSM / Spesialis</label>
                <select name="kd_sps">
                    <option value="">Semua KSM</option>
                    <?php foreach ($spsList as $s): ?>
                        <option value="<?= htmlspecialchars($s['kd_sps']) ?>" <?= $kd_sps === $s['kd_sps'] ? 'selected' : '' ?>><?= htmlspecialchars($s['nm_sps']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fg">
                <label>Jenis Terapi</label>
                <select name="jenis_terapi">
                    <option value="">Semua</option>
                    <?php foreach (['Empiris','Definitif','Profilaksis','Lainnya'] as $jt): ?>
                        <option value="<?= $jt ?>" <?= $jenis === $jt ? 'selected' : '' ?>><?= $jt ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fg">
                <label>AWaRe</label>
                <select name="aware">
                    <option value="">Semua</option>
                    <option value="Access"  <?= $aware === 'Access'  ? 'selected' : '' ?>>Access</option>
                    <option value="Watch"   <?= $aware === 'Watch'   ? 'selected' : '' ?>>Watch</option>
                    <option value="Reserve" <?= $aware === 'Reserve' ? 'selected' : '' ?>>Reserve</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Tampilkan</button>
            <a href="laporan_ppra_gyssens.php" class="btn btn-outline">Reset</a>
        </form>
    </div>

    <!-- KPI CARDS -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-label">Total Regimen Diaudit</div>
            <div class="kpi-val"><?= number_format($totalAudit, 0, ',', '.') ?></div>
            <div class="kpi-sub">Evaluasi kualitatif antibiotik rawat inap</div>
        </div>
        <div class="kpi-card k-ok">
            <div class="kpi-label">Rasional / Bijak (Kategori 0)</div>
            <div class="kpi-val" style="color:#198754;"><?= $pctRasional ?>%</div>
            <div class="kpi-sub"><b><?= $cntRasional ?> regimen</b> tepat indikasi, obat, dosis &amp; durasi</div>
        </div>
        <div class="kpi-card k-bad">
            <div class="kpi-label">Tidak Rasional (Kategori I–V)</div>
            <div class="kpi-val" style="color:#dc3545;"><?= $pctTidakRasional ?>%</div>
            <div class="kpi-sub"><b><?= $cntTidakRasional ?> regimen</b> (Tanpa indikasi Kat V: <?= $katCounts['V'] ?>)</div>
        </div>
        <div class="kpi-card k-inc">
            <div class="kpi-label">Data Tidak Lengkap (Kategori VI)</div>
            <div class="kpi-val" style="color:#6c757d;"><?= $pctTidakLengkap ?>%</div>
            <div class="kpi-sub"><b><?= $cntTidakLengkap ?> regimen</b> belum dapat dievaluasi</div>
        </div>
    </div>

    <!-- CHARTS -->
    <div class="charts-grid">
        <div class="card">
            <h2>Distribusi Kategori Gyssens (0 – VI)</h2>
            <p class="desc">Jumlah regimen berdasarkan kategori utama hasil evaluasi alur Gyssens</p>
            <div style="height:290px;"><canvas id="chartKat"></canvas></div>
        </div>
        <div class="card">
            <h2>% Rasionalitas (Kategori 0) per KSM / Spesialis</h2>
            <p class="desc">Perbandingan ketepatan penggunaan antibiotik antar KSM</p>
            <div style="height:290px;"><canvas id="chartKsm"></canvas></div>
        </div>
    </div>

    <!-- TABEL 1: DISTRIBUSI KATEGORI -->
    <div class="card">
        <h2>1. Rekapitulasi Kategori Gyssens (0 – VI)</h2>
        <p class="desc">Klasifikasi sesuai diagram alir resmi Gyssens (Permenkes No. 8 Tahun 2015)</p>
        <table>
            <thead><tr><th>Kategori</th><th>Deskripsi</th><th class="num">Jumlah</th><th class="num">Persentase</th></tr></thead>
            <tbody>
                <?php foreach ($katMeta as $k => $m):
                    $c = $katCounts[$k];
                    $p = $totalAudit > 0 ? round(($c / $totalAudit) * 100, 1) : 0;
                ?>
                <tr>
                    <td><span class="badge" style="background:<?= $m['color'] ?>;color:#fff;"><?= $m['label'] ?></span></td>
                    <td><?= htmlspecialchars($m['desc']) ?></td>
                    <td class="num"><b><?= $c ?></b></td>
                    <td class="num"><?= $p ?>%</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- TABEL 2 & 3: PER KSM & PER BANGSAL -->
    <div class="two-col">
        <div class="card">
            <h2>2. Rasionalitas per KSM / Spesialis</h2>
            <p class="desc">Proporsi Kategori 0 (Rasional) dibanding total audit tiap KSM</p>
            <table>
                <thead><tr><th>KSM</th><th class="num">Audit</th><th class="num">Kat 0</th><th class="num">Kat I–V</th><th class="num">% Rasional</th></tr></thead>
                <tbody>
                    <?php if (empty($byKsm)): ?>
                        <tr><td colspan="5" class="center" style="color:#777;padding:18px;">Belum ada data audit pada periode ini.</td></tr>
                    <?php else: foreach ($byKsm as $nm => $d): $pr = $d['total'] > 0 ? round(($d['kat0']/$d['total'])*100,1) : 0; ?>
                    <tr>
                        <td><b><?= htmlspecialchars($nm) ?></b></td>
                        <td class="num"><?= $d['total'] ?></td>
                        <td class="num" style="color:#198754;font-weight:700;"><?= $d['kat0'] ?></td>
                        <td class="num" style="color:#dc3545;"><?= $d['bad'] ?></td>
                        <td class="num"><b><?= $pr ?>%</b></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h2>3. Rasionalitas per Bangsal</h2>
            <p class="desc">Proporsi Kategori 0 (Rasional) pada setiap ruang rawat inap</p>
            <table>
                <thead><tr><th>Bangsal</th><th class="num">Audit</th><th class="num">Kat 0</th><th class="num">Kat I–V</th><th class="num">% Rasional</th></tr></thead>
                <tbody>
                    <?php if (empty($byBangsal)): ?>
                        <tr><td colspan="5" class="center" style="color:#777;padding:18px;">Belum ada data audit pada periode ini.</td></tr>
                    <?php else: foreach ($byBangsal as $nm => $d): $pr = $d['total'] > 0 ? round(($d['kat0']/$d['total'])*100,1) : 0; ?>
                    <tr>
                        <td><b><?= htmlspecialchars($nm) ?></b></td>
                        <td class="num"><?= $d['total'] ?></td>
                        <td class="num" style="color:#198754;font-weight:700;"><?= $d['kat0'] ?></td>
                        <td class="num" style="color:#dc3545;"><?= $d['bad'] ?></td>
                        <td class="num"><b><?= $pr ?>%</b></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- TABEL 4: PER JENIS ANTIBIOTIK -->
    <div class="card">
        <h2>4. Rasionalitas per Jenis Antibiotik (ATC / Rute / AWaRe)</h2>
        <p class="desc">Menyandingkan kualitas penggunaan antibiotik (Gyssens) terhadap jenis obat yang paling tinggi konsumsinya di DDD</p>
        <table>
            <thead><tr><th>Kode ATC</th><th>Antibiotik</th><th class="center">Rute</th><th class="center">AWaRe</th><th class="num">Total Audit</th><th class="num">Kat 0 (Rasional)</th><th class="num">Kat I–V</th><th class="num">% Rasional</th></tr></thead>
            <tbody>
                <?php if (empty($byAb)): ?>
                    <tr><td colspan="8" class="center" style="color:#777;padding:18px;">Belum ada data audit pada periode ini.</td></tr>
                <?php else: foreach ($byAb as $ab):
                    $pr = $ab['total'] > 0 ? round(($ab['kat0']/$ab['total'])*100,1) : 0;
                    $ac = $ab['kategori_aware'] === 'Access' ? 'b-acc' : ($ab['kategori_aware'] === 'Watch' ? 'b-wat' : 'b-res');
                ?>
                <tr>
                    <td><code><?= htmlspecialchars($ab['kode_atc']) ?></code></td>
                    <td><b><?= htmlspecialchars($ab['nama_generik']) ?></b></td>
                    <td class="center"><?= $ab['rute'] === 'P' ? 'Parenteral' : 'Oral' ?></td>
                    <td class="center"><span class="badge <?= $ac ?>"><?= htmlspecialchars($ab['kategori_aware']) ?></span></td>
                    <td class="num"><?= $ab['total'] ?></td>
                    <td class="num" style="color:#198754;font-weight:700;"><?= $ab['kat0'] ?></td>
                    <td class="num" style="color:#dc3545;"><?= $ab['bad'] ?></td>
                    <td class="num"><b><?= $pr ?>%</b></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <!-- TABEL 5: RINCIAN SEMUA HASIL AUDIT -->
    <div class="card">
        <h2>5. Daftar Rinci Hasil Audit Gyssens</h2>
        <p class="desc">Klik <b>Edit</b> untuk meninjau ulang atau memperbarui hasil penilaian pada workspace split-screen</p>
        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>Tgl Audit</th><th>No. Rawat / Pasien</th><th>Bangsal &amp; KSM</th>
                        <th>Antibiotik</th><th>Terapi &amp; Diagnosa</th>
                        <th class="center">Kategori</th><th>Rekomendasi &amp; Reviewer</th>
                        <th class="center no-print">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="8" class="center" style="color:#777;padding:22px;">Belum ada data audit Gyssens. Klik <b>+ Mulai Audit Gyssens</b> di pojok kanan atas untuk memulai evaluasi.</td></tr>
                    <?php else: foreach ($rows as $r):
                        $bc = $r['kesimpulan'] === 'Rasional' ? 'b-ok' : ($r['kesimpulan'] === 'Data Tidak Lengkap' ? 'b-inc' : ($r['kategori_utama'] === 'V' ? 'b-v' : 'b-bad'));
                        $editUrl = "audit_ppra_gyssens.php?no_rawat=" . urlencode($r['no_rawat']) . "&atc=" . urlencode($r['kode_atc']) . "&rute=" . urlencode($r['rute']) . "&f_status=semua";
                    ?>
                    <tr>
                        <td style="white-space:nowrap;"><?= substr($r['tgl_audit'], 0, 16) ?></td>
                        <td><code><?= htmlspecialchars($r['no_rawat']) ?></code><br><b><?= htmlspecialchars($r['nm_pasien']) ?></b></td>
                        <td><?= htmlspecialchars($r['nm_bangsal']) ?><br><small style="color:#666;"><?= htmlspecialchars($r['nm_sps']) ?></small></td>
                        <td><b><?= htmlspecialchars($r['nama_generik']) ?></b> (<?= $r['rute'] ?>)<br><small style="color:#666;"><?= (int)$r['lama_hari_ab'] ?> hr | <?= $r['total_ddd'] ?> DDD</small></td>
                        <td><b><?= htmlspecialchars($r['jenis_terapi']) ?></b><br><small style="color:#555;"><?= htmlspecialchars($r['diagnosa_utama']) ?></small></td>
                        <td class="center"><span class="badge <?= $bc ?>">Kat <?= htmlspecialchars($r['kategori_semua']) ?></span></td>
                        <td><b><?= htmlspecialchars($r['rekomendasi_ppra']) ?></b><br><small style="color:#666;">Oleh: <?= htmlspecialchars($r['nama_reviewer']) ?></small></td>
                        <td class="center no-print"><a href="<?= htmlspecialchars($editUrl) ?>" class="btn btn-sm btn-outline">Edit</a></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<script>
new Chart(document.getElementById('chartKat'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_keys($katMeta)) ?>,
        datasets: [{
            label: 'Jumlah Regimen',
            data: <?= json_encode(array_values($katCounts)) ?>,
            backgroundColor: <?= json_encode(array_column($katMeta, 'color')) ?>,
            borderRadius: 4
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
    }
});

new Chart(document.getElementById('chartKsm'), {
    type: 'bar',
    data: {
        labels: <?= json_encode($ksmChartLabels, JSON_UNESCAPED_UNICODE) ?>,
        datasets: [{
            label: '% Rasional (Kategori 0)',
            data: <?= json_encode($ksmChartPct0) ?>,
            backgroundColor: '#198754',
            borderRadius: 4
        }]
    },
    options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { x: { beginAtZero: true, max: 100, title: { display: true, text: '% Kategori 0' } } }
    }
});
</script>
</body>
</html>
