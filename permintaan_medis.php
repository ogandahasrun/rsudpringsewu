<?php
session_start();
date_default_timezone_set('Asia/Jakarta');
include 'koneksi.php';

// ============================================================
// HELPER FUNCTIONS
// ============================================================
function pmJsonResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function pmGenerateNoPermintaan($koneksi, $tanggal) {
    $ymd = date('Ymd', strtotime($tanggal));
    $prefix = 'PM' . $ymd;
    $prefixEsc = mysqli_real_escape_string($koneksi, $prefix);

    $sql = "SELECT MAX(CAST(SUBSTRING(no_permintaan, 11) AS UNSIGNED)) AS max_seq
            FROM permintaan_medis
            WHERE no_permintaan LIKE '{$prefixEsc}%'
            FOR UPDATE";
    $res = mysqli_query($koneksi, $sql);
    $nextSeq = 1;
    if ($res && $row = mysqli_fetch_assoc($res)) {
        if ($row['max_seq'] !== null) {
            $nextSeq = ((int)$row['max_seq']) + 1;
        }
    }
    return $prefix . str_pad((string)$nextSeq, 3, '0', STR_PAD_LEFT);
}

// ============================================================
// AJAX ENDPOINTS
// ============================================================
if (isset($_GET['ajax'])) {
    $ajax = $_GET['ajax'];

    // 1. Pencarian barang sesuai tab (umum vs nk_psi) + stok tujuan & asal
    if ($ajax === 'search_items') {
        $tab = (isset($_GET['tab']) && $_GET['tab'] === 'nk_psi') ? 'nk_psi' : 'umum';
        $q = isset($_GET['q']) ? trim($_GET['q']) : '';
        $tujuan = isset($_GET['tujuan']) ? trim($_GET['tujuan']) : 'GO';
        $asal = isset($_GET['asal']) ? trim($_GET['asal']) : '';
        $subGol = isset($_GET['sub_gol']) ? strtoupper(trim($_GET['sub_gol'])) : '';

        $tujuanEsc = mysqli_real_escape_string($koneksi, $tujuan);
        $asalEsc = mysqli_real_escape_string($koneksi, $asal);

        $where = ["d.status = '1'"];
        if ($tab === 'nk_psi') {
            if ($subGol === 'NK' || $subGol === 'PSI') {
                $where[] = "d.kode_golongan = '{$subGol}'";
            } else {
                $where[] = "d.kode_golongan IN ('NK', 'PSI')";
            }
        } else {
            $where[] = "(d.kode_golongan IS NULL OR d.kode_golongan NOT IN ('NK', 'PSI'))";
        }

        if ($q !== '') {
            $qEsc = mysqli_real_escape_string($koneksi, $q);
            $where[] = "(d.kode_brng LIKE '%{$qEsc}%' OR d.nama_brng LIKE '%{$qEsc}%')";
        }

        // Wajib hanya tampilkan item dengan stok tersedia (> 0) di lokasi tujuan
        $having = "HAVING stok_tujuan > 0";
        $limit = ($tab === 'nk_psi') ? 100 : 60;

        $sql = "SELECT
                    d.kode_brng,
                    d.nama_brng,
                    d.kode_sat,
                    COALESCE(ks.satuan, d.kode_sat) AS nama_satuan,
                    COALESCE(d.kode_golongan, '-') AS kode_golongan,
                    COALESCE(gb.nama, '-') AS nama_golongan,
                    COALESCE(kb.nama, '-') AS nama_kategori,
                    COALESCE(SUM(CASE WHEN g.kd_bangsal = '{$tujuanEsc}' THEN g.stok ELSE 0 END), 0) AS stok_tujuan,
                    COALESCE(SUM(CASE WHEN g.kd_bangsal = '{$asalEsc}' THEN g.stok ELSE 0 END), 0) AS stok_asal
                FROM databarang d
                LEFT JOIN kodesatuan ks ON d.kode_sat = ks.kode_sat
                LEFT JOIN golongan_barang gb ON d.kode_golongan = gb.kode
                LEFT JOIN kategori_barang kb ON d.kode_kategori = kb.kode
                LEFT JOIN gudangbarang g ON d.kode_brng = g.kode_brng
                    AND g.kd_bangsal IN ('{$tujuanEsc}', '{$asalEsc}')
                WHERE " . implode(' AND ', $where) . "
                GROUP BY
                    d.kode_brng, d.nama_brng, d.kode_sat, ks.satuan,
                    d.kode_golongan, gb.nama, kb.nama
                {$having}
                ORDER BY " . ($tab === 'nk_psi' ? "d.kode_golongan ASC, d.nama_brng ASC" : "d.nama_brng ASC") . "
                LIMIT {$limit}";

        $items = [];
        $res = mysqli_query($koneksi, $sql);
        if (!$res) {
            pmJsonResponse(['ok' => false, 'message' => 'Gagal mencari barang: ' . mysqli_error($koneksi)], 500);
        }
        while ($row = mysqli_fetch_assoc($res)) {
            $row['stok_tujuan'] = (float)$row['stok_tujuan'];
            $row['stok_asal'] = (float)$row['stok_asal'];
            $items[] = $row;
        }
        pmJsonResponse(['ok' => true, 'tab' => $tab, 'items' => $items]);
    }

    // 2. Detail satu nomor permintaan (untuk modal lihat detail & cetak)
    if ($ajax === 'get_detail') {
        $noPerm = isset($_GET['no_permintaan']) ? trim($_GET['no_permintaan']) : '';
        if ($noPerm === '') {
            pmJsonResponse(['ok' => false, 'message' => 'Nomor permintaan tidak valid.'], 400);
        }
        $noEsc = mysqli_real_escape_string($koneksi, $noPerm);

        $qHead = "SELECT
                    pm.no_permintaan, pm.tanggal, pm.status,
                    pm.kd_bangsal, COALESCE(b1.nm_bangsal, pm.kd_bangsal) AS nm_asal,
                    pm.kd_bangsaltujuan, COALESCE(b2.nm_bangsal, pm.kd_bangsaltujuan) AS nm_tujuan,
                    pm.nip, COALESCE(p.nama, pm.nip) AS nm_pemohon
                  FROM permintaan_medis pm
                  LEFT JOIN bangsal b1 ON pm.kd_bangsal = b1.kd_bangsal
                  LEFT JOIN bangsal b2 ON pm.kd_bangsaltujuan = b2.kd_bangsal
                  LEFT JOIN pegawai p ON pm.nip = p.nik
                  WHERE pm.no_permintaan = '{$noEsc}'
                  LIMIT 1";
        $rHead = mysqli_query($koneksi, $qHead);
        $header = $rHead ? mysqli_fetch_assoc($rHead) : null;
        if (!$header) {
            pmJsonResponse(['ok' => false, 'message' => 'Data permintaan tidak ditemukan.'], 404);
        }

        $qDet = "SELECT
                    dp.kode_brng,
                    COALESCE(d.nama_brng, dp.kode_brng) AS nama_brng,
                    dp.kode_sat,
                    dp.jumlah,
                    dp.keterangan,
                    COALESCE(d.kode_golongan, '-') AS kode_golongan
                 FROM detail_permintaan_medis dp
                 LEFT JOIN databarang d ON dp.kode_brng = d.kode_brng
                 WHERE dp.no_permintaan = '{$noEsc}'
                 ORDER BY d.nama_brng ASC";
        $details = [];
        $nkPsiCount = 0;
        if ($rDet = mysqli_query($koneksi, $qDet)) {
            while ($row = mysqli_fetch_assoc($rDet)) {
                if (in_array($row['kode_golongan'], ['NK', 'PSI'], true)) {
                    $nkPsiCount++;
                }
                $row['jumlah'] = (float)$row['jumlah'];
                $details[] = $row;
            }
        }
        $totalDet = count($details);
        if ($nkPsiCount > 0 && $nkPsiCount === $totalDet) {
            $header['jenis_permintaan'] = 'NK / PSI';
        } elseif ($nkPsiCount > 0) {
            $header['jenis_permintaan'] = 'CAMPURAN (NK/PSI)';
        } else {
            $header['jenis_permintaan'] = 'UMUM';
        }
        pmJsonResponse(['ok' => true, 'header' => $header, 'details' => $details]);
    }

    // 3. Daftar riwayat permintaan terbaru
    if ($ajax === 'list_history') {
        $tglDari = isset($_GET['tgl_dari']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['tgl_dari'])
            ? $_GET['tgl_dari'] : date('Y-m-d', strtotime('-7 days'));
        $tglSampai = isset($_GET['tgl_sampai']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['tgl_sampai'])
            ? $_GET['tgl_sampai'] : date('Y-m-d');
        $filterJenis = isset($_GET['jenis']) ? $_GET['jenis'] : 'semua';

        $dEsc = mysqli_real_escape_string($koneksi, $tglDari);
        $sEsc = mysqli_real_escape_string($koneksi, $tglSampai);

        $sql = "SELECT
                    pm.no_permintaan,
                    pm.tanggal,
                    pm.status,
                    pm.kd_bangsal,
                    COALESCE(b1.nm_bangsal, pm.kd_bangsal) AS nm_asal,
                    pm.kd_bangsaltujuan,
                    COALESCE(b2.nm_bangsal, pm.kd_bangsaltujuan) AS nm_tujuan,
                    pm.nip,
                    COALESCE(p.nama, pm.nip) AS nm_pemohon,
                    COUNT(dp.kode_brng) AS jml_item,
                    SUM(CASE WHEN d.kode_golongan IN ('NK','PSI') THEN 1 ELSE 0 END) AS jml_nkpsi
                FROM permintaan_medis pm
                LEFT JOIN bangsal b1 ON pm.kd_bangsal = b1.kd_bangsal
                LEFT JOIN bangsal b2 ON pm.kd_bangsaltujuan = b2.kd_bangsal
                LEFT JOIN pegawai p ON pm.nip = p.nik
                LEFT JOIN detail_permintaan_medis dp ON dp.no_permintaan = pm.no_permintaan
                LEFT JOIN databarang d ON dp.kode_brng = d.kode_brng
                WHERE pm.tanggal BETWEEN '{$dEsc}' AND '{$sEsc}'
                GROUP BY
                    pm.no_permintaan, pm.tanggal, pm.status,
                    pm.kd_bangsal, b1.nm_bangsal,
                    pm.kd_bangsaltujuan, b2.nm_bangsal,
                    pm.nip, p.nama
                ORDER BY pm.tanggal DESC, pm.no_permintaan DESC
                LIMIT 100";

        $rows = [];
        if ($res = mysqli_query($koneksi, $sql)) {
            while ($row = mysqli_fetch_assoc($res)) {
                $isNkPsi = ((int)$row['jml_nkpsi'] > 0);
                if ($filterJenis === 'nk_psi' && !$isNkPsi) continue;
                if ($filterJenis === 'umum' && $isNkPsi) continue;
                $row['jml_item'] = (int)$row['jml_item'];
                $row['jml_nkpsi'] = (int)$row['jml_nkpsi'];
                $row['is_nkpsi'] = $isNkPsi;
                $rows[] = $row;
            }
        }
        pmJsonResponse(['ok' => true, 'rows' => $rows]);
    }

    // 4. Simpan permintaan baru (POST JSON) dengan validasi ketat pemisahan Umum vs NK/PSI
    if ($ajax === 'save_permintaan' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $rawBody = file_get_contents('php://input');
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            pmJsonResponse(['ok' => false, 'message' => 'Format data tidak valid.'], 400);
        }

        $tab = (isset($payload['tab']) && $payload['tab'] === 'nk_psi') ? 'nk_psi' : 'umum';
        $tanggal = isset($payload['tanggal']) ? trim((string)$payload['tanggal']) : date('Y-m-d');
        $kdBangsal = isset($payload['kd_bangsal']) ? trim((string)$payload['kd_bangsal']) : '';
        $kdTujuan = isset($payload['kd_bangsaltujuan']) ? trim((string)$payload['kd_bangsaltujuan']) : '';
        $nip = isset($payload['nip']) ? trim((string)$payload['nip']) : '';
        $items = isset($payload['items']) && is_array($payload['items']) ? $payload['items'] : [];

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            pmJsonResponse(['ok' => false, 'message' => 'Format tanggal tidak valid (YYYY-MM-DD).'], 400);
        }
        if ($kdBangsal === '') {
            pmJsonResponse(['ok' => false, 'message' => 'Unit / Ruangan Peminta wajib dipilih.'], 400);
        }
        if ($kdTujuan === '') {
            pmJsonResponse(['ok' => false, 'message' => 'Unit Tujuan (Gudang) wajib dipilih.'], 400);
        }
        if ($nip === '') {
            pmJsonResponse(['ok' => false, 'message' => 'Pegawai Pemohon wajib dipilih.'], 400);
        }
        if (count($items) === 0) {
            pmJsonResponse(['ok' => false, 'message' => 'Daftar barang permintaan masih kosong.'], 400);
        }

        // Validasi keberadaan FK bangsal & pegawai
        $kbEsc = mysqli_real_escape_string($koneksi, $kdBangsal);
        $ktEsc = mysqli_real_escape_string($koneksi, $kdTujuan);
        $nipEsc = mysqli_real_escape_string($koneksi, $nip);

        $chkB1 = mysqli_query($koneksi, "SELECT kd_bangsal FROM bangsal WHERE kd_bangsal = '{$kbEsc}' LIMIT 1");
        if (!$chkB1 || mysqli_num_rows($chkB1) === 0) {
            pmJsonResponse(['ok' => false, 'message' => 'Kode unit peminta tidak ditemukan di master bangsal.'], 400);
        }
        $chkB2 = mysqli_query($koneksi, "SELECT kd_bangsal FROM bangsal WHERE kd_bangsal = '{$ktEsc}' LIMIT 1");
        if (!$chkB2 || mysqli_num_rows($chkB2) === 0) {
            pmJsonResponse(['ok' => false, 'message' => 'Kode unit tujuan tidak ditemukan di master bangsal.'], 400);
        }
        $chkPeg = mysqli_query($koneksi, "SELECT nik FROM pegawai WHERE nik = '{$nipEsc}' LIMIT 1");
        if (!$chkPeg || mysqli_num_rows($chkPeg) === 0) {
            pmJsonResponse(['ok' => false, 'message' => 'NIP/NIK pemohon tidak ditemukan di master pegawai.'], 400);
        }

        // Gabungkan jika ada kode_brng duplikat & validasi terhadap databarang + golongan NK/PSI
        $mergedItems = [];
        foreach ($items as $it) {
            $kode = isset($it['kode_brng']) ? trim((string)$it['kode_brng']) : '';
            $jml = isset($it['jumlah']) ? (float)$it['jumlah'] : 0;
            $ket = isset($it['keterangan']) ? mb_substr(trim((string)$it['keterangan']), 0, 150) : '';
            if ($kode === '' || $jml <= 0) {
                continue;
            }
            if (!isset($mergedItems[$kode])) {
                $mergedItems[$kode] = ['kode_brng' => $kode, 'jumlah' => $jml, 'keterangan' => $ket];
            } else {
                $mergedItems[$kode]['jumlah'] += $jml;
                if ($ket !== '' && $mergedItems[$kode]['keterangan'] === '') {
                    $mergedItems[$kode]['keterangan'] = $ket;
                }
            }
        }

        if (count($mergedItems) === 0) {
            pmJsonResponse(['ok' => false, 'message' => 'Tidak ada barang dengan jumlah lebih dari 0.'], 400);
        }

        $validatedRows = [];
        foreach ($mergedItems as $kode => $rowIn) {
            $kEsc = mysqli_real_escape_string($koneksi, $kode);
            $rBrg = mysqli_query($koneksi, "SELECT kode_brng, nama_brng, kode_sat, COALESCE(kode_golongan, '') AS kode_golongan FROM databarang WHERE kode_brng = '{$kEsc}' LIMIT 1");
            $brg = $rBrg ? mysqli_fetch_assoc($rBrg) : null;
            if (!$brg) {
                pmJsonResponse(['ok' => false, 'message' => "Barang dengan kode {$kode} tidak ditemukan di master databarang."], 400);
            }

            $isNkPsi = in_array($brg['kode_golongan'], ['NK', 'PSI'], true);
            if ($tab === 'umum' && $isNkPsi) {
                pmJsonResponse([
                    'ok' => false,
                    'message' => "Ditolak: '{$brg['nama_brng']}' termasuk golongan {$brg['kode_golongan']}. Barang NK/PSI wajib diinput pada Tab Khusus NK & PSI."
                ], 400);
            }
            if ($tab === 'nk_psi' && !$isNkPsi) {
                pmJsonResponse([
                    'ok' => false,
                    'message' => "Ditolak: '{$brg['nama_brng']}' bukan golongan NK/PSI. Barang umum wajib diinput pada Tab Barang Umum."
                ], 400);
            }

            // Validasi ketat stok aktual di lokasi tujuan (stok > 0 dan jumlah minta <= stok tujuan)
            $rStok = mysqli_query(
                $koneksi,
                "SELECT COALESCE(SUM(stok), 0) AS stok_tujuan FROM gudangbarang WHERE kode_brng = '{$kEsc}' AND kd_bangsal = '{$ktEsc}'"
            );
            $stokRow = $rStok ? mysqli_fetch_assoc($rStok) : null;
            $stokTujuan = $stokRow ? (float)$stokRow['stok_tujuan'] : 0.0;

            if ($stokTujuan <= 0) {
                pmJsonResponse([
                    'ok' => false,
                    'message' => "Ditolak: Stok '{$brg['nama_brng']}' di lokasi tujuan ({$kdTujuan}) kosong (0). Hanya item dengan stok tersedia yang boleh diminta."
                ], 400);
            }
            if ($rowIn['jumlah'] > $stokTujuan) {
                $jmlFmt = rtrim(rtrim(number_format($rowIn['jumlah'], 2, ',', '.'), '0'), ',');
                $stokFmt = rtrim(rtrim(number_format($stokTujuan, 2, ',', '.'), '0'), ',');
                pmJsonResponse([
                    'ok' => false,
                    'message' => "Ditolak: Jumlah minta '{$brg['nama_brng']}' ({$jmlFmt} {$brg['kode_sat']}) melebihi stok tersedia di lokasi tujuan {$kdTujuan} ({$stokFmt} {$brg['kode_sat']})."
                ], 400);
            }

            $validatedRows[] = [
                'kode_brng' => $brg['kode_brng'],
                'kode_sat' => $brg['kode_sat'],
                'jumlah' => $rowIn['jumlah'],
                'keterangan' => $rowIn['keterangan'],
            ];
        }

        // Simpan secara atomik dalam transaksi database
        mysqli_begin_transaction($koneksi);
        try {
            $noPermintaan = pmGenerateNoPermintaan($koneksi, $tanggal);
            $status = 'Baru';

            $stmtHead = mysqli_prepare(
                $koneksi,
                "INSERT INTO permintaan_medis (no_permintaan, kd_bangsal, nip, tanggal, status, kd_bangsaltujuan) VALUES (?, ?, ?, ?, ?, ?)"
            );
            if (!$stmtHead) {
                throw new Exception('Gagal menyiapkan query header: ' . mysqli_error($koneksi));
            }
            mysqli_stmt_bind_param($stmtHead, 'ssssss', $noPermintaan, $kdBangsal, $nip, $tanggal, $status, $kdTujuan);
            if (!mysqli_stmt_execute($stmtHead)) {
                throw new Exception('Gagal menyimpan header permintaan: ' . mysqli_stmt_error($stmtHead));
            }
            mysqli_stmt_close($stmtHead);

            $stmtDet = mysqli_prepare(
                $koneksi,
                "INSERT INTO detail_permintaan_medis (no_permintaan, kode_brng, kode_sat, jumlah, keterangan) VALUES (?, ?, ?, ?, ?)"
            );
            if (!$stmtDet) {
                throw new Exception('Gagal menyiapkan query detail: ' . mysqli_error($koneksi));
            }
            foreach ($validatedRows as $vr) {
                mysqli_stmt_bind_param($stmtDet, 'sssds', $noPermintaan, $vr['kode_brng'], $vr['kode_sat'], $vr['jumlah'], $vr['keterangan']);
                if (!mysqli_stmt_execute($stmtDet)) {
                    throw new Exception('Gagal menyimpan detail barang ' . $vr['kode_brng'] . ': ' . mysqli_stmt_error($stmtDet));
                }
            }
            mysqli_stmt_close($stmtDet);

            mysqli_commit($koneksi);
            pmJsonResponse([
                'ok' => true,
                'no_permintaan' => $noPermintaan,
                'tab' => $tab,
                'jumlah_item' => count($validatedRows),
                'message' => "Permintaan {$noPermintaan} (" . ($tab === 'nk_psi' ? 'Khusus NK & PSI' : 'Barang Umum') . ") berhasil disimpan dengan " . count($validatedRows) . " item.",
            ]);
        } catch (Exception $ex) {
            mysqli_rollback($koneksi);
            pmJsonResponse(['ok' => false, 'message' => $ex->getMessage()], 500);
        }
    }

    pmJsonResponse(['ok' => false, 'message' => 'Aksi AJAX tidak dikenali.'], 400);
}

// ============================================================
// DATA MASTER UNTUK HALAMAN UTAMA
// ============================================================
$nama_instansi = 'RSUD PRINGSEWU';
$logo_src = '';
if ($resInst = mysqli_query($koneksi, "SELECT nama_instansi, logo FROM setting LIMIT 1")) {
    if ($rInst = mysqli_fetch_assoc($resInst)) {
        if (!empty($rInst['nama_instansi'])) $nama_instansi = $rInst['nama_instansi'];
        if (!empty($rInst['logo'])) $logo_src = 'data:image/png;base64,' . base64_encode($rInst['logo']);
    }
}

$bangsalList = [];
if ($resB = mysqli_query($koneksi, "SELECT kd_bangsal, nm_bangsal FROM bangsal WHERE status = '1' ORDER BY nm_bangsal ASC")) {
    while ($row = mysqli_fetch_assoc($resB)) {
        $bangsalList[] = $row;
    }
}

$pegawaiList = [];
$defaultNip = '';
$sessionUser = isset($_SESSION['username']) ? trim((string)$_SESSION['username']) : '';
if ($resP = mysqli_query($koneksi, "SELECT nik, nama, jbtn FROM pegawai WHERE stts_aktif = 'AKTIF' ORDER BY nama ASC")) {
    while ($row = mysqli_fetch_assoc($resP)) {
        $pegawaiList[] = $row;
        if ($sessionUser !== '' && strcasecmp($row['nik'], $sessionUser) === 0) {
            $defaultNip = $row['nik'];
        }
    }
}

$today = date('Y-m-d');
$weekAgo = date('Y-m-d', strtotime('-7 days'));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Permintaan Barang Medis (Umum &amp; NK/PSI) - <?php echo htmlspecialchars($nama_instansi); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #059669;
            --primary-dark: #065f46;
            --primary-light: #ecfdf5;
            --nkpsi: #b91c1c;
            --nkpsi-dark: #7f1d1d;
            --nkpsi-light: #fef2f2;
            --nkpsi-border: #fecaca;
            --bg-body: #f1f5f9;
            --surface: #ffffff;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --border: #e2e8f0;
            --radius: 12px;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            background: var(--bg-body);
            color: var(--text-main);
            padding: 18px 16px 40px;
        }
        .container { max-width: 1360px; margin: 0 auto; }

        /* Top bar & Header */
        .top-bar {
            display: flex; justify-content: space-between; align-items: center;
            flex-wrap: wrap; gap: 10px; margin-bottom: 16px;
        }
        .btn-nav {
            display: inline-flex; align-items: center; gap: 7px;
            padding: 8px 15px; border-radius: 999px; font-size: 13px; font-weight: 500;
            text-decoration: none; background: var(--surface); color: var(--text-main);
            border: 1px solid var(--border); box-shadow: 0 1px 2px rgba(0,0,0,0.05);
        }
        .btn-nav:hover { background: #f8fafc; border-color: #cbd5e1; }

        .header-card {
            background: linear-gradient(135deg, #065f46 0%, #0d9488 100%);
            color: #fff; border-radius: 14px; padding: 20px 24px;
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 14px; margin-bottom: 18px;
            box-shadow: 0 6px 18px rgba(6,95,70,0.18);
        }
        .header-left { display: flex; align-items: center; gap: 14px; }
        .header-logo {
            width: 48px; height: 48px; border-radius: 10px; background: #fff;
            padding: 4px; object-fit: contain;
        }
        .header-card h1 { font-size: 20px; font-weight: 700; line-height: 1.25; }
        .header-card p { font-size: 12.5px; opacity: 0.92; margin-top: 2px; }

        /* Tabs */
        .tabs-nav {
            display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 16px;
        }
        .tab-btn {
            flex: 1; min-width: 260px;
            display: flex; align-items: center; justify-content: space-between; gap: 10px;
            padding: 14px 18px; border-radius: 12px; border: 2px solid var(--border);
            background: var(--surface); cursor: pointer; text-align: left;
            font-family: inherit; transition: all 0.18s ease;
        }
        .tab-btn:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(0,0,0,0.06); }
        .tab-btn .tab-title { font-size: 14.5px; font-weight: 700; display: flex; align-items: center; gap: 8px; }
        .tab-btn .tab-sub { font-size: 11.5px; color: var(--text-muted); margin-top: 2px; }
        .tab-btn .tab-count {
            font-size: 12px; font-weight: 700; padding: 4px 11px; border-radius: 999px;
            background: #e2e8f0; color: #334155; white-space: nowrap;
        }
        .tab-btn.active-umum {
            border-color: var(--primary); background: var(--primary-light);
            box-shadow: 0 4px 14px rgba(5,150,105,0.16);
        }
        .tab-btn.active-umum .tab-title { color: var(--primary-dark); }
        .tab-btn.active-umum .tab-count { background: var(--primary); color: #fff; }

        .tab-btn.active-nkpsi {
            border-color: var(--nkpsi); background: var(--nkpsi-light);
            box-shadow: 0 4px 14px rgba(185,28,28,0.16);
        }
        .tab-btn.active-nkpsi .tab-title { color: var(--nkpsi-dark); }
        .tab-btn.active-nkpsi .tab-count { background: var(--nkpsi); color: #fff; }

        /* Banner mode */
        .mode-banner {
            border-radius: 10px; padding: 11px 16px; margin-bottom: 16px;
            font-size: 12.5px; display: flex; align-items: center; gap: 10px; line-height: 1.5;
        }
        .mode-banner.umum {
            background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46;
        }
        .mode-banner.nkpsi {
            background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b;
        }

        /* Cards & Layout */
        .card {
            background: var(--surface); border-radius: var(--radius);
            border: 1px solid var(--border); padding: 18px 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.04); margin-bottom: 16px;
        }
        .card-title {
            font-size: 14.5px; font-weight: 700; color: #0f172a;
            display: flex; align-items: center; justify-content: space-between;
            gap: 10px; margin-bottom: 14px; padding-bottom: 9px;
            border-bottom: 1px solid var(--border);
        }

        .form-grid {
            display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px;
        }
        .form-group { display: flex; flex-direction: column; gap: 4px; }
        .form-group label { font-size: 12px; font-weight: 600; color: #334155; }
        .form-control {
            padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px;
            font-size: 13px; font-family: inherit; width: 100%; background: #fff;
        }
        .form-control:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(5,150,105,0.12); }

        .workspace-grid {
            display: grid; grid-template-columns: 1.15fr 1fr; gap: 16px; align-items: start;
        }

        /* Search controls */
        .search-bar {
            display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-bottom: 12px;
        }
        .search-input-wrap { flex: 1; min-width: 200px; position: relative; }
        .search-input-wrap i {
            position: absolute; left: 11px; top: 50%; transform: translateY(-50%);
            color: #94a3b8; font-size: 13px;
        }
        .search-input-wrap input { padding-left: 32px; }
        .chk-inline {
            display: inline-flex; align-items: center; gap: 5px;
            font-size: 12px; color: #475569; cursor: pointer; user-select: none;
        }

        /* Tables */
        .table-wrap {
            max-height: 460px; overflow-y: auto; border: 1px solid var(--border); border-radius: 8px;
        }
        table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        th, td { padding: 8px 9px; border-bottom: 1px solid #f1f5f9; text-align: left; vertical-align: middle; }
        thead th {
            position: sticky; top: 0; z-index: 2;
            background: #f8fafc; color: #334155; font-weight: 700;
            border-bottom: 2px solid var(--border); font-size: 11.5px; text-transform: uppercase;
        }
        tbody tr:hover td { background: #f8fafc; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }

        /* Badges */
        .badge {
            display: inline-block; padding: 2px 7px; border-radius: 999px;
            font-size: 10.5px; font-weight: 700; white-space: nowrap;
        }
        .badge-nk { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .badge-psi { background: #ffedd5; color: #9a3412; border: 1px solid #fdba74; }
        .badge-umum { background: #e0f2fe; color: #075985; }
        .badge-baru { background: #fef3c7; color: #92400e; }
        .badge-disetujui { background: #dcfce7; color: #166534; }
        .badge-ditolak { background: #fee2e2; color: #991b1b; }
        .stok-zero { color: #dc2626; font-weight: 600; }
        .stok-ok { color: #059669; font-weight: 600; }

        /* Buttons */
        .btn {
            border: none; border-radius: 8px; padding: 8px 14px; font-size: 12.5px;
            font-weight: 600; font-family: inherit; cursor: pointer;
            display: inline-flex; align-items: center; gap: 6px; transition: all 0.15s ease;
        }
        .btn:disabled { opacity: 0.55; cursor: not-allowed; }
        .btn-primary { background: var(--primary); color: #fff; }
        .btn-primary:hover:not(:disabled) { background: var(--primary-dark); }
        .btn-nkpsi { background: var(--nkpsi); color: #fff; }
        .btn-nkpsi:hover:not(:disabled) { background: var(--nkpsi-dark); }
        .btn-outline { background: #fff; color: #334155; border: 1px solid #cbd5e1; }
        .btn-outline:hover:not(:disabled) { background: #f8fafc; }
        .btn-danger-soft { background: #fee2e2; color: #b91c1c; padding: 5px 8px; font-size: 11.5px; }
        .btn-danger-soft:hover { background: #fecaca; }
        .btn-sm { padding: 5px 10px; font-size: 11.5px; }

        .qty-input {
            width: 72px; padding: 5px 6px; border: 1px solid #cbd5e1; border-radius: 6px;
            font-size: 12.5px; text-align: right; font-family: inherit;
        }
        .ket-input {
            width: 100%; min-width: 110px; padding: 5px 7px; border: 1px solid #cbd5e1;
            border-radius: 6px; font-size: 12px; font-family: inherit;
        }

        /* Toast Alert */
        .toast {
            position: fixed; right: 20px; bottom: 20px; z-index: 9999;
            max-width: 440px; padding: 14px 18px; border-radius: 10px;
            color: #fff; font-size: 13px; line-height: 1.45;
            box-shadow: 0 10px 28px rgba(0,0,0,0.22); display: none;
        }
        .toast.success { background: #059669; }
        .toast.error { background: #dc2626; }
        .toast.info { background: #0284c7; }

        /* Modal */
        .modal-backdrop {
            position: fixed; inset: 0; background: rgba(15,23,42,0.55);
            display: none; align-items: center; justify-content: center;
            z-index: 9000; padding: 16px;
        }
        .modal-backdrop.open { display: flex; }
        .modal-box {
            background: #fff; border-radius: 14px; width: 100%; max-width: 820px;
            max-height: 90vh; display: flex; flex-direction: column;
            box-shadow: 0 20px 50px rgba(0,0,0,0.25); overflow: hidden;
        }
        .modal-header {
            padding: 15px 20px; background: #f8fafc; border-bottom: 1px solid var(--border);
            display: flex; justify-content: space-between; align-items: center;
        }
        .modal-body { padding: 18px 20px; overflow-y: auto; }
        .modal-footer {
            padding: 12px 20px; background: #f8fafc; border-top: 1px solid var(--border);
            display: flex; justify-content: flex-end; gap: 8px;
        }
        .detail-meta {
            display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px 16px;
            background: #f8fafc; border: 1px solid var(--border); border-radius: 8px;
            padding: 12px 14px; margin-bottom: 14px; font-size: 12.5px;
        }

        .empty-state {
            text-align: center; padding: 28px 14px; color: #94a3b8; font-size: 12.5px;
        }
        .warn-same-unit {
            display: none; margin-top: 10px; padding: 8px 12px; border-radius: 8px;
            background: #fef3c7; border: 1px solid #fcd34d; color: #92400e; font-size: 12px;
        }

        @media (max-width: 1080px) {
            .workspace-grid { grid-template-columns: 1fr; }
            .form-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 600px) {
            .form-grid { grid-template-columns: 1fr; }
            .detail-meta { grid-template-columns: 1fr; }
        }
        @media print {
            body * { visibility: hidden; }
            #modalDetail, #modalDetail * { visibility: visible; }
            #modalDetail { position: absolute; inset: 0; background: #fff; padding: 0; }
            .modal-box { box-shadow: none; max-width: 100%; max-height: none; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="top-bar">
        <a href="farmasi.php" class="btn-nav"><i class="fa-solid fa-arrow-left"></i> Kembali ke Menu Farmasi</a>
    </div>

    <div class="header-card">
        <div class="header-left">
            <?php if ($logo_src !== ''): ?>
                <img src="<?php echo $logo_src; ?>" alt="Logo" class="header-logo">
            <?php endif; ?>
            <div>
                <h1><i class="fa-solid fa-file-medical"></i> Permintaan Barang Medis</h1>
                <p><?php echo htmlspecialchars($nama_instansi); ?> — Pemisahan Otomatis Permintaan Barang Umum &amp; Khusus Narkotika (NK) / Psikotropika (PSI)</p>
            </div>
        </div>
        <div style="font-size:12.5px;text-align:right;">
            <div><i class="fa-regular fa-calendar"></i> <?php echo date('d-m-Y'); ?></div>
            <div style="opacity:0.88;">Status default: <b>Baru</b></div>
        </div>
    </div>

    <!-- 2 TAB UTAMA -->
    <div class="tabs-nav">
        <button type="button" id="tabBtnUmum" class="tab-btn active-umum" onclick="switchTab('umum')">
            <div>
                <div class="tab-title"><i class="fa-solid fa-boxes-stacked"></i> Tab 1: Permintaan Barang Umum</div>
                <div class="tab-sub">Seluruh obat &amp; BMHP aktif <b>tanpa</b> golongan NK &amp; PSI</div>
            </div>
            <span class="tab-count" id="badgeCountUmum">0 item</span>
        </button>

        <button type="button" id="tabBtnNkPsi" class="tab-btn" onclick="switchTab('nk_psi')">
            <div>
                <div class="tab-title"><i class="fa-solid fa-triangle-exclamation"></i> Tab 2: Khusus Narkotika (NK) &amp; Psikotropika (PSI)</div>
                <div class="tab-sub">Hanya obat golongan <b>NK</b> &amp; <b>PSI</b> — nomor permintaan terpisah</div>
            </div>
            <span class="tab-count" id="badgeCountNkPsi">0 item</span>
        </button>
    </div>

    <div id="modeBanner" class="mode-banner umum">
        <i class="fa-solid fa-circle-info"></i>
        <span id="modeBannerText"><b>Mode Barang Umum:</b> Pencarian dan penyimpanan hanya memproses obat/BMHP umum. Barang golongan Narkotika (NK) dan Psikotropika (PSI) tidak ditampilkan di tab ini.</span>
    </div>

    <!-- HEADER FORM PERMINTAAN -->
    <div class="card">
        <div class="card-title">
            <span><i class="fa-solid fa-clipboard-list"></i> Data Permintaan (Header)</span>
            <span style="font-size:12px;font-weight:500;color:#64748b;">No. Permintaan dibuat otomatis (<code>PMYYYYMMDDxxx</code>) saat disimpan</span>
        </div>
        <div class="form-grid">
            <div class="form-group">
                <label for="inpTanggal">Tanggal Permintaan</label>
                <input type="date" id="inpTanggal" class="form-control" value="<?php echo htmlspecialchars($today); ?>">
            </div>
            <div class="form-group">
                <label for="selAsal">Unit / Ruangan Peminta (<code>kd_bangsal</code>)</label>
                <select id="selAsal" class="form-control" onchange="onUnitChange()">
                    <option value="">-- Pilih Unit Peminta --</option>
                    <?php foreach ($bangsalList as $b): ?>
                        <option value="<?php echo htmlspecialchars($b['kd_bangsal']); ?>">
                            <?php echo htmlspecialchars($b['nm_bangsal'] . ' (' . $b['kd_bangsal'] . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="selTujuan">Unit Tujuan / Gudang (<code>kd_bangsaltujuan</code>)</label>
                <select id="selTujuan" class="form-control" onchange="onUnitChange()">
                    <?php foreach ($bangsalList as $b): ?>
                        <option value="<?php echo htmlspecialchars($b['kd_bangsal']); ?>" <?php echo $b['kd_bangsal'] === 'GO' ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($b['nm_bangsal'] . ' (' . $b['kd_bangsal'] . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="inpPegawaiSearch">Pegawai Pemohon (<code>nip</code>)</label>
                <input type="text" id="inpPegawaiSearch" class="form-control" list="pegawaiDataList"
                       placeholder="Ketik nama atau NIK pegawai..."
                       value="<?php
                           if ($defaultNip !== '') {
                               foreach ($pegawaiList as $p) {
                                   if ($p['nik'] === $defaultNip) {
                                       echo htmlspecialchars($p['nik'] . ' - ' . $p['nama']);
                                       break;
                                   }
                               }
                           }
                       ?>">
                <datalist id="pegawaiDataList">
                    <?php foreach ($pegawaiList as $p): ?>
                        <option value="<?php echo htmlspecialchars($p['nik'] . ' - ' . $p['nama']); ?>"><?php echo htmlspecialchars($p['jbtn']); ?></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
        </div>
        <div id="warnSameUnit" class="warn-same-unit">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <b>Perhatian:</b> Unit Peminta dan Unit Tujuan yang dipilih sama (atau tujuan bukan Gudang Obat <code>GO</code>). Pastikan pilihan tujuan sudah sesuai!
        </div>
    </div>

    <!-- WORKSPACE: KIRI PENCARIAN BARANG, KANAN KERANJANG PERMINTAAN -->
    <div class="workspace-grid">
        <!-- KIRI: KATALOG / PENCARIAN BARANG -->
        <div class="card">
            <div class="card-title">
                <span id="catalogTitle"><i class="fa-solid fa-magnifying-glass"></i> Daftar Barang Umum (Non NK/PSI)</span>
                <span id="catalogCount" style="font-size:12px;font-weight:500;color:#64748b;">Memuat...</span>
            </div>

            <div class="search-bar">
                <div class="search-input-wrap">
                    <i class="fa-solid fa-search"></i>
                    <input type="text" id="inpSearch" class="form-control" placeholder="Cari nama atau kode barang..." oninput="debouncedSearch()">
                </div>

                <select id="selSubGol" class="form-control" style="width:auto;display:none;" onchange="loadItems()">
                    <option value="">Semua (NK &amp; PSI)</option>
                    <option value="NK">Hanya Narkotika (NK)</option>
                    <option value="PSI">Hanya Psikotropika (PSI)</option>
                </select>

                <span class="badge" style="background:#dcfce7;color:#166534;padding:5px 10px;font-size:11px;">
                    <i class="fa-solid fa-lock"></i> Hanya stok tujuan &gt; 0 (maks. ≤ stok)
                </span>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Barang</th>
                            <th class="text-center">Gol</th>
                            <th class="text-right" title="Stok tersedia di unit tujuan">Stok Tujuan</th>
                            <th class="text-right" title="Stok saat ini di unit peminta">Stok Asal</th>
                            <th class="text-right">Jml Minta</th>
                            <th class="text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyCatalog">
                        <tr><td colspan="6" class="empty-state">Memuat daftar barang...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- KANAN: KERANJANG PERMINTAAN AKTIF -->
        <div class="card" id="cartCard">
            <div class="card-title">
                <span id="cartTitle"><i class="fa-solid fa-cart-plus"></i> Daftar Permintaan — Barang Umum</span>
                <button type="button" class="btn btn-outline btn-sm" onclick="clearCurrentCart()">
                    <i class="fa-solid fa-trash-can"></i> Kosongkan
                </button>
            </div>

            <div class="table-wrap" style="max-height:420px;">
                <table>
                    <thead>
                        <tr>
                            <th style="width:28px;">#</th>
                            <th>Barang</th>
                            <th class="text-right" style="width:82px;">Jumlah</th>
                            <th>Keterangan</th>
                            <th class="text-center" style="width:42px;"></th>
                        </tr>
                    </thead>
                    <tbody id="tbodyCart">
                        <tr><td colspan="5" class="empty-state">Belum ada barang ditambahkan ke daftar permintaan.</td></tr>
                    </tbody>
                </table>
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-top:14px;padding-top:12px;border-top:1px solid var(--border);">
                <div style="font-size:13px;color:#475569;">
                    Total item: <b id="cartSummaryCount">0</b> jenis barang
                </div>
                <button type="button" id="btnSimpan" class="btn btn-primary" onclick="submitPermintaan()">
                    <i class="fa-solid fa-floppy-disk"></i> Simpan Permintaan Barang Umum
                </button>
            </div>
        </div>
    </div>

    <!-- RIWAYAT PERMINTAAN TERBARU -->
    <div class="card">
        <div class="card-title">
            <span><i class="fa-solid fa-clock-rotate-left"></i> Riwayat Permintaan Barang Medis</span>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;font-weight:400;">
                <input type="date" id="histDari" class="form-control" style="width:auto;padding:5px 8px;font-size:12px;" value="<?php echo htmlspecialchars($weekAgo); ?>" onchange="loadHistory()">
                <span style="font-size:12px;color:#64748b;">s/d</span>
                <input type="date" id="histSampai" class="form-control" style="width:auto;padding:5px 8px;font-size:12px;" value="<?php echo htmlspecialchars($today); ?>" onchange="loadHistory()">
                <select id="histJenis" class="form-control" style="width:auto;padding:5px 8px;font-size:12px;" onchange="loadHistory()">
                    <option value="semua">Semua Jenis</option>
                    <option value="umum">Hanya Umum</option>
                    <option value="nk_psi">Hanya NK / PSI</option>
                </select>
                <button type="button" class="btn btn-outline btn-sm" onclick="loadHistory()"><i class="fa-solid fa-rotate"></i> Muat Ulang</button>
            </div>
        </div>

        <div class="table-wrap" style="max-height:360px;">
            <table>
                <thead>
                    <tr>
                        <th>No. Permintaan</th>
                        <th>Tanggal</th>
                        <th>Jenis</th>
                        <th>Unit Peminta</th>
                        <th>Unit Tujuan</th>
                        <th>Pemohon</th>
                        <th class="text-center">Jml Item</th>
                        <th class="text-center">Status</th>
                        <th class="text-center">Detail</th>
                    </tr>
                </thead>
                <tbody id="tbodyHistory">
                    <tr><td colspan="9" class="empty-state">Memuat riwayat permintaan...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- MODAL DETAIL PERMINTAAN -->
<div class="modal-backdrop" id="modalDetail" onclick="if(event.target===this) closeModal()">
    <div class="modal-box">
        <div class="modal-header">
            <h3 id="modalTitle" style="font-size:15.5px;color:#0f172a;">Detail Permintaan</h3>
            <button type="button" class="btn btn-outline btn-sm no-print" onclick="closeModal()"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="modal-body">
            <div class="detail-meta" id="modalMeta"></div>
            <div class="table-wrap" style="max-height:360px;">
                <table>
                    <thead>
                        <tr>
                            <th style="width:36px;">No</th>
                            <th>Kode</th>
                            <th>Nama Barang</th>
                            <th class="text-center">Gol</th>
                            <th class="text-right">Jumlah</th>
                            <th>Satuan</th>
                            <th>Keterangan</th>
                        </tr>
                    </thead>
                    <tbody id="modalTbody"></tbody>
                </table>
            </div>
        </div>
        <div class="modal-footer no-print">
            <button type="button" class="btn btn-outline" onclick="window.print()"><i class="fa-solid fa-print"></i> Cetak</button>
            <button type="button" class="btn btn-primary" onclick="closeModal()">Tutup</button>
        </div>
    </div>
</div>

<div id="toastBox" class="toast"></div>

<script>
const PEGAWAI_MAP = <?php
    $pMap = [];
    foreach ($pegawaiList as $p) {
        $pMap[$p['nik']] = $p['nama'];
    }
    echo json_encode($pMap, JSON_UNESCAPED_UNICODE);
?>;

let activeTab = 'umum'; // 'umum' | 'nk_psi'
const carts = {
    umum: [],
    nk_psi: []
};
let catalogItems = [];
let searchTimer = null;
let lastTujuan = document.getElementById('selTujuan') ? document.getElementById('selTujuan').value : 'GO';

function escHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function fmtNum(val) {
    const n = Number(val || 0);
    return Number.isInteger(n) ? n.toLocaleString('id-ID') : n.toLocaleString('id-ID', { maximumFractionDigits: 2 });
}

function showToast(msg, type = 'success') {
    const el = document.getElementById('toastBox');
    el.textContent = msg;
    el.className = 'toast ' + type;
    el.style.display = 'block';
    clearTimeout(el._timer);
    el._timer = setTimeout(() => { el.style.display = 'none'; }, 5000);
}

function switchTab(tab) {
    activeTab = tab;
    const btnUmum = document.getElementById('tabBtnUmum');
    const btnNkPsi = document.getElementById('tabBtnNkPsi');
    const banner = document.getElementById('modeBanner');
    const bannerText = document.getElementById('modeBannerText');
    const catTitle = document.getElementById('catalogTitle');
    const cartTitle = document.getElementById('cartTitle');
    const btnSimpan = document.getElementById('btnSimpan');
    const selSubGol = document.getElementById('selSubGol');

    if (tab === 'umum') {
        btnUmum.className = 'tab-btn active-umum';
        btnNkPsi.className = 'tab-btn';
        banner.className = 'mode-banner umum';
        bannerText.innerHTML = '<b>Mode Barang Umum:</b> Pencarian dan penyimpanan hanya memproses obat/BMHP umum. Barang golongan Narkotika (NK) dan Psikotropika (PSI) dipisahkan ke Tab 2.';
        catTitle.innerHTML = '<i class="fa-solid fa-magnifying-glass"></i> Daftar Barang Umum (Non NK/PSI)';
        cartTitle.innerHTML = '<i class="fa-solid fa-cart-plus"></i> Daftar Permintaan — Barang Umum';
        btnSimpan.className = 'btn btn-primary';
        btnSimpan.innerHTML = '<i class="fa-solid fa-floppy-disk"></i> Simpan Permintaan Barang Umum';
        selSubGol.style.display = 'none';
    } else {
        btnUmum.className = 'tab-btn';
        btnNkPsi.className = 'tab-btn active-nkpsi';
        banner.className = 'mode-banner nkpsi';
        bannerText.innerHTML = '<b>Mode Khusus Narkotika (NK) &amp; Psikotropika (PSI):</b> Permintaan disimpan sebagai dokumen <code>no_permintaan</code> tersendiri khusus obat NK &amp; PSI agar tertib administrasi &amp; pelaporan.';
        catTitle.innerHTML = '<i class="fa-solid fa-pills"></i> Daftar Obat Narkotika (NK) &amp; Psikotropika (PSI)';
        cartTitle.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> Daftar Permintaan — Khusus NK &amp; PSI';
        btnSimpan.className = 'btn btn-nkpsi';
        btnSimpan.innerHTML = '<i class="fa-solid fa-floppy-disk"></i> Simpan Permintaan Khusus NK &amp; PSI';
        selSubGol.style.display = 'inline-block';
    }

    document.getElementById('inpSearch').value = '';
    renderCart();
    loadItems();
}

function onUnitChange() {
    const asal = document.getElementById('selAsal').value;
    const tujuanEl = document.getElementById('selTujuan');
    const tujuan = tujuanEl.value;

    // Jika lokasi tujuan berubah saat keranjang sudah terisi, kosongkan keranjang agar batas stok selalu akurat
    const totalInCarts = carts.umum.length + carts.nk_psi.length;
    if (tujuan !== lastTujuan && totalInCarts > 0) {
        if (!confirm('Mengubah Unit Tujuan akan mengosongkan daftar barang di keranjang agar sesuai stok di tujuan baru. Lanjutkan?')) {
            tujuanEl.value = lastTujuan;
            return;
        }
        carts.umum = [];
        carts.nk_psi = [];
        renderCart();
    }
    lastTujuan = tujuan;

    const warn = document.getElementById('warnSameUnit');
    if ((asal !== '' && asal === tujuan) || (tujuan !== '' && tujuan !== 'GO')) {
        warn.style.display = 'block';
    } else {
        warn.style.display = 'none';
    }
    loadItems();
}

function debouncedSearch() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(loadItems, 240);
}

async function loadItems() {
    const q = document.getElementById('inpSearch').value.trim();
    const tujuan = document.getElementById('selTujuan').value || 'GO';
    const asal = document.getElementById('selAsal').value || '';
    const subGol = activeTab === 'nk_psi' ? document.getElementById('selSubGol').value : '';

    const tbody = document.getElementById('tbodyCatalog');
    tbody.innerHTML = '<tr><td colspan="6" class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i> Mencari barang...</td></tr>';

    try {
        const params = new URLSearchParams({
            ajax: 'search_items',
            tab: activeTab,
            q: q,
            tujuan: tujuan,
            asal: asal,
            sub_gol: subGol
        });
        const resp = await fetch('permintaan_medis.php?' + params.toString());
        const data = await resp.json();
        if (!data.ok) {
            tbody.innerHTML = '<tr><td colspan="6" class="empty-state">' + escHtml(data.message || 'Gagal memuat data.') + '</td></tr>';
            return;
        }
        catalogItems = data.items || [];
        document.getElementById('catalogCount').textContent = 'Tersedia ' + catalogItems.length + ' barang (stok > 0)';
        renderCatalog();
    } catch (err) {
        tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Gagal terhubung ke server.</td></tr>';
    }
}

function renderCatalog() {
    const tbody = document.getElementById('tbodyCatalog');
    if (catalogItems.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Tidak ada barang dengan stok tersedia (&gt; 0) di lokasi tujuan pada tab ini.</td></tr>';
        return;
    }

    const activeCart = carts[activeTab];
    const inCartQtyMap = new Map(activeCart.map(i => [i.kode_brng, Number(i.jumlah || 0)]));

    let html = '';
    catalogItems.forEach((item, idx) => {
        const gol = item.kode_golongan || '-';
        let golBadge = '<span class="badge badge-umum">' + escHtml(gol) + '</span>';
        if (gol === 'NK') golBadge = '<span class="badge badge-nk">NK</span>';
        else if (gol === 'PSI') golBadge = '<span class="badge badge-psi">PSI</span>';

        const inCartQty = inCartQtyMap.get(item.kode_brng) || 0;
        const sisaBoleh = Math.max(0, Number((item.stok_tujuan - inCartQty).toFixed(4)));
        const stokTujClass = item.stok_tujuan > 0 ? 'stok-ok' : 'stok-zero';
        const addedMark = inCartQty > 0
            ? ' <span style="font-size:10.5px;color:#059669;font-weight:700;">(di daftar: ' + fmtNum(inCartQty) + ')</span>'
            : '';
        const defaultVal = sisaBoleh >= 1 ? 1 : (sisaBoleh > 0 ? sisaBoleh : 0);

        html += `<tr>
            <td>
                <div style="font-weight:600;color:#0f172a;">${escHtml(item.nama_brng)}${addedMark}</div>
                <div style="font-size:11px;color:#64748b;"><code>${escHtml(item.kode_brng)}</code> &bull; ${escHtml(item.kode_sat)} &bull; ${escHtml(item.nama_kategori)}</div>
            </td>
            <td class="text-center">${golBadge}</td>
            <td class="text-right ${stokTujClass}">${fmtNum(item.stok_tujuan)}</td>
            <td class="text-right">${fmtNum(item.stok_asal)}</td>
            <td class="text-right">
                <input type="number" min="0.01" max="${sisaBoleh}" step="any" value="${defaultVal}" id="qty_${idx}" class="qty-input"
                       ${sisaBoleh <= 0 ? 'disabled' : ''}
                       onkeydown="if(event.key==='Enter'){event.preventDefault();addToCart(${idx});}">
            </td>
            <td class="text-center">
                <button type="button" class="btn ${activeTab === 'nk_psi' ? 'btn-nkpsi' : 'btn-primary'} btn-sm"
                        ${sisaBoleh <= 0 ? 'disabled title="Sudah mencapai batas maksimal stok tujuan"' : ''}
                        onclick="addToCart(${idx})">
                    <i class="fa-solid fa-plus"></i>
                </button>
            </td>
        </tr>`;
    });
    tbody.innerHTML = html;
}

function addToCart(catalogIdx) {
    const item = catalogItems[catalogIdx];
    if (!item) return;

    // Safeguard frontend pemisahan tab
    const isNkPsi = (item.kode_golongan === 'NK' || item.kode_golongan === 'PSI');
    if (activeTab === 'umum' && isNkPsi) {
        showToast('Barang NK/PSI hanya boleh ditambahkan di Tab 2 (Khusus NK & PSI).', 'error');
        return;
    }
    if (activeTab === 'nk_psi' && !isNkPsi) {
        showToast('Barang umum hanya boleh ditambahkan di Tab 1 (Barang Umum).', 'error');
        return;
    }

    if (item.stok_tujuan <= 0) {
        showToast('Stok barang di lokasi tujuan kosong (0).', 'error');
        return;
    }

    const qtyEl = document.getElementById('qty_' + catalogIdx);
    const qty = parseFloat(qtyEl ? qtyEl.value : '1');
    if (isNaN(qty) || qty <= 0) {
        showToast('Jumlah permintaan harus lebih dari 0.', 'error');
        if (qtyEl) qtyEl.focus();
        return;
    }

    const list = carts[activeTab];
    const existing = list.find(x => x.kode_brng === item.kode_brng);
    const newTotal = existing ? Number((existing.jumlah + qty).toFixed(4)) : qty;
    if (newTotal > item.stok_tujuan) {
        showToast('Jumlah minta "' + item.nama_brng + '" (' + fmtNum(newTotal) + ') melebihi stok tersedia di tujuan (' + fmtNum(item.stok_tujuan) + ' ' + item.kode_sat + ').', 'error');
        if (qtyEl) qtyEl.focus();
        return;
    }

    if (existing) {
        existing.jumlah = newTotal;
        existing.stok_tujuan = item.stok_tujuan;
    } else {
        list.push({
            kode_brng: item.kode_brng,
            nama_brng: item.nama_brng,
            kode_sat: item.kode_sat,
            kode_golongan: item.kode_golongan,
            stok_tujuan: item.stok_tujuan,
            jumlah: qty,
            keterangan: ''
        });
    }

    renderCart();
    renderCatalog();
}

function updateCartField(idx, field, value) {
    const list = carts[activeTab];
    if (!list[idx]) return;
    if (field === 'jumlah') {
        const n = parseFloat(value);
        const maxStok = Number(list[idx].stok_tujuan || 0);
        if (isNaN(n) || n <= 0) {
            list[idx].jumlah = 0;
        } else if (maxStok > 0 && n > maxStok) {
            showToast('Maksimal permintaan "' + list[idx].nama_brng + '" sesuai stok tujuan adalah ' + fmtNum(maxStok) + ' ' + list[idx].kode_sat + '.', 'error');
            list[idx].jumlah = maxStok;
            renderCart();
            renderCatalog();
        } else {
            list[idx].jumlah = n;
            renderCatalog();
        }
    } else {
        list[idx][field] = value;
    }
}

function removeFromCart(idx) {
    carts[activeTab].splice(idx, 1);
    renderCart();
    renderCatalog();
}

function clearCurrentCart() {
    if (carts[activeTab].length === 0) return;
    if (!confirm('Kosongkan seluruh daftar barang di tab ini?')) return;
    carts[activeTab] = [];
    renderCart();
    renderCatalog();
}

function renderCart() {
    document.getElementById('badgeCountUmum').textContent = carts.umum.length + ' item';
    document.getElementById('badgeCountNkPsi').textContent = carts.nk_psi.length + ' item';

    const list = carts[activeTab];
    document.getElementById('cartSummaryCount').textContent = list.length;

    const tbody = document.getElementById('tbodyCart');
    if (list.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" class="empty-state">Belum ada barang ditambahkan di tab ini.<br>Pilih barang di sisi kiri lalu klik tombol <b>+</b>.</td></tr>';
        return;
    }

    let html = '';
    list.forEach((item, idx) => {
        let golTag = '';
        if (item.kode_golongan === 'NK') golTag = ' <span class="badge badge-nk">NK</span>';
        else if (item.kode_golongan === 'PSI') golTag = ' <span class="badge badge-psi">PSI</span>';

        html += `<tr>
            <td>${idx + 1}</td>
            <td>
                <div style="font-weight:600;color:#0f172a;">${escHtml(item.nama_brng)}${golTag}</div>
                <div style="font-size:11px;color:#64748b;"><code>${escHtml(item.kode_brng)}</code> &bull; ${escHtml(item.kode_sat)}</div>
            </td>
            <td class="text-right">
                <input type="number" min="0.01" max="${escHtml(item.stok_tujuan)}" step="any" class="qty-input" value="${escHtml(item.jumlah)}"
                       onchange="updateCartField(${idx}, 'jumlah', this.value)">
                <div style="font-size:10.5px;color:#64748b;margin-top:2px;">Maks: ${fmtNum(item.stok_tujuan)}</div>
            </td>
            <td>
                <input type="text" maxlength="150" class="ket-input" placeholder="Opsional..." value="${escHtml(item.keterangan)}"
                       oninput="updateCartField(${idx}, 'keterangan', this.value)">
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-danger-soft" title="Hapus" onclick="removeFromCart(${idx})">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </td>
        </tr>`;
    });
    tbody.innerHTML = html;
}

function resolveSelectedNip() {
    const raw = document.getElementById('inpPegawaiSearch').value.trim();
    if (!raw) return '';
    // Format "NIK - NAMA"
    const dashIdx = raw.indexOf(' - ');
    if (dashIdx > 0) {
        const candidate = raw.substring(0, dashIdx).trim();
        if (PEGAWAI_MAP[candidate]) return candidate;
    }
    if (PEGAWAI_MAP[raw]) return raw;
    // Cari cocok persis nama
    const lower = raw.toLowerCase();
    for (const [nik, nama] of Object.entries(PEGAWAI_MAP)) {
        if (nama.toLowerCase() === lower) return nik;
    }
    return '';
}

async function submitPermintaan() {
    const list = carts[activeTab];
    if (list.length === 0) {
        showToast('Tambahkan minimal 1 barang sebelum menyimpan.', 'error');
        return;
    }

    const tanggal = document.getElementById('inpTanggal').value;
    const kdBangsal = document.getElementById('selAsal').value;
    const kdTujuan = document.getElementById('selTujuan').value;
    const nip = resolveSelectedNip();

    if (!tanggal) { showToast('Tanggal permintaan wajib diisi.', 'error'); return; }
    if (!kdBangsal) { showToast('Pilih Unit / Ruangan Peminta terlebih dahulu.', 'error'); return; }
    if (!kdTujuan) { showToast('Pilih Unit Tujuan (Gudang) terlebih dahulu.', 'error'); return; }
    if (!nip) {
        showToast('Pilih Pegawai Pemohon yang valid dari daftar.', 'error');
        document.getElementById('inpPegawaiSearch').focus();
        return;
    }

    const invalidQty = list.find(x => !x.jumlah || x.jumlah <= 0);
    if (invalidQty) {
        showToast('Jumlah permintaan untuk "' + invalidQty.nama_brng + '" harus lebih dari 0.', 'error');
        return;
    }
    const overStock = list.find(x => x.jumlah > x.stok_tujuan);
    if (overStock) {
        showToast('Jumlah minta "' + overStock.nama_brng + '" melebihi stok tersedia di lokasi tujuan (' + fmtNum(overStock.stok_tujuan) + ').', 'error');
        return;
    }

    if (kdBangsal === kdTujuan) {
        if (!confirm('Unit Peminta dan Unit Tujuan sama (' + kdBangsal + '). Yakin tetap ingin menyimpan?')) return;
    } else if (kdTujuan !== 'GO') {
        if (!confirm('Unit Tujuan bukan Gudang Obat (GO), melainkan ' + kdTujuan + '. Lanjutkan simpan?')) return;
    }

    const labelTab = activeTab === 'nk_psi' ? 'KHUSUS NK & PSI' : 'BARANG UMUM';
    if (!confirm('Simpan permintaan ' + labelTab + ' sebanyak ' + list.length + ' jenis barang?')) return;

    const btn = document.getElementById('btnSimpan');
    btn.disabled = true;

    try {
        const resp = await fetch('permintaan_medis.php?ajax=save_permintaan', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                tab: activeTab,
                tanggal: tanggal,
                kd_bangsal: kdBangsal,
                kd_bangsaltujuan: kdTujuan,
                nip: nip,
                items: list.map(i => ({
                    kode_brng: i.kode_brng,
                    jumlah: i.jumlah,
                    keterangan: i.keterangan || ''
                }))
            })
        });
        const data = await resp.json();
        if (data.ok) {
            showToast(data.message, 'success');
            carts[activeTab] = [];
            renderCart();
            renderCatalog();
            loadHistory();
            if (data.no_permintaan) {
                openDetail(data.no_permintaan);
            }
        } else {
            showToast(data.message || 'Gagal menyimpan permintaan.', 'error');
        }
    } catch (err) {
        showToast('Terjadi kesalahan jaringan saat menyimpan.', 'error');
    } finally {
        btn.disabled = false;
    }
}

async function loadHistory() {
    const dari = document.getElementById('histDari').value;
    const sampai = document.getElementById('histSampai').value;
    const jenis = document.getElementById('histJenis').value;
    const tbody = document.getElementById('tbodyHistory');
    tbody.innerHTML = '<tr><td colspan="9" class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i> Memuat riwayat...</td></tr>';

    try {
        const params = new URLSearchParams({
            ajax: 'list_history',
            tgl_dari: dari,
            tgl_sampai: sampai,
            jenis: jenis
        });
        const resp = await fetch('permintaan_medis.php?' + params.toString());
        const data = await resp.json();
        const rows = (data && data.rows) ? data.rows : [];
        if (rows.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="empty-state">Tidak ada data permintaan pada periode ini.</td></tr>';
            return;
        }

        let html = '';
        rows.forEach(r => {
            let jenisBadge = '<span class="badge badge-umum">UMUM</span>';
            if (r.jml_nkpsi > 0 && r.jml_nkpsi === r.jml_item) {
                jenisBadge = '<span class="badge badge-nk">KHUSUS NK/PSI</span>';
            } else if (r.jml_nkpsi > 0) {
                jenisBadge = '<span class="badge badge-psi">CAMPURAN (' + r.jml_nkpsi + ' NK/PSI)</span>';
            }
            let statusBadge = '<span class="badge badge-baru">' + escHtml(r.status) + '</span>';
            if (r.status === 'Disetujui') statusBadge = '<span class="badge badge-disetujui">Disetujui</span>';
            else if (r.status === 'Tidak Disetujui') statusBadge = '<span class="badge badge-ditolak">Tidak Disetujui</span>';

            html += `<tr>
                <td><code><b>${escHtml(r.no_permintaan)}</b></code></td>
                <td>${escHtml(r.tanggal)}</td>
                <td>${jenisBadge}</td>
                <td>${escHtml(r.nm_asal)} <small style="color:#64748b;">(${escHtml(r.kd_bangsal)})</small></td>
                <td>${escHtml(r.nm_tujuan)} <small style="color:#64748b;">(${escHtml(r.kd_bangsaltujuan)})</small></td>
                <td>${escHtml(r.nm_pemohon)}</td>
                <td class="text-center"><b>${r.jml_item}</b></td>
                <td class="text-center">${statusBadge}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-outline btn-sm" onclick="openDetail('${escHtml(r.no_permintaan)}')">
                        <i class="fa-solid fa-eye"></i> Detail
                    </button>
                </td>
            </tr>`;
        });
        tbody.innerHTML = html;
    } catch (err) {
        tbody.innerHTML = '<tr><td colspan="9" class="empty-state">Gagal memuat riwayat permintaan.</td></tr>';
    }
}

async function openDetail(noPermintaan) {
    const modal = document.getElementById('modalDetail');
    document.getElementById('modalTitle').textContent = 'Detail Permintaan ' + noPermintaan;
    document.getElementById('modalMeta').innerHTML = 'Memuat...';
    document.getElementById('modalTbody').innerHTML = '<tr><td colspan="7" class="empty-state">Memuat rincian...</td></tr>';
    modal.classList.add('open');

    try {
        const resp = await fetch('permintaan_medis.php?ajax=get_detail&no_permintaan=' + encodeURIComponent(noPermintaan));
        const data = await resp.json();
        if (!data.ok) {
            document.getElementById('modalMeta').innerHTML = escHtml(data.message || 'Gagal memuat detail.');
            return;
        }
        const h = data.header;
        let jenisModalBadge = '<span class="badge badge-umum">BARANG UMUM</span>';
        if (h.jenis_permintaan === 'NK / PSI') jenisModalBadge = '<span class="badge badge-nk">KHUSUS NK / PSI</span>';
        else if (h.jenis_permintaan === 'CAMPURAN (NK/PSI)') jenisModalBadge = '<span class="badge badge-psi">CAMPURAN (NK/PSI)</span>';
        document.getElementById('modalTitle').innerHTML =
            'Detail Permintaan <code>' + escHtml(h.no_permintaan) + '</code> ' + jenisModalBadge;

        document.getElementById('modalMeta').innerHTML = `
            <div><b>No. Permintaan:</b> ${escHtml(h.no_permintaan)}</div>
            <div><b>Tanggal:</b> ${escHtml(h.tanggal)}</div>
            <div><b>Unit Peminta:</b> ${escHtml(h.nm_asal)} (${escHtml(h.kd_bangsal)})</div>
            <div><b>Unit Tujuan:</b> ${escHtml(h.nm_tujuan)} (${escHtml(h.kd_bangsaltujuan)})</div>
            <div><b>Pemohon:</b> ${escHtml(h.nm_pemohon)} (${escHtml(h.nip)})</div>
            <div><b>Status:</b> ${escHtml(h.status)}</div>
        `;

        const dets = data.details || [];
        if (dets.length === 0) {
            document.getElementById('modalTbody').innerHTML = '<tr><td colspan="7" class="empty-state">Tidak ada item barang.</td></tr>';
            return;
        }
        let html = '';
        dets.forEach((d, idx) => {
            let gBadge = '<span class="badge badge-umum">' + escHtml(d.kode_golongan) + '</span>';
            if (d.kode_golongan === 'NK') gBadge = '<span class="badge badge-nk">NK</span>';
            else if (d.kode_golongan === 'PSI') gBadge = '<span class="badge badge-psi">PSI</span>';
            html += `<tr>
                <td>${idx + 1}</td>
                <td><code>${escHtml(d.kode_brng)}</code></td>
                <td><b>${escHtml(d.nama_brng)}</b></td>
                <td class="text-center">${gBadge}</td>
                <td class="text-right"><b>${fmtNum(d.jumlah)}</b></td>
                <td>${escHtml(d.kode_sat)}</td>
                <td>${escHtml(d.keterangan || '-')}</td>
            </tr>`;
        });
        document.getElementById('modalTbody').innerHTML = html;
    } catch (err) {
        document.getElementById('modalMeta').innerHTML = 'Gagal terhubung ke server.';
    }
}

function closeModal() {
    document.getElementById('modalDetail').classList.remove('open');
}

// Inisialisasi saat halaman dimuat
window.addEventListener('DOMContentLoaded', () => {
    loadItems();
    loadHistory();
});
</script>
</body>
</html>
