<?php
require_once 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

$tab   = isset($_GET['tab']) ? $_GET['tab'] : 'mapping';
$flash = '';
$flashType = 'success';

// =========================================================================
// PROSES FORM POST (CRUD MAPPING OBAT & MASTER WHO ATC/DDD)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if ($action === 'save_mapping') {
        $kode_brng = trim($_POST['kode_brng'] ?? '');
        $atc_rute  = trim($_POST['atc_rute'] ?? ''); // format: "J01DD04|P"
        $gram      = (float)str_replace(',', '.', trim($_POST['gram_per_satuan'] ?? '0'));
        $aktif     = (isset($_POST['aktif']) && $_POST['aktif'] === 'false') ? 'false' : 'true';

        $parts = explode('|', $atc_rute);
        if ($kode_brng === '' || count($parts) !== 2 || $gram <= 0) {
            $flash = 'Data tidak lengkap atau nilai gram per satuan harus lebih dari 0.';
            $flashType = 'danger';
        } else {
            $kode_atc = trim($parts[0]);
            $rute     = ($parts[1] === 'P') ? 'P' : 'O';
            $stmt = mysqli_prepare($koneksi, "INSERT INTO ppra_mapping_obat_ddd (kode_brng, kode_atc, rute, gram_per_satuan, aktif)
                                              VALUES (?, ?, ?, ?, ?)
                                              ON DUPLICATE KEY UPDATE kode_atc = VALUES(kode_atc), rute = VALUES(rute), gram_per_satuan = VALUES(gram_per_satuan), aktif = VALUES(aktif)");
            mysqli_stmt_bind_param($stmt, 'sssds', $kode_brng, $kode_atc, $rute, $gram, $aktif);
            if (mysqli_stmt_execute($stmt)) {
                $flash = "Mapping obat <b>" . htmlspecialchars($kode_brng) . "</b> berhasil disimpan.";
            } else {
                $flash = "Gagal menyimpan mapping: " . htmlspecialchars(mysqli_error($koneksi));
                $flashType = 'danger';
            }
        }
        $tab = 'mapping';

    } elseif ($action === 'delete_mapping') {
        $kode_brng = trim($_POST['kode_brng'] ?? '');
        if ($kode_brng !== '') {
            $stmt = mysqli_prepare($koneksi, "DELETE FROM ppra_mapping_obat_ddd WHERE kode_brng = ?");
            mysqli_stmt_bind_param($stmt, 's', $kode_brng);
            if (mysqli_stmt_execute($stmt)) {
                $flash = "Mapping obat <b>" . htmlspecialchars($kode_brng) . "</b> dihapus.";
            } else {
                $flash = "Gagal menghapus: " . htmlspecialchars(mysqli_error($koneksi));
                $flashType = 'danger';
            }
        }
        $tab = 'mapping';

    } elseif ($action === 'toggle_aktif') {
        $kode_brng = trim($_POST['kode_brng'] ?? '');
        $newStatus = (isset($_POST['new_status']) && $_POST['new_status'] === 'false') ? 'false' : 'true';
        if ($kode_brng !== '') {
            $stmt = mysqli_prepare($koneksi, "UPDATE ppra_mapping_obat_ddd SET aktif = ? WHERE kode_brng = ?");
            mysqli_stmt_bind_param($stmt, 'ss', $newStatus, $kode_brng);
            mysqli_stmt_execute($stmt);
            $flash = "Status aktif obat <b>" . htmlspecialchars($kode_brng) . "</b> diperbarui menjadi <b>$newStatus</b>.";
        }
        $tab = 'mapping';

    } elseif ($action === 'save_master') {
        $kode_atc   = strtoupper(trim($_POST['kode_atc'] ?? ''));
        $rute       = (isset($_POST['rute']) && $_POST['rute'] === 'P') ? 'P' : 'O';
        $nama_gen   = trim($_POST['nama_generik'] ?? '');
        $nilai_ddd  = (float)str_replace(',', '.', trim($_POST['nilai_ddd'] ?? '0'));
        $satuan_ddd = trim($_POST['satuan_ddd'] ?? 'g');
        $aware      = in_array($_POST['kategori_aware'] ?? '', ['Access', 'Watch', 'Reserve', 'Lainnya'], true) ? $_POST['kategori_aware'] : 'Access';

        if ($kode_atc === '' || $nama_gen === '' || $nilai_ddd <= 0) {
            $flash = 'Kode ATC, Nama Generik, dan Nilai DDD WHO wajib diisi (> 0).';
            $flashType = 'danger';
        } else {
            $stmt = mysqli_prepare($koneksi, "INSERT INTO ppra_master_atc_ddd (kode_atc, rute, nama_generik, nilai_ddd, satuan_ddd, kategori_aware)
                                              VALUES (?, ?, ?, ?, ?, ?)
                                              ON DUPLICATE KEY UPDATE nama_generik = VALUES(nama_generik), nilai_ddd = VALUES(nilai_ddd), satuan_ddd = VALUES(satuan_ddd), kategori_aware = VALUES(kategori_aware)");
            mysqli_stmt_bind_param($stmt, 'sssdss', $kode_atc, $rute, $nama_gen, $nilai_ddd, $satuan_ddd, $aware);
            if (mysqli_stmt_execute($stmt)) {
                $flash = "Master WHO ATC/DDD <b>" . htmlspecialchars($kode_atc) . " ($rute)</b> berhasil disimpan.";
            } else {
                $flash = "Gagal menyimpan master ATC: " . htmlspecialchars(mysqli_error($koneksi));
                $flashType = 'danger';
            }
        }
        $tab = 'master';
    }
}

// =========================================================================
// LOAD DATA UNTUK KETIGA TAB
// =========================================================================
// 1. Master ATC/DDD
$masterList = [];
$rM = mysqli_query($koneksi, "SELECT a.*, (SELECT COUNT(*) FROM ppra_mapping_obat_ddd m WHERE m.kode_atc = a.kode_atc AND m.rute = a.rute) AS jml_item
                              FROM ppra_master_atc_ddd a
                              ORDER BY a.nama_generik ASC, a.rute ASC");
while ($row = mysqli_fetch_assoc($rM)) { $masterList[] = $row; }

// 2. Daftar Mapping Obat
$mappingList = [];
$rMap = mysqli_query($koneksi, "SELECT m.kode_brng, d.nama_brng, d.kode_sat, d.kapasitas, d.kode_golongan, d.status AS status_brng,
                                       m.kode_atc, m.rute, m.gram_per_satuan, m.aktif,
                                       a.nama_generik, a.nilai_ddd, a.kategori_aware
                                FROM ppra_mapping_obat_ddd m
                                LEFT JOIN databarang d ON m.kode_brng = d.kode_brng
                                INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
                                ORDER BY a.nama_generik ASC, m.rute ASC, d.nama_brng ASC");
while ($row = mysqli_fetch_assoc($rMap)) { $mappingList[] = $row; }

// 3. Obat Belum Ter-mapping (Golongan AB + pencarian manual databarang)
$searchUnmap = trim($_GET['q_unmap'] ?? '');
$unmappedList = [];
if ($searchUnmap !== '') {
    $like = '%' . $searchUnmap . '%';
    $stmtU = mysqli_prepare($koneksi, "SELECT d.kode_brng, d.nama_brng, d.kode_sat, d.kapasitas, d.kode_golongan, d.status,
                                              (SELECT COALESCE(SUM(dpo.jml),0) FROM detail_pemberian_obat dpo WHERE dpo.kode_brng = d.kode_brng AND dpo.status = 'Ranap' AND dpo.tgl_perawatan >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)) AS jml_6m
                                       FROM databarang d
                                       LEFT JOIN ppra_mapping_obat_ddd m ON d.kode_brng = m.kode_brng
                                       WHERE m.kode_brng IS NULL
                                         AND (d.nama_brng LIKE ? OR d.kode_brng LIKE ?)
                                       ORDER BY jml_6m DESC, d.nama_brng ASC LIMIT 100");
    mysqli_stmt_bind_param($stmtU, 'ss', $like, $like);
    mysqli_stmt_execute($stmtU);
    $rU = mysqli_stmt_get_result($stmtU);
} else {
    $rU = mysqli_query($koneksi, "SELECT d.kode_brng, d.nama_brng, d.kode_sat, d.kapasitas, d.kode_golongan, d.status,
                                         (SELECT COALESCE(SUM(dpo.jml),0) FROM detail_pemberian_obat dpo WHERE dpo.kode_brng = d.kode_brng AND dpo.status = 'Ranap' AND dpo.tgl_perawatan >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)) AS jml_6m
                                  FROM databarang d
                                  LEFT JOIN ppra_mapping_obat_ddd m ON d.kode_brng = m.kode_brng
                                  WHERE d.kode_golongan = 'AB' AND m.kode_brng IS NULL
                                  ORDER BY jml_6m DESC, d.nama_brng ASC");
}
while ($row = mysqli_fetch_assoc($rU)) { $unmappedList[] = $row; }

// Daftar semua obat aktif untuk datalist Tambah Mapping Cepat
$allDrugs = [];
$rAll = mysqli_query($koneksi, "SELECT d.kode_brng, d.nama_brng, d.kode_sat
                                FROM databarang d
                                WHERE d.status = '1' AND d.kode_kategori = 'OBT'
                                ORDER BY d.nama_brng ASC");
while ($row = mysqli_fetch_assoc($rAll)) { $allDrugs[] = $row; }
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen Mapping Obat ATC/DDD | PPRA RSUD Pringsewu</title>
    <style>
        :root {
            --primary: #0d6efd;
            --primary-dark: #0a58ca;
            --navy: #1a3b5d;
            --success: #198754;
            --warning: #fd7e14;
            --danger: #dc3545;
            --border: #dee2e6;
            --bg: #f4f6f9;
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
        .btn-primary:hover { background: var(--primary-dark); }
        .btn-success { background: var(--success); color: #fff; }
        .btn-navy    { background: var(--navy); color: #fff; }
        .btn-danger  { background: var(--danger); color: #fff; }
        .btn-outline { background: #fff; border-color: #6c757d; color: #333; }
        .btn-outline:hover { background: #e9ecef; }
        .btn-sm { padding: 4px 9px; font-size: 12px; }

        .alert { padding: 12px 16px; border-radius: 6px; margin-bottom: 16px; font-size: 13.5px; }
        .alert-success { background: #d1e7dd; border: 1px solid #badbcc; color: #0f5132; }
        .alert-danger  { background: #f8d7da; border: 1px solid #f5c2c7; color: #842029; }

        .tabs { display: flex; gap: 6px; margin-bottom: -1px; flex-wrap: wrap; }
        .tab-link {
            padding: 10px 18px; font-size: 13.5px; font-weight: 600; text-decoration: none;
            color: #495057; background: #e9ecef; border: 1px solid var(--border);
            border-bottom: none; border-radius: 7px 7px 0 0;
        }
        .tab-link.active { background: #fff; color: var(--navy); border-top: 3px solid var(--primary); }

        .card { background: #fff; border: 1px solid var(--border); border-radius: 0 8px 8px 8px; padding: 18px 22px; }
        .toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
        .search-input { padding: 7px 12px; border: 1px solid #ced4da; border-radius: 5px; font-size: 13px; min-width: 280px; }

        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { border-bottom: 1px solid #e9ecef; padding: 8px 10px; text-align: left; }
        th { background: #f1f5f9; color: var(--navy); font-weight: 700; font-size: 12px; text-transform: uppercase; }
        tbody tr:hover { background: #f8fafc; }
        .num { text-align: right; font-variant-numeric: tabular-nums; }
        .center { text-align: center; }

        .badge { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: 700; }
        .badge-access  { background: #d1e7dd; color: #0f5132; }
        .badge-watch   { background: #ffe5d0; color: #984c0c; }
        .badge-reserve { background: #f8d7da; color: #842029; }
        .badge-other   { background: #e2e3e5; color: #41464b; }
        .badge-o       { background: #e7f1ff; color: #0a58ca; }
        .badge-p       { background: #ede9fe; color: #5b21b6; }
        .badge-on      { background: #d1e7dd; color: #0f5132; }
        .badge-off     { background: #e2e3e5; color: #6c757d; }

        /* Modal */
        .modal-backdrop {
            display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55);
            z-index: 1000; align-items: center; justify-content: center; padding: 20px;
        }
        .modal-backdrop.open { display: flex; }
        .modal-box {
            background: #fff; border-radius: 10px; width: 100%; max-width: 540px;
            box-shadow: 0 20px 50px rgba(0,0,0,0.25); overflow: hidden;
        }
        .modal-head {
            padding: 14px 20px; border-bottom: 1px solid var(--border);
            display: flex; justify-content: space-between; align-items: center; background: #f8fafc;
        }
        .modal-head h3 { margin: 0; font-size: 16px; color: var(--navy); }
        .modal-body { padding: 18px 20px; }
        .form-row { margin-bottom: 13px; }
        .form-row label { display: block; font-size: 12.5px; font-weight: 600; margin-bottom: 5px; color: #334155; }
        .form-row input, .form-row select {
            width: 100%; padding: 8px 10px; border: 1px solid #ced4da; border-radius: 5px; font-size: 13.5px;
        }
        .hint { font-size: 11.5px; color: #64748b; margin-top: 4px; }
        .modal-foot { padding: 12px 20px; border-top: 1px solid var(--border); display: flex; justify-content: flex-end; gap: 8px; background: #f8fafc; }
        .close-btn { background: none; border: none; font-size: 22px; cursor: pointer; color: #666; }
        .calc-box { background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 6px; padding: 8px 10px; font-size: 12px; color: #1e3a8a; margin-top: 6px; }
    </style>
</head>
<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Manajemen Mapping Obat ATC / DDD — PPRA</h1>
            <p>RSUD Pringsewu &bull; Kelola konversi satuan obat (`databarang`) ke standar WHO ATC/DDD &amp; AWaRe tanpa menyentuh SQL</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="farmasi.php" class="btn btn-outline">&larr; Menu Farmasi</a>
            <a href="laporan_ppra_ddd.php" class="btn btn-primary">Laporan DDD</a>
        </div>
    </div>

    <?php if ($flash !== ''): ?>
        <div class="alert alert-<?= $flashType ?>"><?= $flash ?></div>
    <?php endif; ?>

    <div class="tabs">
        <a href="?tab=mapping"  class="tab-link <?= $tab === 'mapping'  ? 'active' : '' ?>">1. Daftar Mapping Obat (<?= count($mappingList) ?>)</a>
        <a href="?tab=unmapped" class="tab-link <?= $tab === 'unmapped' ? 'active' : '' ?>">2. Obat Belum Ter-mapping (<?= count($unmappedList) ?>)</a>
        <a href="?tab=master"   class="tab-link <?= $tab === 'master'   ? 'active' : '' ?>">3. Master WHO ATC/DDD (<?= count($masterList) ?>)</a>
    </div>

    <div class="card">

        <?php if ($tab === 'mapping'): ?>
            <div class="toolbar">
                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <input type="text" id="filterMap" class="search-input" placeholder="Cari nama obat, kode barang, ATC, generik..." oninput="filterMappingTable()">
                    <select id="filterAware" onchange="filterMappingTable()" style="padding:7px 10px;border:1px solid #ced4da;border-radius:5px;font-size:13px;">
                        <option value="">Semua AWaRe</option>
                        <option value="Access">Access</option>
                        <option value="Watch">Watch</option>
                        <option value="Reserve">Reserve</option>
                    </select>
                </div>
                <button type="button" class="btn btn-success" onclick="openMapModal('', '', '', '', 'true')">+ Tambah Mapping Obat</button>
            </div>
            <div style="overflow-x:auto;">
                <table id="tblMapping">
                    <thead>
                        <tr>
                            <th>Kode Brng</th>
                            <th>Nama Obat (`databarang`)</th>
                            <th class="center">Sat</th>
                            <th>ATC</th>
                            <th class="center">Rute</th>
                            <th>Generik WHO</th>
                            <th class="center">AWaRe</th>
                            <th class="num">Gram / Satuan</th>
                            <th class="num">DDD WHO (g)</th>
                            <th class="center">Aktif</th>
                            <th class="center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($mappingList as $m):
                            $awClass = 'badge-other';
                            if ($m['kategori_aware'] === 'Access')  $awClass = 'badge-access';
                            if ($m['kategori_aware'] === 'Watch')   $awClass = 'badge-watch';
                            if ($m['kategori_aware'] === 'Reserve') $awClass = 'badge-reserve';
                        ?>
                        <tr data-aware="<?= htmlspecialchars($m['kategori_aware']) ?>">
                            <td><code><?= htmlspecialchars($m['kode_brng']) ?></code></td>
                            <td>
                                <b><?= htmlspecialchars($m['nama_brng'] ?? '-') ?></b>
                                <?php if (($m['status_brng'] ?? '1') === '0'): ?>
                                    <span class="badge badge-off">Non-Aktif di Master</span>
                                <?php endif; ?>
                            </td>
                            <td class="center"><?= htmlspecialchars($m['kode_sat'] ?? '-') ?></td>
                            <td><code><?= htmlspecialchars($m['kode_atc']) ?></code></td>
                            <td class="center"><span class="badge <?= $m['rute'] === 'P' ? 'badge-p' : 'badge-o' ?>"><?= $m['rute'] ?></span></td>
                            <td><?= htmlspecialchars($m['nama_generik']) ?></td>
                            <td class="center"><span class="badge <?= $awClass ?>"><?= htmlspecialchars($m['kategori_aware']) ?></span></td>
                            <td class="num"><b><?= number_format((float)$m['gram_per_satuan'], 4, ',', '.') ?></b></td>
                            <td class="num"><?= number_format((float)$m['nilai_ddd'], 2, ',', '.') ?></td>
                            <td class="center">
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action" value="toggle_aktif">
                                    <input type="hidden" name="kode_brng" value="<?= htmlspecialchars($m['kode_brng']) ?>">
                                    <input type="hidden" name="new_status" value="<?= $m['aktif'] === 'true' ? 'false' : 'true' ?>">
                                    <button type="submit" class="badge <?= $m['aktif'] === 'true' ? 'badge-on' : 'badge-off' ?>" style="border:none;cursor:pointer;" title="Klik untuk ubah status">
                                        <?= $m['aktif'] === 'true' ? 'Aktif' : 'Nonaktif' ?>
                                    </button>
                                </form>
                            </td>
                            <td class="center" style="white-space:nowrap;">
                                <button type="button" class="btn btn-sm btn-outline"
                                    onclick="openMapModal('<?= htmlspecialchars($m['kode_brng'], ENT_QUOTES) ?>','<?= htmlspecialchars($m['nama_brng'] ?? '', ENT_QUOTES) ?>','<?= htmlspecialchars($m['kode_atc'] . '|' . $m['rute'], ENT_QUOTES) ?>','<?= (float)$m['gram_per_satuan'] ?>','<?= $m['aktif'] ?>')">
                                    Edit
                                </button>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus mapping obat <?= htmlspecialchars($m['kode_brng'], ENT_QUOTES) ?>?');">
                                    <input type="hidden" name="action" value="delete_mapping">
                                    <input type="hidden" name="kode_brng" value="<?= htmlspecialchars($m['kode_brng']) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Hapus</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        <?php elseif ($tab === 'unmapped'): ?>
            <div class="toolbar">
                <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;margin:0;">
                    <input type="hidden" name="tab" value="unmapped">
                    <input type="text" name="q_unmap" class="search-input" value="<?= htmlspecialchars($searchUnmap) ?>" placeholder="Cari obat apa saja di databarang (kosongkan = golongan AB)...">
                    <button type="submit" class="btn btn-primary">Cari di databarang</button>
                    <?php if ($searchUnmap !== ''): ?><a href="?tab=unmapped" class="btn btn-outline">Reset (Golongan AB)</a><?php endif; ?>
                </form>
                <span style="font-size:12.5px;color:#64748b;">Catatan: Sediaan topikal (Salep/Tetes Mata/Tetes Telinga/Ovula) memang tidak perlu di-mapping ke DDD sistemik.</span>
            </div>
            <div style="overflow-x:auto;">
                <table>
                    <thead>
                        <tr>
                            <th>Kode Brng</th><th>Nama Barang</th><th class="center">Satuan</th>
                            <th class="num">Kapasitas</th><th class="center">Gol</th>
                            <th class="num">Pemakaian Ranap (6 Bln)</th><th class="center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($unmappedList)): ?>
                            <tr><td colspan="7" class="center" style="padding:22px;color:#777;">Tidak ada item yang ditemukan.</td></tr>
                        <?php else: foreach ($unmappedList as $u): ?>
                        <tr>
                            <td><code><?= htmlspecialchars($u['kode_brng']) ?></code></td>
                            <td><b><?= htmlspecialchars($u['nama_brng']) ?></b></td>
                            <td class="center"><?= htmlspecialchars($u['kode_sat']) ?></td>
                            <td class="num"><?= htmlspecialchars($u['kapasitas']) ?></td>
                            <td class="center"><?= htmlspecialchars($u['kode_golongan']) ?></td>
                            <td class="num"><?= number_format((float)$u['jml_6m'], 0, ',', '.') ?></td>
                            <td class="center">
                                <button type="button" class="btn btn-sm btn-success"
                                    onclick="openMapModal('<?= htmlspecialchars($u['kode_brng'], ENT_QUOTES) ?>','<?= htmlspecialchars($u['nama_brng'], ENT_QUOTES) ?>','','','true')">
                                    + Mapping Sekarang
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>

        <?php elseif ($tab === 'master'): ?>
            <div class="toolbar">
                <p style="margin:0;font-size:13px;color:#555;">Referensi standar WHO ATC/DDD (revisi WHO 2019–2025) &amp; kategori WHO AWaRe.</p>
                <button type="button" class="btn btn-success" onclick="openMasterModal('','O','','','g','Access')">+ Tambah Master ATC/DDD</button>
            </div>
            <div style="overflow-x:auto;">
                <table>
                    <thead>
                        <tr>
                            <th>Kode ATC</th><th class="center">Rute</th><th>Nama Generik</th>
                            <th class="num">Nilai DDD WHO</th><th class="center">Satuan</th>
                            <th class="center">AWaRe</th><th class="num">Item Terhubung</th><th class="center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($masterList as $ms):
                            $awClass = 'badge-other';
                            if ($ms['kategori_aware'] === 'Access')  $awClass = 'badge-access';
                            if ($ms['kategori_aware'] === 'Watch')   $awClass = 'badge-watch';
                            if ($ms['kategori_aware'] === 'Reserve') $awClass = 'badge-reserve';
                        ?>
                        <tr>
                            <td><code><?= htmlspecialchars($ms['kode_atc']) ?></code></td>
                            <td class="center"><span class="badge <?= $ms['rute'] === 'P' ? 'badge-p' : 'badge-o' ?>"><?= $ms['rute'] === 'P' ? 'Parenteral' : 'Oral' ?></span></td>
                            <td><b><?= htmlspecialchars($ms['nama_generik']) ?></b></td>
                            <td class="num"><b><?= number_format((float)$ms['nilai_ddd'], 4, ',', '.') ?></b></td>
                            <td class="center"><?= htmlspecialchars($ms['satuan_ddd']) ?></td>
                            <td class="center"><span class="badge <?= $awClass ?>"><?= htmlspecialchars($ms['kategori_aware']) ?></span></td>
                            <td class="num"><?= (int)$ms['jml_item'] ?> item</td>
                            <td class="center">
                                <button type="button" class="btn btn-sm btn-outline"
                                    onclick="openMasterModal('<?= htmlspecialchars($ms['kode_atc'], ENT_QUOTES) ?>','<?= $ms['rute'] ?>','<?= htmlspecialchars($ms['nama_generik'], ENT_QUOTES) ?>','<?= (float)$ms['nilai_ddd'] ?>','<?= htmlspecialchars($ms['satuan_ddd'], ENT_QUOTES) ?>','<?= $ms['kategori_aware'] ?>')">
                                    Edit
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

    </div>
</div>

<!-- MODAL TAMBAH / EDIT MAPPING OBAT -->
<div class="modal-backdrop" id="mapModal">
    <div class="modal-box">
        <form method="POST">
            <input type="hidden" name="action" value="save_mapping">
            <div class="modal-head">
                <h3 id="mapModalTitle">Tambah / Edit Mapping Obat</h3>
                <button type="button" class="close-btn" onclick="closeMapModal()">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-row">
                    <label>Kode Barang (`databarang.kode_brng`)</label>
                    <input type="text" name="kode_brng" id="mKodeBrng" list="drugDatalist" required placeholder="Ketik kode atau pilih nama obat...">
                    <datalist id="drugDatalist">
                        <?php foreach ($allDrugs as $dr): ?>
                            <option value="<?= htmlspecialchars($dr['kode_brng']) ?>"><?= htmlspecialchars($dr['nama_brng'] . ' [' . $dr['kode_sat'] . ']') ?></option>
                        <?php endforeach; ?>
                    </datalist>
                    <div class="hint" id="mNamaPreview"></div>
                </div>
                <div class="form-row">
                    <label>Master WHO ATC &amp; Rute</label>
                    <select name="atc_rute" id="mAtcRute" required>
                        <option value="">— Pilih Kode ATC &amp; Rute —</option>
                        <?php foreach ($masterList as $ms): ?>
                            <option value="<?= htmlspecialchars($ms['kode_atc'] . '|' . $ms['rute']) ?>">
                                <?= htmlspecialchars($ms['nama_generik'] . ' — ' . $ms['kode_atc'] . ' (' . ($ms['rute'] === 'P' ? 'Parenteral' : 'Oral') . ' | DDD ' . (float)$ms['nilai_ddd'] . ' g | ' . $ms['kategori_aware'] . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-row">
                    <label>Gram Zat Aktif per 1 Satuan Jml (`gram_per_satuan`)</label>
                    <input type="number" step="0.0001" min="0.0001" name="gram_per_satuan" id="mGram" required placeholder="Contoh: 0.5 untuk 500 mg, 1 untuk 1 g">
                    <div class="calc-box">
                        <b>Panduan cepat konversi:</b> 500 mg = <code>0.5</code> g &bull; 1.000 mg (1 g) = <code>1</code> g &bull; Sirup 125 mg/5 ml (60 ml) = <code>1.5</code> g &bull; Obat kombinasi (Amox-Clav / Amp-Sulb) gunakan gram komponen utamanya saja.
                    </div>
                </div>
                <div class="form-row">
                    <label>Status dalam Perhitungan DDD</label>
                    <select name="aktif" id="mAktif">
                        <option value="true">Aktif (Masuk Hitungan DDD)</option>
                        <option value="false">Nonaktif (Dikecualikan)</option>
                    </select>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeMapModal()">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Mapping</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL TAMBAH / EDIT MASTER ATC/DDD -->
<div class="modal-backdrop" id="masterModal">
    <div class="modal-box">
        <form method="POST">
            <input type="hidden" name="action" value="save_master">
            <div class="modal-head">
                <h3 id="masterModalTitle">Tambah / Edit Master WHO ATC/DDD</h3>
                <button type="button" class="close-btn" onclick="closeMasterModal()">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-row">
                    <label>Kode ATC WHO</label>
                    <input type="text" name="kode_atc" id="msAtc" required placeholder="Contoh: J01CR05">
                </div>
                <div class="form-row">
                    <label>Rute Pemberian</label>
                    <select name="rute" id="msRute">
                        <option value="O">O — Oral</option>
                        <option value="P">P — Parenteral (Injeksi / Infus)</option>
                    </select>
                </div>
                <div class="form-row">
                    <label>Nama Generik</label>
                    <input type="text" name="nama_generik" id="msNama" required placeholder="Contoh: Piperacillin + Tazobactam">
                </div>
                <div class="form-row">
                    <label>Nilai Standar DDD WHO (gram)</label>
                    <input type="number" step="0.0001" min="0.0001" name="nilai_ddd" id="msDdd" required placeholder="Contoh: 14.0000">
                </div>
                <div class="form-row">
                    <label>Satuan DDD</label>
                    <input type="text" name="satuan_ddd" id="msSat" value="g" required>
                </div>
                <div class="form-row">
                    <label>Kategori WHO AWaRe</label>
                    <select name="kategori_aware" id="msAware">
                        <option value="Access">Access</option>
                        <option value="Watch">Watch</option>
                        <option value="Reserve">Reserve</option>
                        <option value="Lainnya">Lainnya</option>
                    </select>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeMasterModal()">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Master ATC</button>
            </div>
        </form>
    </div>
</div>

<script>
function filterMappingTable() {
    const q = (document.getElementById('filterMap')?.value || '').toLowerCase();
    const aw = document.getElementById('filterAware')?.value || '';
    document.querySelectorAll('#tblMapping tbody tr').forEach(tr => {
        const text = tr.innerText.toLowerCase();
        const matchQ = text.includes(q);
        const matchAw = (aw === '' || tr.dataset.aware === aw);
        tr.style.display = (matchQ && matchAw) ? '' : 'none';
    });
}

function openMapModal(kode, nama, atcRute, gram, aktif) {
    document.getElementById('mapModalTitle').textContent = kode ? 'Edit Mapping Obat' : 'Tambah Mapping Obat Baru';
    document.getElementById('mKodeBrng').value = kode;
    document.getElementById('mNamaPreview').textContent = nama ? ('Nama barang: ' + nama) : '';
    document.getElementById('mAtcRute').value = atcRute;
    document.getElementById('mGram').value = gram;
    document.getElementById('mAktif').value = aktif || 'true';
    document.getElementById('mapModal').classList.add('open');
}
function closeMapModal() { document.getElementById('mapModal').classList.remove('open'); }

function openMasterModal(atc, rute, nama, ddd, sat, aware) {
    document.getElementById('masterModalTitle').textContent = atc ? 'Edit Master WHO ATC/DDD' : 'Tambah Master WHO ATC/DDD';
    document.getElementById('msAtc').value = atc;
    document.getElementById('msRute').value = rute || 'O';
    document.getElementById('msNama').value = nama;
    document.getElementById('msDdd').value = ddd;
    document.getElementById('msSat').value = sat || 'g';
    document.getElementById('msAware').value = aware || 'Access';
    document.getElementById('masterModal').classList.add('open');
}
function closeMasterModal() { document.getElementById('masterModal').classList.remove('open'); }

document.getElementById('mapModal').addEventListener('click', e => { if (e.target.id === 'mapModal') closeMapModal(); });
document.getElementById('masterModal').addEventListener('click', e => { if (e.target.id === 'masterModal') closeMasterModal(); });
</script>
</body>
</html>
