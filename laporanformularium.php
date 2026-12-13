<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include 'koneksi.php';

// Ambil nama instansi & logo
$nama_instansi = 'RSUD PRINGSEWU';
$logo_src = 'images/logo.png';
if ($res_set = @mysqli_query($koneksi, "SELECT nama_instansi, logo FROM setting LIMIT 1")) {
    if ($r_set = mysqli_fetch_assoc($res_set)) {
        $nama_instansi = $r_set['nama_instansi'] ?: $nama_instansi;
        if (!empty($r_set['logo'])) {
            $logo_src = 'data:image/png;base64,' . base64_encode($r_set['logo']);
        }
    }
}

// =========================================================================
// Parameter Filter (GET agar mudah bookmark, cetak, dan export)
// =========================================================================
$mode = ($_REQUEST['mode'] ?? 'periode') === 'tahunan' ? 'tahunan' : 'periode';
$status_rawat = $_REQUEST['status_rawat'] ?? 'semua';
if (!in_array($status_rawat, ['semua', 'Ralan', 'Ranap'], true)) {
    $status_rawat = 'semua';
}

$cur_year = max(2026, (int)date('Y'));
$tahun = isset($_REQUEST['tahun']) ? (int)$_REQUEST['tahun'] : (int)date('Y');
if ($tahun < 2016 || $tahun > $cur_year + 1) {
    $tahun = (int)date('Y');
}

$tanggal_awal  = $_REQUEST['tanggal_awal']  ?? date('Y-m-01');
$tanggal_akhir = $_REQUEST['tanggal_akhir'] ?? date('Y-m-d');
$export_csv    = isset($_GET['export']) && $_GET['export'] === 'csv';

// Auto-tampilkan data saat dibuka atau saat filter dikirim
$run_query = true;

$TARGET_FORNAS = 80.0; // Standar INM / Kemenkes >= 80%
$FORNAS_CODES  = ['GFN', 'NGFN'];
$GENERIK_CODES = ['GFN', 'GNFN'];

$NAMA_BULAN = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];
$BULAN_SINGKAT = [
    1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
    5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
    9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
];

// Master jenis formularium (industrifarmasi)
$master_jenis = [];
if ($q_ind = mysqli_query($koneksi, "SELECT kode_industri, nama_industri FROM industrifarmasi ORDER BY FIELD(kode_industri, 'GFN','NGFN','GNFN','NGNFN','-'), kode_industri ASC")) {
    while ($ri = mysqli_fetch_assoc($q_ind)) {
        $master_jenis[$ri['kode_industri']] = $ri['nama_industri'];
    }
}

function isFornas($kode) {
    return in_array($kode, ['GFN', 'NGFN'], true);
}
function isGenerik($kode) {
    return in_array($kode, ['GFN', 'GNFN'], true);
}
function fmtPct($num, $den) {
    return $den > 0 ? round(($num / $den) * 100, 2) : 0.0;
}

// =========================================================================
// Eksekusi Query Sesuai Mode
// =========================================================================
$periode_rows = [];
$summary = [
    'total' => 0,
    'fornas' => 0,
    'non_fornas' => 0,
    'generik' => 0,
    'non_generik' => 0,
];

// Struktur data mode tahunan
$yearly_matrix = []; // kode_industri => [1..12 => count, 'total' => count, 'nama' => string]
$monthly_totals = []; // 1..12 => ['total'=>0, 'fornas'=>0, 'non_fornas'=>0, 'generik'=>0, 'by_code'=>[]]
for ($m = 1; $m <= 12; $m++) {
    $monthly_totals[$m] = [
        'total' => 0, 'fornas' => 0, 'non_fornas' => 0, 'generik' => 0,
        'GFN' => 0, 'NGFN' => 0, 'GNFN' => 0, 'NGNFN' => 0, 'LAIN' => 0,
    ];
}

$status_sql = ($status_rawat !== 'semua') ? " AND dpo.status = ? " : "";

if ($run_query) {
    if ($mode === 'periode') {
        $sql = "
            SELECT
                d.kode_industri,
                i.nama_industri,
                COUNT(*) AS jumlah
            FROM detail_pemberian_obat dpo
            INNER JOIN databarang d ON dpo.kode_brng = d.kode_brng
            INNER JOIN industrifarmasi i ON d.kode_industri = i.kode_industri
            WHERE dpo.tgl_perawatan BETWEEN ? AND ?
              AND d.kode_kategori = 'OBT'
              $status_sql
            GROUP BY d.kode_industri, i.nama_industri
            ORDER BY FIELD(d.kode_industri, 'GFN','NGFN','GNFN','NGNFN','-'), d.kode_industri ASC
        ";
        $stmt = mysqli_prepare($koneksi, $sql);
        if ($status_rawat !== 'semua') {
            mysqli_stmt_bind_param($stmt, 'sss', $tanggal_awal, $tanggal_akhir, $status_rawat);
        } else {
            mysqli_stmt_bind_param($stmt, 'ss', $tanggal_awal, $tanggal_akhir);
        }
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($res)) {
            $kode = $row['kode_industri'];
            $jml  = (int)$row['jumlah'];
            $periode_rows[] = [
                'kode' => $kode,
                'nama' => $row['nama_industri'],
                'jumlah' => $jml,
                'is_fornas' => isFornas($kode),
                'is_generik' => isGenerik($kode),
            ];
            $summary['total'] += $jml;
            if (isFornas($kode)) $summary['fornas'] += $jml; else $summary['non_fornas'] += $jml;
            if (isGenerik($kode)) $summary['generik'] += $jml; else $summary['non_generik'] += $jml;
        }
        mysqli_stmt_close($stmt);

    } else {
        // Mode Tahunan dengan rincian per bulan (pakai BETWEEN agar memakai indeks tgl_perawatan!)
        $start_y = sprintf('%04d-01-01', $tahun);
        $end_y   = sprintf('%04d-12-31', $tahun);

        $sql = "
            SELECT
                MONTH(dpo.tgl_perawatan) AS bln,
                d.kode_industri,
                i.nama_industri,
                COUNT(*) AS jumlah
            FROM detail_pemberian_obat dpo
            INNER JOIN databarang d ON dpo.kode_brng = d.kode_brng
            INNER JOIN industrifarmasi i ON d.kode_industri = i.kode_industri
            WHERE dpo.tgl_perawatan BETWEEN ? AND ?
              AND d.kode_kategori = 'OBT'
              $status_sql
            GROUP BY MONTH(dpo.tgl_perawatan), d.kode_industri, i.nama_industri
            ORDER BY FIELD(d.kode_industri, 'GFN','NGFN','GNFN','NGNFN','-'), d.kode_industri ASC, bln ASC
        ";
        $stmt = mysqli_prepare($koneksi, $sql);
        if ($status_rawat !== 'semua') {
            mysqli_stmt_bind_param($stmt, 'sss', $start_y, $end_y, $status_rawat);
        } else {
            mysqli_stmt_bind_param($stmt, 'ss', $start_y, $end_y);
        }
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($res)) {
            $bln  = (int)$row['bln'];
            $kode = $row['kode_industri'];
            $nama = $row['nama_industri'];
            $jml  = (int)$row['jumlah'];
            if ($bln < 1 || $bln > 12) continue;

            if (!isset($yearly_matrix[$kode])) {
                $yearly_matrix[$kode] = [
                    'kode' => $kode,
                    'nama' => $nama,
                    'is_fornas' => isFornas($kode),
                    'is_generik' => isGenerik($kode),
                    'months' => array_fill(1, 12, 0),
                    'total' => 0,
                ];
            }
            $yearly_matrix[$kode]['months'][$bln] += $jml;
            $yearly_matrix[$kode]['total'] += $jml;

            $monthly_totals[$bln]['total'] += $jml;
            if (isFornas($kode)) $monthly_totals[$bln]['fornas'] += $jml;
            else $monthly_totals[$bln]['non_fornas'] += $jml;
            if (isGenerik($kode)) $monthly_totals[$bln]['generik'] += $jml;

            if (in_array($kode, ['GFN', 'NGFN', 'GNFN', 'NGNFN'], true)) {
                $monthly_totals[$bln][$kode] += $jml;
            } else {
                $monthly_totals[$bln]['LAIN'] += $jml;
            }

            $summary['total'] += $jml;
            if (isFornas($kode)) $summary['fornas'] += $jml; else $summary['non_fornas'] += $jml;
            if (isGenerik($kode)) $summary['generik'] += $jml; else $summary['non_generik'] += $jml;
        }
        mysqli_stmt_close($stmt);
    }
}

$pct_fornas  = fmtPct($summary['fornas'], $summary['total']);
$pct_nonforn = fmtPct($summary['non_fornas'], $summary['total']);
$pct_generik = fmtPct($summary['generik'], $summary['total']);

// =========================================================================
// Export CSV (Excel-friendly UTF-8 BOM)
// =========================================================================
if ($export_csv) {
    $fname = $mode === 'tahunan'
        ? "laporan_formularium_tahun_{$tahun}_{$status_rawat}.csv"
        : "laporan_formularium_{$tanggal_awal}_sd_{$tanggal_akhir}_{$status_rawat}.csv";
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    if ($mode === 'periode') {
        fputcsv($out, ["Laporan Formularium Periode {$tanggal_awal} s/d {$tanggal_akhir} (Status: {$status_rawat})"]);
        fputcsv($out, ['Kode', 'Jenis Formularium', 'Kategori', 'Jumlah Item', 'Persentase (%)']);
        foreach ($periode_rows as $r) {
            fputcsv($out, [
                $r['kode'],
                $r['nama'],
                $r['is_fornas'] ? 'Fornas' : 'Non-Fornas',
                $r['jumlah'],
                fmtPct($r['jumlah'], $summary['total']) . '%',
            ]);
        }
        fputcsv($out, ['', 'TOTAL FORNAS (GFN + NGFN)', 'Fornas', $summary['fornas'], $pct_fornas . '%']);
        fputcsv($out, ['', 'TOTAL NON-FORNAS', 'Non-Fornas', $summary['non_fornas'], $pct_nonforn . '%']);
        fputcsv($out, ['', 'TOTAL KESELURUHAN', '', $summary['total'], '100%']);
    } else {
        fputcsv($out, ["Laporan Formularium Tahun {$tahun} - Rincian Per Bulan (Status: {$status_rawat})"]);
        fputcsv($out, ['Bulan', 'GFN', 'NGFN', 'Total Fornas', 'GNFN', 'NGNFN', 'Lainnya (-)', 'Total Non-Fornas', 'Total Obat', '% Fornas', '% Generik']);
        for ($m = 1; $m <= 12; $m++) {
            $mt = $monthly_totals[$m];
            fputcsv($out, [
                $NAMA_BULAN[$m],
                $mt['GFN'],
                $mt['NGFN'],
                $mt['fornas'],
                $mt['GNFN'],
                $mt['NGNFN'],
                $mt['LAIN'],
                $mt['non_fornas'],
                $mt['total'],
                fmtPct($mt['fornas'], $mt['total']) . '%',
                fmtPct($mt['generik'], $mt['total']) . '%',
            ]);
        }
        $sum_gfn   = $yearly_matrix['GFN']['total'] ?? 0;
        $sum_ngfn  = $yearly_matrix['NGFN']['total'] ?? 0;
        $sum_gnfn  = $yearly_matrix['GNFN']['total'] ?? 0;
        $sum_ngnfn = $yearly_matrix['NGNFN']['total'] ?? 0;
        $sum_lain  = $summary['total'] - ($sum_gfn + $sum_ngfn + $sum_gnfn + $sum_ngnfn);
        fputcsv($out, [
            "TOTAL {$tahun}",
            $sum_gfn, $sum_ngfn, $summary['fornas'],
            $sum_gnfn, $sum_ngnfn, $sum_lain, $summary['non_fornas'],
            $summary['total'], $pct_fornas . '%', $pct_generik . '%'
        ]);
    }
    fclose($out);
    exit();
}

$qs_base = [
    'mode' => $mode,
    'status_rawat' => $status_rawat,
    'tanggal_awal' => $tanggal_awal,
    'tanggal_akhir' => $tanggal_akhir,
    'tahun' => $tahun,
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Laporan Formularium - <?php echo htmlspecialchars($nama_instansi); ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    :root {
        --primary: #0f766e;
        --primary-dark: #115e59;
        --accent: #7c3aed;
        --bg: #f1f5f9;
        --card: #ffffff;
        --border: #e2e8f0;
        --text: #0f172a;
        --muted: #64748b;
        --success: #15803d;
        --success-bg: #dcfce7;
        --warn: #b45309;
        --warn-bg: #fef3c7;
        --danger: #b91c1c;
        --danger-bg: #fee2e2;
        --info: #1d4ed8;
        --info-bg: #dbeafe;
    }
    * { box-sizing: border-box; }
    body {
        margin: 0;
        font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        background: var(--bg);
        color: var(--text);
        font-size: 14px;
    }
    .topbar {
        background: linear-gradient(135deg, #0f766e 0%, #6d28d9 100%);
        color: #fff;
        padding: 14px 24px;
        display: flex; align-items: center; justify-content: space-between;
        flex-wrap: wrap; gap: 12px;
        box-shadow: 0 2px 10px rgba(15,23,42,0.14);
    }
    .brand { display: flex; align-items: center; gap: 12px; }
    .brand img { height: 42px; width: auto; background: #fff; border-radius: 8px; padding: 3px; }
    .brand h1 { margin: 0; font-size: 18px; font-weight: 700; }
    .brand small { opacity: 0.9; font-size: 12px; display: block; }
    .nav-links { display: flex; gap: 8px; flex-wrap: wrap; }
    .nav-links a {
        color: #fff; text-decoration: none; font-weight: 600; font-size: 13px;
        background: rgba(255,255,255,0.16); padding: 7px 13px; border-radius: 8px;
        display: inline-flex; align-items: center; gap: 6px; transition: 0.15s;
    }
    .nav-links a:hover { background: rgba(255,255,255,0.28); }

    .container { max-width: 1440px; margin: 20px auto 40px; padding: 0 18px; }

    .mode-tabs { display: flex; gap: 8px; margin-bottom: 14px; }
    .mode-tab {
        padding: 10px 18px; border-radius: 10px; text-decoration: none;
        font-weight: 700; font-size: 13px; color: var(--muted);
        background: #fff; border: 1px solid var(--border);
        display: inline-flex; align-items: center; gap: 8px; transition: 0.15s;
    }
    .mode-tab:hover { border-color: var(--primary); color: var(--primary); }
    .mode-tab.active { background: var(--primary); color: #fff; border-color: var(--primary); }

    .card {
        background: var(--card); border: 1px solid var(--border); border-radius: 12px;
        margin-bottom: 18px; box-shadow: 0 1px 4px rgba(0,0,0,0.04); overflow: hidden;
    }
    .card-head {
        padding: 14px 18px; background: #f8fafc; border-bottom: 1px solid var(--border);
        display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;
    }
    .card-head h2 { margin: 0; font-size: 15px; font-weight: 700; display: flex; align-items: center; gap: 8px; }
    .card-body { padding: 16px 18px; }

    .filter-form { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
    .fg { display: flex; flex-direction: column; gap: 4px; min-width: 160px; }
    .fg label { font-size: 12px; font-weight: 600; color: var(--muted); }
    .fg input, .fg select {
        padding: 8px 11px; border: 1px solid #cbd5e1; border-radius: 8px;
        font-size: 13px; background: #fff; color: var(--text);
    }

    .btn {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 8px 15px; border-radius: 8px; font-size: 13px; font-weight: 600;
        border: none; cursor: pointer; text-decoration: none; transition: 0.15s;
    }
    .btn-primary { background: var(--primary); color: #fff; }
    .btn-primary:hover { background: var(--primary-dark); }
    .btn-success { background: #16a34a; color: #fff; }
    .btn-success:hover { background: #15803d; }
    .btn-outline { background: #fff; color: var(--text); border: 1px solid #cbd5e1; }
    .btn-outline:hover { background: #f8fafc; }
    .btn-sm { padding: 6px 12px; font-size: 12px; }

    .kpi-grid {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 14px; margin-bottom: 18px;
    }
    .kpi {
        background: var(--card); border: 1px solid var(--border); border-radius: 12px;
        padding: 15px 18px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    }
    .kpi .lbl { font-size: 11px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: 0.5px; }
    .kpi .num { font-size: 26px; font-weight: 800; margin: 4px 0; }
    .kpi .sub { font-size: 12px; color: var(--muted); }

    .badge {
        display: inline-flex; align-items: center; gap: 4px;
        padding: 3px 9px; border-radius: 999px; font-size: 11px; font-weight: 700;
    }
    .badge-success { background: var(--success-bg); color: var(--success); }
    .badge-danger  { background: var(--danger-bg); color: var(--danger); }
    .badge-info    { background: var(--info-bg); color: var(--info); }
    .badge-warn    { background: var(--warn-bg); color: var(--warn); }
    .badge-muted   { background: #e2e8f0; color: #475569; }

    table.data-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    table.data-table th {
        background: #f1f5f9; color: #1e293b; font-weight: 700; font-size: 12px;
        padding: 10px 10px; border-bottom: 2px solid #cbd5e1; text-align: left; white-space: nowrap;
    }
    table.data-table td {
        padding: 9px 10px; border-bottom: 1px solid var(--border);
    }
    table.data-table tbody tr:hover { background: #f8fafc; }
    .num-col { text-align: right !important; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .row-fornas td { background: #f0fdf4; font-weight: 700; color: #14532d; }
    .row-nonfornas td { background: #fff7ed; font-weight: 700; color: #9a3412; }
    .row-total td { background: #e2e8f0; font-weight: 800; color: #0f172a; border-top: 2px solid #94a3b8; }
    .row-pct td { background: #eff6ff; font-weight: 800; color: #1e3a8a; }

    .bar-bg { width: 120px; height: 8px; background: #e2e8f0; border-radius: 999px; overflow: hidden; display: inline-block; vertical-align: middle; margin-right: 6px; }
    .bar-fill { height: 100%; background: var(--primary); }
    .bar-fill.non { background: #ea580c; }

    /* Visual Chart (Pure CSS - print friendly) */
    .chart-box {
        display: grid; grid-template-columns: repeat(12, 1fr); gap: 8px;
        align-items: end; height: 210px; padding: 24px 8px 6px; position: relative;
        border-bottom: 2px solid #cbd5e1;
    }
    .target-line {
        position: absolute; left: 0; right: 0; bottom: calc(20px + 0.8 * 165px);
        border-top: 2px dashed #dc2626; pointer-events: none; z-index: 2;
    }
    .target-line span {
        position: absolute; right: 6px; top: -18px;
        background: #fee2e2; color: #b91c1c; font-size: 10px; font-weight: 700;
        padding: 1px 6px; border-radius: 4px;
    }
    .chart-col { display: flex; flex-direction: column; align-items: center; height: 100%; justify-content: flex-end; position: relative; z-index: 1; }
    .chart-val { font-size: 11px; font-weight: 700; margin-bottom: 4px; }
    .chart-bar {
        width: 100%; max-width: 44px; border-radius: 6px 6px 0 0;
        transition: height 0.3s; min-height: 2px;
    }
    .chart-bar.ok { background: linear-gradient(180deg, #16a34a, #0f766e); }
    .chart-bar.low { background: linear-gradient(180deg, #f97316, #dc2626); }
    .chart-bar.empty { background: #e2e8f0; }
    .chart-lbl { font-size: 11px; font-weight: 600; color: var(--muted); margin-top: 6px; }

    .print-title { display: none; text-align: center; margin-bottom: 14px; }
    @media print {
        .topbar, .mode-tabs, .filter-card, .no-print { display: none !important; }
        body { background: #fff; font-size: 11px; }
        .container { margin: 0; padding: 0; max-width: 100%; }
        .print-title { display: block; }
        .card { box-shadow: none; border: 1px solid #94a3b8; break-inside: avoid; }
        table.data-table th, table.data-table td { padding: 5px 6px; font-size: 11px; }
    }
</style>
</head>
<body>

<div class="topbar">
    <div class="brand">
        <img src="<?php echo htmlspecialchars($logo_src); ?>" alt="Logo">
        <div>
            <h1>Laporan Penggunaan Formularium</h1>
            <small><?php echo htmlspecialchars($nama_instansi); ?> &bull; Evaluasi Kepatuhan Fornas (Per Periode &amp; Tahunan per Bulan)</small>
        </div>
    </div>
    <div class="nav-links">
        <a href="formulariumbarangmedis.php"><i class="fas fa-sliders"></i> Kontrol Master Formularium</a>
        <a href="farmasi.php"><i class="fas fa-arrow-left"></i> Menu Farmasi</a>
    </div>
</div>

<div class="container">

    <div class="print-title">
        <h2 style="margin:0;"><?php echo htmlspecialchars($nama_instansi); ?></h2>
        <div style="font-weight:700;font-size:15px;">LAPORAN PENGGUNAAN FORMULARIUM OBAT</div>
        <div>
            <?php if ($mode === 'tahunan'): ?>
                Tahun <?php echo $tahun; ?> (Rincian Per Bulan)
            <?php else: ?>
                Periode <?php echo htmlspecialchars($tanggal_awal); ?> s/d <?php echo htmlspecialchars($tanggal_akhir); ?>
            <?php endif; ?>
            &bull; Layanan: <?php echo $status_rawat === 'semua' ? 'Ralan & Ranap' : htmlspecialchars($status_rawat); ?>
        </div>
    </div>

    <!-- Mode Switcher -->
    <div class="mode-tabs">
        <a href="laporanformularium.php?<?php echo htmlspecialchars(http_build_query(array_merge($qs_base, ['mode' => 'periode']))); ?>"
           class="mode-tab <?php echo $mode === 'periode' ? 'active' : ''; ?>">
            <i class="fas fa-calendar-day"></i> Laporan Per Periode (Tanggal)
        </a>
        <a href="laporanformularium.php?<?php echo htmlspecialchars(http_build_query(array_merge($qs_base, ['mode' => 'tahunan']))); ?>"
           class="mode-tab <?php echo $mode === 'tahunan' ? 'active' : ''; ?>">
            <i class="fas fa-calendar-alt"></i> Laporan Per Tahun (Rincian Per Bulan)
        </a>
    </div>

    <!-- Filter Card -->
    <div class="card filter-card">
        <div class="card-body">
            <form method="GET" action="laporanformularium.php" class="filter-form">
                <input type="hidden" name="mode" value="<?php echo htmlspecialchars($mode); ?>">

                <?php if ($mode === 'periode'): ?>
                    <div class="fg">
                        <label>Tanggal Awal</label>
                        <input type="date" name="tanggal_awal" required value="<?php echo htmlspecialchars($tanggal_awal); ?>">
                    </div>
                    <div class="fg">
                        <label>Tanggal Akhir</label>
                        <input type="date" name="tanggal_akhir" required value="<?php echo htmlspecialchars($tanggal_akhir); ?>">
                    </div>
                <?php else: ?>
                    <div class="fg">
                        <label>Pilih Tahun</label>
                        <select name="tahun">
                            <?php for ($y = $cur_year; $y >= 2016; $y--): ?>
                                <option value="<?php echo $y; ?>" <?php echo $tahun === $y ? 'selected' : ''; ?>>Tahun <?php echo $y; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                <?php endif; ?>

                <div class="fg">
                    <label>Jenis Layanan</label>
                    <select name="status_rawat">
                        <option value="semua" <?php echo $status_rawat === 'semua' ? 'selected' : ''; ?>>Semua (Ralan &amp; Ranap)</option>
                        <option value="Ralan" <?php echo $status_rawat === 'Ralan' ? 'selected' : ''; ?>>Rawat Jalan (Ralan)</option>
                        <option value="Ranap" <?php echo $status_rawat === 'Ranap' ? 'selected' : ''; ?>>Rawat Inap (Ranap)</option>
                    </select>
                </div>

                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Tampilkan</button>
                    <a href="laporanformularium.php?<?php echo htmlspecialchars(http_build_query(array_merge($qs_base, ['export' => 'csv']))); ?>" class="btn btn-success">
                        <i class="fas fa-file-excel"></i> Export Excel (CSV)
                    </a>
                    <button type="button" class="btn btn-outline" onclick="window.print()"><i class="fas fa-print"></i> Cetak</button>
                </div>
            </form>
        </div>
    </div>

    <!-- KPI Cards -->
    <div class="kpi-grid">
        <div class="kpi">
            <div class="lbl">Total Item Pemberian Obat</div>
            <div class="num"><?php echo number_format($summary['total'], 0, ',', '.'); ?></div>
            <div class="sub">
                <?php echo $mode === 'tahunan' ? "Tahun $tahun" : "$tanggal_awal s/d $tanggal_akhir"; ?>
                &bull; <?php echo $status_rawat === 'semua' ? 'Ralan & Ranap' : $status_rawat; ?>
            </div>
        </div>
        <div class="kpi">
            <div class="lbl">Kepatuhan Fornas (GFN + NGFN)</div>
            <div class="num" style="color:<?php echo $pct_fornas >= $TARGET_FORNAS ? 'var(--success)' : 'var(--danger)'; ?>;">
                <?php echo number_format($pct_fornas, 2, ',', '.'); ?>%
            </div>
            <div class="sub">
                <strong><?php echo number_format($summary['fornas'], 0, ',', '.'); ?></strong> item &bull;
                <?php if ($summary['total'] === 0): ?>
                    <span class="badge badge-muted">Belum ada data</span>
                <?php elseif ($pct_fornas >= $TARGET_FORNAS): ?>
                    <span class="badge badge-success"><i class="fas fa-check"></i> Memenuhi Target &ge; <?php echo $TARGET_FORNAS; ?>%</span>
                <?php else: ?>
                    <span class="badge badge-danger"><i class="fas fa-times"></i> Di Bawah Target <?php echo $TARGET_FORNAS; ?>%</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="kpi">
            <div class="lbl">Non-Fornas (GNFN + NGNFN + Lainnya)</div>
            <div class="num" style="color:#c2410c;"><?php echo number_format($pct_nonforn, 2, ',', '.'); ?>%</div>
            <div class="sub"><strong><?php echo number_format($summary['non_fornas'], 0, ',', '.'); ?></strong> item obat di luar Fornas</div>
        </div>
        <div class="kpi">
            <div class="lbl">Penggunaan Obat Generik (GFN + GNFN)</div>
            <div class="num" style="color:var(--info);"><?php echo number_format($pct_generik, 2, ',', '.'); ?>%</div>
            <div class="sub"><strong><?php echo number_format($summary['generik'], 0, ',', '.'); ?></strong> item obat generik</div>
        </div>
    </div>

    <?php if ($mode === 'periode'): ?>
        <!-- =============================================================== -->
        <!-- MODE 1: LAPORAN PER PERIODE                                     -->
        <!-- =============================================================== -->
        <div class="card">
            <div class="card-head">
                <h2><i class="fas fa-table" style="color:var(--primary);"></i> Rekap Penggunaan Formularium Periode <?php echo htmlspecialchars($tanggal_awal); ?> s/d <?php echo htmlspecialchars($tanggal_akhir); ?></h2>
                <span class="badge badge-info">Kategori: Obat (OBT)</span>
            </div>
            <div style="overflow-x:auto;">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Kode</th>
                            <th>Jenis Formularium</th>
                            <th>Kelompok</th>
                            <th class="num-col">Jumlah Item</th>
                            <th style="width:220px;">Proporsi (%)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($periode_rows)): ?>
                            <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:28px;">Tidak ada data pemberian obat pada periode ini.</td></tr>
                        <?php else: ?>
                            <?php foreach ($periode_rows as $r):
                                $p = fmtPct($r['jumlah'], $summary['total']);
                            ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($r['kode']); ?></strong></td>
                                <td><?php echo htmlspecialchars($r['nama']); ?></td>
                                <td>
                                    <?php if ($r['is_fornas']): ?>
                                        <span class="badge badge-success">Fornas</span>
                                    <?php else: ?>
                                        <span class="badge badge-warn">Non-Fornas</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num-col"><strong><?php echo number_format($r['jumlah'], 0, ',', '.'); ?></strong></td>
                                <td>
                                    <div class="bar-bg"><div class="bar-fill <?php echo $r['is_fornas'] ? '' : 'non'; ?>" style="width:<?php echo min(100, $p); ?>%;"></div></div>
                                    <strong><?php echo number_format($p, 2, ',', '.'); ?>%</strong>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="row-fornas">
                                <td colspan="3">TOTAL FORNAS (GFN + NGFN)</td>
                                <td class="num-col"><?php echo number_format($summary['fornas'], 0, ',', '.'); ?></td>
                                <td><?php echo number_format($pct_fornas, 2, ',', '.'); ?>%</td>
                            </tr>
                            <tr class="row-nonfornas">
                                <td colspan="3">TOTAL NON-FORNAS (GNFN + NGNFN + Lainnya)</td>
                                <td class="num-col"><?php echo number_format($summary['non_fornas'], 0, ',', '.'); ?></td>
                                <td><?php echo number_format($pct_nonforn, 2, ',', '.'); ?>%</td>
                            </tr>
                            <tr class="row-total">
                                <td colspan="3">TOTAL KESELURUHAN</td>
                                <td class="num-col"><?php echo number_format($summary['total'], 0, ',', '.'); ?></td>
                                <td>100,00%</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php else: ?>
        <!-- =============================================================== -->
        <!-- MODE 2: LAPORAN PER TAHUN DENGAN RINCIAN PER BULAN              -->
        <!-- =============================================================== -->

        <!-- Grafik Tren Bulanan % Fornas -->
        <div class="card">
            <div class="card-head">
                <h2><i class="fas fa-chart-column" style="color:var(--primary);"></i> Tren Bulanan Kepatuhan Fornas (%) — Tahun <?php echo $tahun; ?></h2>
                <span class="badge badge-muted">Garis Merah = Target INM <?php echo $TARGET_FORNAS; ?>%</span>
            </div>
            <div class="card-body">
                <div class="chart-box">
                    <div class="target-line"><span>Target <?php echo $TARGET_FORNAS; ?>%</span></div>
                    <?php for ($m = 1; $m <= 12; $m++):
                        $mt = $monthly_totals[$m];
                        $pm = fmtPct($mt['fornas'], $mt['total']);
                        $barH = $mt['total'] > 0 ? max(4, round(($pm / 100) * 165)) : 4;
                        $cls = $mt['total'] === 0 ? 'empty' : ($pm >= $TARGET_FORNAS ? 'ok' : 'low');
                    ?>
                        <div class="chart-col" title="<?php echo $NAMA_BULAN[$m] . ': ' . number_format($pm, 2, ',', '.') . '% (' . number_format($mt['fornas'], 0, ',', '.') . '/' . number_format($mt['total'], 0, ',', '.') . ')'; ?>">
                            <div class="chart-val" style="color:<?php echo $mt['total'] === 0 ? '#94a3b8' : ($pm >= $TARGET_FORNAS ? 'var(--success)' : 'var(--danger)'); ?>;">
                                <?php echo $mt['total'] > 0 ? number_format($pm, 1, ',', '.') . '%' : '-'; ?>
                            </div>
                            <div class="chart-bar <?php echo $cls; ?>" style="height:<?php echo $barH; ?>px;"></div>
                            <div class="chart-lbl"><?php echo $BULAN_SINGKAT[$m]; ?></div>
                        </div>
                    <?php endfor; ?>
                </div>
            </div>
        </div>

        <!-- Tabel 1: Matriks Jenis Formularium x Bulan (Jan - Des) -->
        <div class="card">
            <div class="card-head">
                <h2><i class="fas fa-table-cells" style="color:var(--primary);"></i> Matriks Jenis Formularium per Bulan — Tahun <?php echo $tahun; ?></h2>
                <span class="badge badge-info">Satuan: Jumlah Item Pemberian Obat</span>
            </div>
            <div style="overflow-x:auto;">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Kode</th>
                            <th>Jenis Formularium</th>
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                                <th class="num-col"><?php echo $BULAN_SINGKAT[$m]; ?></th>
                            <?php endfor; ?>
                            <th class="num-col">Total <?php echo $tahun; ?></th>
                            <th class="num-col">%</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($yearly_matrix)): ?>
                            <tr><td colspan="16" style="text-align:center;color:var(--muted);padding:28px;">Tidak ada data pemberian obat pada tahun <?php echo $tahun; ?>.</td></tr>
                        <?php else: ?>
                            <?php foreach ($yearly_matrix as $kode => $yr): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($kode); ?></strong></td>
                                <td style="white-space:nowrap;"><?php echo htmlspecialchars($yr['nama']); ?></td>
                                <?php for ($m = 1; $m <= 12; $m++): ?>
                                    <td class="num-col"><?php echo $yr['months'][$m] > 0 ? number_format($yr['months'][$m], 0, ',', '.') : '<span style="color:#cbd5e1;">0</span>'; ?></td>
                                <?php endfor; ?>
                                <td class="num-col"><strong><?php echo number_format($yr['total'], 0, ',', '.'); ?></strong></td>
                                <td class="num-col"><strong><?php echo number_format(fmtPct($yr['total'], $summary['total']), 2, ',', '.'); ?>%</strong></td>
                            </tr>
                            <?php endforeach; ?>

                            <tr class="row-fornas">
                                <td colspan="2">TOTAL FORNAS (GFN + NGFN)</td>
                                <?php for ($m = 1; $m <= 12; $m++): ?>
                                    <td class="num-col"><?php echo number_format($monthly_totals[$m]['fornas'], 0, ',', '.'); ?></td>
                                <?php endfor; ?>
                                <td class="num-col"><?php echo number_format($summary['fornas'], 0, ',', '.'); ?></td>
                                <td class="num-col"><?php echo number_format($pct_fornas, 2, ',', '.'); ?>%</td>
                            </tr>
                            <tr class="row-nonfornas">
                                <td colspan="2">TOTAL NON-FORNAS</td>
                                <?php for ($m = 1; $m <= 12; $m++): ?>
                                    <td class="num-col"><?php echo number_format($monthly_totals[$m]['non_fornas'], 0, ',', '.'); ?></td>
                                <?php endfor; ?>
                                <td class="num-col"><?php echo number_format($summary['non_fornas'], 0, ',', '.'); ?></td>
                                <td class="num-col"><?php echo number_format($pct_nonforn, 2, ',', '.'); ?>%</td>
                            </tr>
                            <tr class="row-total">
                                <td colspan="2">TOTAL KESELURUHAN</td>
                                <?php for ($m = 1; $m <= 12; $m++): ?>
                                    <td class="num-col"><?php echo number_format($monthly_totals[$m]['total'], 0, ',', '.'); ?></td>
                                <?php endfor; ?>
                                <td class="num-col"><?php echo number_format($summary['total'], 0, ',', '.'); ?></td>
                                <td class="num-col">100%</td>
                            </tr>
                            <tr class="row-pct">
                                <td colspan="2">% KEPATUHAN FORNAS (Target &ge; <?php echo $TARGET_FORNAS; ?>%)</td>
                                <?php for ($m = 1; $m <= 12; $m++):
                                    $mt = $monthly_totals[$m];
                                    $pm = fmtPct($mt['fornas'], $mt['total']);
                                    $clr = $mt['total'] === 0 ? '#94a3b8' : ($pm >= $TARGET_FORNAS ? '#15803d' : '#b91c1c');
                                ?>
                                    <td class="num-col" style="color:<?php echo $clr; ?>;">
                                        <?php echo $mt['total'] > 0 ? number_format($pm, 1, ',', '.') . '%' : '-'; ?>
                                    </td>
                                <?php endfor; ?>
                                <td class="num-col" style="color:<?php echo $pct_fornas >= $TARGET_FORNAS ? '#15803d' : '#b91c1c'; ?>;">
                                    <?php echo number_format($pct_fornas, 2, ',', '.'); ?>%
                                </td>
                                <td class="num-col">-</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Tabel 2: Rincian Bulanan Vertikal (Januari - Desember) -->
        <div class="card">
            <div class="card-head">
                <h2><i class="fas fa-list-ol" style="color:var(--primary);"></i> Rincian Bulanan Tahun <?php echo $tahun; ?> (Januari – Desember)</h2>
            </div>
            <div style="overflow-x:auto;">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Bulan</th>
                            <th class="num-col">GFN</th>
                            <th class="num-col">NGFN</th>
                            <th class="num-col">Total Fornas</th>
                            <th class="num-col">GNFN</th>
                            <th class="num-col">NGNFN</th>
                            <th class="num-col">Lainnya (-)</th>
                            <th class="num-col">Total Non-Fornas</th>
                            <th class="num-col">Total Obat</th>
                            <th class="num-col">% Fornas</th>
                            <th class="num-col">% Generik</th>
                            <th style="text-align:center;">Status Target</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php for ($m = 1; $m <= 12; $m++):
                            $mt = $monthly_totals[$m];
                            $pm = fmtPct($mt['fornas'], $mt['total']);
                            $pg = fmtPct($mt['generik'], $mt['total']);
                        ?>
                        <tr>
                            <td><strong><?php echo $NAMA_BULAN[$m]; ?></strong></td>
                            <td class="num-col"><?php echo number_format($mt['GFN'], 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($mt['NGFN'], 0, ',', '.'); ?></td>
                            <td class="num-col" style="font-weight:700;color:var(--success);"><?php echo number_format($mt['fornas'], 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($mt['GNFN'], 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($mt['NGNFN'], 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($mt['LAIN'], 0, ',', '.'); ?></td>
                            <td class="num-col" style="font-weight:700;color:#c2410c;"><?php echo number_format($mt['non_fornas'], 0, ',', '.'); ?></td>
                            <td class="num-col"><strong><?php echo number_format($mt['total'], 0, ',', '.'); ?></strong></td>
                            <td class="num-col"><strong><?php echo $mt['total'] > 0 ? number_format($pm, 2, ',', '.') . '%' : '-'; ?></strong></td>
                            <td class="num-col"><?php echo $mt['total'] > 0 ? number_format($pg, 2, ',', '.') . '%' : '-'; ?></td>
                            <td style="text-align:center;">
                                <?php if ($mt['total'] === 0): ?>
                                    <span class="badge badge-muted">-</span>
                                <?php elseif ($pm >= $TARGET_FORNAS): ?>
                                    <span class="badge badge-success"><i class="fas fa-check"></i> Tercapai</span>
                                <?php else: ?>
                                    <span class="badge badge-danger"><i class="fas fa-times"></i> Belum</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endfor; ?>
                        <?php
                            $sum_gfn   = $yearly_matrix['GFN']['total'] ?? 0;
                            $sum_ngfn  = $yearly_matrix['NGFN']['total'] ?? 0;
                            $sum_gnfn  = $yearly_matrix['GNFN']['total'] ?? 0;
                            $sum_ngnfn = $yearly_matrix['NGNFN']['total'] ?? 0;
                            $sum_lain  = $summary['total'] - ($sum_gfn + $sum_ngfn + $sum_gnfn + $sum_ngnfn);
                        ?>
                        <tr class="row-total">
                            <td>TOTAL <?php echo $tahun; ?></td>
                            <td class="num-col"><?php echo number_format($sum_gfn, 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($sum_ngfn, 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($summary['fornas'], 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($sum_gnfn, 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($sum_ngnfn, 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($sum_lain, 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($summary['non_fornas'], 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($summary['total'], 0, ',', '.'); ?></td>
                            <td class="num-col"><?php echo number_format($pct_fornas, 2, ',', '.'); ?>%</td>
                            <td class="num-col"><?php echo number_format($pct_generik, 2, ',', '.'); ?>%</td>
                            <td style="text-align:center;">
                                <?php if ($summary['total'] > 0 && $pct_fornas >= $TARGET_FORNAS): ?>
                                    <span class="badge badge-success">Tercapai</span>
                                <?php elseif ($summary['total'] > 0): ?>
                                    <span class="badge badge-danger">Belum</span>
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

</div>
</body>
</html>
<?php mysqli_close($koneksi); ?>
