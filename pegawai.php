<?php
include 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// Ambil nama instansi
$nama_instansi = 'RSUD PRINGSEWU';
$q_inst = mysqli_query($koneksi, "SELECT nama_instansi FROM setting LIMIT 1");
if ($q_inst && $r_inst = mysqli_fetch_assoc($q_inst)) {
    $nama_instansi = $r_inst['nama_instansi'];
}

function isEmptyVal($val) {
    $v = trim((string)$val);
    return ($v === '' || $v === '-' || $v === '0');
}

// =========================================================================
// AJAX ENDPOINT: SIMPAN PERUBAHAN no_telp & no_ktp
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && $_POST['ajax'] === 'simpan_pegawai') {
    header('Content-Type: application/json; charset=utf-8');

    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    $no_telp = isset($_POST['no_telp']) ? trim((string)$_POST['no_telp']) : '';
    $no_ktp = isset($_POST['no_ktp']) ? trim((string)$_POST['no_ktp']) : '';

    if ($id <= 0) {
        echo json_encode(['ok' => false, 'msg' => 'ID pegawai tidak valid.']);
        mysqli_close($koneksi);
        exit;
    }

    // Ambil data pegawai + cek keberadaan di petugas & dokter
    $st_get = mysqli_prepare($koneksi, "SELECT pg.id, pg.nik, pg.nama,
            (SELECT COUNT(*) FROM petugas pt WHERE pt.nip = pg.nik) AS in_petugas,
            (SELECT COUNT(*) FROM dokter d WHERE d.kd_dokter = pg.nik) AS in_dokter
        FROM pegawai pg WHERE pg.id = ? LIMIT 1");
    if (!$st_get) {
        echo json_encode(['ok' => false, 'msg' => 'Gagal query pegawai: ' . mysqli_error($koneksi)]);
        mysqli_close($koneksi);
        exit;
    }
    mysqli_stmt_bind_param($st_get, 'i', $id);
    mysqli_stmt_execute($st_get);
    $res_get = mysqli_stmt_get_result($st_get);
    $peg = $res_get ? mysqli_fetch_assoc($res_get) : null;
    mysqli_stmt_close($st_get);

    if (!$peg) {
        echo json_encode(['ok' => false, 'msg' => 'Data pegawai tidak ditemukan.']);
        mysqli_close($koneksi);
        exit;
    }

    // Validasi panjang kolom DB
    $no_ktp_clean = mb_substr($no_ktp, 0, 20, 'UTF-8');
    $no_telp_clean = mb_substr($no_telp, 0, 13, 'UTF-8');

    mysqli_begin_transaction($koneksi);
    try {
        // 1. Update no_ktp di tabel pegawai
        $st_u1 = mysqli_prepare($koneksi, "UPDATE pegawai SET no_ktp = ? WHERE id = ?");
        if (!$st_u1) throw new Exception('Gagal prepare update pegawai: ' . mysqli_error($koneksi));
        mysqli_stmt_bind_param($st_u1, 'si', $no_ktp_clean, $id);
        if (!mysqli_stmt_execute($st_u1)) {
            $err = mysqli_stmt_error($st_u1);
            mysqli_stmt_close($st_u1);
            throw new Exception('Gagal update no_ktp: ' . $err);
        }
        mysqli_stmt_close($st_u1);

        // 2. Update no_telp di tabel petugas dan/atau dokter (sesuai struktur SIMRS Khanza)
        $updated_telp_tables = [];
        $telp_warning = '';

        if ((int)$peg['in_petugas'] > 0) {
            $st_u2 = mysqli_prepare($koneksi, "UPDATE petugas SET no_telp = ? WHERE nip = ?");
            if (!$st_u2) throw new Exception('Gagal prepare update petugas: ' . mysqli_error($koneksi));
            mysqli_stmt_bind_param($st_u2, 'ss', $no_telp_clean, $peg['nik']);
            if (!mysqli_stmt_execute($st_u2)) {
                $err = mysqli_stmt_error($st_u2);
                mysqli_stmt_close($st_u2);
                throw new Exception('Gagal update no_telp petugas: ' . $err);
            }
            mysqli_stmt_close($st_u2);
            $updated_telp_tables[] = 'petugas';
        }

        if ((int)$peg['in_dokter'] > 0) {
            $st_u3 = mysqli_prepare($koneksi, "UPDATE dokter SET no_telp = ? WHERE kd_dokter = ?");
            if (!$st_u3) throw new Exception('Gagal prepare update dokter: ' . mysqli_error($koneksi));
            mysqli_stmt_bind_param($st_u3, 'ss', $no_telp_clean, $peg['nik']);
            if (!mysqli_stmt_execute($st_u3)) {
                $err = mysqli_stmt_error($st_u3);
                mysqli_stmt_close($st_u3);
                throw new Exception('Gagal update no_telp dokter: ' . $err);
            }
            mysqli_stmt_close($st_u3);
            $updated_telp_tables[] = 'dokter';
        }

        if (empty($updated_telp_tables) && !isEmptyVal($no_telp_clean)) {
            $telp_warning = ' (Catatan: No. KTP tersimpan, namun No. Telp belum bisa disimpan karena pegawai ini belum terdaftar di tabel petugas/dokter).';
        }

        mysqli_commit($koneksi);
        echo json_encode([
            'ok' => true,
            'no_ktp' => $no_ktp_clean,
            'no_telp' => $no_telp_clean,
            'updated_telp_tables' => $updated_telp_tables,
            'msg' => 'Tersimpan' . $telp_warning
        ]);
    } catch (Exception $e) {
        mysqli_rollback($koneksi);
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    mysqli_close($koneksi);
    exit;
}

// =========================================================================
// FILTER & LOAD DATA PEGAWAI
// =========================================================================
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';
$filter_status = isset($_GET['stts_aktif']) ? trim($_GET['stts_aktif']) : 'AKTIF';
$filter_lengkap = isset($_GET['kelengkapan']) ? trim($_GET['kelengkapan']) : '';

$status_options = ['AKTIF', 'CUTI', 'KELUAR', 'TENAGA LUAR', 'NON AKTIF'];
if ($filter_status !== '' && $filter_status !== 'ALL' && !in_array($filter_status, $status_options, true)) {
    $filter_status = 'AKTIF';
}

$where = [];
$params = [];
$types = '';

if ($filter_status !== '' && $filter_status !== 'ALL') {
    $where[] = "pg.stts_aktif = ?";
    $params[] = $filter_status;
    $types .= 's';
}

if ($keyword !== '') {
    $kw = '%' . $keyword . '%';
    $where[] = "(pg.nik LIKE ? OR pg.nama LIKE ? OR pg.no_ktp LIKE ? OR pt.no_telp LIKE ? OR d.no_telp LIKE ?)";
    array_push($params, $kw, $kw, $kw, $kw, $kw);
    $types .= 'sssss';
}

$sql = "SELECT
            pg.id,
            pg.nik,
            pg.nama,
            pg.stts_aktif,
            pg.no_ktp,
            pt.nip AS in_petugas,
            pt.no_telp AS telp_petugas,
            d.kd_dokter AS in_dokter,
            d.no_telp AS telp_dokter
        FROM pegawai pg
        LEFT JOIN petugas pt ON pg.nik = pt.nip
        LEFT JOIN dokter d ON pg.nik = d.kd_dokter"
        . (!empty($where) ? " WHERE " . implode(' AND ', $where) : '')
        . " ORDER BY pg.nama ASC, pg.nik ASC";

$all_rows = [];
$stmt = mysqli_prepare($koneksi, $sql);
if ($stmt) {
    if ($types !== '') {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    if ($res) {
        while ($r = mysqli_fetch_assoc($res)) {
            $has_ptg = !empty($r['in_petugas']);
            $has_dok = !empty($r['in_dokter']);

            // Ambil no_telp dari petugas atau dokter
            $telp = '';
            if (!isEmptyVal($r['telp_petugas'])) {
                $telp = trim((string)$r['telp_petugas']);
            } elseif (!isEmptyVal($r['telp_dokter'])) {
                $telp = trim((string)$r['telp_dokter']);
            } elseif ($has_ptg && $r['telp_petugas'] !== null) {
                $telp = trim((string)$r['telp_petugas']);
            } elseif ($has_dok && $r['telp_dokter'] !== null) {
                $telp = trim((string)$r['telp_dokter']);
            }

            $ktp = trim((string)$r['no_ktp']);
            $telp_kosong = isEmptyVal($telp);
            $ktp_kosong = isEmptyVal($ktp);
            $ktp_digits = preg_replace('/[^0-9]/', '', $ktp);
            $ktp_invalid_len = (!$ktp_kosong && strlen($ktp_digits) !== 16);

            $r['no_telp_view'] = ($telp === '-') ? '' : $telp;
            $r['no_ktp_view'] = ($ktp === '-') ? '' : $ktp;
            $r['can_edit_telp'] = ($has_ptg || $has_dok);
            $r['telp_source'] = ($has_ptg && $has_dok) ? 'petugas & dokter' : ($has_ptg ? 'petugas' : ($has_dok ? 'dokter' : 'belum ada di petugas/dokter'));
            $r['telp_kosong'] = $telp_kosong;
            $r['ktp_kosong'] = $ktp_kosong;
            $r['ktp_invalid_len'] = $ktp_invalid_len;

            $all_rows[] = $r;
        }
    }
    mysqli_stmt_close($stmt);
}

// Statistik sebelum filter kelengkapan
$stat_total = count($all_rows);
$stat_telp_kosong = 0;
$stat_ktp_kosong = 0;
$stat_ktp_invalid = 0;
$stat_lengkap = 0;

foreach ($all_rows as $r) {
    if ($r['telp_kosong']) $stat_telp_kosong++;
    if ($r['ktp_kosong']) $stat_ktp_kosong++;
    if ($r['ktp_invalid_len']) $stat_ktp_invalid++;
    if (!$r['telp_kosong'] && !$r['ktp_kosong'] && !$r['ktp_invalid_len']) $stat_lengkap++;
}

// Terapkan filter kelengkapan
$rows = [];
foreach ($all_rows as $r) {
    if ($filter_lengkap === 'belum_lengkap' && (!$r['telp_kosong'] && !$r['ktp_kosong'])) continue;
    if ($filter_lengkap === 'tanpa_telp' && !$r['telp_kosong']) continue;
    if ($filter_lengkap === 'tanpa_ktp' && !$r['ktp_kosong']) continue;
    if ($filter_lengkap === 'ktp_salah' && !$r['ktp_invalid_len']) continue;
    if ($filter_lengkap === 'lengkap' && ($r['telp_kosong'] || $r['ktp_kosong'] || $r['ktp_invalid_len'])) continue;
    $rows[] = $r;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Pegawai (No. Telp &amp; No. KTP) - <?= htmlspecialchars($nama_instansi) ?></title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            margin: 0;
            padding: 16px;
            background: linear-gradient(135deg, #0f172a 0%, #0d9488 100%);
            min-height: 100vh;
            color: #1e293b;
        }
        .container {
            max-width: 1320px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.25);
            overflow: hidden;
        }
        .header {
            background: linear-gradient(45deg, #0f766e, #0d9488);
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
        .header-links { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn-nav {
            background: rgba(255, 255, 255, 0.18);
            color: white;
            padding: 8px 14px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 700;
            font-size: 13px;
            border: 1px solid rgba(255, 255, 255, 0.35);
        }
        .btn-nav:hover { background: rgba(255, 255, 255, 0.28); }
        .content { padding: 22px 26px; }

        /* Stats Cards */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(195px, 1fr));
            gap: 12px;
            margin-bottom: 18px;
        }
        .stat-card {
            padding: 15px 17px;
            border-radius: 10px;
            color: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .stat-total { background: linear-gradient(45deg, #0284c7, #0369a1); }
        .stat-ok { background: linear-gradient(45deg, #059669, #047857); }
        .stat-telp { background: linear-gradient(45deg, #d97706, #b45309); }
        .stat-ktp { background: linear-gradient(45deg, #dc2626, #b91c1c); }
        .stat-label { font-size: 12px; opacity: 0.92; }
        .stat-value { font-size: 25px; font-weight: 800; margin-top: 2px; }
        .stat-sub { font-size: 11px; opacity: 0.85; }

        /* Info Banner */
        .info-note {
            background: #f0fdfa;
            border: 1px solid #99f6e4;
            color: #115e59;
            padding: 11px 15px;
            border-radius: 10px;
            font-size: 12.6px;
            margin-bottom: 18px;
            line-height: 1.5;
        }

        /* Filter Box */
        .filter-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 16px 18px;
            margin-bottom: 18px;
        }
        .filter-grid {
            display: grid;
            grid-template-columns: 1.6fr 1fr 1.2fr auto;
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
            border-color: #0d9488;
        }

        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 12px;
        }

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
        .btn:disabled { opacity: 0.5; cursor: not-allowed; transform: none; }
        .btn-primary { background: #0d9488; color: white; }
        .btn-success { background: #059669; color: white; }
        .btn-secondary { background: #64748b; color: white; }
        .btn-sm { padding: 7px 12px; font-size: 12.2px; }

        /* Table */
        .table-wrap {
            overflow-x: auto;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            max-height: 68vh;
            overflow-y: auto;
        }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        thead th {
            position: sticky;
            top: 0;
            z-index: 5;
            background: #1e293b;
            color: white;
            padding: 12px 10px;
            text-align: left;
            white-space: nowrap;
        }
        tbody td {
            padding: 9px 10px;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: middle;
        }
        tbody tr:nth-child(even) { background: #f8fafc; }
        tbody tr.row-dirty { background: #fefce8 !important; }
        tbody tr.row-saved { background: #dcfce7 !important; transition: background 0.6s ease; }

        .cell-input {
            width: 100%;
            padding: 7px 10px;
            border: 1.5px solid #cbd5e1;
            border-radius: 7px;
            font-size: 13px;
            font-family: monospace;
            background: #fff;
            transition: border-color 0.15s ease;
        }
        .cell-input:focus {
            outline: none;
            border-color: #0d9488;
            box-shadow: 0 0 0 2px rgba(13, 148, 136, 0.15);
        }
        .cell-input.is-empty {
            border-color: #fca5a5;
            background: #fff5f5;
        }
        .cell-input.is-warn {
            border-color: #fbbf24;
            background: #fffbeb;
        }
        .cell-input:disabled {
            background: #f1f5f9;
            color: #94a3b8;
            cursor: not-allowed;
        }

        .sub-hint {
            font-size: 11px;
            color: #64748b;
            margin-top: 3px;
            display: flex;
            justify-content: space-between;
            gap: 6px;
        }
        .sub-hint.warn { color: #b45309; font-weight: 600; }
        .sub-hint.ok { color: #15803d; }

        .badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 5px;
            font-size: 10.5px;
            font-weight: 700;
            margin-left: 5px;
            vertical-align: middle;
        }
        .badge-aktif { background: #dcfce7; color: #166534; }
        .badge-non { background: #e2e8f0; color: #475569; }
        .row-status-text {
            font-size: 11px;
            font-weight: 700;
            margin-top: 3px;
            min-height: 15px;
        }

        .no-data {
            text-align: center;
            padding: 36px 20px;
            color: #64748b;
            font-style: italic;
        }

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
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25);
            display: none;
            max-width: 440px;
        }

        @media (max-width: 900px) {
            .filter-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h1>👥 Data Pegawai</h1>
            <p><?= htmlspecialchars($nama_instansi) ?></p>
        </div>
        <div class="header-links">
            <a href="kepegawaian.php" class="btn-nav">← Menu Kepegawaian</a>
            <a href="index.php" class="btn-nav">🏠 Menu Utama</a>
        </div>
    </div>

    <div class="content">
        <!-- Ringkasan Statistik -->
        <div class="stats-grid">
            <div class="stat-card stat-total">
                <div>
                    <div class="stat-label">Total Pegawai (Status Filter)</div>
                    <div class="stat-value"><?= number_format($stat_total) ?></div>
                    <div class="stat-sub">Menampilkan <?= number_format(count($rows)) ?> baris</div>
                </div>
                <div style="font-size:28px;">👥</div>
            </div>
            <div class="stat-card stat-ok">
                <div>
                    <div class="stat-label">Sudah Lengkap (Telp &amp; KTP 16 Digit)</div>
                    <div class="stat-value"><?= number_format($stat_lengkap) ?></div>
                    <div class="stat-sub"><?= $stat_total > 0 ? round(($stat_lengkap / $stat_total) * 100, 1) : 0 ?>% dari total</div>
                </div>
                <div style="font-size:28px;">✅</div>
            </div>
            <div class="stat-card stat-telp">
                <div>
                    <div class="stat-label">Belum Ada No. Telp</div>
                    <div class="stat-value"><?= number_format($stat_telp_kosong) ?></div>
                    <div class="stat-sub">Kosong / tanda "-"</div>
                </div>
                <div style="font-size:28px;">📞</div>
            </div>
            <div class="stat-card stat-ktp">
                <div>
                    <div class="stat-label">KTP Kosong / Belum 16 Digit</div>
                    <div class="stat-value"><?= number_format($stat_ktp_kosong + $stat_ktp_invalid) ?></div>
                    <div class="stat-sub">Kosong: <?= $stat_ktp_kosong ?> • ≠ 16 digit: <?= $stat_ktp_invalid ?></div>
                </div>
                <div style="font-size:28px;">🪪</div>
            </div>
        </div>

        <!-- Filter Form -->
        <form method="GET" class="filter-box">
            <div class="filter-grid">
                <div class="form-group">
                    <label for="keyword">🔎 Cari Pegawai (NIK / Nama / No. Telp / No. KTP)</label>
                    <input type="text" id="keyword" name="keyword" placeholder="Ketik NIK, nama pegawai, nomor HP, atau KTP..." value="<?= htmlspecialchars($keyword) ?>">
                </div>
                <div class="form-group">
                    <label for="stts_aktif">📌 Status Pegawai</label>
                    <select id="stts_aktif" name="stts_aktif">
                        <option value="ALL" <?= $filter_status === 'ALL' ? 'selected' : '' ?>>-- Semua Status --</option>
                        <?php foreach ($status_options as $st): ?>
                            <option value="<?= htmlspecialchars($st) ?>" <?= $filter_status === $st ? 'selected' : '' ?>><?= htmlspecialchars($st) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="kelengkapan">📋 Filter Kelengkapan Data</label>
                    <select id="kelengkapan" name="kelengkapan">
                        <option value="">-- Semua Data --</option>
                        <option value="belum_lengkap" <?= $filter_lengkap === 'belum_lengkap' ? 'selected' : '' ?>>Belum Lengkap (Telp / KTP kosong)</option>
                        <option value="tanpa_telp" <?= $filter_lengkap === 'tanpa_telp' ? 'selected' : '' ?>>Belum Ada No. Telp</option>
                        <option value="tanpa_ktp" <?= $filter_lengkap === 'tanpa_ktp' ? 'selected' : '' ?>>Belum Ada No. KTP</option>
                        <option value="ktp_salah" <?= $filter_lengkap === 'ktp_salah' ? 'selected' : '' ?>>No. KTP Tidak 16 Digit</option>
                        <option value="lengkap" <?= $filter_lengkap === 'lengkap' ? 'selected' : '' ?>>Sudah Lengkap (Telp &amp; KTP 16 Digit)</option>
                    </select>
                </div>
                <div style="display:flex; gap:8px;">
                    <button type="submit" class="btn btn-primary">🔍 Tampilkan</button>
                    <a href="pegawai.php" class="btn btn-secondary">🔄 Reset</a>
                </div>
            </div>
        </form>

        <!-- Toolbar -->
        <div class="toolbar">
            <div style="font-size:13px; color:#475569;">
                Menampilkan <strong><?= number_format(count($rows)) ?></strong> pegawai. Baris berwarna kuning menandakan ada perubahan yang belum disimpan.
            </div>
            <div>
                <button type="button" class="btn btn-success" id="btnSaveAll" onclick="simpanSemuaPerubahan()" disabled>
                    💾 Simpan Semua Perubahan (<span id="dirtyCount">0</span>)
                </button>
            </div>
        </div>

        <!-- Tabel Data Pegawai -->
        <div class="table-wrap">
            <table id="pegawaiTable">
                <thead>
                    <tr>
                        <th style="text-align:center; width:50px;">No</th>
                        <th style="width:185px;">NIK</th>
                        <th>Nama Pegawai</th>
                        <th style="width:210px;">No. Telp</th>
                        <th style="width:235px;">No. KTP</th>
                        <th style="text-align:center; width:130px;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="6" class="no-data">Tidak ada data pegawai sesuai filter yang dipilih.</td>
                    </tr>
                <?php else: ?>
                    <?php $no = 1; foreach ($rows as $r):
                        $ktp_len = strlen(preg_replace('/[^0-9]/', '', $r['no_ktp_view']));
                        $telp_class = $r['telp_kosong'] ? 'is-empty' : '';
                        $ktp_class = $r['ktp_kosong'] ? 'is-empty' : ($r['ktp_invalid_len'] ? 'is-warn' : '');
                    ?>
                    <tr data-id="<?= (int)$r['id'] ?>"
                        data-orig-telp="<?= htmlspecialchars($r['no_telp_view']) ?>"
                        data-orig-ktp="<?= htmlspecialchars($r['no_ktp_view']) ?>">
                        <td style="text-align:center; font-weight:700;"><?= $no++ ?></td>
                        <td style="font-family:monospace; font-weight:700; color:#0369a1;"><?= htmlspecialchars($r['nik']) ?></td>
                        <td>
                            <strong><?= htmlspecialchars($r['nama']) ?></strong>
                            <span class="badge <?= $r['stts_aktif'] === 'AKTIF' ? 'badge-aktif' : 'badge-non' ?>">
                                <?= htmlspecialchars($r['stts_aktif']) ?>
                            </span>
                        </td>
                        <td>
                            <input type="text"
                                   class="cell-input input-telp <?= $telp_class ?>"
                                   value="<?= htmlspecialchars($r['no_telp_view']) ?>"
                                   maxlength="13"
                                   placeholder="<?= $r['can_edit_telp'] ? 'Contoh: 081234567890' : 'Belum di petugas/dokter' ?>"
                                   <?= $r['can_edit_telp'] ? '' : 'disabled title="Pegawai belum terdaftar di tabel petugas atau dokter"' ?>>
                            <div class="sub-hint">
                                <span>Sumber: <?= htmlspecialchars($r['telp_source']) ?></span>
                            </div>
                        </td>
                        <td>
                            <input type="text"
                                   class="cell-input input-ktp <?= $ktp_class ?>"
                                   value="<?= htmlspecialchars($r['no_ktp_view']) ?>"
                                   maxlength="20"
                                   placeholder="16 digit NIK KTP...">
                            <div class="sub-hint ktp-hint <?= $ktp_len === 16 ? 'ok' : ($ktp_len > 0 ? 'warn' : '') ?>">
                                <span class="ktp-count"><?= $ktp_len > 0 ? ($ktp_len . ' digit' . ($ktp_len === 16 ? ' ✓' : ' (harusnya 16)')) : 'Belum diisi' ?></span>
                            </div>
                        </td>
                        <td style="text-align:center;">
                            <button type="button" class="btn btn-primary btn-sm btn-save-row" onclick="simpanBaris(this)">
                                💾 Simpan
                            </button>
                            <div class="row-status-text"></div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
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
    window._toastTimer = setTimeout(() => { t.style.display = 'none'; }, 3500);
}

function updateDirtyCount() {
    const dirtyRows = document.querySelectorAll('#pegawaiTable tbody tr.row-dirty');
    document.getElementById('dirtyCount').textContent = dirtyRows.length;
    document.getElementById('btnSaveAll').disabled = (dirtyRows.length === 0);
}

function refreshRowVisual(tr) {
    const inpTelp = tr.querySelector('.input-telp');
    const inpKtp = tr.querySelector('.input-ktp');
    const ktpHint = tr.querySelector('.ktp-hint');
    const ktpCount = tr.querySelector('.ktp-count');

    const curTelp = inpTelp ? inpTelp.value.trim() : '';
    const curKtp = inpKtp ? inpKtp.value.trim() : '';
    const origTelp = tr.dataset.origTelp || '';
    const origKtp = tr.dataset.origKtp || '';

    const isDirty = (curTelp !== origTelp) || (curKtp !== origKtp);
    tr.classList.toggle('row-dirty', isDirty);

    // Visual status No. Telp
    if (inpTelp && !inpTelp.disabled) {
        inpTelp.classList.toggle('is-empty', curTelp === '' || curTelp === '-');
    }

    // Visual status No. KTP
    if (inpKtp) {
        const digits = curKtp.replace(/[^0-9]/g, '');
        inpKtp.classList.remove('is-empty', 'is-warn');
        ktpHint.classList.remove('ok', 'warn');

        if (curKtp === '' || curKtp === '-') {
            inpKtp.classList.add('is-empty');
            ktpCount.textContent = 'Belum diisi';
        } else if (digits.length === 16) {
            ktpHint.classList.add('ok');
            ktpCount.textContent = '16 digit ✓';
        } else {
            inpKtp.classList.add('is-warn');
            ktpHint.classList.add('warn');
            ktpCount.textContent = digits.length + ' digit (harusnya 16)';
        }
    }

    updateDirtyCount();
}

// Pasang listener di seluruh input
document.querySelectorAll('#pegawaiTable tbody tr[data-id]').forEach(tr => {
    const inputs = tr.querySelectorAll('.input-telp, .input-ktp');
    inputs.forEach(inp => {
        inp.addEventListener('input', () => {
            tr.querySelector('.row-status-text').textContent = '';
            refreshRowVisual(tr);
        });
        inp.addEventListener('keydown', e => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const btn = tr.querySelector('.btn-save-row');
                if (btn) simpanBaris(btn);
            }
        });
    });
});

async function simpanBaris(btn) {
    const tr = btn.closest('tr');
    const id = tr.dataset.id;
    const inpTelp = tr.querySelector('.input-telp');
    const inpKtp = tr.querySelector('.input-ktp');
    const statusEl = tr.querySelector('.row-status-text');

    const no_telp = inpTelp ? inpTelp.value.trim() : '';
    const no_ktp = inpKtp ? inpKtp.value.trim() : '';

    btn.disabled = true;
    btn.textContent = '⏳...';
    statusEl.textContent = '';

    try {
        const body = new URLSearchParams({
            ajax: 'simpan_pegawai',
            id,
            no_telp,
            no_ktp
        });
        const resp = await fetch('pegawai.php', { method: 'POST', body });
        const res = await resp.json();

        if (res.ok) {
            if (inpTelp && !inpTelp.disabled) inpTelp.value = res.no_telp;
            if (inpKtp) inpKtp.value = res.no_ktp;
            tr.dataset.origTelp = inpTelp ? inpTelp.value.trim() : '';
            tr.dataset.origKtp = inpKtp ? inpKtp.value.trim() : '';
            refreshRowVisual(tr);

            tr.classList.add('row-saved');
            setTimeout(() => tr.classList.remove('row-saved'), 1400);

            statusEl.style.color = '#15803d';
            statusEl.textContent = '✅ Tersimpan';
            if (res.msg && res.msg !== 'Tersimpan') {
                showToast(res.msg);
            }
            return true;
        } else {
            statusEl.style.color = '#dc2626';
            statusEl.textContent = '❌ Gagal';
            showToast('❌ ' + (res.msg || 'Gagal menyimpan data'), true);
            return false;
        }
    } catch (err) {
        statusEl.style.color = '#dc2626';
        statusEl.textContent = '❌ Error';
        showToast('❌ Terjadi kesalahan koneksi ke server.', true);
        return false;
    } finally {
        btn.disabled = false;
        btn.textContent = '💾 Simpan';
    }
}

async function simpanSemuaPerubahan() {
    const dirtyRows = Array.from(document.querySelectorAll('#pegawaiTable tbody tr.row-dirty'));
    if (dirtyRows.length === 0) return;

    const btnAll = document.getElementById('btnSaveAll');
    btnAll.disabled = true;

    let okCount = 0;
    let failCount = 0;
    for (const tr of dirtyRows) {
        const btn = tr.querySelector('.btn-save-row');
        const ok = await simpanBaris(btn);
        if (ok) okCount++;
        else failCount++;
    }

    showToast(`Selesai menyimpan massal: ${okCount} berhasil` + (failCount > 0 ? `, ${failCount} gagal.` : '.'), failCount > 0);
    updateDirtyCount();
}

// Peringatkan jika meninggalkan halaman saat masih ada perubahan belum disimpan
window.addEventListener('beforeunload', function(e) {
    if (document.querySelectorAll('#pegawaiTable tbody tr.row-dirty').length > 0) {
        e.preventDefault();
        e.returnValue = '';
    }
});
</script>
</body>
</html>
<?php mysqli_close($koneksi); ?>
