<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include 'koneksi.php';

// Wajib login
$user_login = trim($_SESSION['username'] ?? ($_SESSION['nik'] ?? ''));
if ($user_login === '') {
    header('Location: login.php');
    exit();
}

// =========================================================================
// 1. Identitas Instansi & User Login (Deteksi Otomatis DPJP vs Surveyor)
// =========================================================================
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

$is_dokter = false;
$kd_dokter_login = '';
$nm_user_login = $user_login;
$jbtn_user_login = '';

$stmt_doc = mysqli_prepare($koneksi, "SELECT kd_dokter, nm_dokter FROM dokter WHERE kd_dokter = ? AND status = '1' LIMIT 1");
mysqli_stmt_bind_param($stmt_doc, 's', $user_login);
mysqli_stmt_execute($stmt_doc);
$res_doc = mysqli_stmt_get_result($stmt_doc);
if ($r_doc = mysqli_fetch_assoc($res_doc)) {
    $is_dokter = true;
    $kd_dokter_login = $r_doc['kd_dokter'];
    $nm_user_login = $r_doc['nm_dokter'];
    $jbtn_user_login = 'Dokter / DPJP';
} else {
    $stmt_peg = mysqli_prepare($koneksi, "SELECT nama, jbtn FROM pegawai WHERE nik = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt_peg, 's', $user_login);
    mysqli_stmt_execute($stmt_peg);
    $res_peg = mysqli_stmt_get_result($stmt_peg);
    if ($r_peg = mysqli_fetch_assoc($res_peg)) {
        $nm_user_login = $r_peg['nama'];
        $jbtn_user_login = $r_peg['jbtn'];
    }
    mysqli_stmt_close($stmt_peg);
}
mysqli_stmt_close($stmt_doc);

// Cek apakah tabel validasi_pemeriksaan_ranap sudah dibuat di DB
$table_exists = false;
if ($chk = @mysqli_query($koneksi, "SHOW TABLES LIKE 'validasi_pemeriksaan_ranap'")) {
    $table_exists = (mysqli_num_rows($chk) > 0);
}

$sql_ddl = "CREATE TABLE IF NOT EXISTS `validasi_pemeriksaan_ranap` (
  `no_rawat` varchar(17) NOT NULL,
  `tgl_perawatan` date NOT NULL,
  `jam_rawat` time NOT NULL,
  `kd_dokter` varchar(20) NOT NULL,
  `tgl_validasi` date NOT NULL,
  `jam_validasi` time NOT NULL,
  `status_validasi` enum('Validasi','Perlu Revisi') NOT NULL DEFAULT 'Validasi',
  `catatan_validasi` varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY (`no_rawat`,`tgl_perawatan`,`jam_rawat`),
  KEY `idx_val_kd_dokter` (`kd_dokter`),
  KEY `idx_val_tgl` (`tgl_validasi`),
  CONSTRAINT `fk_validasi_pr_cppt` FOREIGN KEY (`no_rawat`,`tgl_perawatan`,`jam_rawat`)
    REFERENCES `pemeriksaan_ranap` (`no_rawat`,`tgl_perawatan`,`jam_rawat`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_validasi_pr_dokter` FOREIGN KEY (`kd_dokter`)
    REFERENCES `dokter` (`kd_dokter`)
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;";

// =========================================================================
// 2. Helper Verifikasi DPJP (Ketat Server-Side)
// =========================================================================
function isUserDpjpOf($koneksi, $no_rawat, $kd_dokter) {
    if ($kd_dokter === '' || $no_rawat === '') return false;
    $stmt = mysqli_prepare($koneksi, "SELECT 1 FROM dpjp_ranap WHERE no_rawat = ? AND kd_dokter = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'ss', $no_rawat, $kd_dokter);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $ok = ($res && mysqli_num_rows($res) > 0);
    mysqli_stmt_close($stmt);
    return $ok;
}

// =========================================================================
// 3. Handler Aksi POST Validasi (HANYA DPJP Pasien Bersangkutan)
// =========================================================================
$flash_msg = '';
$flash_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aksi'])) {
    $aksi = $_POST['aksi'];

    if (!$table_exists) {
        $flash_type = 'error';
        $flash_msg = 'Tabel <code>validasi_pemeriksaan_ranap</code> belum dibuat di database. Silakan jalankan skrip SQL di atas melalui admin database terlebih dahulu.';
    } elseif (!$is_dokter) {
        $flash_type = 'error';
        $flash_msg = 'Akses ditolak: Hanya Dokter Penanggung Jawab Pasien (DPJP) yang login dengan akun dokternya yang dapat melakukan validasi CPPT.';
    } else {
        $no_rawat = trim($_POST['no_rawat'] ?? '');
        if (!isUserDpjpOf($koneksi, $no_rawat, $kd_dokter_login)) {
            $flash_type = 'error';
            $flash_msg = 'Akses ditolak: Anda tidak tercatat sebagai DPJP pada tabel <code>dpjp_ranap</code> untuk nomor rawat <strong>' . htmlspecialchars($no_rawat) . '</strong>.';
        } else {
            $tgl_val = date('Y-m-d');
            $jam_val = date('H:i:s');

            if ($aksi === 'validasi_satu') {
                $tgl_p = trim($_POST['tgl_perawatan'] ?? '');
                $jam_p = trim($_POST['jam_rawat'] ?? '');
                $st_val = ($_POST['status_validasi'] ?? 'Validasi') === 'Perlu Revisi' ? 'Perlu Revisi' : 'Validasi';
                $catatan = mb_substr(trim($_POST['catatan_validasi'] ?? ''), 0, 500);

                $stmt = mysqli_prepare($koneksi, "
                    INSERT INTO validasi_pemeriksaan_ranap
                        (no_rawat, tgl_perawatan, jam_rawat, kd_dokter, tgl_validasi, jam_validasi, status_validasi, catatan_validasi)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        kd_dokter = VALUES(kd_dokter),
                        tgl_validasi = VALUES(tgl_validasi),
                        jam_validasi = VALUES(jam_validasi),
                        status_validasi = VALUES(status_validasi),
                        catatan_validasi = VALUES(catatan_validasi)
                ");
                mysqli_stmt_bind_param($stmt, 'ssssssss', $no_rawat, $tgl_p, $jam_p, $kd_dokter_login, $tgl_val, $jam_val, $st_val, $catatan);
                if (mysqli_stmt_execute($stmt)) {
                    $flash_type = 'success';
                    $flash_msg = "CPPT tanggal <strong>" . htmlspecialchars($tgl_p . ' ' . $jam_p) . "</strong> berhasil disimpan dengan status <strong>$st_val</strong>.";
                } else {
                    $flash_type = 'error';
                    $flash_msg = 'Gagal menyimpan validasi: ' . htmlspecialchars(mysqli_error($koneksi));
                }
                mysqli_stmt_close($stmt);

            } elseif ($aksi === 'validasi_massal') {
                $catatan = mb_substr(trim($_POST['catatan_validasi'] ?? ''), 0, 500);
                // Validasi seluruh CPPT PPA (non-DPJP) yang belum divalidasi untuk pasien ini
                $stmt_list = mysqli_prepare($koneksi, "
                    SELECT pr.tgl_perawatan, pr.jam_rawat
                    FROM pemeriksaan_ranap pr
                    LEFT JOIN validasi_pemeriksaan_ranap v
                        ON pr.no_rawat = v.no_rawat AND pr.tgl_perawatan = v.tgl_perawatan AND pr.jam_rawat = v.jam_rawat
                    LEFT JOIN dpjp_ranap dr_penulis
                        ON pr.no_rawat = dr_penulis.no_rawat AND pr.nip = dr_penulis.kd_dokter
                    WHERE pr.no_rawat = ?
                      AND v.no_rawat IS NULL
                      AND dr_penulis.kd_dokter IS NULL
                ");
                mysqli_stmt_bind_param($stmt_list, 's', $no_rawat);
                mysqli_stmt_execute($stmt_list);
                $res_list = mysqli_stmt_get_result($stmt_list);

                $stmt_ins = mysqli_prepare($koneksi, "
                    INSERT IGNORE INTO validasi_pemeriksaan_ranap
                        (no_rawat, tgl_perawatan, jam_rawat, kd_dokter, tgl_validasi, jam_validasi, status_validasi, catatan_validasi)
                    VALUES (?, ?, ?, ?, ?, ?, 'Validasi', ?)
                ");
                $cnt_ok = 0;
                while ($row_p = mysqli_fetch_assoc($res_list)) {
                    mysqli_stmt_bind_param($stmt_ins, 'sssssss', $no_rawat, $row_p['tgl_perawatan'], $row_p['jam_rawat'], $kd_dokter_login, $tgl_val, $jam_val, $catatan);
                    if (mysqli_stmt_execute($stmt_ins) && mysqli_stmt_affected_rows($stmt_ins) > 0) {
                        $cnt_ok++;
                    }
                }
                mysqli_stmt_close($stmt_ins);
                mysqli_stmt_close($stmt_list);

                $flash_type = 'success';
                $flash_msg = "Berhasil memvalidasi massal <strong>$cnt_ok CPPT</strong> untuk nomor rawat <strong>" . htmlspecialchars($no_rawat) . "</strong>.";

            } elseif ($aksi === 'batal_validasi') {
                $tgl_p = trim($_POST['tgl_perawatan'] ?? '');
                $jam_p = trim($_POST['jam_rawat'] ?? '');
                $stmt = mysqli_prepare($koneksi, "
                    DELETE FROM validasi_pemeriksaan_ranap
                    WHERE no_rawat = ? AND tgl_perawatan = ? AND jam_rawat = ? AND kd_dokter = ?
                ");
                mysqli_stmt_bind_param($stmt, 'ssss', $no_rawat, $tgl_p, $jam_p, $kd_dokter_login);
                if (mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0) {
                    $flash_type = 'success';
                    $flash_msg = "Validasi CPPT <strong>" . htmlspecialchars($tgl_p . ' ' . $jam_p) . "</strong> telah dibatalkan.";
                } else {
                    $flash_type = 'error';
                    $flash_msg = 'Validasi tidak dapat dibatalkan (hanya dokter validator bersangkutan yang dapat membatalkan).';
                }
                mysqli_stmt_close($stmt);
            }
        }
    }
}

// =========================================================================
// 4. Filter Parameter & Dropdown Master
// =========================================================================
$tab          = ($_GET['tab'] ?? 'daftar') === 'audit' ? 'audit' : 'daftar';
$mode_cakupan = ($_GET['cakupan'] ?? 'aktif') === 'periode' ? 'periode' : 'aktif';
$tgl_awal     = $_GET['tgl_awal'] ?? date('Y-m-d', strtotime('-7 days'));
$tgl_akhir    = $_GET['tgl_akhir'] ?? date('Y-m-d');
$filter_dpjp  = $_GET['dpjp'] ?? ($is_dokter ? $kd_dokter_login : '');
$filter_bgs   = $_GET['bangsal'] ?? '';
$filter_st    = $_GET['status_val'] ?? 'semua'; // semua, belum, sudah, lewat24, revisi
$keyword      = trim($_GET['q'] ?? '');
$export_csv   = isset($_GET['export']) && $_GET['export'] === 'csv';

// Daftar Bangsal
$list_bangsal = [];
$qb = mysqli_query($koneksi, "SELECT DISTINCT b.kd_bangsal, b.nm_bangsal FROM bangsal b INNER JOIN kamar k ON b.kd_bangsal = k.kd_bangsal WHERE k.statusdata = '1' ORDER BY b.nm_bangsal ASC");
if ($qb) while ($rb = mysqli_fetch_assoc($qb)) $list_bangsal[] = $rb;

// Daftar Dokter Aktif (yang pernah jadi DPJP)
$list_dokter = [];
$qd = mysqli_query($koneksi, "SELECT kd_dokter, nm_dokter FROM dokter WHERE status = '1' ORDER BY nm_dokter ASC");
if ($qd) while ($rd = mysqli_fetch_assoc($qd)) $list_dokter[] = $rd;

// =========================================================================
// 5. Ambil Daftar Pasien Ranap & CPPT + Status Validasi
// =========================================================================
$patients = [];
$no_rawat_list = [];

$where_p = [];
$bind_types = '';
$bind_vals = [];

if ($mode_cakupan === 'aktif') {
    $where_p[] = "ki.stts_pulang = '-'";
} else {
    $where_p[] = "EXISTS (SELECT 1 FROM pemeriksaan_ranap prx WHERE prx.no_rawat = ki.no_rawat AND prx.tgl_perawatan BETWEEN ? AND ?)";
    $bind_types .= 'ss';
    $bind_vals[] = $tgl_awal;
    $bind_vals[] = $tgl_akhir;
}

if ($filter_dpjp !== '') {
    $where_p[] = "EXISTS (SELECT 1 FROM dpjp_ranap drf WHERE drf.no_rawat = ki.no_rawat AND drf.kd_dokter = ?)";
    $bind_types .= 's';
    $bind_vals[] = $filter_dpjp;
}

if ($filter_bgs !== '') {
    $where_p[] = "k.kd_bangsal = ?";
    $bind_types .= 's';
    $bind_vals[] = $filter_bgs;
}

if ($keyword !== '') {
    $where_p[] = "(p.nm_pasien LIKE ? OR p.no_rkm_medis LIKE ? OR ki.no_rawat LIKE ?)";
    $kw_like = '%' . $keyword . '%';
    $bind_types .= 'sss';
    $bind_vals[] = $kw_like;
    $bind_vals[] = $kw_like;
    $bind_vals[] = $kw_like;
}

$sql_patients = "
    SELECT
        ki.no_rawat,
        MAX(ki.tgl_masuk) AS tgl_masuk,
        MAX(ki.stts_pulang) AS stts_pulang,
        SUBSTRING_INDEX(GROUP_CONCAT(b.nm_bangsal ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS nm_bangsal,
        SUBSTRING_INDEX(GROUP_CONCAT(ki.kd_kamar ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS kd_kamar,
        p.no_rkm_medis,
        p.nm_pasien,
        p.jk,
        p.tgl_lahir,
        pj.png_jawab
    FROM kamar_inap ki
    INNER JOIN reg_periksa rp ON ki.no_rawat = rp.no_rawat
    INNER JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
    INNER JOIN penjab pj ON rp.kd_pj = pj.kd_pj
    INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
    INNER JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
    WHERE " . implode(' AND ', $where_p) . "
    GROUP BY ki.no_rawat
    ORDER BY tgl_masuk DESC, ki.no_rawat DESC
    LIMIT 250
";

$stmt_p = mysqli_prepare($koneksi, $sql_patients);
if ($bind_types !== '') {
    mysqli_stmt_bind_param($stmt_p, $bind_types, ...$bind_vals);
}
mysqli_stmt_execute($stmt_p);
$res_p = mysqli_stmt_get_result($stmt_p);
while ($rp = mysqli_fetch_assoc($res_p)) {
    $nr = $rp['no_rawat'];
    $rp['dpjp_list'] = [];
    $rp['dpjp_codes'] = [];
    $rp['cppts'] = [];
    $rp['stats'] = [
        'total_cppt' => 0,
        'dpjp_own'   => 0,
        'ppa_total'  => 0,
        'ppa_valid'  => 0,
        'ppa_revisi' => 0,
        'ppa_belum'  => 0,
        'sla_ok'     => 0,
        'sla_late'   => 0,
        'belum_over24' => 0,
    ];
    $patients[$nr] = $rp;
    $no_rawat_list[] = $nr;
}
mysqli_stmt_close($stmt_p);

// Ambil DPJP & CPPT untuk pasien-pasien yang tampil
if (!empty($no_rawat_list)) {
    $in_esc = implode(',', array_map(function($nr) use ($koneksi) {
        return "'" . mysqli_real_escape_string($koneksi, $nr) . "'";
    }, $no_rawat_list));

    // 5a. Ambil semua DPJP per no_rawat
    $q_dpjp = mysqli_query($koneksi, "
        SELECT dr.no_rawat, dr.kd_dokter, d.nm_dokter
        FROM dpjp_ranap dr
        INNER JOIN dokter d ON dr.kd_dokter = d.kd_dokter
        WHERE dr.no_rawat IN ($in_esc)
        ORDER BY d.nm_dokter ASC
    ");
    if ($q_dpjp) {
        while ($rd = mysqli_fetch_assoc($q_dpjp)) {
            $nr = $rd['no_rawat'];
            if (isset($patients[$nr])) {
                $patients[$nr]['dpjp_list'][$rd['kd_dokter']] = $rd['nm_dokter'];
                $patients[$nr]['dpjp_codes'][] = $rd['kd_dokter'];
            }
        }
    }

    // 5b. Ambil CPPT + Validasi (jika tabel validasi sudah ada)
    $date_cppt_cond = '';
    if ($mode_cakupan === 'periode') {
        $ta = mysqli_real_escape_string($koneksi, $tgl_awal);
        $tk = mysqli_real_escape_string($koneksi, $tgl_akhir);
        $date_cppt_cond = " AND pr.tgl_perawatan BETWEEN '$ta' AND '$tk' ";
    }

    if ($table_exists) {
        $sql_cppt = "
            SELECT
                pr.no_rawat, pr.tgl_perawatan, pr.jam_rawat,
                pr.suhu_tubuh, pr.tensi, pr.nadi, pr.respirasi, pr.spo2, pr.gcs, pr.kesadaran,
                pr.keluhan, pr.pemeriksaan, pr.penilaian, pr.rtl, pr.instruksi, pr.evaluasi, pr.nip,
                COALESCE(pg.nama, pr.nip) AS nm_penulis,
                COALESCE(pg.jbtn, '-') AS jbtn_penulis,
                v.kd_dokter AS val_kd_dokter,
                dv.nm_dokter AS val_nm_dokter,
                v.tgl_validasi, v.jam_validasi, v.status_validasi, v.catatan_validasi
            FROM pemeriksaan_ranap pr
            LEFT JOIN pegawai pg ON pr.nip = pg.nik
            LEFT JOIN validasi_pemeriksaan_ranap v
                ON pr.no_rawat = v.no_rawat AND pr.tgl_perawatan = v.tgl_perawatan AND pr.jam_rawat = v.jam_rawat
            LEFT JOIN dokter dv ON v.kd_dokter = dv.kd_dokter
            WHERE pr.no_rawat IN ($in_esc) $date_cppt_cond
            ORDER BY pr.tgl_perawatan DESC, pr.jam_rawat DESC
        ";
    } else {
        $sql_cppt = "
            SELECT
                pr.no_rawat, pr.tgl_perawatan, pr.jam_rawat,
                pr.suhu_tubuh, pr.tensi, pr.nadi, pr.respirasi, pr.spo2, pr.gcs, pr.kesadaran,
                pr.keluhan, pr.pemeriksaan, pr.penilaian, pr.rtl, pr.instruksi, pr.evaluasi, pr.nip,
                COALESCE(pg.nama, pr.nip) AS nm_penulis,
                COALESCE(pg.jbtn, '-') AS jbtn_penulis,
                NULL AS val_kd_dokter, NULL AS val_nm_dokter,
                NULL AS tgl_validasi, NULL AS jam_validasi, NULL AS status_validasi, NULL AS catatan_validasi
            FROM pemeriksaan_ranap pr
            LEFT JOIN pegawai pg ON pr.nip = pg.nik
            WHERE pr.no_rawat IN ($in_esc) $date_cppt_cond
            ORDER BY pr.tgl_perawatan DESC, pr.jam_rawat DESC
        ";
    }

    $now_ts = time();
    $q_cppt = mysqli_query($koneksi, $sql_cppt);
    if ($q_cppt) {
        while ($c = mysqli_fetch_assoc($q_cppt)) {
            $nr = $c['no_rawat'];
            if (!isset($patients[$nr])) continue;

            $is_own_dpjp = in_array($c['nip'], $patients[$nr]['dpjp_codes'], true);
            $cppt_ts = strtotime($c['tgl_perawatan'] . ' ' . $c['jam_rawat']);

            $c['is_own_dpjp'] = $is_own_dpjp;
            $c['is_validated'] = !empty($c['val_kd_dokter']);
            $c['diff_hours'] = null;
            $c['sla_status'] = '';

            $patients[$nr]['stats']['total_cppt']++;

            if ($is_own_dpjp) {
                $patients[$nr]['stats']['dpjp_own']++;
            } else {
                $patients[$nr]['stats']['ppa_total']++;
                if ($c['is_validated']) {
                    if ($c['status_validasi'] === 'Perlu Revisi') {
                        $patients[$nr]['stats']['ppa_revisi']++;
                    } else {
                        $patients[$nr]['stats']['ppa_valid']++;
                    }
                    $val_ts = strtotime($c['tgl_validasi'] . ' ' . $c['jam_validasi']);
                    $diff_h = ($val_ts - $cppt_ts) / 3600.0;
                    $c['diff_hours'] = $diff_h;
                    if ($diff_h <= 24.0) {
                        $c['sla_status'] = 'ok';
                        $patients[$nr]['stats']['sla_ok']++;
                    } else {
                        $c['sla_status'] = 'late';
                        $patients[$nr]['stats']['sla_late']++;
                    }
                } else {
                    $patients[$nr]['stats']['ppa_belum']++;
                    $wait_h = ($now_ts - $cppt_ts) / 3600.0;
                    $c['diff_hours'] = $wait_h;
                    if ($wait_h > 24.0) {
                        $c['sla_status'] = 'overdue';
                        $patients[$nr]['stats']['belum_over24']++;
                    } else {
                        $c['sla_status'] = 'pending';
                    }
                }
            }

            $patients[$nr]['cppts'][] = $c;
        }
    }
}

// =========================================================================
// 6. Filter Pasien Berdasarkan Status Validasi & Hitung KPI + Rekap Audit
// =========================================================================
$filtered_patients = [];
$kpi = [
    'pasien' => 0,
    'ppa_total' => 0,
    'ppa_sudah' => 0,
    'ppa_revisi' => 0,
    'ppa_belum' => 0,
    'sla_ok' => 0,
    'belum_over24' => 0,
];
$audit_by_dpjp = [];

foreach ($patients as $nr => $pt) {
    $st = $pt['stats'];
    $keep = true;
    if ($filter_st === 'belum' && $st['ppa_belum'] <= 0) $keep = false;
    elseif ($filter_st === 'sudah' && ($st['ppa_total'] <= 0 || $st['ppa_belum'] > 0)) $keep = false;
    elseif ($filter_st === 'lewat24' && ($st['belum_over24'] <= 0 && $st['sla_late'] <= 0)) $keep = false;
    elseif ($filter_st === 'revisi' && $st['ppa_revisi'] <= 0) $keep = false;

    if (!$keep) continue;

    $filtered_patients[$nr] = $pt;
    $kpi['pasien']++;
    $kpi['ppa_total']    += $st['ppa_total'];
    $kpi['ppa_sudah']    += ($st['ppa_valid'] + $st['ppa_revisi']);
    $kpi['ppa_revisi']   += $st['ppa_revisi'];
    $kpi['ppa_belum']    += $st['ppa_belum'];
    $kpi['sla_ok']       += $st['sla_ok'];
    $kpi['belum_over24'] += $st['belum_over24'];

    // Agregasi audit per DPJP
    $dpjp_entries = !empty($pt['dpjp_list']) ? $pt['dpjp_list'] : ['_NONE_' => '(Belum Ada DPJP di dpjp_ranap)'];
    foreach ($dpjp_entries as $kd => $nm) {
        if (!isset($audit_by_dpjp[$kd])) {
            $audit_by_dpjp[$kd] = [
                'kd_dokter' => $kd,
                'nm_dokter' => $nm,
                'pasien' => 0,
                'ppa_total' => 0,
                'ppa_sudah' => 0,
                'ppa_revisi' => 0,
                'ppa_belum' => 0,
                'sla_ok' => 0,
                'sla_late' => 0,
                'belum_over24' => 0,
            ];
        }
        $audit_by_dpjp[$kd]['pasien']++;
        $audit_by_dpjp[$kd]['ppa_total']    += $st['ppa_total'];
        $audit_by_dpjp[$kd]['ppa_sudah']    += ($st['ppa_valid'] + $st['ppa_revisi']);
        $audit_by_dpjp[$kd]['ppa_revisi']   += $st['ppa_revisi'];
        $audit_by_dpjp[$kd]['ppa_belum']    += $st['ppa_belum'];
        $audit_by_dpjp[$kd]['sla_ok']       += $st['sla_ok'];
        $audit_by_dpjp[$kd]['sla_late']     += $st['sla_late'];
        $audit_by_dpjp[$kd]['belum_over24'] += $st['belum_over24'];
    }
}

uasort($audit_by_dpjp, function($a, $b) {
    return $b['ppa_total'] <=> $a['ppa_total'];
});

$pct_valid = $kpi['ppa_total'] > 0 ? round(($kpi['ppa_sudah'] / $kpi['ppa_total']) * 100, 1) : 0;
$pct_sla   = $kpi['ppa_sudah'] > 0 ? round(($kpi['sla_ok'] / $kpi['ppa_sudah']) * 100, 1) : 0;

// =========================================================================
// 7. Export CSV Laporan Audit Surveyor
// =========================================================================
if ($export_csv) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit_validasi_cppt_dpjp_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM for Excel
    fputcsv($out, ['Kode DPJP', 'Nama DPJP', 'Jml Pasien', 'Total CPPT PPA', 'Sudah Divalidasi', 'Perlu Revisi', 'Belum Divalidasi', 'Tepat Waktu <=24 Jam', 'Terlambat >24 Jam', 'Belum >24 Jam', '% Kepatuhan Validasi', '% Tepat Waktu <=24 Jam']);
    foreach ($audit_by_dpjp as $row) {
        $p_val = $row['ppa_total'] > 0 ? round(($row['ppa_sudah'] / $row['ppa_total']) * 100, 1) : 0;
        $p_sla = $row['ppa_sudah'] > 0 ? round(($row['sla_ok'] / $row['ppa_sudah']) * 100, 1) : 0;
        fputcsv($out, [
            $row['kd_dokter'] === '_NONE_' ? '-' : $row['kd_dokter'],
            $row['nm_dokter'],
            $row['pasien'],
            $row['ppa_total'],
            $row['ppa_sudah'],
            $row['ppa_revisi'],
            $row['ppa_belum'],
            $row['sla_ok'],
            $row['sla_late'],
            $row['belum_over24'],
            $p_val . '%',
            $p_sla . '%',
        ]);
    }
    fclose($out);
    exit();
}

function formatDurasi($hours) {
    if ($hours === null) return '-';
    if ($hours < 0) return '0 mnt';
    $totalMin = (int)round($hours * 60);
    $h = intdiv($totalMin, 60);
    $m = $totalMin % 60;
    if ($h >= 24) {
        $d = intdiv($h, 24);
        $rh = $h % 24;
        return "{$d}h {$rh}j";
    }
    return $h > 0 ? "{$h}j {$m}m" : "{$m} mnt";
}

// Preserve query string for form actions
$qs_params = $_GET;
unset($qs_params['export']);
$current_url = 'validasi_cppt_dpjp.php' . (!empty($qs_params) ? '?' . http_build_query($qs_params) : '');
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Validasi CPPT/SOAPIE DPJP - <?php echo htmlspecialchars($nama_instansi); ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    :root {
        --primary: #0f766e;
        --primary-dark: #115e59;
        --accent: #0284c7;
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
        background: linear-gradient(135deg, #0f766e 0%, #0369a1 100%);
        color: #fff;
        padding: 14px 24px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.12);
    }
    .brand { display: flex; align-items: center; gap: 12px; }
    .brand img { height: 42px; width: auto; background: #fff; border-radius: 8px; padding: 3px; }
    .brand h1 { margin: 0; font-size: 18px; font-weight: 700; letter-spacing: 0.2px; }
    .brand small { opacity: 0.9; font-size: 12px; display: block; }
    .user-chip {
        display: flex; align-items: center; gap: 10px;
        background: rgba(255,255,255,0.16);
        padding: 8px 14px; border-radius: 999px; font-size: 13px;
    }
    .user-chip a { color: #fff; text-decoration: none; font-weight: 600; margin-left: 8px; padding-left: 10px; border-left: 1px solid rgba(255,255,255,0.35); }
    .container { max-width: 1440px; margin: 18px auto 40px; padding: 0 18px; }

    .role-banner {
        padding: 12px 16px; border-radius: 10px; margin-bottom: 16px;
        display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;
        border: 1px solid transparent;
    }
    .role-dpjp { background: #ecfdf5; border-color: #6ee7b7; color: #065f46; }
    .role-surveyor { background: #eff6ff; border-color: #93c5fd; color: #1e40af; }

    .alert {
        padding: 12px 16px; border-radius: 10px; margin-bottom: 16px;
        border: 1px solid; font-weight: 500;
    }
    .alert-success { background: var(--success-bg); border-color: #86efac; color: var(--success); }
    .alert-error   { background: var(--danger-bg); border-color: #fca5a5; color: var(--danger); }
    .alert-warn    { background: var(--warn-bg); border-color: #fcd34d; color: #92400e; }

    .ddl-box {
        background: #0f172a; color: #e2e8f0; padding: 12px; border-radius: 8px;
        font-family: Consolas, monospace; font-size: 12px; overflow-x: auto; margin-top: 10px;
    }

    .tabs { display: flex; gap: 8px; margin-bottom: 16px; border-bottom: 2px solid var(--border); padding-bottom: 0; }
    .tab-btn {
        padding: 10px 18px; border-radius: 8px 8px 0 0; text-decoration: none;
        font-weight: 600; color: var(--muted); border: 1px solid transparent; border-bottom: none;
        display: inline-flex; align-items: center; gap: 8px;
    }
    .tab-btn.active {
        background: #fff; color: var(--primary); border-color: var(--border);
        margin-bottom: -2px; border-bottom: 2px solid #fff;
    }

    .filter-card {
        background: var(--card); border: 1px solid var(--border); border-radius: 12px;
        padding: 16px; margin-bottom: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    }
    .filter-grid {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
        gap: 12px; align-items: end;
    }
    .fg label { display: block; font-size: 12px; font-weight: 600; color: var(--muted); margin-bottom: 4px; }
    .fg input, .fg select {
        width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px;
        font-size: 13px; background: #fff; color: var(--text);
    }
    .btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        padding: 8px 14px; border-radius: 8px; font-size: 13px; font-weight: 600;
        border: none; cursor: pointer; text-decoration: none; transition: 0.15s;
    }
    .btn-primary { background: var(--primary); color: #fff; }
    .btn-primary:hover { background: var(--primary-dark); }
    .btn-success { background: #16a34a; color: #fff; }
    .btn-success:hover { background: #15803d; }
    .btn-outline { background: #fff; color: var(--text); border: 1px solid #cbd5e1; }
    .btn-outline:hover { background: #f8fafc; }
    .btn-warn { background: #d97706; color: #fff; }
    .btn-danger-outline { background: #fff; color: var(--danger); border: 1px solid #fca5a5; }
    .btn-danger-outline:hover { background: var(--danger-bg); }
    .btn-sm { padding: 5px 10px; font-size: 12px; border-radius: 6px; }

    .kpi-grid {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 14px; margin-bottom: 18px;
    }
    .kpi-card {
        background: var(--card); border: 1px solid var(--border); border-radius: 12px;
        padding: 15px 18px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    }
    .kpi-card .label { font-size: 12px; color: var(--muted); font-weight: 600; text-transform: uppercase; letter-spacing: 0.4px; }
    .kpi-card .val { font-size: 26px; font-weight: 800; margin: 4px 0; color: var(--text); }
    .kpi-card .sub { font-size: 12px; color: var(--muted); }

    .patient-card {
        background: var(--card); border: 1px solid var(--border); border-radius: 12px;
        margin-bottom: 14px; overflow: hidden; box-shadow: 0 1px 4px rgba(0,0,0,0.04);
    }
    .patient-header {
        padding: 14px 18px; background: #f8fafc; border-bottom: 1px solid var(--border);
        display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;
        cursor: pointer;
    }
    .patient-header:hover { background: #f1f5f9; }
    .pt-title { display: flex; flex-direction: column; gap: 4px; }
    .pt-name { font-size: 15px; font-weight: 700; color: var(--text); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .pt-meta { font-size: 12px; color: var(--muted); display: flex; flex-wrap: wrap; gap: 12px; }
    .pt-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

    .badge {
        display: inline-flex; align-items: center; gap: 4px;
        padding: 3px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; white-space: nowrap;
    }
    .badge-success { background: var(--success-bg); color: var(--success); }
    .badge-warn    { background: var(--warn-bg); color: var(--warn); }
    .badge-danger  { background: var(--danger-bg); color: var(--danger); }
    .badge-info    { background: var(--info-bg); color: var(--info); }
    .badge-muted   { background: #e2e8f0; color: #475569; }

    .cppt-body { padding: 0; display: none; }
    .cppt-body.open { display: block; }
    table.cppt-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    table.cppt-table th {
        background: #f8fafc; color: #334155; text-align: left; padding: 10px 12px;
        border-bottom: 1px solid var(--border); font-size: 12px; font-weight: 700;
    }
    table.cppt-table td {
        padding: 12px; border-bottom: 1px solid var(--border); vertical-align: top;
    }
    table.cppt-table tr:last-child td { border-bottom: none; }

    .soapie-grid { display: grid; grid-template-columns: 1fr; gap: 4px; line-height: 1.45; }
    .soapie-row strong {
        display: inline-block; width: 20px; text-align: center;
        background: #e2e8f0; color: #0f172a; border-radius: 4px; font-size: 11px; margin-right: 6px;
    }
    .ttv-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; }
    .ttv-chip { background: #f1f5f9; border: 1px solid #cbd5e1; border-radius: 5px; padding: 1px 6px; font-size: 11px; color: #334155; }

    .val-box {
        background: #f8fafc; border: 1px solid var(--border); border-radius: 8px;
        padding: 9px 11px; font-size: 12px; min-width: 230px;
    }
    .val-box.validated { background: #f0fdf4; border-color: #86efac; }
    .val-box.revisi    { background: #fffbeb; border-color: #fcd34d; }
    .val-box.overdue   { background: #fef2f2; border-color: #fca5a5; }
    .val-box.own       { background: #eff6ff; border-color: #bfdbfe; }
    .val-note { margin-top: 6px; padding-top: 6px; border-top: 1px dashed #cbd5e1; color: #334155; font-style: italic; }

    .audit-card {
        background: var(--card); border: 1px solid var(--border); border-radius: 12px;
        overflow: hidden; box-shadow: 0 1px 4px rgba(0,0,0,0.04);
    }
    .audit-header {
        padding: 14px 18px; display: flex; justify-content: space-between; align-items: center;
        flex-wrap: wrap; gap: 10px; border-bottom: 1px solid var(--border);
    }
    .progress-wrap { width: 110px; height: 8px; background: #e2e8f0; border-radius: 999px; overflow: hidden; display: inline-block; vertical-align: middle; margin-right: 6px; }
    .progress-bar { height: 100%; background: #16a34a; }
    .progress-bar.med { background: #d97706; }
    .progress-bar.low { background: #dc2626; }

    /* Modal */
    .modal-backdrop {
        position: fixed; inset: 0; background: rgba(15,23,42,0.55);
        display: none; align-items: center; justify-content: center; z-index: 9999; padding: 16px;
    }
    .modal-backdrop.show { display: flex; }
    .modal {
        background: #fff; border-radius: 12px; max-width: 480px; width: 100%;
        box-shadow: 0 20px 50px rgba(0,0,0,0.25); overflow: hidden;
    }
    .modal-head { padding: 14px 18px; background: var(--primary); color: #fff; font-weight: 700; display: flex; justify-content: space-between; align-items: center; }
    .modal-body { padding: 18px; }
    .modal-foot { padding: 12px 18px; background: #f8fafc; border-top: 1px solid var(--border); display: flex; justify-content: flex-end; gap: 8px; }
    textarea { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-family: inherit; font-size: 13px; resize: vertical; }

    @media print {
        .topbar, .role-banner, .tabs, .filter-card, .pt-actions, .no-print { display: none !important; }
        body { background: #fff; }
        .container { margin: 0; padding: 0; max-width: 100%; }
        .cppt-body { display: block !important; }
        .patient-card, .audit-card { box-shadow: none; border: 1px solid #94a3b8; break-inside: avoid; }
    }
</style>
</head>
<body>

<div class="topbar">
    <div class="brand">
        <img src="<?php echo htmlspecialchars($logo_src); ?>" alt="Logo">
        <div>
            <h1>Validasi CPPT / SOAPIE Rawat Inap oleh DPJP</h1>
            <small><?php echo htmlspecialchars($nama_instansi); ?> &bull; Verifikasi DPJP (Akreditasi STARKES)</small>
        </div>
    </div>
    <div class="user-chip">
        <i class="fas <?php echo $is_dokter ? 'fa-user-md' : 'fa-clipboard-check'; ?>"></i>
        <span><strong><?php echo htmlspecialchars($nm_user_login); ?></strong> (<?php echo htmlspecialchars($user_login); ?>)</span>
        <a href="surveilans.php"><i class="fas fa-arrow-left"></i> Menu</a>
        <a href="logout.php"><i class="fas fa-sign-out-alt"></i> Logout</a>
    </div>
</div>

<div class="container">

    <?php if ($is_dokter): ?>
        <div class="role-banner role-dpjp">
            <div>
                <i class="fas fa-user-check"></i>
                <strong>Mode Dokter Penanggung Jawab Pasien (DPJP):</strong>
                Anda login sebagai <strong><?php echo htmlspecialchars($nm_user_login); ?></strong>. Anda dapat memvalidasi CPPT/SOAPIE (satuan maupun massal per pasien) khusus pada pasien yang tercatat atas nama Anda di <code>dpjp_ranap</code>.
            </div>
            <span class="badge badge-success"><i class="fas fa-lock"></i> Otorisasi DPJP Aktif</span>
        </div>
    <?php else: ?>
        <div class="role-banner role-surveyor">
            <div>
                <i class="fas fa-search"></i>
                <strong>Mode Monitoring &amp; Audit Surveyor (Read-Only):</strong>
                Anda dapat memantau dan memverifikasi bukti validasi DPJP (nama DPJP validator, tanggal/jam validasi, ketepatan waktu &le; 24 jam, dan catatan) serta mencetak laporan rekap kepatuhan.
            </div>
            <span class="badge badge-info"><i class="fas fa-eye"></i> Read-Only Audit</span>
        </div>
    <?php endif; ?>

    <?php if (!$table_exists): ?>
        <div class="alert alert-warn">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                <div>
                    <i class="fas fa-database"></i>
                    <strong>Tabel <code>validasi_pemeriksaan_ranap</code> belum tersedia di database <code>sik</code>.</strong>
                    Mohon jalankan query SQL berikut 1 kali melalui phpMyAdmin / akun admin database (file juga tersimpan di <code>validasi_pemeriksaan_ranap.sql</code>) agar tombol simpan validasi aktif.
                </div>
                <button type="button" class="btn btn-warn btn-sm" onclick="copyDDL()"><i class="fas fa-copy"></i> Salin SQL</button>
            </div>
            <pre class="ddl-box" id="ddlCode"><?php echo htmlspecialchars($sql_ddl); ?></pre>
        </div>
    <?php endif; ?>

    <?php if ($flash_msg !== ''): ?>
        <div class="alert alert-<?php echo $flash_type === 'success' ? 'success' : 'error'; ?>">
            <i class="fas <?php echo $flash_type === 'success' ? 'fa-check-circle' : 'fa-exclamation-triangle'; ?>"></i>
            <?php echo $flash_msg; ?>
        </div>
    <?php endif; ?>

    <!-- Tabs -->
    <div class="tabs">
        <?php
            $qs_daftar = http_build_query(array_merge($qs_params, ['tab' => 'daftar']));
            $qs_audit  = http_build_query(array_merge($qs_params, ['tab' => 'audit']));
        ?>
        <a href="validasi_cppt_dpjp.php?<?php echo htmlspecialchars($qs_daftar); ?>" class="tab-btn <?php echo $tab === 'daftar' ? 'active' : ''; ?>">
            <i class="fas fa-notes-medical"></i> Daftar Pasien &amp; Validasi CPPT (<?php echo $kpi['pasien']; ?>)
        </a>
        <a href="validasi_cppt_dpjp.php?<?php echo htmlspecialchars($qs_audit); ?>" class="tab-btn <?php echo $tab === 'audit' ? 'active' : ''; ?>">
            <i class="fas fa-chart-bar"></i> Rekap Audit Kepatuhan DPJP (Surveyor)
        </a>
    </div>

    <!-- Filter Form -->
    <form method="GET" action="validasi_cppt_dpjp.php" class="filter-card">
        <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
        <div class="filter-grid">
            <div class="fg">
                <label>Cakupan Pasien</label>
                <select name="cakupan" id="cakupanSelect" onchange="toggleDates()">
                    <option value="aktif" <?php echo $mode_cakupan === 'aktif' ? 'selected' : ''; ?>>Pasien Masih Dirawat (Aktif)</option>
                    <option value="periode" <?php echo $mode_cakupan === 'periode' ? 'selected' : ''; ?>>Berdasarkan Periode Tanggal CPPT</option>
                </select>
            </div>
            <div class="fg date-field" style="<?php echo $mode_cakupan === 'periode' ? '' : 'display:none;'; ?>">
                <label>Tanggal CPPT Awal</label>
                <input type="date" name="tgl_awal" value="<?php echo htmlspecialchars($tgl_awal); ?>">
            </div>
            <div class="fg date-field" style="<?php echo $mode_cakupan === 'periode' ? '' : 'display:none;'; ?>">
                <label>Tanggal CPPT Akhir</label>
                <input type="date" name="tgl_akhir" value="<?php echo htmlspecialchars($tgl_akhir); ?>">
            </div>
            <div class="fg">
                <label>Dokter Penanggung Jawab (DPJP)</label>
                <select name="dpjp">
                    <option value="">-- Semua DPJP --</option>
                    <?php foreach ($list_dokter as $d): ?>
                        <option value="<?php echo htmlspecialchars($d['kd_dokter']); ?>" <?php echo $filter_dpjp === $d['kd_dokter'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($d['nm_dokter']); ?><?php echo ($is_dokter && $d['kd_dokter'] === $kd_dokter_login) ? ' (Saya)' : ''; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fg">
                <label>Bangsal / Ruang</label>
                <select name="bangsal">
                    <option value="">-- Semua Bangsal --</option>
                    <?php foreach ($list_bangsal as $b): ?>
                        <option value="<?php echo htmlspecialchars($b['kd_bangsal']); ?>" <?php echo $filter_bgs === $b['kd_bangsal'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($b['nm_bangsal']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fg">
                <label>Status Validasi</label>
                <select name="status_val">
                    <option value="semua" <?php echo $filter_st === 'semua' ? 'selected' : ''; ?>>Semua Pasien</option>
                    <option value="belum" <?php echo $filter_st === 'belum' ? 'selected' : ''; ?>>Ada CPPT Belum Divalidasi</option>
                    <option value="sudah" <?php echo $filter_st === 'sudah' ? 'selected' : ''; ?>>Sudah Lengkap Tervalidasi</option>
                    <option value="lewat24" <?php echo $filter_st === 'lewat24' ? 'selected' : ''; ?>>Melewati 24 Jam</option>
                    <option value="revisi" <?php echo $filter_st === 'revisi' ? 'selected' : ''; ?>>Ada Status Perlu Revisi</option>
                </select>
            </div>
            <div class="fg">
                <label>Cari Pasien (Nama / RM / No.Rawat)</label>
                <input type="text" name="q" value="<?php echo htmlspecialchars($keyword); ?>" placeholder="Ketik nama / No. RM...">
            </div>
            <div class="fg" style="display:flex;gap:8px;">
                <button type="submit" class="btn btn-primary" style="flex:1;"><i class="fas fa-filter"></i> Tampilkan</button>
                <a href="validasi_cppt_dpjp.php?tab=<?php echo htmlspecialchars($tab); ?>" class="btn btn-outline" title="Reset Filter"><i class="fas fa-rotate-left"></i></a>
            </div>
        </div>
    </form>

    <!-- KPI Cards -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="label">Pasien Rawat Inap</div>
            <div class="val"><?php echo number_format($kpi['pasien']); ?></div>
            <div class="sub"><?php echo $mode_cakupan === 'aktif' ? 'Sedang dirawat saat ini' : "Periode $tgl_awal s/d $tgl_akhir"; ?></div>
        </div>
        <div class="kpi-card">
            <div class="label">Total CPPT PPA (Wajib Validasi)</div>
            <div class="val"><?php echo number_format($kpi['ppa_total']); ?></div>
            <div class="sub">Tidak termasuk CPPT yang ditulis sendiri oleh DPJP</div>
        </div>
        <div class="kpi-card">
            <div class="label">Sudah Divalidasi DPJP</div>
            <div class="val" style="color:var(--success);"><?php echo number_format($kpi['ppa_sudah']); ?> <span style="font-size:15px;">(<?php echo $pct_valid; ?>%)</span></div>
            <div class="sub">Tepat waktu &le; 24 jam: <strong><?php echo number_format($kpi['sla_ok']); ?></strong> (<?php echo $pct_sla; ?>%)<?php echo $kpi['ppa_revisi'] > 0 ? " &bull; Perlu Revisi: {$kpi['ppa_revisi']}" : ''; ?></div>
        </div>
        <div class="kpi-card">
            <div class="label">Belum Divalidasi DPJP</div>
            <div class="val" style="color:<?php echo $kpi['ppa_belum'] > 0 ? 'var(--danger)' : 'var(--success)'; ?>;"><?php echo number_format($kpi['ppa_belum']); ?></div>
            <div class="sub">Sudah melewati 24 jam: <strong style="color:var(--danger);"><?php echo number_format($kpi['belum_over24']); ?></strong> CPPT</div>
        </div>
    </div>

    <?php if ($tab === 'daftar'): ?>
        <!-- =============================================================== -->
        <!-- TAB 1: DAFTAR PASIEN & VALIDASI CPPT                            -->
        <!-- =============================================================== -->
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px;" class="no-print">
            <div style="font-size:13px;color:var(--muted);">
                Klik baris pasien untuk membuka/menutup detail CPPT/SOAPIE.
            </div>
            <div style="display:flex;gap:8px;">
                <button type="button" class="btn btn-outline btn-sm" onclick="toggleAll(true)"><i class="fas fa-angles-down"></i> Buka Semua</button>
                <button type="button" class="btn btn-outline btn-sm" onclick="toggleAll(false)"><i class="fas fa-angles-up"></i> Tutup Semua</button>
                <button type="button" class="btn btn-outline btn-sm" onclick="window.print()"><i class="fas fa-print"></i> Cetak</button>
            </div>
        </div>

        <?php if (empty($filtered_patients)): ?>
            <div class="patient-card" style="padding:40px;text-align:center;color:var(--muted);">
                <i class="fas fa-folder-open" style="font-size:36px;margin-bottom:10px;opacity:0.5;"></i>
                <div>Tidak ada data pasien / CPPT sesuai filter yang dipilih.</div>
            </div>
        <?php else: ?>
            <?php
            $idx = 0;
            foreach ($filtered_patients as $nr => $pt):
                $idx++;
                $st = $pt['stats'];
                $can_validate_patient = ($table_exists && $is_dokter && in_array($kd_dokter_login, $pt['dpjp_codes'], true));
                $dpjp_names = !empty($pt['dpjp_list']) ? implode(' / ', $pt['dpjp_list']) : '';
                $auto_open = ($idx <= 3); // Buka otomatis 3 pasien pertama
            ?>
            <div class="patient-card">
                <div class="patient-header" onclick="togglePatient('pt-<?php echo $idx; ?>')">
                    <div class="pt-title">
                        <div class="pt-name">
                            <i class="fas fa-chevron-right chev" id="chev-pt-<?php echo $idx; ?>" style="font-size:12px;transition:0.2s;<?php echo $auto_open ? 'transform:rotate(90deg);' : ''; ?>"></i>
                            <span><?php echo htmlspecialchars($pt['nm_pasien']); ?></span>
                            <span class="badge badge-muted">RM: <?php echo htmlspecialchars($pt['no_rkm_medis']); ?></span>
                            <span class="badge badge-info"><?php echo htmlspecialchars($pt['nm_bangsal']); ?> (<?php echo htmlspecialchars($pt['kd_kamar']); ?>)</span>
                            <?php if ($dpjp_names !== ''): ?>
                                <span class="badge badge-success"><i class="fas fa-user-md"></i> DPJP: <?php echo htmlspecialchars($dpjp_names); ?></span>
                            <?php else: ?>
                                <span class="badge badge-danger"><i class="fas fa-triangle-exclamation"></i> Belum ada DPJP di dpjp_ranap</span>
                            <?php endif; ?>
                        </div>
                        <div class="pt-meta">
                            <span><i class="fas fa-hashtag"></i> <?php echo htmlspecialchars($nr); ?></span>
                            <span><i class="fas fa-calendar-day"></i> Masuk: <?php echo htmlspecialchars($pt['tgl_masuk']); ?></span>
                            <span><i class="fas fa-shield-heart"></i> <?php echo htmlspecialchars($pt['png_jawab']); ?></span>
                            <span><i class="fas fa-file-medical"></i> Total CPPT: <strong><?php echo $st['total_cppt']; ?></strong> (PPA: <?php echo $st['ppa_total']; ?>, DPJP: <?php echo $st['dpjp_own']; ?>)</span>
                        </div>
                    </div>

                    <div class="pt-actions" onclick="event.stopPropagation();">
                        <?php if ($st['ppa_total'] === 0): ?>
                            <span class="badge badge-muted">Belum ada CPPT PPA</span>
                        <?php elseif ($st['ppa_belum'] === 0): ?>
                            <span class="badge badge-success"><i class="fas fa-check-double"></i> Lengkap (<?php echo $st['ppa_valid'] + $st['ppa_revisi']; ?>/<?php echo $st['ppa_total']; ?>)</span>
                        <?php else: ?>
                            <span class="badge badge-warn"><i class="fas fa-clock"></i> Belum Validasi: <?php echo $st['ppa_belum']; ?>/<?php echo $st['ppa_total']; ?></span>
                            <?php if ($st['belum_over24'] > 0): ?>
                                <span class="badge badge-danger"><i class="fas fa-exclamation-circle"></i> <?php echo $st['belum_over24']; ?> lewat 24 jam</span>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php if ($can_validate_patient && $st['ppa_belum'] > 0): ?>
                            <form method="POST" action="<?php echo htmlspecialchars($current_url); ?>" onsubmit="return confirm('Validasi seluruh <?php echo $st['ppa_belum']; ?> CPPT PPA yang belum divalidasi untuk pasien <?php echo htmlspecialchars(addslashes($pt['nm_pasien'])); ?>?');" style="display:inline;">
                                <input type="hidden" name="aksi" value="validasi_massal">
                                <input type="hidden" name="no_rawat" value="<?php echo htmlspecialchars($nr); ?>">
                                <button type="submit" class="btn btn-success btn-sm">
                                    <i class="fas fa-check-double"></i> Validasi Semua (<?php echo $st['ppa_belum']; ?>)
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="cppt-body <?php echo $auto_open ? 'open' : ''; ?>" id="pt-<?php echo $idx; ?>">
                    <?php if (empty($pt['cppts'])): ?>
                        <div style="padding:18px;color:var(--muted);text-align:center;">Belum ada catatan CPPT/SOAPIE pada periode ini.</div>
                    <?php else: ?>
                        <div style="overflow-x:auto;">
                            <table class="cppt-table">
                                <thead>
                                    <tr>
                                        <th style="width:170px;">Waktu &amp; PPA Penulis</th>
                                        <th>Isi CPPT / SOAPIE</th>
                                        <th style="width:270px;">Status Validasi DPJP</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($pt['cppts'] as $c): ?>
                                    <tr>
                                        <td>
                                            <div style="font-weight:700;color:var(--text);">
                                                <i class="far fa-calendar"></i> <?php echo htmlspecialchars($c['tgl_perawatan']); ?>
                                            </div>
                                            <div style="font-size:12px;color:var(--primary);font-weight:600;margin-bottom:6px;">
                                                <i class="far fa-clock"></i> <?php echo htmlspecialchars($c['jam_rawat']); ?>
                                            </div>
                                            <div style="font-weight:600;"><?php echo htmlspecialchars($c['nm_penulis']); ?></div>
                                            <div style="font-size:11px;color:var(--muted);"><?php echo htmlspecialchars($c['jbtn_penulis']); ?></div>
                                            <div style="font-size:11px;color:#94a3b8;">NIP: <?php echo htmlspecialchars($c['nip']); ?></div>
                                        </td>
                                        <td>
                                            <div class="soapie-grid">
                                                <?php if (trim($c['keluhan']) !== ''): ?>
                                                    <div class="soapie-row"><strong>S</strong><?php echo nl2br(htmlspecialchars($c['keluhan'])); ?></div>
                                                <?php endif; ?>
                                                <?php if (trim($c['pemeriksaan']) !== ''): ?>
                                                    <div class="soapie-row"><strong>O</strong><?php echo nl2br(htmlspecialchars($c['pemeriksaan'])); ?></div>
                                                <?php endif; ?>
                                                <div class="ttv-chips">
                                                    <?php if ($c['tensi'] !== ''): ?><span class="ttv-chip">TD: <?php echo htmlspecialchars($c['tensi']); ?></span><?php endif; ?>
                                                    <?php if ($c['nadi'] !== ''): ?><span class="ttv-chip">N: <?php echo htmlspecialchars($c['nadi']); ?></span><?php endif; ?>
                                                    <?php if ($c['respirasi'] !== ''): ?><span class="ttv-chip">RR: <?php echo htmlspecialchars($c['respirasi']); ?></span><?php endif; ?>
                                                    <?php if ($c['suhu_tubuh'] !== ''): ?><span class="ttv-chip">S: <?php echo htmlspecialchars($c['suhu_tubuh']); ?>°C</span><?php endif; ?>
                                                    <?php if ($c['spo2'] !== ''): ?><span class="ttv-chip">SpO2: <?php echo htmlspecialchars($c['spo2']); ?>%</span><?php endif; ?>
                                                    <?php if ($c['gcs'] !== ''): ?><span class="ttv-chip">GCS: <?php echo htmlspecialchars($c['gcs']); ?></span><?php endif; ?>
                                                    <?php if ($c['kesadaran'] !== ''): ?><span class="ttv-chip"><?php echo htmlspecialchars($c['kesadaran']); ?></span><?php endif; ?>
                                                </div>
                                                <?php if (trim($c['penilaian']) !== ''): ?>
                                                    <div class="soapie-row"><strong>A</strong><?php echo nl2br(htmlspecialchars($c['penilaian'])); ?></div>
                                                <?php endif; ?>
                                                <?php if (trim($c['rtl']) !== ''): ?>
                                                    <div class="soapie-row"><strong>P</strong><?php echo nl2br(htmlspecialchars($c['rtl'])); ?></div>
                                                <?php endif; ?>
                                                <?php if (trim($c['instruksi']) !== ''): ?>
                                                    <div class="soapie-row"><strong>I</strong><?php echo nl2br(htmlspecialchars($c['instruksi'])); ?></div>
                                                <?php endif; ?>
                                                <?php if (trim($c['evaluasi']) !== ''): ?>
                                                    <div class="soapie-row"><strong>E</strong><?php echo nl2br(htmlspecialchars($c['evaluasi'])); ?></div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ($c['is_own_dpjp']): ?>
                                                <div class="val-box own">
                                                    <span class="badge badge-info"><i class="fas fa-user-md"></i> Ditulis Sendiri oleh DPJP</span>
                                                    <div style="margin-top:6px;color:#1e40af;">Catatan ini dibuat langsung oleh DPJP pasien sehingga tidak memerlukan verifikasi ulang.</div>
                                                </div>
                                            <?php elseif ($c['is_validated']): ?>
                                                <?php $is_rev = ($c['status_validasi'] === 'Perlu Revisi'); ?>
                                                <div class="val-box <?php echo $is_rev ? 'revisi' : 'validated'; ?>">
                                                    <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap;">
                                                        <span class="badge <?php echo $is_rev ? 'badge-warn' : 'badge-success'; ?>">
                                                            <i class="fas <?php echo $is_rev ? 'fa-pen-to-square' : 'fa-circle-check'; ?>"></i>
                                                            <?php echo htmlspecialchars($c['status_validasi']); ?>
                                                        </span>
                                                        <?php if ($c['sla_status'] === 'ok'): ?>
                                                            <span class="badge badge-success" title="Divalidasi dalam 24 jam">&le; 24 jam (<?php echo formatDurasi($c['diff_hours']); ?>)</span>
                                                        <?php else: ?>
                                                            <span class="badge badge-warn" title="Melewati 24 jam">&gt; 24 jam (<?php echo formatDurasi($c['diff_hours']); ?>)</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div style="margin-top:7px;font-weight:700;color:#0f172a;">
                                                        <?php echo htmlspecialchars($c['val_nm_dokter'] ?: $c['val_kd_dokter']); ?>
                                                    </div>
                                                    <div style="color:var(--muted);margin-top:2px;">
                                                        <i class="far fa-clock"></i> <?php echo htmlspecialchars($c['tgl_validasi'] . ' ' . $c['jam_validasi']); ?>
                                                    </div>
                                                    <?php if (trim($c['catatan_validasi']) !== ''): ?>
                                                        <div class="val-note">
                                                            <i class="fas fa-comment-medical"></i> <?php echo nl2br(htmlspecialchars($c['catatan_validasi'])); ?>
                                                        </div>
                                                    <?php endif; ?>

                                                    <?php if ($can_validate_patient && $c['val_kd_dokter'] === $kd_dokter_login): ?>
                                                        <div style="margin-top:8px;display:flex;gap:6px;" class="no-print">
                                                            <button type="button" class="btn btn-outline btn-sm"
                                                                onclick='openModal(<?php echo json_encode([
                                                                    "no_rawat" => $nr,
                                                                    "tgl_perawatan" => $c["tgl_perawatan"],
                                                                    "jam_rawat" => $c["jam_rawat"],
                                                                    "nm_pasien" => $pt["nm_pasien"],
                                                                    "nm_penulis" => $c["nm_penulis"],
                                                                    "status" => $c["status_validasi"],
                                                                    "catatan" => $c["catatan_validasi"]
                                                                ], JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                                                <i class="fas fa-edit"></i> Ubah
                                                            </button>
                                                            <form method="POST" action="<?php echo htmlspecialchars($current_url); ?>" onsubmit="return confirm('Batalkan validasi CPPT ini?');" style="display:inline;">
                                                                <input type="hidden" name="aksi" value="batal_validasi">
                                                                <input type="hidden" name="no_rawat" value="<?php echo htmlspecialchars($nr); ?>">
                                                                <input type="hidden" name="tgl_perawatan" value="<?php echo htmlspecialchars($c['tgl_perawatan']); ?>">
                                                                <input type="hidden" name="jam_rawat" value="<?php echo htmlspecialchars($c['jam_rawat']); ?>">
                                                                <button type="submit" class="btn btn-danger-outline btn-sm"><i class="fas fa-times"></i> Batal</button>
                                                            </form>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            <?php else: ?>
                                                <div class="val-box <?php echo $c['sla_status'] === 'overdue' ? 'overdue' : ''; ?>">
                                                    <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap;">
                                                        <span class="badge <?php echo $c['sla_status'] === 'overdue' ? 'badge-danger' : 'badge-muted'; ?>">
                                                            <i class="fas fa-hourglass-half"></i> Belum Divalidasi
                                                        </span>
                                                        <?php if ($c['sla_status'] === 'overdue'): ?>
                                                            <span class="badge badge-danger">&gt; 24j (<?php echo formatDurasi($c['diff_hours']); ?>)</span>
                                                        <?php else: ?>
                                                            <span style="font-size:11px;color:var(--muted);"><?php echo formatDurasi($c['diff_hours']); ?> lalu</span>
                                                        <?php endif; ?>
                                                    </div>

                                                    <?php if ($can_validate_patient): ?>
                                                        <div style="margin-top:9px;display:flex;gap:6px;flex-wrap:wrap;" class="no-print">
                                                            <form method="POST" action="<?php echo htmlspecialchars($current_url); ?>" style="display:inline;">
                                                                <input type="hidden" name="aksi" value="validasi_satu">
                                                                <input type="hidden" name="no_rawat" value="<?php echo htmlspecialchars($nr); ?>">
                                                                <input type="hidden" name="tgl_perawatan" value="<?php echo htmlspecialchars($c['tgl_perawatan']); ?>">
                                                                <input type="hidden" name="jam_rawat" value="<?php echo htmlspecialchars($c['jam_rawat']); ?>">
                                                                <input type="hidden" name="status_validasi" value="Validasi">
                                                                <input type="hidden" name="catatan_validasi" value="">
                                                                <button type="submit" class="btn btn-success btn-sm">
                                                                    <i class="fas fa-check"></i> Validasi
                                                                </button>
                                                            </form>
                                                            <button type="button" class="btn btn-outline btn-sm"
                                                                onclick='openModal(<?php echo json_encode([
                                                                    "no_rawat" => $nr,
                                                                    "tgl_perawatan" => $c["tgl_perawatan"],
                                                                    "jam_rawat" => $c["jam_rawat"],
                                                                    "nm_pasien" => $pt["nm_pasien"],
                                                                    "nm_penulis" => $c["nm_penulis"],
                                                                    "status" => "Validasi",
                                                                    "catatan" => ""
                                                                ], JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                                                <i class="fas fa-comment-dots"></i> + Catatan / Revisi
                                                            </button>
                                                        </div>
                                                    <?php else: ?>
                                                        <div style="margin-top:6px;font-size:11px;color:var(--muted);">
                                                            Menunggu verifikasi DPJP<?php echo $dpjp_names !== '' ? ' (' . htmlspecialchars($dpjp_names) . ')' : ''; ?>.
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>

    <?php else: ?>
        <!-- =============================================================== -->
        <!-- TAB 2: REKAP AUDIT KEPATUHAN DPJP (KHUSUS SURVEYOR)             -->
        <!-- =============================================================== -->
        <div class="audit-card">
            <div class="audit-header">
                <div>
                    <strong style="font-size:15px;"><i class="fas fa-award" style="color:var(--primary);"></i> Rekap Kepatuhan Validasi CPPT per DPJP</strong>
                    <div style="font-size:12px;color:var(--muted);">
                        Cakupan: <?php echo $mode_cakupan === 'aktif' ? 'Pasien Rawat Inap Aktif' : "CPPT Periode $tgl_awal s/d $tgl_akhir"; ?>
                        &bull; Standar Akreditasi: Validasi DPJP &le; 24 jam
                    </div>
                </div>
                <div style="display:flex;gap:8px;" class="no-print">
                    <?php $qs_exp = http_build_query(array_merge($qs_params, ['export' => 'csv'])); ?>
                    <a href="validasi_cppt_dpjp.php?<?php echo htmlspecialchars($qs_exp); ?>" class="btn btn-success btn-sm"><i class="fas fa-file-excel"></i> Export CSV/Excel</a>
                    <button type="button" class="btn btn-outline btn-sm" onclick="window.print()"><i class="fas fa-print"></i> Cetak Laporan</button>
                </div>
            </div>
            <div style="overflow-x:auto;">
                <table class="cppt-table">
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Dokter Penanggung Jawab (DPJP)</th>
                            <th style="text-align:center;">Jml Pasien</th>
                            <th style="text-align:center;">Total CPPT PPA</th>
                            <th style="text-align:center;">Sudah Divalidasi</th>
                            <th style="text-align:center;">Belum Divalidasi</th>
                            <th style="text-align:center;">Tepat Waktu (&le;24j)</th>
                            <th style="text-align:center;">Lewat 24j (Belum)</th>
                            <th>% Kepatuhan Validasi</th>
                            <th style="text-align:center;">Aksi Telusur</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($audit_by_dpjp)): ?>
                            <tr><td colspan="10" style="text-align:center;color:var(--muted);padding:30px;">Tidak ada data untuk periode/filter ini.</td></tr>
                        <?php else: ?>
                            <?php $no = 0; foreach ($audit_by_dpjp as $row): $no++;
                                $pv = $row['ppa_total'] > 0 ? round(($row['ppa_sudah'] / $row['ppa_total']) * 100, 1) : 0;
                                $ps = $row['ppa_sudah'] > 0 ? round(($row['sla_ok'] / $row['ppa_sudah']) * 100, 1) : 0;
                                $bar_cls = $pv >= 80 ? '' : ($pv >= 50 ? 'med' : 'low');
                            ?>
                            <tr>
                                <td><?php echo $no; ?></td>
                                <td>
                                    <strong><?php echo htmlspecialchars($row['nm_dokter']); ?></strong>
                                    <?php if ($row['kd_dokter'] !== '_NONE_'): ?>
                                        <div style="font-size:11px;color:var(--muted);"><?php echo htmlspecialchars($row['kd_dokter']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:center;"><?php echo number_format($row['pasien']); ?></td>
                                <td style="text-align:center;font-weight:700;"><?php echo number_format($row['ppa_total']); ?></td>
                                <td style="text-align:center;color:var(--success);font-weight:700;">
                                    <?php echo number_format($row['ppa_sudah']); ?>
                                    <?php if ($row['ppa_revisi'] > 0): ?>
                                        <div style="font-size:11px;color:var(--warn);">(<?php echo $row['ppa_revisi']; ?> revisi)</div>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:center;color:<?php echo $row['ppa_belum'] > 0 ? 'var(--danger)' : 'var(--muted)'; ?>;font-weight:700;">
                                    <?php echo number_format($row['ppa_belum']); ?>
                                </td>
                                <td style="text-align:center;">
                                    <?php echo number_format($row['sla_ok']); ?>
                                    <div style="font-size:11px;color:var(--muted);">(<?php echo $ps; ?>%)</div>
                                </td>
                                <td style="text-align:center;">
                                    <?php if ($row['belum_over24'] > 0): ?>
                                        <span class="badge badge-danger"><?php echo $row['belum_over24']; ?></span>
                                    <?php else: ?>
                                        <span class="badge badge-success">0</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="progress-wrap"><div class="progress-bar <?php echo $bar_cls; ?>" style="width:<?php echo $pv; ?>%;"></div></div>
                                    <strong><?php echo $pv; ?>%</strong>
                                </td>
                                <td style="text-align:center;">
                                    <?php if ($row['kd_dokter'] !== '_NONE_'):
                                        $telusur_qs = http_build_query([
                                            'tab' => 'daftar',
                                            'cakupan' => $mode_cakupan,
                                            'tgl_awal' => $tgl_awal,
                                            'tgl_akhir' => $tgl_akhir,
                                            'dpjp' => $row['kd_dokter'],
                                            'bangsal' => $filter_bgs,
                                        ]);
                                    ?>
                                        <a href="validasi_cppt_dpjp.php?<?php echo htmlspecialchars($telusur_qs); ?>" class="btn btn-outline btn-sm">
                                            <i class="fas fa-magnifying-glass"></i> Telusur Pasien
                                        </a>
                                    <?php else: ?>
                                        <span style="font-size:11px;color:var(--muted);">-</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

</div>

<!-- Modal Validasi dengan Catatan / Revisi -->
<div class="modal-backdrop" id="valModal">
    <div class="modal">
        <div class="modal-head">
            <span><i class="fas fa-check-to-slot"></i> Validasi CPPT oleh DPJP</span>
            <button type="button" onclick="closeModal()" style="background:none;border:none;color:#fff;font-size:18px;cursor:pointer;">&times;</button>
        </div>
        <form method="POST" action="<?php echo htmlspecialchars($current_url); ?>">
            <div class="modal-body">
                <input type="hidden" name="aksi" value="validasi_satu">
                <input type="hidden" name="no_rawat" id="m_no_rawat">
                <input type="hidden" name="tgl_perawatan" id="m_tgl_perawatan">
                <input type="hidden" name="jam_rawat" id="m_jam_rawat">

                <div style="background:#f8fafc;border:1px solid var(--border);border-radius:8px;padding:10px 12px;margin-bottom:14px;font-size:12px;">
                    <div><strong>Pasien:</strong> <span id="m_nm_pasien"></span> (<span id="m_nr_disp"></span>)</div>
                    <div><strong>CPPT:</strong> <span id="m_waktu_disp"></span> &bull; Penulis: <span id="m_penulis_disp"></span></div>
                </div>

                <div class="fg" style="margin-bottom:12px;">
                    <label>Status Validasi</label>
                    <select name="status_validasi" id="m_status">
                        <option value="Validasi">Validasi (Setuju / Sesuai)</option>
                        <option value="Perlu Revisi">Perlu Revisi / Ada Koreksi DPJP</option>
                    </select>
                </div>

                <div class="fg">
                    <label>Catatan / Arahan DPJP (Opsional, maks. 500 karakter)</label>
                    <textarea name="catatan_validasi" id="m_catatan" rows="4" maxlength="500" placeholder="Tulis catatan klinis, koreksi, atau arahan untuk PPA bila diperlukan..."></textarea>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-outline" onclick="closeModal()">Batal</button>
                <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Simpan Validasi</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleDates() {
    var show = document.getElementById('cakupanSelect').value === 'periode';
    document.querySelectorAll('.date-field').forEach(function(el) {
        el.style.display = show ? '' : 'none';
    });
}
function togglePatient(id) {
    var body = document.getElementById(id);
    var chev = document.getElementById('chev-' + id);
    if (!body) return;
    body.classList.toggle('open');
    if (chev) chev.style.transform = body.classList.contains('open') ? 'rotate(90deg)' : '';
}
function toggleAll(open) {
    document.querySelectorAll('.cppt-body').forEach(function(el) {
        el.classList.toggle('open', open);
    });
    document.querySelectorAll('.chev').forEach(function(el) {
        el.style.transform = open ? 'rotate(90deg)' : '';
    });
}
function openModal(data) {
    document.getElementById('m_no_rawat').value = data.no_rawat;
    document.getElementById('m_tgl_perawatan').value = data.tgl_perawatan;
    document.getElementById('m_jam_rawat').value = data.jam_rawat;
    document.getElementById('m_nm_pasien').textContent = data.nm_pasien;
    document.getElementById('m_nr_disp').textContent = data.no_rawat;
    document.getElementById('m_waktu_disp').textContent = data.tgl_perawatan + ' ' + data.jam_rawat;
    document.getElementById('m_penulis_disp').textContent = data.nm_penulis;
    document.getElementById('m_status').value = data.status || 'Validasi';
    document.getElementById('m_catatan').value = data.catatan || '';
    document.getElementById('valModal').classList.add('show');
}
function closeModal() {
    document.getElementById('valModal').classList.remove('show');
}
function copyDDL() {
    var txt = document.getElementById('ddlCode').innerText;
    navigator.clipboard.writeText(txt).then(function() {
        alert('SQL berhasil disalin! Silakan jalankan di phpMyAdmin pada database sik.');
    });
}
</script>
</body>
</html>
