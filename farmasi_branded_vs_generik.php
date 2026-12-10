<?php
include 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// Ambil nama instansi
$nama_instansi = 'RSUD PRINGSEWU';
$q_inst = mysqli_query($koneksi, "SELECT nama_instansi FROM setting LIMIT 1");
if ($q_inst && $r_inst = mysqli_fetch_assoc($q_inst)) {
    $nama_instansi = $r_inst['nama_instansi'];
}

// =========================================================================
// AJAX: CARI OBAT DI databarang (ABAIKAN KODE INDUSTRI / GFN / NGFN)
// =========================================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'cari_obat') {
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
                d.h_beli,
                COALESCE(j.nama, '-') AS nm_jenis,
                COALESCE((SELECT SUM(gb.stok) FROM gudangbarang gb WHERE gb.kode_brng = d.kode_brng), 0) AS stok_total
              FROM databarang d
              LEFT JOIN jenis j ON d.kdjns = j.kdjns
              WHERE d.kode_kategori = 'OBT'
                AND (d.kode_brng LIKE ? OR d.nama_brng LIKE ?)
              ORDER BY
                (CASE WHEN d.status = '1' THEN 0 ELSE 1 END),
                (CASE WHEN d.nama_brng LIKE ? THEN 0 WHEN d.kode_brng LIKE ? THEN 1 ELSE 2 END),
                d.nama_brng ASC
              LIMIT 25";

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
                    'nm_jenis' => $row['nm_jenis'],
                    'status' => $row['status'],
                    'h_beli' => (float)$row['h_beli'],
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
// AJAX: DETAIL RESEP PENGGUNAAN OBAT BRANDED OLEH DOKTER
// =========================================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'detail_resep_branded') {
    header('Content-Type: application/json; charset=utf-8');
    $kb = trim((string)($_GET['kode_brng'] ?? ''));
    $kd_dok = trim((string)($_GET['kd_dokter'] ?? ''));
    $t1 = trim((string)($_GET['tgl_awal'] ?? date('Y-m-01')));
    $t2 = trim((string)($_GET['tgl_akhir'] ?? date('Y-m-d')));
    $st_l = trim((string)($_GET['status_lanjut'] ?? ''));

    if ($kb === '' || $kd_dok === '') {
        echo json_encode(['ok' => false, 'msg' => 'Parameter obat/dokter tidak lengkap.']);
        mysqli_close($koneksi);
        exit;
    }

    $st_cond = ($st_l === 'ralan' || $st_l === 'ranap') ? " AND ro.status = ?" : "";
    $sql_det = "SELECT * FROM (
                    SELECT
                        ro.no_resep,
                        ro.tgl_peresepan,
                        ro.jam_peresepan,
                        ro.no_rawat,
                        ro.status,
                        p.no_rkm_medis,
                        p.nm_pasien,
                        rd.jml,
                        'Non-Racik' AS jenis_resep
                    FROM resep_obat ro
                    INNER JOIN resep_dokter rd ON ro.no_resep = rd.no_resep
                    LEFT JOIN reg_periksa rp ON ro.no_rawat = rp.no_rawat
                    LEFT JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
                    WHERE ro.tgl_peresepan BETWEEN ? AND ?
                      AND ro.kd_dokter = ?
                      AND rd.kode_brng = ?
                      {$st_cond}
                    UNION ALL
                    SELECT
                        ro.no_resep,
                        ro.tgl_peresepan,
                        ro.jam_peresepan,
                        ro.no_rawat,
                        ro.status,
                        p.no_rkm_medis,
                        p.nm_pasien,
                        rdrd.jml,
                        'Racikan' AS jenis_resep
                    FROM resep_obat ro
                    INNER JOIN resep_dokter_racikan_detail rdrd ON ro.no_resep = rdrd.no_resep
                    LEFT JOIN reg_periksa rp ON ro.no_rawat = rp.no_rawat
                    LEFT JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
                    WHERE ro.tgl_peresepan BETWEEN ? AND ?
                      AND ro.kd_dokter = ?
                      AND rdrd.kode_brng = ?
                      {$st_cond}
                ) t
                ORDER BY t.tgl_peresepan DESC, t.jam_peresepan DESC
                LIMIT 200";

    $st = mysqli_prepare($koneksi, $sql_det);
    $list = [];
    if ($st) {
        if ($st_cond !== '') {
            mysqli_stmt_bind_param($st, 'ssssssssss', $t1, $t2, $kd_dok, $kb, $st_l, $t1, $t2, $kd_dok, $kb, $st_l);
        } else {
            mysqli_stmt_bind_param($st, 'ssssssss', $t1, $t2, $kd_dok, $kb, $t1, $t2, $kd_dok, $kb);
        }
        mysqli_stmt_execute($st);
        $rs = mysqli_stmt_get_result($st);
        if ($rs) {
            while ($r = mysqli_fetch_assoc($rs)) {
                $list[] = $r;
            }
        }
        mysqli_stmt_close($st);
    }
    echo json_encode(['ok' => true, 'rows' => $list]);
    mysqli_close($koneksi);
    exit;
}

// =========================================================================
// HANDLE FORM POST: TAMBAH, EDIT, HAPUS MAPPING
// =========================================================================
$flash_msg = '';
$flash_type = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $act = $_POST['action'];

    if ($act === 'tambah_mapping') {
        $kb_branded = trim((string)($_POST['kode_brng_branded'] ?? ''));
        $kb_generik = trim((string)($_POST['kode_brng_generik'] ?? ''));

        if ($kb_branded === '' || $kb_generik === '') {
            $flash_msg = '⚠️ Silakan pilih obat Branded dan obat Generik terlebih dahulu.';
            $flash_type = 'error';
        } elseif ($kb_branded === $kb_generik) {
            $flash_msg = '⚠️ Kode obat Branded dan Generik tidak boleh sama.';
            $flash_type = 'error';
        } else {
            $st = mysqli_prepare($koneksi, "INSERT IGNORE INTO farmasi_branded_vs_generik (kode_brng_branded, kode_brng_generik) VALUES (?, ?)");
            if ($st) {
                mysqli_stmt_bind_param($st, 'ss', $kb_branded, $kb_generik);
                if (mysqli_stmt_execute($st)) {
                    if (mysqli_stmt_affected_rows($st) > 0) {
                        $flash_msg = "✅ Mapping berhasil ditambahkan ({$kb_branded} ↔ {$kb_generik}).";
                        $flash_type = 'success';
                    } else {
                        $flash_msg = "ℹ️ Mapping {$kb_branded} ↔ {$kb_generik} sudah ada sebelumnya.";
                        $flash_type = 'info';
                    }
                } else {
                    $flash_msg = '❌ Gagal menambahkan mapping: ' . mysqli_stmt_error($st);
                    $flash_type = 'error';
                }
                mysqli_stmt_close($st);
            }
        }
    } elseif ($act === 'edit_mapping') {
        $old_b = trim((string)($_POST['old_branded'] ?? ''));
        $old_g = trim((string)($_POST['old_generik'] ?? ''));
        $new_b = trim((string)($_POST['kode_brng_branded'] ?? ''));
        $new_g = trim((string)($_POST['kode_brng_generik'] ?? ''));

        if ($old_b === '' || $old_g === '' || $new_b === '' || $new_g === '') {
            $flash_msg = '⚠️ Data obat Branded dan Generik wajib diisi.';
            $flash_type = 'error';
        } elseif ($new_b === $new_g) {
            $flash_msg = '⚠️ Kode obat Branded dan Generik tidak boleh sama.';
            $flash_type = 'error';
        } else {
            $st = mysqli_prepare($koneksi, "UPDATE farmasi_branded_vs_generik SET kode_brng_branded = ?, kode_brng_generik = ? WHERE kode_brng_branded = ? AND kode_brng_generik = ? LIMIT 1");
            if ($st) {
                mysqli_stmt_bind_param($st, 'ssss', $new_b, $new_g, $old_b, $old_g);
                if (mysqli_stmt_execute($st)) {
                    $flash_msg = "✅ Mapping berhasil diperbarui menjadi {$new_b} ↔ {$new_g}.";
                    $flash_type = 'success';
                } else {
                    $flash_msg = '❌ Gagal memperbarui mapping (kemungkinan pasangan sudah ada): ' . mysqli_stmt_error($st);
                    $flash_type = 'error';
                }
                mysqli_stmt_close($st);
            }
        }
    } elseif ($act === 'hapus_mapping') {
        $del_b = trim((string)($_POST['kode_brng_branded'] ?? ''));
        $del_g = trim((string)($_POST['kode_brng_generik'] ?? ''));
        if ($del_b !== '' && $del_g !== '') {
            $st = mysqli_prepare($koneksi, "DELETE FROM farmasi_branded_vs_generik WHERE kode_brng_branded = ? AND kode_brng_generik = ? LIMIT 1");
            if ($st) {
                mysqli_stmt_bind_param($st, 'ss', $del_b, $del_g);
                mysqli_stmt_execute($st);
                $aff = mysqli_stmt_affected_rows($st);
                mysqli_stmt_close($st);
                if ($aff > 0) {
                    $flash_msg = "✅ Mapping {$del_b} ↔ {$del_g} berhasil dihapus.";
                    $flash_type = 'success';
                } else {
                    $flash_msg = '⚠️ Data mapping tidak ditemukan.';
                    $flash_type = 'error';
                }
            }
        }
    }
}

// =========================================================================
// FILTER & PARAMETER
// =========================================================================
$tab_req = isset($_GET['tab']) ? $_GET['tab'] : 'mapping';
$active_tab = in_array($tab_req, ['mapping', 'belum', 'analisa'], true) ? $tab_req : 'mapping';
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : ''; // '', 'aktif', 'nonaktif'

// Parameter khusus Tab Analisa
$tgl_awal = isset($_GET['tgl_awal']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['tgl_awal']) ? $_GET['tgl_awal'] : date('Y-m-01');
$tgl_akhir = isset($_GET['tgl_akhir']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['tgl_akhir']) ? $_GET['tgl_akhir'] : date('Y-m-d');
$status_lanjut = isset($_GET['status_lanjut']) && in_array($_GET['status_lanjut'], ['ralan', 'ranap'], true) ? $_GET['status_lanjut'] : '';
$filter_dokter = isset($_GET['kd_dokter']) ? trim($_GET['kd_dokter']) : '';
$view_mode = isset($_GET['view_mode']) && in_array($_GET['view_mode'], ['per_obat', 'per_dokter', 'tabel'], true) ? $_GET['view_mode'] : 'per_obat';

// Statistik global
$stat = ['total_mapping' => 0, 'jml_branded' => 0, 'jml_generik' => 0, 'total_obt' => 0, 'belum_termap' => 0];
$qs1 = mysqli_query($koneksi, "SELECT COUNT(*) total_mapping, COUNT(DISTINCT kode_brng_branded) jml_branded, COUNT(DISTINCT kode_brng_generik) jml_generik FROM farmasi_branded_vs_generik");
if ($qs1 && $rs1 = mysqli_fetch_assoc($qs1)) {
    $stat['total_mapping'] = (int)$rs1['total_mapping'];
    $stat['jml_branded'] = (int)$rs1['jml_branded'];
    $stat['jml_generik'] = (int)$rs1['jml_generik'];
}
$qs2 = mysqli_query($koneksi, "SELECT COUNT(*) total_obt,
    SUM(CASE WHEN NOT EXISTS (SELECT 1 FROM farmasi_branded_vs_generik f WHERE f.kode_brng_branded = d.kode_brng OR f.kode_brng_generik = d.kode_brng) THEN 1 ELSE 0 END) AS belum_termap
    FROM databarang d WHERE d.kode_kategori = 'OBT'");
if ($qs2 && $rs2 = mysqli_fetch_assoc($qs2)) {
    $stat['total_obt'] = (int)$rs2['total_obt'];
    $stat['belum_termap'] = (int)$rs2['belum_termap'];
}

// Query Tab 1: Daftar Mapping
$map_where = [];
$map_params = [];
$map_types = '';

if ($filter_status === 'aktif') {
    $map_where[] = "db.status = '1'";
} elseif ($filter_status === 'nonaktif') {
    $map_where[] = "db.status = '0'";
} elseif ($filter_status === 'keduanya_aktif') {
    $map_where[] = "db.status = '1' AND dg.status = '1'";
}

if ($keyword !== '') {
    $kw = '%' . $keyword . '%';
    $map_where[] = "(f.kode_brng_branded LIKE ? OR db.nama_brng LIKE ? OR f.kode_brng_generik LIKE ? OR dg.nama_brng LIKE ?)";
    array_push($map_params, $kw, $kw, $kw, $kw);
    $map_types .= 'ssss';
}

$sql_map = "SELECT
                f.kode_brng_branded,
                db.nama_brng AS nama_branded,
                db.kode_sat AS sat_branded,
                db.status AS status_branded,
                db.h_beli AS hbeli_branded,
                COALESCE(jb.nama, '-') AS jenis_branded,
                COALESCE((SELECT SUM(gb.stok) FROM gudangbarang gb WHERE gb.kode_brng = f.kode_brng_branded), 0) AS stok_branded,
                f.kode_brng_generik,
                dg.nama_brng AS nama_generik,
                dg.kode_sat AS sat_generik,
                dg.status AS status_generik,
                dg.h_beli AS hbeli_generik,
                COALESCE(jg.nama, '-') AS jenis_generik,
                COALESCE((SELECT SUM(gb2.stok) FROM gudangbarang gb2 WHERE gb2.kode_brng = f.kode_brng_generik), 0) AS stok_generik
            FROM farmasi_branded_vs_generik f
            INNER JOIN databarang db ON f.kode_brng_branded = db.kode_brng
            INNER JOIN databarang dg ON f.kode_brng_generik = dg.kode_brng
            LEFT JOIN jenis jb ON db.kdjns = jb.kdjns
            LEFT JOIN jenis jg ON dg.kdjns = jg.kdjns"
            . (!empty($map_where) ? " WHERE " . implode(' AND ', $map_where) : '')
            . " ORDER BY dg.nama_brng ASC, db.nama_brng ASC";

$mapping_rows = [];
if ($active_tab === 'mapping' || (isset($_GET['export']) && $_GET['export'] === 'excel')) {
    $st_m = mysqli_prepare($koneksi, $sql_map);
    if ($st_m) {
        if ($map_types !== '') {
            mysqli_stmt_bind_param($st_m, $map_types, ...$map_params);
        }
        mysqli_stmt_execute($st_m);
        $rm = mysqli_stmt_get_result($st_m);
        if ($rm) {
            while ($r = mysqli_fetch_assoc($rm)) {
                $mapping_rows[] = $r;
            }
        }
        mysqli_stmt_close($st_m);
    }
}

// Handle Export Excel (.xls)
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="Mapping_Obat_Branded_vs_Generik.xls"');
    echo "\xEF\xBB\xBF";
    echo '<html><head><meta charset="UTF-8"><style>table{border-collapse:collapse;} th,td{border:1px solid #000;padding:6px;font-family:Arial;font-size:11px;} th{background:#d9edf7;}</style></head><body>';
    echo '<h3>MAPPING OBAT BRANDED VS GENERIK (' . htmlspecialchars($nama_instansi) . ')</h3>';
    echo '<table><thead><tr><th>No</th><th>Kode Branded</th><th>Nama Obat Branded</th><th>Satuan</th><th>Status Branded</th><th>Harga Beli Branded</th><th>Stok RS Branded</th><th>Kode Generik</th><th>Nama Obat Generik</th><th>Satuan</th><th>Status Generik</th><th>Harga Beli Generik</th><th>Stok RS Generik</th></tr></thead><tbody>';
    $no = 1;
    foreach ($mapping_rows as $r) {
        echo '<tr>'
            . '<td>' . $no++ . '</td>'
            . '<td>' . htmlspecialchars($r['kode_brng_branded']) . '</td>'
            . '<td>' . htmlspecialchars($r['nama_branded']) . '</td>'
            . '<td>' . htmlspecialchars($r['sat_branded']) . '</td>'
            . '<td>' . ($r['status_branded'] === '1' ? 'Aktif' : 'Non-Aktif') . '</td>'
            . '<td>' . number_format((float)$r['hbeli_branded'], 0, ',', '.') . '</td>'
            . '<td>' . number_format((float)$r['stok_branded'], 0, ',', '.') . '</td>'
            . '<td>' . htmlspecialchars($r['kode_brng_generik']) . '</td>'
            . '<td>' . htmlspecialchars($r['nama_generik']) . '</td>'
            . '<td>' . htmlspecialchars($r['sat_generik']) . '</td>'
            . '<td>' . ($r['status_generik'] === '1' ? 'Aktif' : 'Non-Aktif') . '</td>'
            . '<td>' . number_format((float)$r['hbeli_generik'], 0, ',', '.') . '</td>'
            . '<td>' . number_format((float)$r['stok_generik'], 0, ',', '.') . '</td>'
            . '</tr>';
    }
    echo '</tbody></table></body></html>';
    mysqli_close($koneksi);
    exit;
}

// Query Tab 2: Obat OBT Belum Ter-mapping
$unmapped_rows = [];
if ($active_tab === 'belum') {
    $u_where = [
        "d.kode_kategori = 'OBT'",
        "NOT EXISTS (SELECT 1 FROM farmasi_branded_vs_generik f WHERE f.kode_brng_branded = d.kode_brng OR f.kode_brng_generik = d.kode_brng)"
    ];
    $u_params = [];
    $u_types = '';

    if ($filter_status === 'aktif' || $filter_status === 'keduanya_aktif') {
        $u_where[] = "d.status = '1'";
    } elseif ($filter_status === 'nonaktif') {
        $u_where[] = "d.status = '0'";
    }

    if ($keyword !== '') {
        $kw = '%' . $keyword . '%';
        $u_where[] = "(d.kode_brng LIKE ? OR d.nama_brng LIKE ?)";
        array_push($u_params, $kw, $kw);
        $u_types .= 'ss';
    }

    $sql_un = "SELECT
                d.kode_brng,
                d.nama_brng,
                d.kode_sat,
                d.status,
                d.h_beli,
                COALESCE(j.nama, '-') AS nm_jenis,
                COALESCE((SELECT SUM(gb.stok) FROM gudangbarang gb WHERE gb.kode_brng = d.kode_brng), 0) AS stok_total
               FROM databarang d
               LEFT JOIN jenis j ON d.kdjns = j.kdjns
               WHERE " . implode(' AND ', $u_where) . "
               ORDER BY d.status DESC, d.nama_brng ASC
               LIMIT 500";
    $st_u = mysqli_prepare($koneksi, $sql_un);
    if ($st_u) {
        if ($u_types !== '') {
            mysqli_stmt_bind_param($st_u, $u_types, ...$u_params);
        }
        mysqli_stmt_execute($st_u);
        $ru = mysqli_stmt_get_result($st_u);
        if ($ru) {
            while ($r = mysqli_fetch_assoc($ru)) {
                $unmapped_rows[] = $r;
            }
        }
        mysqli_stmt_close($st_u);
    }
}

// =========================================================================
// QUERY TAB 3: ANALISA PENGGUNAAN OBAT BRANDED PER DOKTER & PER OBAT
// =========================================================================
$dokter_list = [];
$analisa_rows = [];
$analisa_per_obat = [];
$analisa_per_dokter = [];
$analisa_stat = [
    'total_resep_item' => 0,
    'total_qty' => 0,
    'jml_dokter' => 0,
    'jml_obat_branded' => 0,
    'potensi_hemat' => 0
];

if ($active_tab === 'analisa' || (isset($_GET['export']) && $_GET['export'] === 'excel_analisa')) {
    // Daftar dokter untuk dropdown filter
    $qd = mysqli_query($koneksi, "SELECT kd_dokter, nm_dokter FROM dokter WHERE status = '1' ORDER BY nm_dokter ASC");
    if ($qd) {
        while ($rd = mysqli_fetch_assoc($qd)) {
            $dokter_list[] = $rd;
        }
    }

    $ro_where = ["ro.tgl_peresepan BETWEEN ? AND ?"];
    $ro_params = [$tgl_awal, $tgl_akhir];
    $ro_types = 'ss';

    if ($status_lanjut !== '') {
        $ro_where[] = "ro.status = ?";
        $ro_params[] = $status_lanjut;
        $ro_types .= 's';
    }
    if ($filter_dokter !== '') {
        $ro_where[] = "ro.kd_dokter = ?";
        $ro_params[] = $filter_dokter;
        $ro_types .= 's';
    }
    $ro_where_sql = implode(' AND ', $ro_where);

    $outer_where = [];
    $outer_params = [];
    $outer_types = '';
    if ($keyword !== '') {
        $kw = '%' . $keyword . '%';
        $outer_where[] = "(u.kode_brng_branded LIKE ? OR db.nama_brng LIKE ? OR u.kode_brng_generik LIKE ? OR dg.nama_brng LIKE ? OR dok.nm_dokter LIKE ?)";
        array_push($outer_params, $kw, $kw, $kw, $kw, $kw);
        $outer_types .= 'sssss';
    }

    // Gabungkan resep non-racikan & racikan (filter tgl_peresepan & farmasi_branded_vs_generik di dalam tiap cabang agar sangat cepat)
    $sql_an = "SELECT
                    u.kode_brng_branded,
                    db.nama_brng AS nama_branded,
                    db.kode_sat AS sat_branded,
                    db.h_beli AS hbeli_branded,
                    u.kode_brng_generik,
                    dg.nama_brng AS nama_generik,
                    dg.kode_sat AS sat_generik,
                    dg.h_beli AS hbeli_generik,
                    COALESCE((SELECT SUM(gb.stok) FROM gudangbarang gb WHERE gb.kode_brng = u.kode_brng_generik), 0) AS stok_generik,
                    COALESCE((SELECT SUM(gb2.stok) FROM gudangbarang gb2 WHERE gb2.kode_brng = u.kode_brng_branded), 0) AS stok_branded,
                    u.kd_dokter,
                    COALESCE(dok.nm_dokter, u.kd_dokter) AS nm_dokter,
                    COUNT(DISTINCT u.no_resep) AS jml_resep,
                    SUM(u.jml) AS total_qty
               FROM (
                    SELECT ro.no_resep, ro.kd_dokter, f.kode_brng_branded, f.kode_brng_generik, rd.jml
                    FROM resep_obat ro
                    INNER JOIN resep_dokter rd ON ro.no_resep = rd.no_resep
                    INNER JOIN farmasi_branded_vs_generik f ON rd.kode_brng = f.kode_brng_branded
                    WHERE {$ro_where_sql}
                    UNION ALL
                    SELECT ro.no_resep, ro.kd_dokter, f.kode_brng_branded, f.kode_brng_generik, rdrd.jml
                    FROM resep_obat ro
                    INNER JOIN resep_dokter_racikan_detail rdrd ON ro.no_resep = rdrd.no_resep
                    INNER JOIN farmasi_branded_vs_generik f ON rdrd.kode_brng = f.kode_brng_branded
                    WHERE {$ro_where_sql}
               ) u
               INNER JOIN databarang db ON u.kode_brng_branded = db.kode_brng
               INNER JOIN databarang dg ON u.kode_brng_generik = dg.kode_brng
               LEFT JOIN dokter dok ON u.kd_dokter = dok.kd_dokter"
               . (!empty($outer_where) ? " WHERE " . implode(' AND ', $outer_where) : '')
               . " GROUP BY u.kode_brng_branded, u.kode_brng_generik, u.kd_dokter
               ORDER BY jml_resep DESC, total_qty DESC";

    $a_types = $ro_types . $ro_types . $outer_types;
    $a_params = array_merge($ro_params, $ro_params, $outer_params);

    $st_a = mysqli_prepare($koneksi, $sql_an);
    if ($st_a) {
        mysqli_stmt_bind_param($st_a, $a_types, ...$a_params);
        mysqli_stmt_execute($st_a);
        $ra = mysqli_stmt_get_result($st_a);
        $dok_set = [];
        $obat_set = [];

        if ($ra) {
            while ($r = mysqli_fetch_assoc($ra)) {
                $jml_resep = (int)$r['jml_resep'];
                $qty = (float)$r['total_qty'];
                $hb_b = (float)$r['hbeli_branded'];
                $hb_g = (float)$r['hbeli_generik'];
                $selisih_satuan = max(0, $hb_b - $hb_g);
                $hemat = $selisih_satuan * $qty;

                $r['jml_resep'] = $jml_resep;
                $r['total_qty'] = $qty;
                $r['hbeli_branded'] = $hb_b;
                $r['hbeli_generik'] = $hb_g;
                $r['stok_generik'] = (float)$r['stok_generik'];
                $r['stok_branded'] = (float)$r['stok_branded'];
                $r['potensi_hemat'] = $hemat;

                $analisa_rows[] = $r;

                $analisa_stat['total_resep_item'] += $jml_resep;
                $analisa_stat['total_qty'] += $qty;
                $analisa_stat['potensi_hemat'] += $hemat;
                $dok_set[$r['kd_dokter']] = true;
                $obat_set[$r['kode_brng_branded']] = true;

                // Grouping Per Obat Branded
                $ok = $r['kode_brng_branded'] . '|' . $r['kode_brng_generik'];
                if (!isset($analisa_per_obat[$ok])) {
                    $analisa_per_obat[$ok] = [
                        'kode_brng_branded' => $r['kode_brng_branded'],
                        'nama_branded' => $r['nama_branded'],
                        'sat_branded' => $r['sat_branded'],
                        'hbeli_branded' => $hb_b,
                        'stok_branded' => (float)$r['stok_branded'],
                        'kode_brng_generik' => $r['kode_brng_generik'],
                        'nama_generik' => $r['nama_generik'],
                        'sat_generik' => $r['sat_generik'],
                        'hbeli_generik' => $hb_g,
                        'stok_generik' => (float)$r['stok_generik'],
                        'total_resep' => 0,
                        'total_qty' => 0,
                        'potensi_hemat' => 0,
                        'dokters' => []
                    ];
                }
                $analisa_per_obat[$ok]['total_resep'] += $jml_resep;
                $analisa_per_obat[$ok]['total_qty'] += $qty;
                $analisa_per_obat[$ok]['potensi_hemat'] += $hemat;
                $analisa_per_obat[$ok]['dokters'][] = [
                    'kd_dokter' => $r['kd_dokter'],
                    'nm_dokter' => $r['nm_dokter'],
                    'jml_resep' => $jml_resep,
                    'total_qty' => $qty
                ];

                // Grouping Per Dokter
                $dk = $r['kd_dokter'];
                if (!isset($analisa_per_dokter[$dk])) {
                    $analisa_per_dokter[$dk] = [
                        'kd_dokter' => $dk,
                        'nm_dokter' => $r['nm_dokter'],
                        'total_resep' => 0,
                        'total_qty' => 0,
                        'potensi_hemat' => 0,
                        'obats' => []
                    ];
                }
                $analisa_per_dokter[$dk]['total_resep'] += $jml_resep;
                $analisa_per_dokter[$dk]['total_qty'] += $qty;
                $analisa_per_dokter[$dk]['potensi_hemat'] += $hemat;
                $analisa_per_dokter[$dk]['obats'][] = [
                    'kode_brng_branded' => $r['kode_brng_branded'],
                    'nama_branded' => $r['nama_branded'],
                    'sat_branded' => $r['sat_branded'],
                    'kode_brng_generik' => $r['kode_brng_generik'],
                    'nama_generik' => $r['nama_generik'],
                    'stok_generik' => (float)$r['stok_generik'],
                    'jml_resep' => $jml_resep,
                    'total_qty' => $qty,
                    'potensi_hemat' => $hemat
                ];
            }
        }
        mysqli_stmt_close($st_a);

        $analisa_stat['jml_dokter'] = count($dok_set);
        $analisa_stat['jml_obat_branded'] = count($obat_set);

        usort($analisa_per_obat, function($a, $b) {
            return $b['total_resep'] - $a['total_resep'];
        });
        foreach ($analisa_per_obat as &$po) {
            usort($po['dokters'], function($a, $b) {
                return $b['jml_resep'] - $a['jml_resep'];
            });
        }
        unset($po);

        usort($analisa_per_dokter, function($a, $b) {
            return $b['total_resep'] - $a['total_resep'];
        });
        foreach ($analisa_per_dokter as &$pd) {
            usort($pd['obats'], function($a, $b) {
                return $b['jml_resep'] - $a['jml_resep'];
            });
        }
        unset($pd);
    }

    // Export Excel Analisa
    if (isset($_GET['export']) && $_GET['export'] === 'excel_analisa') {
        $fname = "Analisa_Penggunaan_Obat_Branded_{$tgl_awal}_sd_{$tgl_akhir}.xls";
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        echo "\xEF\xBB\xBF";
        echo '<html><head><meta charset="UTF-8"><style>table{border-collapse:collapse;} th,td{border:1px solid #000;padding:6px;font-family:Arial;font-size:11px;} th{background:#d9edf7;}</style></head><body>';
        echo '<h3>ANALISA PENGGUNAAN OBAT BRANDED PER DOKTER (' . htmlspecialchars($nama_instansi) . ')</h3>';
        echo '<p>Periode: ' . htmlspecialchars($tgl_awal) . ' s/d ' . htmlspecialchars($tgl_akhir) . ($status_lanjut !== '' ? ' | Status: ' . strtoupper($status_lanjut) : '') . '</p>';
        echo '<table><thead><tr><th>No</th><th>Kode Branded</th><th>Nama Obat Branded</th><th>Kode Generik Padanan</th><th>Nama Obat Generik Padanan</th><th>Stok Generik RS</th><th>Kode Dokter</th><th>Nama Dokter</th><th>Frekuensi Resep (x)</th><th>Total Qty</th><th>Satuan</th><th>Harga Beli Branded</th><th>Harga Beli Generik</th><th>Estimasi Penghematan (Rp)</th></tr></thead><tbody>';
        $n = 1;
        foreach ($analisa_rows as $ar) {
            echo '<tr>'
                . '<td>' . $n++ . '</td>'
                . '<td>' . htmlspecialchars($ar['kode_brng_branded']) . '</td>'
                . '<td>' . htmlspecialchars($ar['nama_branded']) . '</td>'
                . '<td>' . htmlspecialchars($ar['kode_brng_generik']) . '</td>'
                . '<td>' . htmlspecialchars($ar['nama_generik']) . '</td>'
                . '<td>' . number_format($ar['stok_generik'], 0, ',', '.') . '</td>'
                . '<td>' . htmlspecialchars($ar['kd_dokter']) . '</td>'
                . '<td>' . htmlspecialchars($ar['nm_dokter']) . '</td>'
                . '<td>' . $ar['jml_resep'] . '</td>'
                . '<td>' . number_format($ar['total_qty'], 0, ',', '.') . '</td>'
                . '<td>' . htmlspecialchars($ar['sat_branded']) . '</td>'
                . '<td>' . number_format($ar['hbeli_branded'], 0, ',', '.') . '</td>'
                . '<td>' . number_format($ar['hbeli_generik'], 0, ',', '.') . '</td>'
                . '<td>' . number_format($ar['potensi_hemat'], 0, ',', '.') . '</td>'
                . '</tr>';
        }
        echo '</tbody></table></body></html>';
        mysqli_close($koneksi);
        exit;
    }
}

$base_url_params = http_build_query([
    'tab' => $active_tab,
    'keyword' => $keyword,
    'status' => $filter_status
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mapping Obat Branded vs Generik - <?= htmlspecialchars($nama_instansi) ?></title>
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
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.24);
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

        /* Stats Cards */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 12px;
            margin-bottom: 20px;
        }
        .stat-card {
            padding: 15px 18px;
            border-radius: 10px;
            color: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .stat-map { background: linear-gradient(45deg, #059669, #047857); }
        .stat-brand { background: linear-gradient(45deg, #7c3aed, #6d28d9); }
        .stat-gen { background: linear-gradient(45deg, #0284c7, #0369a1); }
        .stat-unmap { background: linear-gradient(45deg, #d97706, #b45309); }
        .stat-label { font-size: 12px; opacity: 0.92; }
        .stat-value { font-size: 26px; font-weight: 800; margin-top: 2px; }
        .stat-sub { font-size: 11px; opacity: 0.85; }

        /* Add Mapping Form Card */
        .form-card {
            background: linear-gradient(135deg, #f0fdfa 0%, #eff6ff 100%);
            border: 1.5px solid #99f6e4;
            border-radius: 12px;
            padding: 18px 20px;
            margin-bottom: 20px;
        }
        .form-card h3 {
            margin: 0 0 12px 0;
            font-size: 15.5px;
            color: #0f766e;
        }
        .map-form-grid {
            display: grid;
            grid-template-columns: 1fr 44px 1fr auto;
            gap: 12px;
            align-items: end;
        }
        .arrow-mid {
            text-align: center;
            font-size: 22px;
            font-weight: 800;
            color: #0d9488;
            padding-bottom: 8px;
        }
        .form-group { display: flex; flex-direction: column; gap: 5px; }
        .form-group label { font-size: 12px; font-weight: 700; color: #334155; }
        .form-group input, .form-group select {
            padding: 9px 11px;
            border: 1.5px solid #cbd5e1;
            border-radius: 8px;
            font-size: 13px;
            background: #fff;
            width: 100%;
        }
        .form-group input:focus, .form-group select:focus {
            outline: none;
            border-color: #059669;
        }
        .picked-preview {
            font-size: 11.5px;
            color: #0f766e;
            min-height: 17px;
            font-weight: 600;
        }

        /* Autocomplete */
        .ac-wrap { position: relative; }
        .ac-list {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: #fff;
            border: 1.5px solid #059669;
            border-top: none;
            border-radius: 0 0 10px 10px;
            max-height: 270px;
            overflow-y: auto;
            z-index: 200;
            box-shadow: 0 10px 25px rgba(0,0,0,0.18);
        }
        .ac-item {
            padding: 9px 11px;
            border-bottom: 1px solid #f1f5f9;
            cursor: pointer;
            display: flex;
            justify-content: space-between;
            gap: 8px;
            font-size: 12.5px;
        }
        .ac-item:hover { background: #ecfdf5; }
        .ac-empty { padding: 12px; text-align: center; color: #64748b; font-style: italic; font-size: 12px; }

        /* Tabs */
        .tabs {
            display: flex;
            gap: 8px;
            border-bottom: 2px solid #e2e8f0;
            margin-bottom: 16px;
            flex-wrap: wrap;
        }
        .tab-btn {
            padding: 10px 18px;
            text-decoration: none;
            font-size: 13.8px;
            font-weight: 700;
            color: #64748b;
            border-bottom: 3px solid transparent;
            margin-bottom: -2px;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .tab-btn.active {
            color: #059669;
            border-bottom-color: #059669;
        }
        .tab-badge {
            background: #e2e8f0;
            color: #334155;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 11.5px;
        }
        .tab-btn.active .tab-badge { background: #d1fae5; color: #065f46; }

        /* Filter Bar */
        .filter-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 14px 16px;
            margin-bottom: 16px;
            display: flex;
            justify-content: space-between;
            align-items: end;
            flex-wrap: wrap;
            gap: 12px;
        }
        .filter-left {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: end;
            flex: 1;
        }
        .btn-group { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn {
            padding: 9px 14px;
            border: none;
            border-radius: 8px;
            font-size: 12.8px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            text-decoration: none;
            transition: opacity 0.15s ease, transform 0.1s ease;
        }
        .btn:hover { opacity: 0.92; transform: translateY(-1px); }
        .btn-primary { background: #059669; color: white; }
        .btn-secondary { background: #64748b; color: white; }
        .btn-info { background: #0284c7; color: white; }
        .btn-excel { background: #15803d; color: white; }
        .btn-print { background: #334155; color: white; }
        .btn-warn { background: #f59e0b; color: #fff; }
        .btn-danger { background: #dc2626; color: white; }
        .btn-purple { background: #7c3aed; color: white; }
        .btn-sm { padding: 5px 9px; font-size: 11.8px; }

        /* Table */
        .table-wrap {
            overflow-x: auto;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            max-height: 66vh;
            overflow-y: auto;
        }
        table { width: 100%; border-collapse: collapse; font-size: 12.8px; }
        thead th {
            position: sticky;
            top: 0;
            z-index: 5;
            background: #1e293b;
            color: white;
            padding: 11px 10px;
            text-align: left;
            white-space: nowrap;
        }
        tbody td {
            padding: 10px;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: middle;
        }
        tbody tr:nth-child(even) { background: #f8fafc; }
        tbody tr:hover { background: #ecfdf5; }
        .no-data { text-align: center; padding: 36px 20px; color: #64748b; font-style: italic; }

        .code-tag { font-family: monospace; font-size: 11.8px; color: #0369a1; font-weight: 700; }
        .meta-line { font-size: 11.5px; color: #64748b; margin-top: 3px; }
        .badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 5px;
            font-size: 10.5px;
            font-weight: 700;
            vertical-align: middle;
        }
        .badge-aktif { background: #dcfce7; color: #166534; }
        .badge-non { background: #e2e8f0; color: #475569; }
        .badge-brand { background: #f3e8ff; color: #6b21a8; }
        .badge-gen { background: #dbeafe; color: #1d4ed8; }
        .badge-stok-ok { background: #dcfce7; color: #166534; }
        .badge-stok-kosong { background: #fee2e2; color: #b91c1c; }

        /* Analisa Sub-view & Pills */
        .subview-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 14px;
        }
        .subview-pills { display: flex; gap: 6px; flex-wrap: wrap; }
        .subview-pill {
            padding: 7px 14px;
            border-radius: 999px;
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 700;
            background: #f1f5f9;
            color: #475569;
            border: 1.5px solid #cbd5e1;
        }
        .subview-pill.active {
            background: #0284c7;
            color: #fff;
            border-color: #0284c7;
        }
        .dokter-chip-list {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }
        .dokter-chip {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 7px;
            padding: 5px 10px;
            font-size: 12.2px;
            cursor: pointer;
            transition: all 0.12s ease;
        }
        .dokter-chip:hover {
            background: #eff6ff;
            border-color: #93c5fd;
        }
        .count-pill {
            background: #7c3aed;
            color: #fff;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 11.5px;
            font-weight: 800;
            white-space: nowrap;
        }
        .hemat-text {
            color: #059669;
            font-weight: 800;
        }
        .modal-card.modal-wide { max-width: 860px; max-height: 86vh; display: flex; flex-direction: column; overflow: hidden; }
        .modal-card.modal-wide .modal-body { overflow-y: auto; }

        /* Modal Edit */
        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.65);
            z-index: 1000;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .modal-overlay.show { display: flex; }
        .modal-card {
            background: #fff;
            border-radius: 12px;
            width: 100%;
            max-width: 600px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.35);
            overflow: visible;
        }
        .modal-header {
            background: linear-gradient(45deg, #047857, #0d9488);
            color: white;
            padding: 14px 20px;
            border-radius: 12px 12px 0 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-header h3 { margin: 0; font-size: 16px; }
        .modal-close { background: transparent; border: none; color: white; font-size: 22px; cursor: pointer; }
        .modal-body { padding: 18px 20px; }
        .modal-footer {
            padding: 12px 20px;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            border-radius: 0 0 12px 12px;
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }

        @media (max-width: 900px) {
            .map-form-grid { grid-template-columns: 1fr; }
            .arrow-mid { display: none; }
        }
        @media print {
            body { background: #fff; padding: 0; }
            .container { box-shadow: none; border-radius: 0; }
            .btn-back, .form-card, .tabs, .filter-box, .flash-alert, .no-print { display: none !important; }
            .table-wrap { max-height: none; overflow: visible; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h1>💊 Mapping Obat Branded vs Generik</h1>
            <p><?= htmlspecialchars($nama_instansi) ?> • Manajemen padanan obat bermerek (Branded) dengan obat generiknya di <code>farmasi_branded_vs_generik</code></p>
        </div>
        <a href="farmasi.php" class="btn-back">← Kembali ke Menu Farmasi</a>
    </div>

    <div class="content">
        <?php if ($flash_msg !== ''): ?>
            <div class="flash-alert flash-<?= htmlspecialchars($flash_type) ?>">
                <?= htmlspecialchars($flash_msg) ?>
            </div>
        <?php endif; ?>

        <!-- Ringkasan Statistik -->
        <div class="stats-grid">
            <div class="stat-card stat-map">
                <div>
                    <div class="stat-label">Total Pasangan Mapping</div>
                    <div class="stat-value"><?= number_format($stat['total_mapping']) ?></div>
                    <div class="stat-sub">Baris di farmasi_branded_vs_generik</div>
                </div>
                <div style="font-size:28px;">🔗</div>
            </div>
            <div class="stat-card stat-brand">
                <div>
                    <div class="stat-label">Obat Branded Ter-mapping</div>
                    <div class="stat-value"><?= number_format($stat['jml_branded']) ?></div>
                    <div class="stat-sub">Item branded memiliki padanan</div>
                </div>
                <div style="font-size:28px;">🏷️</div>
            </div>
            <div class="stat-card stat-gen">
                <div>
                    <div class="stat-label">Obat Generik Padanan</div>
                    <div class="stat-value"><?= number_format($stat['jml_generik']) ?></div>
                    <div class="stat-sub">Item generik unik terhubung</div>
                </div>
                <div style="font-size:28px;">💊</div>
            </div>
            <div class="stat-card stat-unmap">
                <div>
                    <div class="stat-label">Obat OBT Belum Ter-mapping</div>
                    <div class="stat-value"><?= number_format($stat['belum_termap']) ?></div>
                    <div class="stat-sub">Dari <?= number_format($stat['total_obt']) ?> total obat (aktif &amp; non-aktif)</div>
                </div>
                <div style="font-size:28px;">📋</div>
            </div>
        </div>

        <!-- Form Tambah Mapping Baru (tampil di tab Mapping & Belum Ter-mapping) -->
        <?php if ($active_tab !== 'analisa'): ?>
        <div class="form-card no-print" id="addMappingCard">
            <h3>➕ Tambah Mapping Obat Branded ↔ Generik</h3>
            <form method="POST" action="farmasi_branded_vs_generik.php?<?= htmlspecialchars($base_url_params) ?>" id="addMappingForm">
                <input type="hidden" name="action" value="tambah_mapping">
                <input type="hidden" name="kode_brng_branded" id="addBrandedCode">
                <input type="hidden" name="kode_brng_generik" id="addGenerikCode">
                <div class="map-form-grid">
                    <div class="form-group ac-wrap">
                        <label for="addBrandedInput">🏷️ Obat Branded (Cari Kode / Nama Obat)</label>
                        <input type="text" id="addBrandedInput" placeholder="Ketik min. 2 huruf, contoh: Cardisan, Sanmol, Epexol..." autocomplete="off">
                        <div class="ac-list" id="addBrandedList"></div>
                        <div class="picked-preview" id="addBrandedPreview"></div>
                    </div>
                    <div class="arrow-mid">↔</div>
                    <div class="form-group ac-wrap">
                        <label for="addGenerikInput">💊 Obat Generik Padanan (Cari Kode / Nama Obat)</label>
                        <input type="text" id="addGenerikInput" placeholder="Ketik min. 2 huruf, contoh: Amlodipin 5, Parasetamol 500..." autocomplete="off">
                        <div class="ac-list" id="addGenerikList"></div>
                        <div class="picked-preview" id="addGenerikPreview"></div>
                    </div>
                    <div class="form-group" style="padding-bottom:17px;">
                        <button type="submit" class="btn btn-primary" style="padding:10px 18px;">💾 Simpan Mapping</button>
                    </div>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- Tabs -->
        <div class="tabs no-print">
            <a href="farmasi_branded_vs_generik.php?<?= http_build_query(['tab' => 'mapping', 'keyword' => $keyword, 'status' => $filter_status]) ?>"
               class="tab-btn <?= $active_tab === 'mapping' ? 'active' : '' ?>">
                🔗 Daftar Mapping Tersimpan <span class="tab-badge"><?= number_format($stat['total_mapping']) ?></span>
            </a>
            <a href="farmasi_branded_vs_generik.php?<?= http_build_query(['tab' => 'analisa', 'tgl_awal' => $tgl_awal, 'tgl_akhir' => $tgl_akhir, 'status_lanjut' => $status_lanjut, 'kd_dokter' => $filter_dokter, 'view_mode' => $view_mode]) ?>"
               class="tab-btn <?= $active_tab === 'analisa' ? 'active' : '' ?>">
                📊 Analisa Peresepan Branded (Per Dokter)
            </a>
            <a href="farmasi_branded_vs_generik.php?<?= http_build_query(['tab' => 'belum', 'keyword' => $keyword, 'status' => $filter_status]) ?>"
               class="tab-btn <?= $active_tab === 'belum' ? 'active' : '' ?>">
                📋 Obat OBT Belum Ter-mapping <span class="tab-badge"><?= number_format($stat['belum_termap']) ?></span>
            </a>
        </div>

        <!-- Filter Bar -->
        <?php if ($active_tab !== 'analisa'): ?>
        <form method="GET" class="filter-box no-print">
            <input type="hidden" name="tab" value="<?= htmlspecialchars($active_tab) ?>">
            <div class="filter-left">
                <div class="form-group" style="min-width:260px; flex:1;">
                    <label for="keyword">🔎 Cari Kode / Nama Obat</label>
                    <input type="text" id="keyword" name="keyword" placeholder="Cari nama obat branded, generik, atau kode barang..." value="<?= htmlspecialchars($keyword) ?>">
                </div>
                <div class="form-group" style="min-width:190px;">
                    <label for="status">📌 Status Obat</label>
                    <select id="status" name="status">
                        <option value="">-- Semua (Aktif &amp; Non-Aktif) --</option>
                        <option value="aktif" <?= $filter_status === 'aktif' ? 'selected' : '' ?>>Aktif Saja</option>
                        <option value="nonaktif" <?= $filter_status === 'nonaktif' ? 'selected' : '' ?>>Non-Aktif Saja</option>
                        <?php if ($active_tab === 'mapping'): ?>
                            <option value="keduanya_aktif" <?= $filter_status === 'keduanya_aktif' ? 'selected' : '' ?>>Branded &amp; Generik Keduanya Aktif</option>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="btn-group">
                    <button type="submit" class="btn btn-primary">🔍 Tampilkan</button>
                    <a href="farmasi_branded_vs_generik.php?tab=<?= htmlspecialchars($active_tab) ?>" class="btn btn-secondary">🔄 Reset</a>
                </div>
            </div>
            <?php if ($active_tab === 'mapping'): ?>
            <div class="btn-group">
                <button type="button" class="btn btn-info" onclick="copyMappingTable()">📋 Copy</button>
                <a href="farmasi_branded_vs_generik.php?<?= http_build_query(['keyword' => $keyword, 'status' => $filter_status, 'export' => 'excel']) ?>" class="btn btn-excel">📊 Excel</a>
                <button type="button" class="btn btn-print" onclick="window.print()">🖨️ Cetak</button>
            </div>
            <?php endif; ?>
        </form>
        <?php else: ?>
        <form method="GET" class="filter-box no-print">
            <input type="hidden" name="tab" value="analisa">
            <input type="hidden" name="view_mode" value="<?= htmlspecialchars($view_mode) ?>">
            <div class="filter-left">
                <div class="form-group" style="min-width:145px;">
                    <label for="tgl_awal">📅 Tanggal Awal</label>
                    <input type="date" id="tgl_awal" name="tgl_awal" value="<?= htmlspecialchars($tgl_awal) ?>">
                </div>
                <div class="form-group" style="min-width:145px;">
                    <label for="tgl_akhir">📅 Tanggal Akhir</label>
                    <input type="date" id="tgl_akhir" name="tgl_akhir" value="<?= htmlspecialchars($tgl_akhir) ?>">
                </div>
                <div class="form-group" style="min-width:145px;">
                    <label for="status_lanjut">🏥 Rawat Jalan / Inap</label>
                    <select id="status_lanjut" name="status_lanjut">
                        <option value="">-- Semua --</option>
                        <option value="ralan" <?= $status_lanjut === 'ralan' ? 'selected' : '' ?>>Rawat Jalan</option>
                        <option value="ranap" <?= $status_lanjut === 'ranap' ? 'selected' : '' ?>>Rawat Inap</option>
                    </select>
                </div>
                <div class="form-group" style="min-width:220px;">
                    <label for="kd_dokter">👨‍⚕️ Filter Dokter</label>
                    <select id="kd_dokter" name="kd_dokter">
                        <option value="">-- Semua Dokter --</option>
                        <?php foreach ($dokter_list as $dk): ?>
                            <option value="<?= htmlspecialchars($dk['kd_dokter']) ?>" <?= $filter_dokter === $dk['kd_dokter'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($dk['nm_dokter']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="min-width:190px; flex:1;">
                    <label for="keyword">🔎 Cari Obat / Dokter</label>
                    <input type="text" id="keyword" name="keyword" placeholder="Nama obat branded, generik, dokter..." value="<?= htmlspecialchars($keyword) ?>">
                </div>
                <div class="btn-group">
                    <button type="submit" class="btn btn-primary">🔍 Analisa</button>
                    <a href="farmasi_branded_vs_generik.php?tab=analisa" class="btn btn-secondary">🔄 Reset</a>
                </div>
            </div>
            <div class="btn-group">
                <button type="button" class="btn btn-info" onclick="copyAnalisaTable()">📋 Copy</button>
                <a href="farmasi_branded_vs_generik.php?<?= http_build_query(['tab' => 'analisa', 'tgl_awal' => $tgl_awal, 'tgl_akhir' => $tgl_akhir, 'status_lanjut' => $status_lanjut, 'kd_dokter' => $filter_dokter, 'keyword' => $keyword, 'export' => 'excel_analisa']) ?>" class="btn btn-excel">📊 Excel</a>
                <button type="button" class="btn btn-print" onclick="window.print()">🖨️ Cetak</button>
            </div>
        </form>
        <?php endif; ?>

        <!-- TAB 1: DAFTAR MAPPING -->
        <?php if ($active_tab === 'mapping'): ?>
            <div style="margin-bottom:10px; font-size:13px; color:#475569;">
                Menampilkan <strong><?= number_format(count($mapping_rows)) ?></strong> pasangan obat Branded ↔ Generik.
            </div>
            <div class="table-wrap">
                <table id="mappingTable">
                    <thead>
                        <tr>
                            <th style="text-align:center; width:46px;">No</th>
                            <th>Obat Branded</th>
                            <th style="text-align:right; width:115px;">Harga / Stok Branded</th>
                            <th style="text-align:center; width:36px;">↔</th>
                            <th>Obat Generik Padanan</th>
                            <th style="text-align:right; width:115px;">Harga / Stok Generik</th>
                            <th class="no-print" style="text-align:center; width:145px;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($mapping_rows)): ?>
                        <tr><td colspan="7" class="no-data">Tidak ada data mapping yang sesuai filter.</td></tr>
                    <?php else: ?>
                        <?php $no = 1; foreach ($mapping_rows as $r): ?>
                        <tr>
                            <td style="text-align:center; font-weight:700;"><?= $no++ ?></td>
                            <td>
                                <div>
                                    <span class="badge badge-brand">BRANDED</span>
                                    <strong style="margin-left:4px;"><?= htmlspecialchars($r['nama_branded']) ?></strong>
                                    <span class="badge <?= $r['status_branded'] === '1' ? 'badge-aktif' : 'badge-non' ?>">
                                        <?= $r['status_branded'] === '1' ? 'Aktif' : 'Non-Aktif' ?>
                                    </span>
                                </div>
                                <div class="meta-line">
                                    <span class="code-tag"><?= htmlspecialchars($r['kode_brng_branded']) ?></span>
                                    • Satuan: <?= htmlspecialchars($r['sat_branded']) ?>
                                    • Jenis: <?= htmlspecialchars($r['jenis_branded']) ?>
                                </div>
                            </td>
                            <td style="text-align:right; white-space:nowrap;">
                                <div style="font-weight:700;">Rp <?= number_format((float)$r['hbeli_branded'], 0, ',', '.') ?></div>
                                <div class="meta-line">Stok: <strong><?= number_format((float)$r['stok_branded'], 0, ',', '.') ?></strong></div>
                            </td>
                            <td style="text-align:center; font-size:18px; color:#0d9488; font-weight:800;">↔</td>
                            <td>
                                <div>
                                    <span class="badge badge-gen">GENERIK</span>
                                    <strong style="margin-left:4px;"><?= htmlspecialchars($r['nama_generik']) ?></strong>
                                    <span class="badge <?= $r['status_generik'] === '1' ? 'badge-aktif' : 'badge-non' ?>">
                                        <?= $r['status_generik'] === '1' ? 'Aktif' : 'Non-Aktif' ?>
                                    </span>
                                </div>
                                <div class="meta-line">
                                    <span class="code-tag"><?= htmlspecialchars($r['kode_brng_generik']) ?></span>
                                    • Satuan: <?= htmlspecialchars($r['sat_generik']) ?>
                                    • Jenis: <?= htmlspecialchars($r['jenis_generik']) ?>
                                </div>
                            </td>
                            <td style="text-align:right; white-space:nowrap;">
                                <div style="font-weight:700;">Rp <?= number_format((float)$r['hbeli_generik'], 0, ',', '.') ?></div>
                                <div class="meta-line">Stok: <strong><?= number_format((float)$r['stok_generik'], 0, ',', '.') ?></strong></div>
                            </td>
                            <td class="no-print" style="text-align:center; white-space:nowrap;">
                                <button type="button" class="btn btn-warn btn-sm"
                                    onclick="openEditModal(
                                        '<?= htmlspecialchars($r['kode_brng_branded'], ENT_QUOTES) ?>',
                                        '<?= htmlspecialchars($r['nama_branded'], ENT_QUOTES) ?>',
                                        '<?= htmlspecialchars($r['kode_brng_generik'], ENT_QUOTES) ?>',
                                        '<?= htmlspecialchars($r['nama_generik'], ENT_QUOTES) ?>'
                                    )">✏️ Edit</button>
                                <form method="POST" action="farmasi_branded_vs_generik.php?<?= htmlspecialchars($base_url_params) ?>" style="display:inline; margin:0;" onsubmit="return confirm('Hapus mapping <?= htmlspecialchars($r['nama_branded'], ENT_QUOTES) ?> ↔ <?= htmlspecialchars($r['nama_generik'], ENT_QUOTES) ?>?');">
                                    <input type="hidden" name="action" value="hapus_mapping">
                                    <input type="hidden" name="kode_brng_branded" value="<?= htmlspecialchars($r['kode_brng_branded']) ?>">
                                    <input type="hidden" name="kode_brng_generik" value="<?= htmlspecialchars($r['kode_brng_generik']) ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">🗑️</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <!-- TAB 2: OBAT BELUM TER-MAPPING -->
        <?php elseif ($active_tab === 'belum'): ?>
            <div style="margin-bottom:10px; font-size:13px; color:#475569;">
                Menampilkan <strong><?= number_format(count($unmapped_rows)) ?></strong> obat OBT yang belum terhubung di <code>farmasi_branded_vs_generik</code> (maks. 500 baris per tampilan; gunakan pencarian untuk menyaring).
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th style="text-align:center; width:46px;">No</th>
                            <th style="width:130px;">Kode Barang</th>
                            <th>Nama Obat</th>
                            <th style="text-align:center; width:80px;">Satuan</th>
                            <th>Jenis</th>
                            <th style="text-align:center; width:90px;">Status</th>
                            <th style="text-align:right; width:115px;">Harga Beli</th>
                            <th style="text-align:right; width:90px;">Stok RS</th>
                            <th style="text-align:center; width:215px;">Pilih Cepat ke Form Atas</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($unmapped_rows)): ?>
                        <tr><td colspan="9" class="no-data">Tidak ada obat belum ter-mapping sesuai filter.</td></tr>
                    <?php else: ?>
                        <?php $nu = 1; foreach ($unmapped_rows as $u): ?>
                        <tr>
                            <td style="text-align:center; font-weight:700;"><?= $nu++ ?></td>
                            <td class="code-tag"><?= htmlspecialchars($u['kode_brng']) ?></td>
                            <td><strong><?= htmlspecialchars($u['nama_brng']) ?></strong></td>
                            <td style="text-align:center;"><?= htmlspecialchars($u['kode_sat']) ?></td>
                            <td><?= htmlspecialchars($u['nm_jenis']) ?></td>
                            <td style="text-align:center;">
                                <span class="badge <?= $u['status'] === '1' ? 'badge-aktif' : 'badge-non' ?>">
                                    <?= $u['status'] === '1' ? 'Aktif' : 'Non-Aktif' ?>
                                </span>
                            </td>
                            <td style="text-align:right;">Rp <?= number_format((float)$u['h_beli'], 0, ',', '.') ?></td>
                            <td style="text-align:right; font-weight:700;"><?= number_format((float)$u['stok_total'], 0, ',', '.') ?></td>
                            <td style="text-align:center; white-space:nowrap;">
                                <button type="button" class="btn btn-purple btn-sm"
                                    onclick="pickToAddForm('branded', '<?= htmlspecialchars($u['kode_brng'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['nama_brng'], ENT_QUOTES) ?>')">
                                    + Branded
                                </button>
                                <button type="button" class="btn btn-info btn-sm"
                                    onclick="pickToAddForm('generik', '<?= htmlspecialchars($u['kode_brng'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['nama_brng'], ENT_QUOTES) ?>')">
                                    + Generik
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <!-- TAB 3: ANALISA PENGGUNAAN OBAT BRANDED -->
        <?php else: ?>
            <!-- Ringkasan Analisa Periode -->
            <div class="stats-grid" style="margin-bottom:16px;">
                <div class="stat-card" style="background:linear-gradient(45deg,#7c3aed,#5b21b6);">
                    <div>
                        <div class="stat-label">Total Peresepan Branded</div>
                        <div class="stat-value"><?= number_format($analisa_stat['total_resep_item']) ?>x</div>
                        <div class="stat-sub">Periode <?= htmlspecialchars($tgl_awal) ?> s/d <?= htmlspecialchars($tgl_akhir) ?></div>
                    </div>
                    <div style="font-size:28px;">🧾</div>
                </div>
                <div class="stat-card" style="background:linear-gradient(45deg,#0284c7,#0369a1);">
                    <div>
                        <div class="stat-label">Total Qty Branded Diresepkan</div>
                        <div class="stat-value"><?= number_format($analisa_stat['total_qty'], 0, ',', '.') ?></div>
                        <div class="stat-sub">Dari <?= number_format($analisa_stat['jml_obat_branded']) ?> jenis obat branded</div>
                    </div>
                    <div style="font-size:28px;">📦</div>
                </div>
                <div class="stat-card" style="background:linear-gradient(45deg,#d97706,#b45309);">
                    <div>
                        <div class="stat-label">Dokter Peresep Branded</div>
                        <div class="stat-value"><?= number_format($analisa_stat['jml_dokter']) ?></div>
                        <div class="stat-sub">Dokter meresepkan obat branded</div>
                    </div>
                    <div style="font-size:28px;">👨‍⚕️</div>
                </div>
                <div class="stat-card" style="background:linear-gradient(45deg,#059669,#047857);">
                    <div>
                        <div class="stat-label">Estimasi Potensi Penghematan</div>
                        <div class="stat-value" style="font-size:21px;">Rp <?= number_format($analisa_stat['potensi_hemat'], 0, ',', '.') ?></div>
                        <div class="stat-sub">Jika dialihkan ke padanan generik (harga beli)</div>
                    </div>
                    <div style="font-size:28px;">💰</div>
                </div>
            </div>

            <!-- Sub-view Switcher -->
            <?php
            $an_base = [
                'tab' => 'analisa',
                'tgl_awal' => $tgl_awal,
                'tgl_akhir' => $tgl_akhir,
                'status_lanjut' => $status_lanjut,
                'kd_dokter' => $filter_dokter,
                'keyword' => $keyword
            ];
            ?>
            <div class="subview-bar">
                <div class="subview-pills no-print">
                    <a href="farmasi_branded_vs_generik.php?<?= http_build_query(array_merge($an_base, ['view_mode' => 'per_obat'])) ?>"
                       class="subview-pill <?= $view_mode === 'per_obat' ? 'active' : '' ?>">
                        💊 Per Obat Branded &amp; Rincian Dokter (<?= count($analisa_per_obat) ?>)
                    </a>
                    <a href="farmasi_branded_vs_generik.php?<?= http_build_query(array_merge($an_base, ['view_mode' => 'per_dokter'])) ?>"
                       class="subview-pill <?= $view_mode === 'per_dokter' ? 'active' : '' ?>">
                        👨‍⚕️ Per Dokter (Ranking) (<?= count($analisa_per_dokter) ?>)
                    </a>
                    <a href="farmasi_branded_vs_generik.php?<?= http_build_query(array_merge($an_base, ['view_mode' => 'tabel'])) ?>"
                       class="subview-pill <?= $view_mode === 'tabel' ? 'active' : '' ?>">
                        📊 Tabel Rinci Obat × Dokter (<?= count($analisa_rows) ?>)
                    </a>
                </div>
                <div style="font-size:12.2px; color:#64748b;">
                    💡 Klik nama dokter / tombol jumlah resep untuk melihat rincian nomor resep &amp; pasien.
                </div>
            </div>

            <!-- SUB-VIEW 1: PER OBAT BRANDED -->
            <?php if ($view_mode === 'per_obat'): ?>
                <div class="table-wrap">
                    <table id="analisaTable">
                        <thead>
                            <tr>
                                <th style="text-align:center; width:44px;">No</th>
                                <th>Obat Branded Diresepkan</th>
                                <th>Padanan Generik &amp; Ketersediaan Stok</th>
                                <th style="text-align:center; width:125px;">Total Resep / Qty</th>
                                <th style="text-align:right; width:145px;">Est. Penghematan</th>
                                <th style="min-width:340px;">Rincian Per Dokter (Urut Terbanyak)</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (empty($analisa_per_obat)): ?>
                            <tr><td colspan="6" class="no-data">Tidak ada peresepan obat branded (yang ter-mapping) pada periode <?= htmlspecialchars($tgl_awal) ?> s/d <?= htmlspecialchars($tgl_akhir) ?>.</td></tr>
                        <?php else: ?>
                            <?php $no = 1; foreach ($analisa_per_obat as $po): ?>
                            <tr>
                                <td style="text-align:center; font-weight:700; vertical-align:top;"><?= $no++ ?></td>
                                <td style="vertical-align:top;">
                                    <span class="badge badge-brand">BRANDED</span>
                                    <strong style="margin-left:4px;"><?= htmlspecialchars($po['nama_branded']) ?></strong>
                                    <div class="meta-line">
                                        <span class="code-tag"><?= htmlspecialchars($po['kode_brng_branded']) ?></span>
                                        • Harga: Rp <?= number_format($po['hbeli_branded'], 0, ',', '.') ?>/<?= htmlspecialchars($po['sat_branded']) ?>
                                        • Stok RS: <?= number_format($po['stok_branded'], 0, ',', '.') ?>
                                    </div>
                                </td>
                                <td style="vertical-align:top;">
                                    <span class="badge badge-gen">GENERIK</span>
                                    <strong style="margin-left:4px;"><?= htmlspecialchars($po['nama_generik']) ?></strong>
                                    <div class="meta-line">
                                        <span class="code-tag"><?= htmlspecialchars($po['kode_brng_generik']) ?></span>
                                        • Harga: Rp <?= number_format($po['hbeli_generik'], 0, ',', '.') ?>/<?= htmlspecialchars($po['sat_generik']) ?>
                                    </div>
                                    <div style="margin-top:4px;">
                                        <span class="badge <?= $po['stok_generik'] > 0 ? 'badge-stok-ok' : 'badge-stok-kosong' ?>">
                                            Stok Generik RS: <?= number_format($po['stok_generik'], 0, ',', '.') ?> <?= htmlspecialchars($po['sat_generik']) ?>
                                        </span>
                                    </div>
                                </td>
                                <td style="text-align:center; vertical-align:top;">
                                    <div style="font-size:17px; font-weight:800; color:#7c3aed;"><?= number_format($po['total_resep']) ?>x</div>
                                    <div class="meta-line"><?= number_format($po['total_qty'], 0, ',', '.') ?> <?= htmlspecialchars($po['sat_branded']) ?></div>
                                </td>
                                <td style="text-align:right; vertical-align:top;">
                                    <div class="hemat-text">Rp <?= number_format($po['potensi_hemat'], 0, ',', '.') ?></div>
                                </td>
                                <td style="vertical-align:top;">
                                    <div class="dokter-chip-list">
                                        <?php foreach ($po['dokters'] as $d): ?>
                                            <div class="dokter-chip"
                                                 title="Klik untuk melihat daftar resep dokter ini"
                                                 onclick="lihatDetailResep('<?= htmlspecialchars($po['kode_brng_branded'], ENT_QUOTES) ?>', '<?= htmlspecialchars($po['nama_branded'], ENT_QUOTES) ?>', '<?= htmlspecialchars($d['kd_dokter'], ENT_QUOTES) ?>', '<?= htmlspecialchars($d['nm_dokter'], ENT_QUOTES) ?>')">
                                                <span><strong><?= htmlspecialchars($d['nm_dokter']) ?></strong></span>
                                                <span style="display:flex; align-items:center; gap:6px;">
                                                    <small style="color:#64748b;">(<?= number_format($d['total_qty'], 0, ',', '.') ?> <?= htmlspecialchars($po['sat_branded']) ?>)</small>
                                                    <span class="count-pill"><?= number_format($d['jml_resep']) ?>x</span>
                                                </span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <!-- SUB-VIEW 2: PER DOKTER -->
            <?php elseif ($view_mode === 'per_dokter'): ?>
                <div class="table-wrap">
                    <table id="analisaTable">
                        <thead>
                            <tr>
                                <th style="text-align:center; width:44px;">No</th>
                                <th style="width:260px;">Nama Dokter</th>
                                <th style="text-align:center; width:125px;">Total Resep Branded</th>
                                <th style="text-align:right; width:150px;">Est. Penghematan</th>
                                <th>Rincian Obat Branded yang Diresepkan &amp; Saran Padanan Generik</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (empty($analisa_per_dokter)): ?>
                            <tr><td colspan="5" class="no-data">Tidak ada peresepan obat branded pada periode ini.</td></tr>
                        <?php else: ?>
                            <?php $nd = 1; foreach ($analisa_per_dokter as $pd): ?>
                            <tr>
                                <td style="text-align:center; font-weight:700; vertical-align:top;"><?= $nd++ ?></td>
                                <td style="vertical-align:top;">
                                    <strong style="font-size:13.5px;"><?= htmlspecialchars($pd['nm_dokter']) ?></strong>
                                    <div class="meta-line">Kode: <?= htmlspecialchars($pd['kd_dokter']) ?> • <?= count($pd['obats']) ?> jenis obat branded</div>
                                </td>
                                <td style="text-align:center; vertical-align:top;">
                                    <div style="font-size:18px; font-weight:800; color:#7c3aed;"><?= number_format($pd['total_resep']) ?>x</div>
                                    <div class="meta-line">Total Qty: <?= number_format($pd['total_qty'], 0, ',', '.') ?></div>
                                </td>
                                <td style="text-align:right; vertical-align:top;">
                                    <div class="hemat-text">Rp <?= number_format($pd['potensi_hemat'], 0, ',', '.') ?></div>
                                </td>
                                <td style="vertical-align:top;">
                                    <div class="dokter-chip-list">
                                        <?php foreach ($pd['obats'] as $ob): ?>
                                            <div class="dokter-chip"
                                                 title="Klik untuk melihat rincian resep"
                                                 onclick="lihatDetailResep('<?= htmlspecialchars($ob['kode_brng_branded'], ENT_QUOTES) ?>', '<?= htmlspecialchars($ob['nama_branded'], ENT_QUOTES) ?>', '<?= htmlspecialchars($pd['kd_dokter'], ENT_QUOTES) ?>', '<?= htmlspecialchars($pd['nm_dokter'], ENT_QUOTES) ?>')">
                                                <div>
                                                    <strong><?= htmlspecialchars($ob['nama_branded']) ?></strong>
                                                    <span style="color:#0d9488; font-weight:700;"> ➔ </span>
                                                    <span style="color:#0369a1; font-weight:600;"><?= htmlspecialchars($ob['nama_generik']) ?></span>
                                                    <span class="badge <?= $ob['stok_generik'] > 0 ? 'badge-stok-ok' : 'badge-stok-kosong' ?>" style="margin-left:4px;">
                                                        Stok Gen: <?= number_format($ob['stok_generik'], 0, ',', '.') ?>
                                                    </span>
                                                </div>
                                                <span style="display:flex; align-items:center; gap:6px; white-space:nowrap;">
                                                    <small style="color:#64748b;">(<?= number_format($ob['total_qty'], 0, ',', '.') ?> <?= htmlspecialchars($ob['sat_branded']) ?>)</small>
                                                    <span class="count-pill"><?= number_format($ob['jml_resep']) ?>x</span>
                                                </span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <!-- SUB-VIEW 3: TABEL RINCI OBAT x DOKTER -->
            <?php else: ?>
                <div class="table-wrap">
                    <table id="analisaTable">
                        <thead>
                            <tr>
                                <th style="text-align:center; width:44px;">No</th>
                                <th>Obat Branded</th>
                                <th>Padanan Generik</th>
                                <th style="text-align:right;">Stok Gen</th>
                                <th>Dokter Peresep</th>
                                <th style="text-align:center;">Frekuensi</th>
                                <th style="text-align:right;">Total Qty</th>
                                <th style="text-align:right;">Est. Penghematan</th>
                                <th class="no-print" style="text-align:center;">Detail</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (empty($analisa_rows)): ?>
                            <tr><td colspan="9" class="no-data">Tidak ada peresepan obat branded pada periode ini.</td></tr>
                        <?php else: ?>
                            <?php $nr = 1; foreach ($analisa_rows as $ar): ?>
                            <tr>
                                <td style="text-align:center; font-weight:700;"><?= $nr++ ?></td>
                                <td>
                                    <strong><?= htmlspecialchars($ar['nama_branded']) ?></strong>
                                    <div class="meta-line"><span class="code-tag"><?= htmlspecialchars($ar['kode_brng_branded']) ?></span> • Rp <?= number_format($ar['hbeli_branded'], 0, ',', '.') ?></div>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars($ar['nama_generik']) ?></strong>
                                    <div class="meta-line"><span class="code-tag"><?= htmlspecialchars($ar['kode_brng_generik']) ?></span> • Rp <?= number_format($ar['hbeli_generik'], 0, ',', '.') ?></div>
                                </td>
                                <td style="text-align:right; font-weight:700; color:<?= $ar['stok_generik'] > 0 ? '#15803d' : '#dc2626' ?>;">
                                    <?= number_format($ar['stok_generik'], 0, ',', '.') ?>
                                </td>
                                <td><strong><?= htmlspecialchars($ar['nm_dokter']) ?></strong></td>
                                <td style="text-align:center;"><span class="count-pill"><?= number_format($ar['jml_resep']) ?>x</span></td>
                                <td style="text-align:right; font-weight:700;"><?= number_format($ar['total_qty'], 0, ',', '.') ?> <?= htmlspecialchars($ar['sat_branded']) ?></td>
                                <td style="text-align:right;" class="hemat-text">Rp <?= number_format($ar['potensi_hemat'], 0, ',', '.') ?></td>
                                <td class="no-print" style="text-align:center;">
                                    <button type="button" class="btn btn-info btn-sm"
                                        onclick="lihatDetailResep('<?= htmlspecialchars($ar['kode_brng_branded'], ENT_QUOTES) ?>', '<?= htmlspecialchars($ar['nama_branded'], ENT_QUOTES) ?>', '<?= htmlspecialchars($ar['kd_dokter'], ENT_QUOTES) ?>', '<?= htmlspecialchars($ar['nm_dokter'], ENT_QUOTES) ?>')">
                                        🔍 Resep
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<!-- Modal Detail Resep Branded -->
<div class="modal-overlay" id="resepModal">
    <div class="modal-card modal-wide">
        <div class="modal-header">
            <h3 id="resepModalTitle">Detail Resep Obat Branded</h3>
            <button type="button" class="modal-close" onclick="closeResepModal()">&times;</button>
        </div>
        <div class="modal-body" id="resepModalBody">
            Memuat data resep...
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeResepModal()">Tutup</button>
        </div>
    </div>
</div>

<!-- Modal Edit Mapping -->
<div class="modal-overlay" id="editModal">
    <div class="modal-card">
        <div class="modal-header">
            <h3>✏️ Edit Mapping Branded ↔ Generik</h3>
            <button type="button" class="modal-close" onclick="closeEditModal()">&times;</button>
        </div>
        <form method="POST" action="farmasi_branded_vs_generik.php?<?= htmlspecialchars($base_url_params) ?>" id="editMappingForm">
            <input type="hidden" name="action" value="edit_mapping">
            <input type="hidden" name="old_branded" id="editOldBranded">
            <input type="hidden" name="old_generik" id="editOldGenerik">
            <input type="hidden" name="kode_brng_branded" id="editBrandedCode">
            <input type="hidden" name="kode_brng_generik" id="editGenerikCode">
            <div class="modal-body">
                <div class="form-group ac-wrap" style="margin-bottom:16px;">
                    <label for="editBrandedInput">🏷️ Obat Branded</label>
                    <input type="text" id="editBrandedInput" autocomplete="off" required>
                    <div class="ac-list" id="editBrandedList"></div>
                    <div class="picked-preview" id="editBrandedPreview"></div>
                </div>
                <div class="form-group ac-wrap">
                    <label for="editGenerikInput">💊 Obat Generik Padanan</label>
                    <input type="text" id="editGenerikInput" autocomplete="off" required>
                    <div class="ac-list" id="editGenerikList"></div>
                    <div class="picked-preview" id="editGenerikPreview"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Batal</button>
                <button type="submit" class="btn btn-primary">💾 Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<script>
function escHtml(s) {
    return String(s || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function setupDrugAutocomplete(inputId, listId, hiddenId, previewId) {
    const input = document.getElementById(inputId);
    const list = document.getElementById(listId);
    const hidden = document.getElementById(hiddenId);
    const preview = document.getElementById(previewId);
    if (!input || !list || !hidden) return;

    let timer = null;

    input.addEventListener('input', function() {
        hidden.value = '';
        if (preview) preview.textContent = '';
        const q = this.value.trim();
        clearTimeout(timer);
        if (q.length < 2) {
            list.style.display = 'none';
            return;
        }
        timer = setTimeout(() => {
            fetch('farmasi_branded_vs_generik.php?ajax=cari_obat&q=' + encodeURIComponent(q))
                .then(r => r.json())
                .then(items => {
                    if (!items || items.length === 0) {
                        list.innerHTML = '<div class="ac-empty">Obat tidak ditemukan.</div>';
                        list.style.display = 'block';
                        return;
                    }
                    list.innerHTML = '';
                    items.forEach(item => {
                        const div = document.createElement('div');
                        div.className = 'ac-item';
                        const stBadge = item.status === '1'
                            ? '<span class="badge badge-aktif">Aktif</span>'
                            : '<span class="badge badge-non">Non-Aktif</span>';
                        div.innerHTML =
                            `<div>` +
                                `<strong>${escHtml(item.nama_brng)}</strong> ${stBadge}` +
                                `<div style="font-size:11px;color:#64748b;font-family:monospace;">${escHtml(item.kode_brng)} • ${escHtml(item.kode_sat)} • ${escHtml(item.nm_jenis)}</div>` +
                            `</div>` +
                            `<div style="text-align:right;white-space:nowrap;font-size:11px;">` +
                                `<div style="font-weight:700;color:#0f172a;">Rp ${Math.round(item.h_beli).toLocaleString('id-ID')}</div>` +
                                `<div style="color:#64748b;">Stok: ${item.stok_total.toLocaleString('id-ID')}</div>` +
                            `</div>`;
                        div.addEventListener('click', function() {
                            hidden.value = item.kode_brng;
                            input.value = item.nama_brng;
                            if (preview) preview.textContent = '✓ Terpilih: ' + item.kode_brng + ' — ' + item.nama_brng;
                            list.style.display = 'none';
                        });
                        list.appendChild(div);
                    });
                    list.style.display = 'block';
                })
                .catch(() => { list.style.display = 'none'; });
        }, 200);
    });

    document.addEventListener('click', function(e) {
        if (!e.target.closest('#' + inputId) && !e.target.closest('#' + listId)) {
            list.style.display = 'none';
        }
    });
}

setupDrugAutocomplete('addBrandedInput', 'addBrandedList', 'addBrandedCode', 'addBrandedPreview');
setupDrugAutocomplete('addGenerikInput', 'addGenerikList', 'addGenerikCode', 'addGenerikPreview');
setupDrugAutocomplete('editBrandedInput', 'editBrandedList', 'editBrandedCode', 'editBrandedPreview');
setupDrugAutocomplete('editGenerikInput', 'editGenerikList', 'editGenerikCode', 'editGenerikPreview');

const addFormEl = document.getElementById('addMappingForm');
if (addFormEl) {
    addFormEl.addEventListener('submit', function(e) {
        const b = document.getElementById('addBrandedCode').value.trim();
        const g = document.getElementById('addGenerikCode').value.trim();
        if (!b || !g) {
            e.preventDefault();
            alert('⚠️ Silakan klik pilihan obat dari daftar pencarian untuk Obat Branded dan Obat Generik terlebih dahulu.');
        } else if (b === g) {
            e.preventDefault();
            alert('⚠️ Obat Branded dan Obat Generik tidak boleh kode barang yang sama.');
        }
    });
}

function pickToAddForm(target, kode, nama) {
    if (target === 'branded') {
        document.getElementById('addBrandedCode').value = kode;
        document.getElementById('addBrandedInput').value = nama;
        document.getElementById('addBrandedPreview').textContent = '✓ Terpilih: ' + kode + ' — ' + nama;
        document.getElementById('addMappingCard').scrollIntoView({ behavior: 'smooth', block: 'center' });
        setTimeout(() => document.getElementById('addGenerikInput').focus(), 350);
    } else {
        document.getElementById('addGenerikCode').value = kode;
        document.getElementById('addGenerikInput').value = nama;
        document.getElementById('addGenerikPreview').textContent = '✓ Terpilih: ' + kode + ' — ' + nama;
        document.getElementById('addMappingCard').scrollIntoView({ behavior: 'smooth', block: 'center' });
        setTimeout(() => document.getElementById('addBrandedInput').focus(), 350);
    }
}

function openEditModal(kbB, nmB, kbG, nmG) {
    document.getElementById('editOldBranded').value = kbB;
    document.getElementById('editOldGenerik').value = kbG;
    document.getElementById('editBrandedCode').value = kbB;
    document.getElementById('editBrandedInput').value = nmB;
    document.getElementById('editBrandedPreview').textContent = '✓ Terpilih: ' + kbB + ' — ' + nmB;
    document.getElementById('editGenerikCode').value = kbG;
    document.getElementById('editGenerikInput').value = nmG;
    document.getElementById('editGenerikPreview').textContent = '✓ Terpilih: ' + kbG + ' — ' + nmG;
    document.getElementById('editModal').classList.add('show');
}

function closeEditModal() {
    document.getElementById('editModal').classList.remove('show');
}

document.getElementById('editModal').addEventListener('click', function(e) {
    if (e.target === this) closeEditModal();
});

function copyMappingTable() {
    const tbl = document.getElementById('mappingTable');
    if (!tbl) return;
    const range = document.createRange();
    range.selectNode(tbl);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    try {
        document.execCommand('copy');
        alert('✅ Tabel mapping berhasil disalin ke clipboard!');
    } catch (e) {
        alert('❌ Browser tidak mendukung salin otomatis.');
    }
    window.getSelection().removeAllRanges();
}

function copyAnalisaTable() {
    const tbl = document.getElementById('analisaTable');
    if (!tbl) return;
    const range = document.createRange();
    range.selectNode(tbl);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    try {
        document.execCommand('copy');
        alert('✅ Tabel analisa berhasil disalin ke clipboard!');
    } catch (e) {
        alert('❌ Browser tidak mendukung salin otomatis.');
    }
    window.getSelection().removeAllRanges();
}

function closeResepModal() {
    document.getElementById('resepModal').classList.remove('show');
}
document.getElementById('resepModal').addEventListener('click', function(e) {
    if (e.target === this) closeResepModal();
});

function lihatDetailResep(kodeBrng, namaBrng, kdDokter, nmDokter) {
    const tglAwal = <?= json_encode($tgl_awal) ?>;
    const tglAkhir = <?= json_encode($tgl_akhir) ?>;
    const statusLanjut = <?= json_encode($status_lanjut) ?>;

    document.getElementById('resepModalTitle').textContent = `Detail Resep: ${namaBrng} — ${nmDokter}`;
    document.getElementById('resepModalBody').innerHTML = '<p style="text-align:center;color:#64748b;">⏳ Memuat daftar resep...</p>';
    document.getElementById('resepModal').classList.add('show');

    const qs = new URLSearchParams({
        ajax: 'detail_resep_branded',
        kode_brng: kodeBrng,
        kd_dokter: kdDokter,
        tgl_awal: tglAwal,
        tgl_akhir: tglAkhir,
        status_lanjut: statusLanjut
    });

    fetch('farmasi_branded_vs_generik.php?' + qs.toString())
        .then(r => r.json())
        .then(res => {
            if (!res.ok || !res.rows || res.rows.length === 0) {
                document.getElementById('resepModalBody').innerHTML = '<p class="no-data">Tidak ada rincian resep ditemukan.</p>';
                return;
            }
            let html = `<div style="margin-bottom:10px;font-size:12.5px;color:#475569;">Periode <strong>${escHtml(tglAwal)}</strong> s/d <strong>${escHtml(tglAkhir)}</strong> • Menampilkan <strong>${res.rows.length}</strong> baris resep (maks. 200 terbaru).</div>`;
            html += '<table style="width:100%;border-collapse:collapse;font-size:12.2px;"><thead><tr><th style="background:#1e293b;color:#fff;padding:8px;">No</th><th style="background:#1e293b;color:#fff;padding:8px;">Tgl &amp; Jam Resep</th><th style="background:#1e293b;color:#fff;padding:8px;">No. Resep</th><th style="background:#1e293b;color:#fff;padding:8px;">No. Rawat / RM</th><th style="background:#1e293b;color:#fff;padding:8px;">Nama Pasien</th><th style="background:#1e293b;color:#fff;padding:8px;text-align:center;">Status</th><th style="background:#1e293b;color:#fff;padding:8px;text-align:right;">Jml</th></tr></thead><tbody>';
            res.rows.forEach((row, idx) => {
                html += `<tr>
                    <td style="padding:7px 8px;border-bottom:1px solid #e2e8f0;text-align:center;">${idx + 1}</td>
                    <td style="padding:7px 8px;border-bottom:1px solid #e2e8f0;white-space:nowrap;">${escHtml(row.tgl_peresepan)} ${escHtml(row.jam_peresepan)}</td>
                    <td style="padding:7px 8px;border-bottom:1px solid #e2e8f0;font-family:monospace;font-weight:700;">${escHtml(row.no_resep)} <small style="color:#64748b;">(${escHtml(row.jenis_resep)})</small></td>
                    <td style="padding:7px 8px;border-bottom:1px solid #e2e8f0;font-family:monospace;">${escHtml(row.no_rawat)}<br><small style="color:#0369a1;">RM: ${escHtml(row.no_rkm_medis || '-')}</small></td>
                    <td style="padding:7px 8px;border-bottom:1px solid #e2e8f0;"><strong>${escHtml(row.nm_pasien || '-')}</strong></td>
                    <td style="padding:7px 8px;border-bottom:1px solid #e2e8f0;text-align:center;"><span class="badge ${row.status === 'ranap' ? 'badge-brand' : 'badge-gen'}">${escHtml((row.status || '').toUpperCase())}</span></td>
                    <td style="padding:7px 8px;border-bottom:1px solid #e2e8f0;text-align:right;font-weight:700;">${Number(row.jml).toLocaleString('id-ID')}</td>
                </tr>`;
            });
            html += '</tbody></table>';
            document.getElementById('resepModalBody').innerHTML = html;
        })
        .catch(() => {
            document.getElementById('resepModalBody').innerHTML = '<p style="color:#dc2626;">Gagal memuat detail resep.</p>';
        });
}
</script>
</body>
</html>
<?php mysqli_close($koneksi); ?>
