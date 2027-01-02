<?php
include 'koneksi.php';
mysqli_set_charset($koneksi, 'utf8mb4');
date_default_timezone_set('Asia/Jakarta');

const BULAN_NAMA = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

// ---------------------------------------------------------------------------
// Parameter filter
// ---------------------------------------------------------------------------
$tahunSekarang = (int)date('Y');
$tahun   = isset($_GET['tahun']) ? (int)$_GET['tahun'] : $tahunSekarang;
if ($tahun < 2000 || $tahun > $tahunSekarang + 1) $tahun = $tahunSekarang;
$bangsal = isset($_GET['bangsal']) ? trim($_GET['bangsal']) : '';
$statusBrg = isset($_GET['status_brg']) ? $_GET['status_brg'] : 'aktif';
if (!in_array($statusBrg, ['aktif', 'nonaktif', 'semua'], true)) $statusBrg = 'aktif';
$export  = isset($_GET['export']) ? $_GET['export'] : '';
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';

// Daftar bangsal
$listBangsal = [];
$rb = mysqli_query($koneksi, "SELECT kd_bangsal, nm_bangsal FROM bangsal ORDER BY nm_bangsal ASC");
if ($rb) while ($r = mysqli_fetch_assoc($rb)) $listBangsal[$r['kd_bangsal']] = $r['nm_bangsal'];

// ---------------------------------------------------------------------------
// Fungsi pengambilan data
// ---------------------------------------------------------------------------
function statusClause($statusBrg) {
    if ($statusBrg === 'aktif') return " AND d.status = '1' ";
    if ($statusBrg === 'nonaktif') return " AND d.status = '0' ";
    return '';
}

/** Dari beberapa transaksi dengan tanggal+jam sama, ambil yang paling akhir secara rantai stok. */
function pilihTransaksiTerakhir(array $rows) {
    if (count($rows) === 1) return $rows[0];
    $cand = [];
    foreach ($rows as $i => $r) {
        $diikuti = false;
        foreach ($rows as $j => $o) {
            if ($i !== $j && abs((float)$o['stok_awal'] - (float)$r['stok_akhir']) < 0.000001
                && abs((float)$o['stok_awal'] - (float)$o['stok_akhir']) > 0.000001 + 0) {
                $diikuti = true;
                break;
            }
        }
        if (!$diikuti) $cand[] = $r;
    }
    if (!empty($cand)) return end($cand);
    return end($rows);
}

function ambilLaporan($koneksi, $bangsal, $tahun, $statusBrg, $keyword) {
    $awal  = sprintf('%04d-01-01', $tahun);
    $akhir = sprintf('%04d-12-31', $tahun);
    $sc = statusClause($statusBrg);
    $data = [];

    // 1. Jumlah masuk & keluar per bulan (Opname diabaikan, status Simpan & Hapus tetap dihitung)
    $sql = "SELECT r.kode_brng, MONTH(r.tanggal) AS bln, SUM(r.masuk) AS masuk, SUM(r.keluar) AS keluar
            FROM riwayat_barang_medis r
            INNER JOIN databarang d ON d.kode_brng = r.kode_brng
            WHERE r.kd_bangsal = ? AND r.tanggal BETWEEN ? AND ? AND r.posisi <> 'Opname' {$sc}
            GROUP BY r.kode_brng, MONTH(r.tanggal)";
    $st = mysqli_prepare($koneksi, $sql);
    mysqli_stmt_bind_param($st, 'sss', $bangsal, $awal, $akhir);
    mysqli_stmt_execute($st);
    $res = mysqli_stmt_get_result($st);
    while ($r = mysqli_fetch_assoc($res)) {
        $k = $r['kode_brng'];
        $data[$k]['masuk'][(int)$r['bln']]  = (float)$r['masuk'];
        $data[$k]['keluar'][(int)$r['bln']] = (float)$r['keluar'];
    }
    mysqli_stmt_close($st);

    // 2. Stok akhir: transaksi terakhir tiap bulan (semua posisi termasuk Opname, semua status)
    $sql = "SELECT r.kode_brng, t.bln, r.tanggal, r.jam, r.stok_awal, r.stok_akhir
            FROM riwayat_barang_medis r
            INNER JOIN (
                SELECT r2.kode_brng, MONTH(r2.tanggal) AS bln, MAX(CONCAT(r2.tanggal, ' ', r2.jam)) AS mx
                FROM riwayat_barang_medis r2
                INNER JOIN databarang d ON d.kode_brng = r2.kode_brng
                WHERE r2.kd_bangsal = ? AND r2.tanggal BETWEEN ? AND ? {$sc}
                GROUP BY r2.kode_brng, MONTH(r2.tanggal)
            ) t ON t.kode_brng = r.kode_brng AND MONTH(r.tanggal) = t.bln AND CONCAT(r.tanggal, ' ', r.jam) = t.mx
            WHERE r.kd_bangsal = ? AND r.tanggal BETWEEN ? AND ?";
    $st = mysqli_prepare($koneksi, $sql);
    mysqli_stmt_bind_param($st, 'ssssss', $bangsal, $awal, $akhir, $bangsal, $awal, $akhir);
    mysqli_stmt_execute($st);
    $res = mysqli_stmt_get_result($st);
    $tmp = [];
    while ($r = mysqli_fetch_assoc($res)) {
        $tmp[$r['kode_brng']][(int)$r['bln']][] = $r;
    }
    mysqli_stmt_close($st);
    foreach ($tmp as $k => $perBulan) {
        foreach ($perBulan as $b => $rows) {
            $p = pilihTransaksiTerakhir($rows);
            $data[$k]['stok'][$b] = (float)$p['stok_akhir'];
        }
    }

    // 3. Saldo awal tahun: stok_akhir transaksi terakhir sebelum 1 Januari
    $sql = "SELECT r.kode_brng, r.stok_awal, r.stok_akhir
            FROM riwayat_barang_medis r
            INNER JOIN (
                SELECT r2.kode_brng, MAX(CONCAT(r2.tanggal, ' ', r2.jam)) AS mx
                FROM riwayat_barang_medis r2
                INNER JOIN databarang d ON d.kode_brng = r2.kode_brng
                WHERE r2.kd_bangsal = ? AND r2.tanggal < ? {$sc}
                GROUP BY r2.kode_brng
            ) t ON t.kode_brng = r.kode_brng AND CONCAT(r.tanggal, ' ', r.jam) = t.mx
            WHERE r.kd_bangsal = ? AND r.tanggal < ?";
    $st = mysqli_prepare($koneksi, $sql);
    mysqli_stmt_bind_param($st, 'ssss', $bangsal, $awal, $bangsal, $awal);
    mysqli_stmt_execute($st);
    $res = mysqli_stmt_get_result($st);
    $base = [];
    while ($r = mysqli_fetch_assoc($res)) $base[$r['kode_brng']][] = $r;
    mysqli_stmt_close($st);
    $saldoAwal = [];
    foreach ($base as $k => $rows) {
        $saldoAwal[$k] = (float)pilihTransaksiTerakhir($rows)['stok_akhir'];
    }

    // Barang yang ditampilkan: punya transaksi di tahun tsb atau saldo awal <> 0
    $kodeList = array_keys($data);
    foreach ($saldoAwal as $k => $v) {
        if (abs($v) > 0.000001) $kodeList[] = $k;
    }
    $kodeList = array_values(array_unique($kodeList));
    if (empty($kodeList)) return [];

    // 4. Data dasar barang
    $meta = [];
    foreach (array_chunk($kodeList, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = mysqli_prepare($koneksi, "SELECT kode_brng, nama_brng, h_beli, status FROM databarang WHERE kode_brng IN ($in)");
        mysqli_stmt_bind_param($st, str_repeat('s', count($chunk)), ...$chunk);
        mysqli_stmt_execute($st);
        $res = mysqli_stmt_get_result($st);
        while ($r = mysqli_fetch_assoc($res)) $meta[$r['kode_brng']] = $r;
        mysqli_stmt_close($st);
    }

    $rows = [];
    foreach ($kodeList as $k) {
        if (!isset($meta[$k])) continue;
        if ($keyword !== '' && stripos($k . ' ' . $meta[$k]['nama_brng'], $keyword) === false) continue;
        $saldo = $saldoAwal[$k] ?? 0.0;
        $item = ['kode' => $k, 'nama' => $meta[$k]['nama_brng'], 'h_beli' => (float)$meta[$k]['h_beli'],
                 'status' => $meta[$k]['status'], 'bulan' => []];
        $prev = $saldo;
        for ($b = 1; $b <= 12; $b++) {
            $m = $data[$k]['masuk'][$b] ?? 0.0;
            $x = $data[$k]['keluar'][$b] ?? 0.0;
            if (isset($data[$k]['stok'][$b])) $prev = $data[$k]['stok'][$b];
            $item['bulan'][$b] = ['masuk' => $m, 'keluar' => $x, 'stok' => $prev];
        }
        $rows[] = $item;
    }
    usort($rows, function ($a, $b) { return strcasecmp($a['nama'], $b['nama']); });
    return $rows;
}

function fmtAngka($v) {
    $v = round((float)$v, 2);
    if (abs($v - round($v)) < 0.000001) return number_format($v, 0, ',', '.');
    return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
}

// ---------------------------------------------------------------------------
// Ambil data (hanya bila bangsal dipilih)
// ---------------------------------------------------------------------------
$rows = [];
$waktuProses = 0;
$bangsalValid = ($bangsal !== '' && isset($listBangsal[$bangsal]));
if ($bangsalValid) {
    $t0 = microtime(true);
    $rows = ambilLaporan($koneksi, $bangsal, $tahun, $statusBrg, $keyword);
    $waktuProses = round(microtime(true) - $t0, 2);
}
$namaBangsal = $bangsalValid ? $listBangsal[$bangsal] : '';

// ---------------------------------------------------------------------------
// Export CSV / Excel
// ---------------------------------------------------------------------------
if ($bangsalValid && ($export === 'csv' || $export === 'xls')) {
    $fname = 'laporan_stok_medis_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $bangsal) . '_' . $tahun;
    if ($export === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"{$fname}.csv\"");
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        $h1 = ['No', 'Kode Barang', 'Nama Barang', 'Harga Beli'];
        for ($b = 1; $b <= 12; $b++) { $h1[] = BULAN_NAMA[$b] . ' - Masuk'; $h1[] = BULAN_NAMA[$b] . ' - Keluar'; $h1[] = BULAN_NAMA[$b] . ' - Stok Akhir'; }
        fputcsv($out, $h1, ';');
        $no = 1;
        foreach ($rows as $r) {
            $line = [$no++, $r['kode'], $r['nama'], $r['h_beli']];
            for ($b = 1; $b <= 12; $b++) { $line[] = $r['bulan'][$b]['masuk']; $line[] = $r['bulan'][$b]['keluar']; $line[] = $r['bulan'][$b]['stok']; }
            fputcsv($out, $line, ';');
        }
        fclose($out);
        exit;
    }
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"{$fname}.xls\"");
    echo "\xEF\xBB\xBF";
}

// ---------------------------------------------------------------------------
// Render tabel (dipakai untuk tampilan & export xls)
// ---------------------------------------------------------------------------
function renderTabel($rows, $excel = false) {
    ob_start();
    $border = $excel ? ' border="1"' : '';
    echo "<table id=\"tblLaporan\"{$border}><thead><tr>";
    echo '<th rowspan="2" class="c-no">No</th><th rowspan="2" class="c-kode">Kode Barang</th><th rowspan="2" class="c-nama">Nama Barang</th><th rowspan="2" class="c-beli">Harga Beli</th>';
    for ($b = 1; $b <= 12; $b++) echo '<th colspan="3" class="bln bln' . ($b % 2) . '">' . BULAN_NAMA[$b] . '</th>';
    echo '</tr><tr>';
    for ($b = 1; $b <= 12; $b++) echo '<th class="sub bln' . ($b % 2) . '">Masuk</th><th class="sub bln' . ($b % 2) . '">Keluar</th><th class="sub bln' . ($b % 2) . '">Stok Akhir</th>';
    echo '</tr></thead><tbody>';
    if (empty($rows)) {
        echo '<tr><td colspan="' . (4 + 36) . '" class="kosong">Tidak ada data.</td></tr>';
    }
    $no = 1;
    foreach ($rows as $r) {
        echo '<tr><td class="c-no num">' . $no++ . '</td><td class="c-kode">' . htmlspecialchars($r['kode']) . '</td>';
        echo '<td class="c-nama">' . htmlspecialchars($r['nama']) . ($r['status'] === '0' ? ' <span class="nonaktif">nonaktif</span>' : '') . '</td>';
        echo '<td class="c-beli num">' . ($excel ? $r['h_beli'] : fmtAngka($r['h_beli'])) . '</td>';
        for ($b = 1; $b <= 12; $b++) {
            $x = $r['bulan'][$b];
            $c = 'num bln' . ($b % 2);
            echo '<td class="' . $c . '">' . ($excel ? $x['masuk'] : fmtAngka($x['masuk'])) . '</td>';
            echo '<td class="' . $c . '">' . ($excel ? $x['keluar'] : fmtAngka($x['keluar'])) . '</td>';
            echo '<td class="' . $c . ' stok">' . ($excel ? $x['stok'] : fmtAngka($x['stok'])) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table>';
    return ob_get_clean();
}

if ($bangsalValid && $export === 'xls') {
    echo '<html><head><meta charset="utf-8"></head><body>';
    echo '<h3>Laporan Tahunan Stok Barang Medis - ' . htmlspecialchars($namaBangsal) . ' - Tahun ' . $tahun . '</h3>';
    echo renderTabel($rows, true);
    echo '</body></html>';
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Laporan Tahunan Stok Medis - RSUD Pringsewu</title>
<style>
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Tahoma, sans-serif; margin: 0; padding: 14px; background: #f1f5f9; color: #1e293b; }
    .card { background: #fff; border-radius: 12px; box-shadow: 0 4px 16px rgba(0,0,0,.08); padding: 16px 18px; margin-bottom: 14px; }
    h2 { margin: 0 0 4px; font-size: 19px; color: #0f172a; }
    .sub-title { color: #64748b; font-size: 12.5px; margin-bottom: 12px; }
    form.filter { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
    .fg { display: flex; flex-direction: column; gap: 4px; }
    .fg label { font-size: 12px; font-weight: 700; color: #475569; }
    select, input[type=text] { padding: 8px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 13px; min-width: 150px; }
    .btn { padding: 9px 15px; border: none; border-radius: 8px; font-size: 13px; font-weight: 700; cursor: pointer; color: #fff; text-decoration: none; display: inline-flex; gap: 6px; align-items: center; }
    .btn-primary { background: #0284c7; } .btn-green { background: #059669; } .btn-gray { background: #64748b; } .btn-orange { background: #d97706; } .btn-teal { background: #0d9488; }
    .toolbar { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; align-items: center; }
    .info { font-size: 12.5px; color: #475569; }
    .wrap { overflow: auto; max-height: 72vh; border: 1px solid #e2e8f0; border-radius: 10px; background: #fff; }
    table { border-collapse: separate; border-spacing: 0; font-size: 12px; width: max-content; min-width: 100%; }
    th, td { padding: 6px 8px; border-bottom: 1px solid #e2e8f0; border-right: 1px solid #e2e8f0; white-space: nowrap; }
    thead th { position: sticky; top: 0; background: #1e293b; color: #fff; z-index: 3; text-align: center; }
    thead tr:nth-child(2) th { top: 31px; background: #334155; font-size: 11px; }
    th.bln1 { background: #1d4ed8; } th.bln0 { background: #0f766e; }
    thead tr:nth-child(2) th.bln1 { background: #2563eb; } thead tr:nth-child(2) th.bln0 { background: #0d9488; }
    td.bln0 { background: #f0fdfa; } td.bln1 { background: #eff6ff; }
    td.num { text-align: right; font-variant-numeric: tabular-nums; }
    td.stok { font-weight: 700; border-right: 2px solid #94a3b8; }
    .c-no { position: sticky; left: 0; min-width: 42px; z-index: 2; background: #fff; }
    .c-kode { position: sticky; left: 42px; min-width: 105px; z-index: 2; background: #fff; font-family: monospace; }
    .c-nama { position: sticky; left: 147px; min-width: 260px; z-index: 2; background: #fff; }
    .c-beli { position: sticky; left: 407px; min-width: 90px; z-index: 2; background: #fff; border-right: 2px solid #94a3b8; }
    thead .c-no, thead .c-kode, thead .c-nama, thead .c-beli { z-index: 4; background: #0f172a; }
    tbody tr:hover td { background: #fef9c3 !important; }
    .nonaktif { background: #fee2e2; color: #991b1b; font-size: 10px; padding: 1px 6px; border-radius: 5px; font-weight: 700; }
    .kosong { text-align: center; padding: 30px; color: #64748b; }
    .empty-state { text-align: center; padding: 40px 10px; color: #64748b; }
    #toast { position: fixed; bottom: 20px; right: 20px; background: #059669; color: #fff; padding: 10px 16px; border-radius: 8px; display: none; z-index: 99; font-size: 13px; }
    @media print {
        body { background: #fff; padding: 0; }
        .no-print { display: none !important; }
        .card { box-shadow: none; padding: 0; }
        .wrap { max-height: none; overflow: visible; border: none; }
        table { font-size: 7px; }
        th, td { padding: 2px 3px; }
        .c-no, .c-kode, .c-nama, .c-beli, thead th { position: static; }
        @page { size: A3 landscape; margin: 8mm; }
    }
</style>
</head>
<body>
<div class="card">
    <h2>📦 Laporan Tahunan Stok Barang Medis</h2>
    <div class="sub-title">Barang masuk, barang keluar, dan stok akhir per bulan berdasarkan <code>riwayat_barang_medis</code> (transaksi Opname tidak dihitung sebagai masuk/keluar).</div>

    <form class="filter no-print" method="get">
        <div class="fg">
            <label>Tahun</label>
            <select name="tahun">
                <?php for ($y = $tahunSekarang + 1; $y >= 2020; $y--): ?>
                    <option value="<?= $y ?>" <?= $y === $tahun ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div class="fg">
            <label>Bangsal <span style="color:#dc2626">*</span></label>
            <select name="bangsal" required>
                <option value="">-- Pilih Bangsal --</option>
                <?php foreach ($listBangsal as $kd => $nm): ?>
                    <option value="<?= htmlspecialchars($kd) ?>" <?= $kd === $bangsal ? 'selected' : '' ?>><?= htmlspecialchars($nm) ?> (<?= htmlspecialchars($kd) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="fg">
            <label>Status Barang</label>
            <select name="status_brg">
                <option value="aktif" <?= $statusBrg === 'aktif' ? 'selected' : '' ?>>Aktif</option>
                <option value="nonaktif" <?= $statusBrg === 'nonaktif' ? 'selected' : '' ?>>Tidak Aktif</option>
                <option value="semua" <?= $statusBrg === 'semua' ? 'selected' : '' ?>>Semua</option>
            </select>
        </div>
        <div class="fg">
            <label>Cari Barang (opsional)</label>
            <input type="text" name="keyword" value="<?= htmlspecialchars($keyword) ?>" placeholder="kode / nama">
        </div>
        <button type="submit" class="btn btn-primary">🔍 Tampilkan</button>
    </form>

    <?php if ($bangsalValid): ?>
    <div class="toolbar no-print">
        <?php $qs = http_build_query(['tahun' => $tahun, 'bangsal' => $bangsal, 'status_brg' => $statusBrg, 'keyword' => $keyword]); ?>
        <a class="btn btn-green" href="?<?= $qs ?>&export=xls">📗 Excel</a>
        <a class="btn btn-teal" href="?<?= $qs ?>&export=csv">📄 CSV</a>
        <button type="button" class="btn btn-orange" onclick="salinTabel()">📋 Copy ke Clipboard</button>
        <button type="button" class="btn btn-gray" onclick="window.print()">🖨️ Cetak</button>
        <span class="info">Bangsal <strong><?= htmlspecialchars($namaBangsal) ?></strong> • Tahun <strong><?= $tahun ?></strong> • <strong><?= count($rows) ?></strong> barang • diproses <?= $waktuProses ?> dtk</span>
    </div>
    <?php endif; ?>
</div>

<div class="card">
<?php if (!$bangsalValid): ?>
    <div class="empty-state">Pilih <strong>bangsal</strong> dan <strong>tahun</strong> terlebih dahulu, lalu klik <em>Tampilkan</em>.</div>
<?php else: ?>
    <div style="font-weight:700; margin-bottom:8px;">Laporan Stok <?= htmlspecialchars($namaBangsal) ?> — Tahun <?= $tahun ?></div>
    <div class="wrap"><?= renderTabel($rows) ?></div>
<?php endif; ?>
</div>

<div id="toast"></div>
<script>
function toast(msg) {
    const t = document.getElementById('toast');
    t.textContent = msg; t.style.display = 'block';
    setTimeout(() => t.style.display = 'none', 2800);
}
function salinTabel() {
    const tbl = document.getElementById('tblLaporan');
    if (!tbl) return;
    const bulan = <?= json_encode(array_slice(BULAN_NAMA, 1)) ?>;
    const lines = [];
    const h1 = ['No', 'Kode Barang', 'Nama Barang', 'Harga Beli'];
    bulan.forEach(b => { h1.push(b + ' - Masuk', b + ' - Keluar', b + ' - Stok Akhir'); });
    lines.push(h1.join('\t'));
    tbl.querySelectorAll('tbody tr').forEach(tr => {
        const tds = tr.querySelectorAll('td');
        if (tds.length < 40) return;
        const cells = Array.from(tds).map((td, i) => {
            let v = td.textContent.replace(/\s+/g, ' ').replace(' nonaktif', '').trim();
            if (i !== 1 && i !== 2) v = v.replace(/\./g, ''); // angka: hilangkan pemisah ribuan (format ID) agar terbaca sebagai angka
            return v;
        });
        lines.push(cells.join('\t'));
    });
    const text = lines.join('\n');
    const done = () => toast('✅ ' + (lines.length - 1) + ' baris disalin. Tempel (Ctrl+V) di Excel / Google Sheets.');
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done).catch(() => fallback(text, done));
    } else {
        fallback(text, done);
    }
}
function fallback(text, cb) {
    const ta = document.createElement('textarea');
    ta.value = text; document.body.appendChild(ta); ta.select();
    document.execCommand('copy'); document.body.removeChild(ta); cb();
}
</script>
</body>
</html>
