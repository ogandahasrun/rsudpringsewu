<?php
// Handle AJAX request untuk panggil pasien - harus di paling atas
if (isset($_POST['action']) && $_POST['action'] === 'panggil_pasien') {
    if (ob_get_level()) {
        ob_end_clean();
    }

    header('Content-Type: application/json');
    header('Cache-Control: no-cache, must-revalidate');

    include 'koneksi.php';
    date_default_timezone_set('Asia/Jakarta');

    if (!isset($_POST['nama_pasien']) || empty($_POST['nama_pasien']) ||
        !isset($_POST['no_resep']) || empty($_POST['no_resep']) ||
        !isset($_POST['no_rawat']) || empty($_POST['no_rawat'])) {
        echo json_encode(['success' => false, 'message' => 'Data tidak lengkap']);
        exit;
    }

    $nama_pasien = $_POST['nama_pasien'];
    $no_resep = $_POST['no_resep'];
    $no_rawat = $_POST['no_rawat'];
    $kalimat_panggil = 'Pasien atas nama ' . $nama_pasien . ', silakan menuju loket farmasi.';
    $waktu_panggil = date('Y-m-d H:i:s');

    $insert_sql = "INSERT INTO antrian_panggilan_farmasi (nama_pasien, no_resep, no_rawat, kalimat_panggil, waktu_panggil, status_tampil) VALUES (?, ?, ?, ?, ?, 'belum')";

    $stmt = $koneksi->prepare($insert_sql);
    if ($stmt) {
        $stmt->bind_param("sssss", $nama_pasien, $no_resep, $no_rawat, $kalimat_panggil, $waktu_panggil);

        if ($stmt->execute()) {
            // Hitung total panggilan untuk no_resep ini
            $cnt_sql = "SELECT COUNT(*) AS cnt FROM antrian_panggilan_farmasi WHERE no_resep = ?";
            $cnt_stmt = $koneksi->prepare($cnt_sql);
            $jumlah_panggil = 1;
            if ($cnt_stmt) {
                $cnt_stmt->bind_param("s", $no_resep);
                $cnt_stmt->execute();
                $cnt_res = $cnt_stmt->get_result();
                if ($cnt_row = $cnt_res->fetch_assoc()) {
                    $jumlah_panggil = (int)$cnt_row['cnt'];
                }
                $cnt_stmt->close();
            }

            echo json_encode([
                'success' => true,
                'message' => 'Panggilan berhasil dikirim ke display',
                'waktu_panggil_jam' => date('H:i:s', strtotime($waktu_panggil)),
                'jumlah_panggil' => $jumlah_panggil
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Gagal menyimpan panggilan']);
        }
        $stmt->close();
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal prepare statement']);
    }

    mysqli_close($koneksi);
    exit;
}

// Handle AJAX request untuk update penyerahan resep - harus di paling atas
if (isset($_POST['action']) && $_POST['action'] === 'update_penyerahan') {
    if (ob_get_level()) {
        ob_end_clean();
    }

    header('Content-Type: application/json');
    header('Cache-Control: no-cache, must-revalidate');

    include 'koneksi.php';

    if (!isset($_POST['no_resep']) || empty($_POST['no_resep'])) {
        echo json_encode(['success' => false, 'message' => 'No resep tidak valid']);
        exit;
    }

    $no_resep = $_POST['no_resep'];

    date_default_timezone_set('Asia/Jakarta');
    $current_date = date('Y-m-d');
    $current_time = date('H:i:s');

    $update_sql = "UPDATE resep_obat SET tgl_penyerahan = ?, jam_penyerahan = ? WHERE no_resep = ? LIMIT 1";

    $stmt = $koneksi->prepare($update_sql);
    if ($stmt) {
        $stmt->bind_param("sss", $current_date, $current_time, $no_resep);

        if ($stmt->execute()) {
            if ($stmt->affected_rows > 0) {
                echo json_encode(['success' => true, 'message' => 'Resep berhasil diserahkan']);
            } else {
                echo json_encode(['success' => false, 'message' => 'No resep tidak ditemukan']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'Gagal update database']);
        }
        $stmt->close();
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal prepare statement']);
    }

    mysqli_close($koneksi);
    exit;
}

ob_start();
include 'koneksi.php';
ob_end_clean();

date_default_timezone_set('Asia/Jakarta');
function tanggal_indo($tanggal) {
    $bulan = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
    ];
    $tgl = date('j', strtotime($tanggal));
    $bln = $bulan[(int)date('m', strtotime($tanggal))];
    $thn = date('Y', strtotime($tanggal));
    return "$tgl $bln $thn";
}

// Ambil filter dari form
$tgl_peresepan = isset($_GET['tgl_peresepan']) ? $_GET['tgl_peresepan'] : date('Y-m-d');
$status_filter = isset($_GET['status']) ? $_GET['status'] : 'ralan';

// Ambil nama organisasi dari database
$nama_organisasi = '';
$org_query = "SELECT nama_instansi FROM setting LIMIT 1";
$org_result = mysqli_query($koneksi, $org_query);
if ($org_result && mysqli_num_rows($org_result) > 0) {
    $org_row = mysqli_fetch_assoc($org_result);
    $nama_organisasi = $org_row['nama_instansi'];
}

// Ambil opsi status dari database
$status_options = [];
$status_query = "SELECT DISTINCT `status` FROM resep_obat ORDER BY `status`";
$status_result = mysqli_query($koneksi, $status_query);
while ($row = mysqli_fetch_assoc($status_result)) {
    if ($row['status'] !== '') $status_options[] = $row['status'];
}

// Query pasien berdasarkan tgl_peresepan beserta riwayat panggilan di antrian_panggilan_farmasi
$sql = "SELECT
    resep_obat.no_resep,
    resep_obat.tgl_peresepan,
    resep_obat.jam_peresepan,
    reg_periksa.no_rawat,
    reg_periksa.kd_poli,
    pasien.no_rkm_medis,
    pasien.nm_pasien,
    resep_obat.`status`,
    resep_obat.tgl_penyerahan,
    (SELECT COUNT(*) FROM antrian_panggilan_farmasi apf WHERE apf.no_resep = resep_obat.no_resep) AS jumlah_panggil,
    (SELECT MAX(apf.waktu_panggil) FROM antrian_panggilan_farmasi apf WHERE apf.no_resep = resep_obat.no_resep) AS terakhir_panggil
FROM
    resep_obat
INNER JOIN reg_periksa ON resep_obat.no_rawat = reg_periksa.no_rawat
INNER JOIN pasien ON reg_periksa.no_rkm_medis = pasien.no_rkm_medis
WHERE
    resep_obat.tgl_penyerahan = '0000-00-00'
    AND resep_obat.tgl_peresepan = ?
    AND reg_periksa.kd_poli NOT IN ('HDL', 'TLM', 'IGDK')
";

$params = [$tgl_peresepan];
$types = "s";

if ($status_filter !== '') {
    $sql .= " AND resep_obat.`status` = ?";
    $params[] = $status_filter;
    $types .= "s";
}

$sql .= " ORDER BY resep_obat.`status` ASC, resep_obat.tgl_peresepan ASC, resep_obat.jam_peresepan ASC";

$stmt = $koneksi->prepare($sql);
$belum_dipanggil = [];
$sudah_dipanggil = [];
$total_resep = 0;

if ($stmt) {
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $total_resep++;
            if ((int)$row['jumlah_panggil'] > 0) {
                $sudah_dipanggil[] = $row;
            } else {
                $belum_dipanggil[] = $row;
            }
        }
    }
}

// Urutkan sisi kanan (sudah dipanggil tapi belum diserahkan) berdasarkan waktu panggil terakhir DESC
usort($sudah_dipanggil, function($a, $b) {
    return strcmp($b['terakhir_panggil'] ?? '', $a['terakhir_panggil'] ?? '');
});
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Konsol Antrian Farmasi</title>
    <meta http-equiv="refresh" content="30">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <style>
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f1f5f9;
            margin: 0;
            padding: 15px 15px 55px 15px;
        }
        .container {
            max-width: 100%;
            margin: auto;
            background: white;
            padding: 20px;
            border-radius: 12px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
        }
        .title {
            text-align: center;
            margin-bottom: 6px;
            font-size: 24px;
            font-weight: bold;
            color: #15803d;
        }
        .subtitle {
            text-align: center;
            color: #64748b;
            font-size: 14px;
            margin-bottom: 4px;
        }
        .date {
            text-align: center;
            color: #475569;
            font-size: 15px;
            font-weight: 600;
            margin-bottom: 16px;
        }
        form {
            text-align: center;
            margin-bottom: 18px;
            background: #f8fafc;
            padding: 12px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
        }
        form label {
            margin-right: 6px;
            font-weight: 600;
            font-size: 13.5px;
        }
        form input, form select {
            margin-right: 14px;
            padding: 7px 11px;
            border-radius: 6px;
            border: 1px solid #cbd5e1;
            font-size: 13.5px;
        }
        form button {
            padding: 7px 18px;
            background: #16a34a;
            color: #fff;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
            font-size: 13.5px;
        }
        form button:hover {
            background: #15803d;
        }
        .stats-container {
            display: flex;
            gap: 14px;
            margin-bottom: 18px;
            justify-content: center;
            flex-wrap: wrap;
        }
        .stat-card {
            color: white;
            padding: 12px 22px;
            border-radius: 8px;
            text-align: center;
            min-width: 160px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.08);
        }
        .stat-total {
            background: linear-gradient(45deg, #334155, #475569);
        }
        .stat-left {
            background: linear-gradient(45deg, #0284c7, #0ea5e9);
        }
        .stat-right {
            background: linear-gradient(45deg, #d97706, #f59e0b);
        }
        .stat-number {
            font-size: 22px;
            font-weight: bold;
            display: block;
        }
        .stat-label {
            font-size: 12px;
            opacity: 0.95;
        }

        /* Layout Split 2 Kolom (Kiri & Kanan) */
        .split-layout {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
            align-items: start;
        }
        .panel {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        }
        .panel-header {
            padding: 12px 16px;
            color: #fff;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-weight: bold;
            font-size: 15px;
        }
        .panel-left .panel-header {
            background: linear-gradient(45deg, #0284c7, #0369a1);
        }
        .panel-right .panel-header {
            background: linear-gradient(45deg, #d97706, #b45309);
        }
        .panel-badge {
            background: rgba(255,255,255,0.22);
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 13px;
        }
        .table-wrap {
            overflow-x: auto;
            max-height: 70vh;
            overflow-y: auto;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            background-color: white;
            font-size: 12.5px;
        }
        th {
            position: sticky;
            top: 0;
            z-index: 2;
            color: white;
            padding: 10px 8px;
            text-align: left;
            font-weight: 600;
            white-space: nowrap;
        }
        .panel-left th {
            background-color: #0369a1;
        }
        .panel-right th {
            background-color: #b45309;
        }
        td {
            padding: 9px 8px;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: middle;
        }
        tr:hover {
            background-color: #f8fafc;
        }
        .no-data {
            text-align: center;
            padding: 30px 15px;
            color: #64748b;
            font-style: italic;
        }
        .action-cell {
            display: flex;
            gap: 6px;
            justify-content: center;
            flex-wrap: wrap;
        }
        .btn-panggil {
            background: #0284c7;
            color: white;
            border: none;
            padding: 6px 10px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 12px;
            font-weight: 600;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            white-space: nowrap;
        }
        .btn-panggil:hover {
            background: #0369a1;
        }
        .btn-panggil-ulang {
            background: #d97706;
        }
        .btn-panggil-ulang:hover {
            background: #b45309;
        }
        .btn-serahkan {
            background: #16a34a;
            color: white;
            border: none;
            padding: 6px 10px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 12px;
            font-weight: 600;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            white-space: nowrap;
        }
        .btn-serahkan:hover {
            background: #15803d;
        }
        .btn-panggil:disabled,
        .btn-serahkan:disabled {
            background: #94a3b8;
            cursor: not-allowed;
        }
        .call-info-badge {
            display: inline-block;
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fde68a;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 600;
            margin-top: 3px;
        }
        .poli-badge {
            background: #e2e8f0;
            color: #334155;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 600;
        }

        @media (max-width: 1100px) {
            .split-layout {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>

<div class="container">
    <div class="title">DASHBOARD KONSOL ANTRIAN FARMASI</div>
    <div class="subtitle"><?= htmlspecialchars($nama_organisasi) ?></div>
    <div class="date"><?= tanggal_indo($tgl_peresepan) ?></div>

    <!-- Filter Form -->
    <form method="get">
        <label for="tgl_peresepan">📅 Tanggal Peresepan:</label>
        <input type="date" id="tgl_peresepan" name="tgl_peresepan" value="<?= htmlspecialchars($tgl_peresepan) ?>" required>
        <label for="status">📋 Status Resep:</label>
        <select id="status" name="status">
            <option value="">Semua Status</option>
            <?php foreach ($status_options as $opt): ?>
                <option value="<?= htmlspecialchars($opt) ?>" <?= ($status_filter == $opt) ? 'selected' : '' ?>><?= htmlspecialchars($opt) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit">🔍 Filter</button>
    </form>

    <!-- Statistics Cards -->
    <div class="stats-container">
        <div class="stat-card stat-total">
            <span class="stat-number" id="stat-total"><?= $total_resep ?></span>
            <span class="stat-label">Total Belum Diserahkan</span>
        </div>
        <div class="stat-card stat-left">
            <span class="stat-number" id="stat-belum"><?= count($belum_dipanggil) ?></span>
            <span class="stat-label">Belum Dipanggil (Sisi Kiri)</span>
        </div>
        <div class="stat-card stat-right">
            <span class="stat-number" id="stat-sudah"><?= count($sudah_dipanggil) ?></span>
            <span class="stat-label">Sudah Dipanggil / Belum Hadir (Sisi Kanan)</span>
        </div>
    </div>

    <!-- Split 2 Kolom: Kiri (Belum Dipanggil) & Kanan (Sudah Dipanggil Belum Diserahkan) -->
    <div class="split-layout">
        <!-- SISI KIRI: BELUM DIPANGGIL -->
        <div class="panel panel-left">
            <div class="panel-header">
                <span>⏳ DAFTAR ANTRIAN BELUM DIPANGGIL</span>
                <span class="panel-badge" id="badge-count-left"><?= count($belum_dipanggil) ?> Pasien</span>
            </div>
            <div class="table-wrap">
                <table id="table-belum">
                    <thead>
                        <tr>
                            <th style="width: 36px; text-align: center;">No</th>
                            <th>No. Rawat &amp; RM</th>
                            <th>Nama Pasien</th>
                            <th>Poli / Status</th>
                            <th style="text-align: center;">No. Resep &amp; Jam</th>
                            <th style="text-align: center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="tbody-belum">
                        <?php if (!empty($belum_dipanggil)): ?>
                            <?php $noKiri = 1; foreach ($belum_dipanggil as $row): ?>
                                <tr id="row-<?= htmlspecialchars($row['no_resep']) ?>"
                                    data-noresep="<?= htmlspecialchars($row['no_resep']) ?>"
                                    data-norawat="<?= htmlspecialchars($row['no_rawat']) ?>"
                                    data-norm="<?= htmlspecialchars($row['no_rkm_medis']) ?>"
                                    data-nama="<?= htmlspecialchars($row['nm_pasien']) ?>"
                                    data-poli="<?= htmlspecialchars($row['kd_poli']) ?>"
                                    data-status="<?= htmlspecialchars($row['status']) ?>"
                                    data-jam="<?= date('H:i', strtotime($row['jam_peresepan'])) ?>">
                                    <td class="col-no" style="text-align: center; font-weight: bold;"><?= $noKiri++ ?></td>
                                    <td style="font-family: monospace;">
                                        <div><?= htmlspecialchars($row['no_rawat']) ?></div>
                                        <div style="color: #0369a1; font-weight: bold;">RM: <?= htmlspecialchars($row['no_rkm_medis']) ?></div>
                                    </td>
                                    <td style="font-weight: 600;"><?= htmlspecialchars($row['nm_pasien']) ?></td>
                                    <td>
                                        <div><?= htmlspecialchars($row['kd_poli']) ?></div>
                                        <span class="poli-badge"><?= htmlspecialchars($row['status']) ?></span>
                                    </td>
                                    <td style="text-align: center; font-size: 12px;">
                                        <div style="font-weight: 600;"><?= htmlspecialchars($row['no_resep']) ?></div>
                                        <div style="color: #64748b;"><?= date('H:i', strtotime($row['jam_peresepan'])) ?></div>
                                        <div class="call-status-slot"></div>
                                    </td>
                                    <td>
                                        <div class="action-cell">
                                            <button class="btn-panggil"
                                                    data-nama="<?= htmlspecialchars($row['nm_pasien']) ?>"
                                                    data-noresep="<?= htmlspecialchars($row['no_resep']) ?>"
                                                    data-norawat="<?= htmlspecialchars($row['no_rawat']) ?>"
                                                    title="Panggil pasien ke loket farmasi">
                                                🔊 Panggil
                                            </button>
                                            <button class="btn-serahkan"
                                                    data-no-resep="<?= htmlspecialchars($row['no_resep']) ?>"
                                                    data-nama="<?= htmlspecialchars($row['nm_pasien']) ?>"
                                                    data-jam="<?= date('H:i', strtotime($row['jam_peresepan'])) ?>"
                                                    title="Tandai resep sudah diserahkan">
                                                ✅ Serahkan
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr class="empty-row">
                                <td colspan="6" class="no-data">
                                    📋 Tidak ada antrian yang belum dipanggil.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- SISI KANAN: SUDAH DIPANGGIL NAMUN BELUM DISERAHKAN (PASIEN TIDAK HADIR SAAT DIPANGGIL) -->
        <div class="panel panel-right">
            <div class="panel-header">
                <span>🔔 SUDAH DIPANGGIL / BELUM DISERAHKAN (PASIEN BELUM HADIR)</span>
                <span class="panel-badge" id="badge-count-right"><?= count($sudah_dipanggil) ?> Pasien</span>
            </div>
            <div class="table-wrap">
                <table id="table-sudah">
                    <thead>
                        <tr>
                            <th style="width: 36px; text-align: center;">No</th>
                            <th>No. Rawat &amp; RM</th>
                            <th>Nama Pasien</th>
                            <th>Poli / Status</th>
                            <th style="text-align: center;">No. Resep &amp; Panggilan</th>
                            <th style="text-align: center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="tbody-sudah">
                        <?php if (!empty($sudah_dipanggil)): ?>
                            <?php $noKanan = 1; foreach ($sudah_dipanggil as $row):
                                $jamPanggilTerakhir = !empty($row['terakhir_panggil']) ? date('H:i:s', strtotime($row['terakhir_panggil'])) : '-';
                            ?>
                                <tr id="row-<?= htmlspecialchars($row['no_resep']) ?>"
                                    data-noresep="<?= htmlspecialchars($row['no_resep']) ?>"
                                    data-norawat="<?= htmlspecialchars($row['no_rawat']) ?>"
                                    data-norm="<?= htmlspecialchars($row['no_rkm_medis']) ?>"
                                    data-nama="<?= htmlspecialchars($row['nm_pasien']) ?>"
                                    data-poli="<?= htmlspecialchars($row['kd_poli']) ?>"
                                    data-status="<?= htmlspecialchars($row['status']) ?>"
                                    data-jam="<?= date('H:i', strtotime($row['jam_peresepan'])) ?>">
                                    <td class="col-no" style="text-align: center; font-weight: bold;"><?= $noKanan++ ?></td>
                                    <td style="font-family: monospace;">
                                        <div><?= htmlspecialchars($row['no_rawat']) ?></div>
                                        <div style="color: #b45309; font-weight: bold;">RM: <?= htmlspecialchars($row['no_rkm_medis']) ?></div>
                                    </td>
                                    <td style="font-weight: 600;"><?= htmlspecialchars($row['nm_pasien']) ?></td>
                                    <td>
                                        <div><?= htmlspecialchars($row['kd_poli']) ?></div>
                                        <span class="poli-badge"><?= htmlspecialchars($row['status']) ?></span>
                                    </td>
                                    <td style="text-align: center; font-size: 12px;">
                                        <div style="font-weight: 600;"><?= htmlspecialchars($row['no_resep']) ?></div>
                                        <div style="color: #64748b;">Resep: <?= date('H:i', strtotime($row['jam_peresepan'])) ?></div>
                                        <div class="call-status-slot">
                                            <span class="call-info-badge">
                                                Dipanggil <?= (int)$row['jumlah_panggil'] ?>x (<?= htmlspecialchars($jamPanggilTerakhir) ?>)
                                            </span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="action-cell">
                                            <button class="btn-panggil btn-panggil-ulang"
                                                    data-nama="<?= htmlspecialchars($row['nm_pasien']) ?>"
                                                    data-noresep="<?= htmlspecialchars($row['no_resep']) ?>"
                                                    data-norawat="<?= htmlspecialchars($row['no_rawat']) ?>"
                                                    title="Panggil ulang pasien">
                                                🔊 Panggil Ulang
                                            </button>
                                            <button class="btn-serahkan"
                                                    data-no-resep="<?= htmlspecialchars($row['no_resep']) ?>"
                                                    data-nama="<?= htmlspecialchars($row['nm_pasien']) ?>"
                                                    data-jam="<?= date('H:i', strtotime($row['jam_peresepan'])) ?>"
                                                    title="Tandai resep sudah diserahkan">
                                                ✅ Serahkan
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr class="empty-row">
                                <td colspan="6" class="no-data">
                                    📋 Belum ada pasien yang tertunda setelah dipanggil.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div style="position:fixed;left:0;right:0;bottom:0;background:#15803d;color:#fff;padding:8px 0;z-index:99;">
    <marquee behavior="scroll" direction="left" scrollamount="8" style="font-size:15px;font-family:Tahoma, Geneva, Verdana, sans-serif;">
        Mohon bersabar, kami dahulukan pasien DARURAT dan OPERASI
    </marquee>
</div>

<script>
$(document).ready(function() {
    function renumberAndRecount() {
        var countLeft = 0;
        $('#tbody-belum tr:not(.empty-row)').each(function(idx) {
            countLeft++;
            $(this).find('.col-no').text(idx + 1);
        });
        if (countLeft === 0 && $('#tbody-belum tr.empty-row').length === 0) {
            $('#tbody-belum').html('<tr class="empty-row"><td colspan="6" class="no-data">📋 Tidak ada antrian yang belum dipanggil.</td></tr>');
        }

        var countRight = 0;
        $('#tbody-sudah tr:not(.empty-row)').each(function(idx) {
            countRight++;
            $(this).find('.col-no').text(idx + 1);
        });
        if (countRight === 0 && $('#tbody-sudah tr.empty-row').length === 0) {
            $('#tbody-sudah').html('<tr class="empty-row"><td colspan="6" class="no-data">📋 Belum ada pasien yang tertunda setelah dipanggil.</td></tr>');
        }

        $('#stat-belum').text(countLeft);
        $('#stat-sudah').text(countRight);
        $('#stat-total').text(countLeft + countRight);
        $('#badge-count-left').text(countLeft + ' Pasien');
        $('#badge-count-right').text(countRight + ' Pasien');
    }

    // Delegated handler tombol panggil / panggil ulang
    $(document).on('click', '.btn-panggil', function() {
        var button = $(this);
        var namaPasien = button.data('nama');
        var noResep = button.data('noresep');
        var noRawat = button.data('norawat');
        var $tr = button.closest('tr');
        var isFromLeft = $tr.closest('tbody').attr('id') === 'tbody-belum';

        button.prop('disabled', true);
        button.html('📡 Mengirim...');

        $.ajax({
            url: window.location.href,
            type: 'POST',
            timeout: 5000,
            data: {
                action: 'panggil_pasien',
                nama_pasien: namaPasien,
                no_resep: noResep,
                no_rawat: noRawat
            },
            dataType: 'json',
            success: function(response) {
                if (response && response.success) {
                    var jmlPanggil = response.jumlah_panggil || 1;
                    var jamPanggil = response.waktu_panggil_jam || '';

                    // Update info badge panggilan pada baris
                    $tr.find('.call-status-slot').html(
                        '<span class="call-info-badge">Dipanggil ' + jmlPanggil + 'x (' + jamPanggil + ')</span>'
                    );

                    button.addClass('btn-panggil-ulang');
                    button.html('✅ Terkirim');

                    // Jika dipanggil dari tabel kiri (Belum Dipanggil), pindahkan baris ke tabel kanan (Sudah Dipanggil)
                    if (isFromLeft) {
                        $('#tbody-sudah tr.empty-row').remove();
                        $tr.fadeOut(150, function() {
                            $(this).prependTo('#tbody-sudah').fadeIn(150);
                            renumberAndRecount();
                        });
                    } else {
                        // Jika sudah di tabel kanan, pindahkan ke urutan paling atas tabel kanan
                        $tr.prependTo('#tbody-sudah');
                        renumberAndRecount();
                    }

                    setTimeout(function() {
                        button.prop('disabled', false);
                        button.html('🔊 Panggil Ulang');
                    }, 2000);
                } else {
                    var errorMsg = response && response.message ? response.message : 'Gagal mengirim panggilan';
                    alert('❌ Error: ' + errorMsg);
                    button.prop('disabled', false);
                    button.html(isFromLeft ? '🔊 Panggil' : '🔊 Panggil Ulang');
                }
            },
            error: function(xhr, status, error) {
                console.log('AJAX Error:', status, error);
                alert('❌ Gagal mengirim panggilan');
                button.prop('disabled', false);
                button.html(isFromLeft ? '🔊 Panggil' : '🔊 Panggil Ulang');
            }
        });
    });

    // Delegated handler untuk tombol serahkan
    $(document).on('click', '.btn-serahkan', function() {
        var button = $(this);
        var noResep = button.data('no-resep');
        var namaPasien = button.data('nama');
        var jamPeresepan = button.data('jam');

        if (confirm('Apakah Anda yakin resep No. ' + noResep + ' untuk pasien "' + namaPasien + '" (jam ' + jamPeresepan + ') sudah diserahkan?')) {
            button.prop('disabled', true);
            button.html('⏳ Processing...');

            $.ajax({
                url: window.location.href,
                type: 'POST',
                timeout: 3000,
                data: {
                    action: 'update_penyerahan',
                    no_resep: noResep
                },
                dataType: 'json',
                success: function(response) {
                    if (response && response.success) {
                        button.prop('disabled', true).html('✅ Berhasil');
                        var $tr = button.closest('tr');
                        $tr.fadeOut(150, function() {
                            $(this).remove();
                            renumberAndRecount();
                        });
                    } else {
                        var errorMsg = response && response.message ? response.message : 'Response tidak valid';
                        alert('❌ Error: ' + errorMsg);
                        button.prop('disabled', false);
                        button.html('✅ Serahkan');
                    }
                },
                error: function(xhr, status, error) {
                    var errorMsg = (status === 'timeout') ? 'Request timeout' : 'Terjadi kesalahan';
                    alert('❌ ' + errorMsg);
                    button.prop('disabled', false);
                    button.html('✅ Serahkan');
                }
            });
        }
    });
});
</script>

</body>
</html>
