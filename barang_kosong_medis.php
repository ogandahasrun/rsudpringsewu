<?php
include 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// =========================================================================
// AJAX: CARI BARANG MEDIS (AUTOCOMPLETE FORM INPUT)
// =========================================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'cari_barang') {
    header('Content-Type: application/json; charset=utf-8');
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    if (mb_strlen($q, 'UTF-8') < 2) {
        echo json_encode([]);
        mysqli_close($koneksi);
        exit;
    }

    $like = '%' . $q . '%';
    $prefix = $q . '%';
    $sql_s = "SELECT
                d.kode_brng,
                d.nama_brng,
                d.kode_sat,
                d.status,
                COALESCE((SELECT SUM(gb1.stok) FROM gudangbarang gb1 WHERE gb1.kode_brng = d.kode_brng AND gb1.kd_bangsal = 'GO'), 0) AS stok_go,
                COALESCE((SELECT SUM(gb2.stok) FROM gudangbarang gb2 WHERE gb2.kode_brng = d.kode_brng), 0) AS stok_total
              FROM databarang d
              WHERE d.kode_brng LIKE ? OR d.nama_brng LIKE ?
              ORDER BY
                (CASE WHEN d.status = '1' THEN 0 ELSE 1 END),
                (CASE WHEN d.nama_brng LIKE ? THEN 0 WHEN d.kode_brng LIKE ? THEN 1 ELSE 2 END),
                d.nama_brng ASC
              LIMIT 20";
    $items = [];
    $st = mysqli_prepare($koneksi, $sql_s);
    if ($st) {
        mysqli_stmt_bind_param($st, 'ssss', $like, $like, $prefix, $prefix);
        mysqli_stmt_execute($st);
        $rs = mysqli_stmt_get_result($st);
        if ($rs) {
            while ($row = mysqli_fetch_assoc($rs)) {
                $items[] = [
                    'kode_brng' => $row['kode_brng'],
                    'nama_brng' => $row['nama_brng'],
                    'kode_sat' => $row['kode_sat'],
                    'status' => $row['status'],
                    'stok_go' => (float)$row['stok_go'],
                    'stok_total' => (float)$row['stok_total']
                ];
            }
        }
        mysqli_stmt_close($st);
    }
    echo json_encode($items);
    mysqli_close($koneksi);
    exit;
}

// =========================================================================
// HANDLE FORM POST: SIMPAN & HAPUS DATA BARANG KOSONG
// =========================================================================
$flash_msg = '';
$flash_type = 'success';
$post_saved_date = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $act = $_POST['action'];

    if ($act === 'simpan_kosong') {
        $tgl_input = isset($_POST['tanggal']) ? trim($_POST['tanggal']) : '';
        $kode_list = isset($_POST['kode_brng']) && is_array($_POST['kode_brng']) ? $_POST['kode_brng'] : [];

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_input)) {
            $flash_msg = '❌ Format tanggal tidak valid.';
            $flash_type = 'error';
        } elseif (empty($kode_list)) {
            $flash_msg = '⚠️ Silakan pilih minimal satu obat/barang terlebih dahulu.';
            $flash_type = 'error';
        } else {
            $inserted = 0;
            $skipped = 0;
            $stmt_ins = mysqli_prepare($koneksi, "INSERT IGNORE INTO barang_kosong_medis (tanggal, kode_brng) VALUES (?, ?)");
            if ($stmt_ins) {
                foreach (array_unique($kode_list) as $kb) {
                    $kb = trim((string)$kb);
                    if ($kb === '') continue;
                    mysqli_stmt_bind_param($stmt_ins, 'ss', $tgl_input, $kb);
                    if (mysqli_stmt_execute($stmt_ins)) {
                        if (mysqli_stmt_affected_rows($stmt_ins) > 0) {
                            $inserted++;
                        } else {
                            $skipped++;
                        }
                    }
                }
                mysqli_stmt_close($stmt_ins);

                $post_saved_date = $tgl_input;
                if ($inserted > 0) {
                    $flash_msg = "✅ Berhasil menyimpan {$inserted} data barang kosong untuk tanggal {$tgl_input}" . ($skipped > 0 ? " ({$skipped} sudah tercatat sebelumnya)." : '.');
                    $flash_type = 'success';
                } elseif ($skipped > 0) {
                    $flash_msg = "ℹ️ Semua barang yang dipilih ({$skipped} item) sudah tercatat kosong pada tanggal {$tgl_input}.";
                    $flash_type = 'info';
                } else {
                    $flash_msg = '❌ Gagal menyimpan data barang kosong.';
                    $flash_type = 'error';
                }
            } else {
                $flash_msg = '❌ Gagal menyiapkan query simpan: ' . mysqli_error($koneksi);
                $flash_type = 'error';
            }
        }
    } elseif ($act === 'hapus_kosong') {
        $tgl_del = isset($_POST['tanggal']) ? trim($_POST['tanggal']) : '';
        $kb_del = isset($_POST['kode_brng']) ? trim($_POST['kode_brng']) : '';
        if ($tgl_del !== '' && $kb_del !== '') {
            $stmt_del = mysqli_prepare($koneksi, "DELETE FROM barang_kosong_medis WHERE tanggal = ? AND kode_brng = ? LIMIT 1");
            if ($stmt_del) {
                mysqli_stmt_bind_param($stmt_del, 'ss', $tgl_del, $kb_del);
                mysqli_stmt_execute($stmt_del);
                $aff = mysqli_stmt_affected_rows($stmt_del);
                mysqli_stmt_close($stmt_del);
                if ($aff > 0) {
                    $flash_msg = "✅ Data barang kosong ({$kb_del} pada {$tgl_del}) berhasil dihapus.";
                    $flash_type = 'success';
                } else {
                    $flash_msg = '⚠️ Data tidak ditemukan atau sudah terhapus.';
                    $flash_type = 'error';
                }
            }
        }
    }
}

// Ambil nama instansi
$nama_instansi = 'RSUD PRINGSEWU';
$q_inst = mysqli_query($koneksi, "SELECT nama_instansi FROM setting LIMIT 1");
if ($q_inst && $r_inst = mysqli_fetch_assoc($q_inst)) {
    $nama_instansi = $r_inst['nama_instansi'];
}

$nama_bulan = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

// Daftar tahun dari barang_kosong_medis
$tahun_list = [];
$q_thn = mysqli_query($koneksi, "SELECT DISTINCT YEAR(tanggal) AS thn FROM barang_kosong_medis ORDER BY thn DESC");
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

// Daftar kategori & jenis untuk filter
$kategori_list = [];
$q_kat = mysqli_query($koneksi, "SELECT kode, nama FROM kategori_barang WHERE nama IS NOT NULL AND nama != '' AND nama != '-' ORDER BY nama ASC");
if ($q_kat) {
    while ($rk = mysqli_fetch_assoc($q_kat)) {
        $kategori_list[] = $rk;
    }
}

$jenis_list = [];
$q_jns = mysqli_query($koneksi, "SELECT kdjns, nama FROM jenis WHERE nama IS NOT NULL AND nama != '' AND nama != '-' ORDER BY nama ASC");
if ($q_jns) {
    while ($rj = mysqli_fetch_assoc($q_jns)) {
        $jenis_list[] = $rj;
    }
}

// Parameter filter
$mode = (isset($_GET['mode']) && $_GET['mode'] === 'tahunan') ? 'tahunan' : 'bulanan';
$tahun = isset($_GET['tahun']) && (int)$_GET['tahun'] > 2000 ? (int)$_GET['tahun'] : $tahun_sekarang;
$bulan = isset($_GET['bulan']) && (int)$_GET['bulan'] >= 1 && (int)$_GET['bulan'] <= 12 ? (int)$_GET['bulan'] : (int)date('n');
if ($post_saved_date !== '') {
    $tahun = (int)substr($post_saved_date, 0, 4);
    $bulan = (int)substr($post_saved_date, 5, 2);
}
$filter_kategori = isset($_GET['kategori']) ? trim($_GET['kategori']) : '';
$filter_jenis = isset($_GET['jenis']) ? trim($_GET['jenis']) : '';
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';

// Bangun WHERE query
$where = ["YEAR(bkm.tanggal) = ?"];
$params = [$tahun];
$types = 'i';

if ($mode === 'bulanan') {
    $where[] = "MONTH(bkm.tanggal) = ?";
    $params[] = $bulan;
    $types .= 'i';
}

if ($filter_kategori !== '') {
    $where[] = "d.kode_kategori = ?";
    $params[] = $filter_kategori;
    $types .= 's';
}

if ($filter_jenis !== '') {
    $where[] = "d.kdjns = ?";
    $params[] = $filter_jenis;
    $types .= 's';
}

if ($keyword !== '') {
    $kw = '%' . $keyword . '%';
    $where[] = "(bkm.kode_brng LIKE ? OR d.nama_brng LIKE ? OR ind.nama_industri LIKE ?)";
    array_push($params, $kw, $kw, $kw);
    $types .= 'sss';
}

$sql = "SELECT
            bkm.tanggal,
            bkm.kode_brng,
            d.nama_brng,
            d.kode_sat,
            COALESCE(k.nama, '-') AS nm_kategori,
            COALESCE(j.nama, '-') AS nm_jenis,
            COALESCE(g.nama, '-') AS nm_golongan,
            COALESCE(ind.nama_industri, '-') AS nama_industri,
            COALESCE((SELECT SUM(gb1.stok) FROM gudangbarang gb1 WHERE gb1.kode_brng = bkm.kode_brng AND gb1.kd_bangsal = 'GO'), 0) AS stok_go,
            COALESCE((SELECT SUM(gb2.stok) FROM gudangbarang gb2 WHERE gb2.kode_brng = bkm.kode_brng), 0) AS stok_total
        FROM barang_kosong_medis bkm
        INNER JOIN databarang d ON bkm.kode_brng = d.kode_brng
        LEFT JOIN kategori_barang k ON d.kode_kategori = k.kode
        LEFT JOIN jenis j ON d.kdjns = j.kdjns
        LEFT JOIN golongan_barang g ON d.kode_golongan = g.kode
        LEFT JOIN industrifarmasi ind ON d.kode_industri = ind.kode_industri
        WHERE " . implode(' AND ', $where) . "
        ORDER BY bkm.tanggal DESC, d.nama_brng ASC";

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

// Hitung statistik & rekapitulasi
$total_kejadian = count($rows);
$unique_items = [];
$unique_dates = [];
$item_freq = [];

// Rekap bulanan 1..12 (untuk mode tahunan)
$rekap_bulanan = [];
for ($m = 1; $m <= 12; $m++) {
    $rekap_bulanan[$m] = [
        'kejadian' => 0,
        'items' => [],
        'dates' => []
    ];
}

foreach ($rows as $r) {
    $kb = $r['kode_brng'];
    $tgl = $r['tanggal'];
    $unique_items[$kb] = (float)$r['stok_total'];
    $unique_dates[$tgl] = true;

    if (!isset($item_freq[$kb])) {
        $item_freq[$kb] = [
            'kode_brng' => $kb,
            'nama_brng' => $r['nama_brng'],
            'kode_sat' => $r['kode_sat'],
            'nm_kategori' => $r['nm_kategori'],
            'nm_jenis' => $r['nm_jenis'],
            'nama_industri' => $r['nama_industri'],
            'stok_go' => (float)$r['stok_go'],
            'stok_total' => (float)$r['stok_total'],
            'frekuensi' => 0,
            'tgl_terakhir' => $tgl
        ];
    }
    $item_freq[$kb]['frekuensi']++;
    if ($tgl > $item_freq[$kb]['tgl_terakhir']) {
        $item_freq[$kb]['tgl_terakhir'] = $tgl;
    }

    $m_num = (int)date('n', strtotime($tgl));
    if (isset($rekap_bulanan[$m_num])) {
        $rekap_bulanan[$m_num]['kejadian']++;
        $rekap_bulanan[$m_num]['items'][$kb] = true;
        $rekap_bulanan[$m_num]['dates'][$tgl] = true;
    }
}

usort($item_freq, function($a, $b) {
    if ($b['frekuensi'] !== $a['frekuensi']) {
        return $b['frekuensi'] - $a['frekuensi'];
    }
    return strcmp($a['nama_brng'], $b['nama_brng']);
});

$total_item_unik = count($unique_items);
$total_hari_kosong = count($unique_dates);
$masih_kosong_count = 0;
foreach ($unique_items as $st) {
    if ($st <= 0) $masih_kosong_count++;
}

$periode_label = ($mode === 'bulanan')
    ? $nama_bulan[$bulan] . ' ' . $tahun
    : 'Tahun ' . $tahun . ' (Januari - Desember)';

// Export Excel (.xls)
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    $filename = 'Laporan_Barang_Kosong_Medis_' . ($mode === 'bulanan' ? sprintf('%04d_%02d', $tahun, $bulan) : $tahun) . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    echo '<html><head><meta charset="UTF-8"><style>table{border-collapse:collapse;} th,td{border:1px solid #000;padding:6px;font-family:Arial;font-size:11px;} th{background:#d9edf7;}</style></head><body>';
    echo '<h3>LAPORAN BARANG FARMASI KOSONG (' . htmlspecialchars($nama_instansi) . ')</h3>';
    echo '<p>Periode: ' . htmlspecialchars($periode_label) . '</p>';

    if ($mode === 'tahunan') {
        echo '<h4>Rekapitulasi Bulanan Tahun ' . $tahun . '</h4>';
        echo '<table><thead><tr><th>Bulan</th><th>Jumlah Kejadian Kosong</th><th>Item Barang Unik</th><th>Jumlah Hari Tercatat</th></tr></thead><tbody>';
        for ($m = 1; $m <= 12; $m++) {
            echo '<tr><td>' . $nama_bulan[$m] . '</td><td>' . $rekap_bulanan[$m]['kejadian'] . '</td><td>' . count($rekap_bulanan[$m]['items']) . '</td><td>' . count($rekap_bulanan[$m]['dates']) . '</td></tr>';
        }
        echo '<tr><th>TOTAL</th><th>' . $total_kejadian . '</th><th>' . $total_item_unik . '</th><th>' . $total_hari_kosong . '</th></tr>';
        echo '</tbody></table><br>';
    }

    echo '<h4>Detail Laporan Barang Kosong</h4>';
    echo '<table><thead><tr><th>No</th><th>Tanggal</th><th>Kode Barang</th><th>Nama Barang</th><th>Satuan</th><th>Kategori</th><th>Jenis</th><th>Industri / Keterangan</th><th>Stok GO Saat Ini</th><th>Total Stok RS Saat Ini</th><th>Status Saat Ini</th></tr></thead><tbody>';
    $no = 1;
    foreach ($rows as $r) {
        $st_label = ((float)$r['stok_total'] <= 0) ? 'Masih Kosong' : 'Sudah Terisi';
        echo '<tr>'
            . '<td>' . $no++ . '</td>'
            . '<td>' . htmlspecialchars($r['tanggal']) . '</td>'
            . '<td>' . htmlspecialchars($r['kode_brng']) . '</td>'
            . '<td>' . htmlspecialchars($r['nama_brng']) . '</td>'
            . '<td>' . htmlspecialchars($r['kode_sat']) . '</td>'
            . '<td>' . htmlspecialchars($r['nm_kategori']) . '</td>'
            . '<td>' . htmlspecialchars($r['nm_jenis']) . '</td>'
            . '<td>' . htmlspecialchars($r['nama_industri']) . '</td>'
            . '<td>' . number_format((float)$r['stok_go'], 0, ',', '.') . '</td>'
            . '<td>' . number_format((float)$r['stok_total'], 0, ',', '.') . '</td>'
            . '<td>' . $st_label . '</td>'
            . '</tr>';
    }
    echo '</tbody></table></body></html>';
    mysqli_close($koneksi);
    exit;
}

$export_params = http_build_query([
    'mode' => $mode,
    'tahun' => $tahun,
    'bulan' => $bulan,
    'kategori' => $filter_kategori,
    'jenis' => $filter_jenis,
    'keyword' => $keyword,
    'export' => 'excel'
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Barang Kosong Medis - <?= htmlspecialchars($nama_instansi) ?></title>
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
            max-width: 1480px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.22);
            overflow: hidden;
        }
        .header {
            background: linear-gradient(45deg, #b91c1c, #dc2626);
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

        /* Mode Tabs */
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
            background: #dc2626;
            color: white;
            border-color: #dc2626;
            box-shadow: 0 3px 10px rgba(220, 38, 38, 0.3);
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
            border-color: #dc2626;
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
        .btn-primary { background: #dc2626; color: white; }
        .btn-secondary { background: #64748b; color: white; }
        .btn-info { background: #0284c7; color: white; }
        .btn-excel { background: #15803d; color: white; }
        .btn-print { background: #334155; color: white; }

        /* Stats Cards */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 12px;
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
        .stat-total { background: linear-gradient(45deg, #dc2626, #b91c1c); }
        .stat-unik { background: linear-gradient(45deg, #d97706, #b45309); }
        .stat-hari { background: linear-gradient(45deg, #0284c7, #0369a1); }
        .stat-now { background: linear-gradient(45deg, #059669, #047857); }
        .stat-now.alert { background: linear-gradient(45deg, #7f1d1d, #991b1b); }
        .stat-label { font-size: 12px; opacity: 0.92; }
        .stat-value { font-size: 26px; font-weight: 800; margin-top: 2px; }
        .stat-sub { font-size: 11px; opacity: 0.85; }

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
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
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
        table { width: 100%; border-collapse: collapse; font-size: 12.8px; }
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
            vertical-align: middle;
        }
        tbody tr:nth-child(even) { background: #f8fafc; }
        tbody tr:hover { background: #fef2f2; }
        tfoot th {
            background: #f1f5f9;
            color: #0f172a;
            font-weight: 800;
        }
        .num { text-align: center; font-weight: 700; }
        .num-right { text-align: right; font-weight: 700; }
        .no-data {
            text-align: center;
            padding: 36px 20px;
            color: #64748b;
            font-style: italic;
        }

        /* Badges */
        .badge {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 6px;
            font-size: 11.5px;
            font-weight: 700;
            white-space: nowrap;
        }
        .badge-empty { background: #fee2e2; color: #b91c1c; }
        .badge-ok { background: #dcfce7; color: #166534; }
        .badge-freq { background: #fef3c7; color: #b45309; }

        .link-bulan {
            color: #0284c7;
            font-weight: 700;
            text-decoration: none;
        }
        .link-bulan:hover { text-decoration: underline; }

        /* Flash Alert */
        .flash-alert {
            padding: 13px 16px;
            border-radius: 10px;
            margin-bottom: 18px;
            font-size: 13.5px;
            font-weight: 600;
        }
        .flash-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .flash-error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .flash-info { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }

        /* Form Input Barang Kosong */
        .input-card {
            background: linear-gradient(135deg, #fff7ed 0%, #fef2f2 100%);
            border: 1.5px solid #fecaca;
            border-radius: 12px;
            padding: 18px 20px;
            margin-bottom: 22px;
        }
        .input-card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 14px;
        }
        .input-card-header h3 {
            margin: 0;
            font-size: 15.5px;
            color: #991b1b;
        }
        .input-row {
            display: grid;
            grid-template-columns: 200px 1fr auto;
            gap: 12px;
            align-items: end;
        }
        .autocomplete-wrap { position: relative; }
        .autocomplete-list {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: #fff;
            border: 1.5px solid #dc2626;
            border-top: none;
            border-radius: 0 0 10px 10px;
            max-height: 270px;
            overflow-y: auto;
            z-index: 100;
            box-shadow: 0 10px 24px rgba(0, 0, 0, 0.16);
        }
        .autocomplete-item {
            padding: 9px 12px;
            border-bottom: 1px solid #f1f5f9;
            cursor: pointer;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            font-size: 12.8px;
        }
        .autocomplete-item:hover { background: #fef2f2; }
        .autocomplete-empty {
            padding: 12px;
            text-align: center;
            color: #64748b;
            font-size: 12.5px;
            font-style: italic;
        }
        .selected-items-box {
            margin-top: 12px;
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            min-height: 28px;
            align-items: center;
        }
        .selected-chip {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            background: #ffffff;
            border: 1.5px solid #f87171;
            color: #7f1d1d;
            padding: 5px 10px;
            border-radius: 999px;
            font-size: 12.2px;
            font-weight: 700;
        }
        .selected-chip button {
            background: #ef4444;
            color: #fff;
            border: none;
            border-radius: 50%;
            width: 18px;
            height: 18px;
            line-height: 16px;
            text-align: center;
            cursor: pointer;
            font-weight: 800;
            font-size: 12px;
            padding: 0;
        }
        .btn-del-row {
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fca5a5;
            padding: 4px 8px;
            border-radius: 6px;
            font-size: 11.5px;
            font-weight: 700;
            cursor: pointer;
        }
        .btn-del-row:hover { background: #dc2626; color: #fff; }
        @media (max-width: 768px) {
            .input-row { grid-template-columns: 1fr; }
        }

        @media print {
            body { background: #fff; padding: 0; }
            .container { box-shadow: none; border-radius: 0; }
            .btn-back, .mode-tabs, .filter-box, .input-card, .flash-alert, .no-print { display: none !important; }
            .header { background: #b91c1c !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            table { font-size: 10.5px; }
            th, td { padding: 5px; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h1>📦 Laporan Barang Farmasi Kosong</h1>
            <p><?= htmlspecialchars($nama_instansi) ?> • Monitoring kekosongan obat &amp; BHP medis per bulan dan per tahun</p>
        </div>
        <a href="farmasi.php" class="btn-back">← Kembali ke Menu Farmasi</a>
    </div>

    <div class="content">
        <?php if ($flash_msg !== ''): ?>
            <div class="flash-alert flash-<?= htmlspecialchars($flash_type) ?>">
                <?= htmlspecialchars($flash_msg) ?>
            </div>
        <?php endif; ?>

        <!-- Formulir Input Barang Kosong -->
        <div class="input-card no-print">
            <div class="input-card-header">
                <h3>➕ Formulir Input Data Barang Kosong</h3>
                <small style="color:#7f1d1d;">Pilih tanggal lalu cari &amp; tambahkan satu atau beberapa obat/BHP yang kosong</small>
            </div>
            <form method="POST" action="barang_kosong_medis.php?<?= http_build_query(['mode' => $mode, 'tahun' => $tahun, 'bulan' => $bulan, 'kategori' => $filter_kategori, 'jenis' => $filter_jenis, 'keyword' => $keyword]) ?>" id="formInputKosong">
                <input type="hidden" name="action" value="simpan_kosong">
                <div class="input-row">
                    <div class="form-group">
                        <label for="input_tanggal">📅 Tanggal Kosong</label>
                        <input type="date" id="input_tanggal" name="tanggal" value="<?= htmlspecialchars($post_saved_date ?: date('Y-m-d')) ?>" required>
                    </div>
                    <div class="form-group autocomplete-wrap">
                        <label for="cariBarangInput">💊 Cari Obat / BHP Medis (Kode atau Nama)</label>
                        <input type="text" id="cariBarangInput" placeholder="Ketik minimal 2 huruf, contoh: amlodipin, parasetamol, B000000544..." autocomplete="off">
                        <div class="autocomplete-list" id="autocompleteList"></div>
                    </div>
                    <div class="form-group">
                        <button type="submit" class="btn btn-primary" id="btnSimpanKosong" disabled>💾 Simpan (<span id="countSelected">0</span>)</button>
                    </div>
                </div>
                <div class="selected-items-box" id="selectedItemsBox">
                    <span id="emptySelectedHint" style="font-size:12.2px; color:#94a3b8; font-style:italic;">Belum ada barang yang dipilih. Ketik di kolom pencarian lalu klik barang untuk menambahkan ke daftar.</span>
                </div>
            </form>
        </div>

        <!-- Mode Laporan -->
        <div class="mode-tabs">
            <?php
            $base_q = [
                'tahun' => $tahun,
                'bulan' => $bulan,
                'kategori' => $filter_kategori,
                'jenis' => $filter_jenis,
                'keyword' => $keyword
            ];
            ?>
            <a href="barang_kosong_medis.php?<?= http_build_query(array_merge($base_q, ['mode' => 'bulanan'])) ?>"
               class="mode-tab <?= $mode === 'bulanan' ? 'active' : '' ?>">
                📅 Laporan Per Bulan
            </a>
            <a href="barang_kosong_medis.php?<?= http_build_query(array_merge($base_q, ['mode' => 'tahunan'])) ?>"
               class="mode-tab <?= $mode === 'tahunan' ? 'active' : '' ?>">
                📆 Laporan Per Tahun (Rekap 12 Bulan + Frekuensi)
            </a>
        </div>

        <!-- Form Filter -->
        <form method="GET" class="filter-box">
            <input type="hidden" name="mode" value="<?= htmlspecialchars($mode) ?>">
            <div class="filter-grid">
                <?php if ($mode === 'bulanan'): ?>
                <div class="form-group">
                    <label for="bulan">📅 Bulan</label>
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
                    <label for="tahun">🗓️ Tahun</label>
                    <select id="tahun" name="tahun">
                        <?php foreach ($tahun_list as $th): ?>
                            <option value="<?= $th ?>" <?= $tahun === $th ? 'selected' : '' ?>><?= $th ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="kategori">🏷️ Kategori Barang</label>
                    <select id="kategori" name="kategori">
                        <option value="">-- Semua Kategori --</option>
                        <?php foreach ($kategori_list as $k): ?>
                            <option value="<?= htmlspecialchars($k['kode']) ?>" <?= $filter_kategori === $k['kode'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($k['nama']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="jenis">💊 Jenis Barang</label>
                    <select id="jenis" name="jenis">
                        <option value="">-- Semua Jenis --</option>
                        <?php foreach ($jenis_list as $j): ?>
                            <option value="<?= htmlspecialchars($j['kdjns']) ?>" <?= $filter_jenis === $j['kdjns'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($j['nama']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="keyword">🔎 Kata Kunci</label>
                    <input type="text" id="keyword" name="keyword" placeholder="Kode barang, nama barang, industri..." value="<?= htmlspecialchars($keyword) ?>">
                </div>
            </div>

            <div class="filter-actions">
                <div class="btn-group">
                    <button type="submit" class="btn btn-primary">🔍 Tampilkan Laporan</button>
                    <a href="barang_kosong_medis.php?mode=<?= htmlspecialchars($mode) ?>" class="btn btn-secondary">🔄 Reset Filter</a>
                </div>
                <div class="btn-group">
                    <button type="button" class="btn btn-info" onclick="copyDetailTable()">📋 Copy Tabel</button>
                    <a href="barang_kosong_medis.php?<?= $export_params ?>" class="btn btn-excel">📊 Export Excel</a>
                    <button type="button" class="btn btn-print" onclick="window.print()">🖨️ Cetak</button>
                </div>
            </div>
        </form>

        <!-- Ringkasan Kartu KPI -->
        <div class="stats-grid">
            <div class="stat-card stat-total">
                <div>
                    <div class="stat-label">Total Kejadian Kosong</div>
                    <div class="stat-value"><?= number_format($total_kejadian) ?></div>
                    <div class="stat-sub"><?= htmlspecialchars($periode_label) ?></div>
                </div>
                <div style="font-size:28px;">📉</div>
            </div>
            <div class="stat-card stat-unik">
                <div>
                    <div class="stat-label">Jumlah Item Barang Unik</div>
                    <div class="stat-value"><?= number_format($total_item_unik) ?></div>
                    <div class="stat-sub">Jenis obat / BHP pernah kosong</div>
                </div>
                <div style="font-size:28px;">💊</div>
            </div>
            <div class="stat-card stat-hari">
                <div>
                    <div class="stat-label">Jumlah Hari Tercatat</div>
                    <div class="stat-value"><?= number_format($total_hari_kosong) ?></div>
                    <div class="stat-sub">Hari ditemukan barang kosong</div>
                </div>
                <div style="font-size:28px;">📅</div>
            </div>
            <div class="stat-card stat-now <?= $masih_kosong_count > 0 ? 'alert' : '' ?>">
                <div>
                    <div class="stat-label">Masih Kosong Saat Ini</div>
                    <div class="stat-value"><?= number_format($masih_kosong_count) ?></div>
                    <div class="stat-sub">Dari <?= number_format($total_item_unik) ?> item unik (stok RS = 0)</div>
                </div>
                <div style="font-size:28px;"><?= $masih_kosong_count > 0 ? '⚠️' : '✅' ?></div>
            </div>
        </div>

        <!-- Rekapitulasi Bulanan & Frekuensi (Mode Tahunan) -->
        <?php if ($mode === 'tahunan'): ?>
            <div class="section-title">
                <span>📈 Rekapitulasi Kekosongan Per Bulan — Tahun <?= $tahun ?></span>
                <span class="period-badge">Tahun <?= $tahun ?></span>
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Bulan</th>
                            <th style="text-align:center;">Jumlah Kejadian Kosong</th>
                            <th style="text-align:center;">Item Barang Unik</th>
                            <th style="text-align:center;">Hari Tercatat Kosong</th>
                            <th class="no-print" style="text-align:center;">Detail</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php for ($m = 1; $m <= 12; $m++):
                            $rb = $rekap_bulanan[$m];
                            $bulan_link = 'barang_kosong_medis.php?' . http_build_query([
                                'mode' => 'bulanan',
                                'tahun' => $tahun,
                                'bulan' => $m,
                                'kategori' => $filter_kategori,
                                'jenis' => $filter_jenis,
                                'keyword' => $keyword
                            ]);
                        ?>
                        <tr>
                            <td><strong><?= $nama_bulan[$m] ?></strong></td>
                            <td class="num" style="color: <?= $rb['kejadian'] > 0 ? '#dc2626' : '#94a3b8' ?>;"><?= $rb['kejadian'] ?></td>
                            <td class="num"><?= count($rb['items']) ?: '-' ?></td>
                            <td class="num"><?= count($rb['dates']) ?: '-' ?></td>
                            <td class="no-print" style="text-align:center;">
                                <a href="<?= htmlspecialchars($bulan_link) ?>" class="link-bulan">Lihat ➔</a>
                            </td>
                        </tr>
                        <?php endfor; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>TOTAL TAHUN <?= $tahun ?></th>
                            <th class="num"><?= $total_kejadian ?></th>
                            <th class="num"><?= $total_item_unik ?></th>
                            <th class="num"><?= $total_hari_kosong ?></th>
                            <th class="no-print"></th>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <?php if (!empty($item_freq)): ?>
                <div class="section-title">
                    <span>🔁 Rekap Frekuensi Kekosongan Per Barang — Tahun <?= $tahun ?></span>
                    <span class="period-badge"><?= number_format($total_item_unik) ?> Item Unik</span>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th style="text-align:center;">No</th>
                                <th>Kode Barang</th>
                                <th>Nama Barang</th>
                                <th style="text-align:center;">Satuan</th>
                                <th>Kategori / Jenis</th>
                                <th style="text-align:center;">Frekuensi Kosong</th>
                                <th>Tgl Kosong Terakhir</th>
                                <th style="text-align:right;">Stok GO Kini</th>
                                <th style="text-align:right;">Total Stok RS</th>
                                <th style="text-align:center;">Status Kini</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $nf = 1; foreach ($item_freq as $it): ?>
                            <tr>
                                <td style="text-align:center; font-weight:700;"><?= $nf++ ?></td>
                                <td style="font-family:monospace;"><?= htmlspecialchars($it['kode_brng']) ?></td>
                                <td><strong><?= htmlspecialchars($it['nama_brng']) ?></strong></td>
                                <td style="text-align:center;"><?= htmlspecialchars($it['kode_sat']) ?></td>
                                <td><?= htmlspecialchars($it['nm_kategori'] . ' / ' . $it['nm_jenis']) ?></td>
                                <td class="num"><span class="badge badge-freq"><?= $it['frekuensi'] ?>x</span></td>
                                <td style="white-space:nowrap;"><?= htmlspecialchars($it['tgl_terakhir']) ?></td>
                                <td class="num-right"><?= number_format($it['stok_go'], 0, ',', '.') ?></td>
                                <td class="num-right"><?= number_format($it['stok_total'], 0, ',', '.') ?></td>
                                <td style="text-align:center;">
                                    <?php if ($it['stok_total'] <= 0): ?>
                                        <span class="badge badge-empty">Masih Kosong</span>
                                    <?php else: ?>
                                        <span class="badge badge-ok">Sudah Terisi</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <!-- Detail Laporan Barang Kosong -->
        <div class="section-title">
            <span>📋 Detail Laporan Barang Kosong — <?= htmlspecialchars($periode_label) ?></span>
            <span class="period-badge"><?= number_format($total_kejadian) ?> Data</span>
        </div>

        <div class="table-wrap">
            <table id="detailTable">
                <thead>
                    <tr>
                        <th style="text-align:center;">No</th>
                        <th>Tanggal Kosong</th>
                        <th>Kode Barang</th>
                        <th>Nama Barang</th>
                        <th style="text-align:center;">Satuan</th>
                        <th>Kategori</th>
                        <th>Jenis</th>
                        <th>Industri / Keterangan</th>
                        <th style="text-align:right;">Stok GO Kini</th>
                        <th style="text-align:right;">Total Stok RS</th>
                        <th style="text-align:center;">Status Saat Ini</th>
                        <th class="no-print" style="text-align:center;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="12" class="no-data">
                            Tidak ada data barang farmasi kosong pada periode <?= htmlspecialchars($periode_label) ?>.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php $no = 1; foreach ($rows as $r):
                        $stok_go = (float)$r['stok_go'];
                        $stok_total = (float)$r['stok_total'];
                    ?>
                    <tr>
                        <td style="text-align:center; font-weight:700;"><?= $no++ ?></td>
                        <td style="white-space:nowrap; font-weight:600;"><?= htmlspecialchars($r['tanggal']) ?></td>
                        <td style="font-family:monospace;"><?= htmlspecialchars($r['kode_brng']) ?></td>
                        <td><strong><?= htmlspecialchars($r['nama_brng']) ?></strong></td>
                        <td style="text-align:center;"><?= htmlspecialchars($r['kode_sat']) ?></td>
                        <td><?= htmlspecialchars($r['nm_kategori']) ?></td>
                        <td><?= htmlspecialchars($r['nm_jenis']) ?></td>
                        <td><?= htmlspecialchars($r['nama_industri']) ?></td>
                        <td class="num-right" style="color: <?= $stok_go <= 0 ? '#dc2626' : '#059669' ?>;">
                            <?= number_format($stok_go, 0, ',', '.') ?>
                        </td>
                        <td class="num-right" style="color: <?= $stok_total <= 0 ? '#dc2626' : '#059669' ?>;">
                            <?= number_format($stok_total, 0, ',', '.') ?>
                        </td>
                        <td style="text-align:center;">
                            <?php if ($stok_total <= 0): ?>
                                <span class="badge badge-empty">Masih Kosong</span>
                            <?php else: ?>
                                <span class="badge badge-ok">Sudah Terisi</span>
                            <?php endif; ?>
                        </td>
                        <td class="no-print" style="text-align:center;">
                            <form method="POST" action="barang_kosong_medis.php?<?= http_build_query(['mode' => $mode, 'tahun' => $tahun, 'bulan' => $bulan, 'kategori' => $filter_kategori, 'jenis' => $filter_jenis, 'keyword' => $keyword]) ?>" style="margin:0;" onsubmit="return confirm('Hapus catatan barang kosong <?= htmlspecialchars($r['nama_brng'], ENT_QUOTES) ?> tanggal <?= htmlspecialchars($r['tanggal']) ?>?');">
                                <input type="hidden" name="action" value="hapus_kosong">
                                <input type="hidden" name="tanggal" value="<?= htmlspecialchars($r['tanggal']) ?>">
                                <input type="hidden" name="kode_brng" value="<?= htmlspecialchars($r['kode_brng']) ?>">
                                <button type="submit" class="btn-del-row" title="Hapus catatan ini">🗑️ Hapus</button>
                            </form>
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
// =========================================================
// AUTOCOMPLETE & MULTI-PILIH BARANG KOSONG
// =========================================================
(function() {
    const input = document.getElementById('cariBarangInput');
    const listEl = document.getElementById('autocompleteList');
    const selectedBox = document.getElementById('selectedItemsBox');
    const emptyHint = document.getElementById('emptySelectedHint');
    const btnSimpan = document.getElementById('btnSimpanKosong');
    const countSpan = document.getElementById('countSelected');
    if (!input || !listEl) return;

    const selectedMap = new Map();
    let debounceTimer = null;

    function esc(s) {
        return String(s || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function renderSelected() {
        selectedBox.querySelectorAll('.selected-chip').forEach(el => el.remove());
        if (selectedMap.size === 0) {
            emptyHint.style.display = 'inline';
            btnSimpan.disabled = true;
        } else {
            emptyHint.style.display = 'none';
            btnSimpan.disabled = false;
            selectedMap.forEach((item, kode) => {
                const chip = document.createElement('span');
                chip.className = 'selected-chip';
                chip.innerHTML =
                    `<input type="hidden" name="kode_brng[]" value="${esc(kode)}">` +
                    `<span>${esc(item.nama_brng)} <small style="opacity:0.75;">(${esc(kode)})</small></span>` +
                    `<button type="button" title="Hapus dari daftar">&times;</button>`;
                chip.querySelector('button').addEventListener('click', function() {
                    selectedMap.delete(kode);
                    renderSelected();
                });
                selectedBox.appendChild(chip);
            });
        }
        countSpan.textContent = selectedMap.size;
    }

    function addBarang(item) {
        selectedMap.set(item.kode_brng, item);
        renderSelected();
        input.value = '';
        listEl.style.display = 'none';
        input.focus();
    }

    input.addEventListener('input', function() {
        const q = this.value.trim();
        clearTimeout(debounceTimer);
        if (q.length < 2) {
            listEl.style.display = 'none';
            return;
        }
        debounceTimer = setTimeout(() => {
            fetch('barang_kosong_medis.php?ajax=cari_barang&q=' + encodeURIComponent(q))
                .then(r => r.json())
                .then(items => {
                    if (!items || items.length === 0) {
                        listEl.innerHTML = '<div class="autocomplete-empty">Barang tidak ditemukan.</div>';
                        listEl.style.display = 'block';
                        return;
                    }
                    listEl.innerHTML = '';
                    items.forEach(item => {
                        const div = document.createElement('div');
                        div.className = 'autocomplete-item';
                        const stokColor = item.stok_total <= 0 ? '#dc2626' : '#059669';
                        const isPicked = selectedMap.has(item.kode_brng);
                        div.innerHTML =
                            `<div>` +
                                `<strong>${esc(item.nama_brng)}</strong>` +
                                (isPicked ? ' <span style="color:#059669;font-size:11px;">(✓ sudah dipilih)</span>' : '') +
                                `<div style="font-size:11.5px;color:#64748b;font-family:monospace;">${esc(item.kode_brng)} • Satuan: ${esc(item.kode_sat || '-')}</div>` +
                            `</div>` +
                            `<div style="text-align:right;white-space:nowrap;font-size:11.5px;">` +
                                `<div style="color:${stokColor};font-weight:700;">Stok RS: ${item.stok_total.toLocaleString('id-ID')}</div>` +
                                `<div style="color:#64748b;">Stok GO: ${item.stok_go.toLocaleString('id-ID')}</div>` +
                            `</div>`;
                        div.addEventListener('click', () => addBarang(item));
                        listEl.appendChild(div);
                    });
                    listEl.style.display = 'block';
                })
                .catch(() => {
                    listEl.style.display = 'none';
                });
        }, 220);
    });

    document.addEventListener('click', function(e) {
        if (!e.target.closest('.autocomplete-wrap')) {
            listEl.style.display = 'none';
        }
    });
})();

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
