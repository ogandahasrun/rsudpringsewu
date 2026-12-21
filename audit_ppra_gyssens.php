<?php
require_once 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// =========================================================================
// HELPER: HITUNG KATEGORI GYSSENS DETERMINISTIK (SESUAI ALUR PERMENKES 8/2015)
// =========================================================================
function evaluateGyssens(array $q): array {
    $q6  = ($q['q6_data_lengkap'] === 'Tidak') ? 'Tidak' : 'Ya';
    if ($q6 === 'Tidak') {
        return ['utama' => 'VI', 'semua' => 'VI', 'kesimpulan' => 'Data Tidak Lengkap'];
    }
    $q5 = ($q['q5_ada_indikasi'] === 'Tidak') ? 'Tidak' : 'Ya';
    if ($q5 === 'Tidak') {
        return ['utama' => 'V', 'semua' => 'V', 'kesimpulan' => 'Tidak Rasional'];
    }

    // Urutan prioritas temuan penyimpangan dari simpul tertinggi (IV -> III -> II -> I)
    $found = [];
    if (($q['q4a_lebih_efektif'] ?? 'Tidak') === 'Ya')   $found[] = 'IVa';
    if (($q['q4b_lebih_aman'] ?? 'Tidak') === 'Ya')      $found[] = 'IVb';
    if (($q['q4c_lebih_murah'] ?? 'Tidak') === 'Ya')     $found[] = 'IVc';
    if (($q['q4d_spektrum_sempit'] ?? 'Tidak') === 'Ya') $found[] = 'IVd';

    $q3 = $q['q3_durasi'] ?? 'Tepat';
    if ($q3 === 'Terlalu Lama')    $found[] = 'IIIa';
    if ($q3 === 'Terlalu Singkat') $found[] = 'IIIb';

    if (($q['q2a_dosis_tepat'] ?? 'Ya') === 'Tidak')    $found[] = 'IIa';
    if (($q['q2b_interval_tepat'] ?? 'Ya') === 'Tidak') $found[] = 'IIb';
    if (($q['q2c_rute_tepat'] ?? 'Ya') === 'Tidak')     $found[] = 'IIc';

    if (($q['q1_timing_tepat'] ?? 'Ya') === 'Tidak')    $found[] = 'I';

    if (empty($found)) {
        return ['utama' => '0', 'semua' => '0', 'kesimpulan' => 'Rasional'];
    }
    return [
        'utama'      => $found[0],
        'semua'      => implode(', ', $found),
        'kesimpulan' => 'Tidak Rasional',
    ];
}

// =========================================================================
// PROSES POST: SIMPAN / HAPUS AUDIT GYSSENS
// =========================================================================
$flash = '';
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_audit') {
        $no_rawat     = trim($_POST['no_rawat'] ?? '');
        $no_rkm_medis = trim($_POST['no_rkm_medis'] ?? '');
        $kode_atc     = trim($_POST['kode_atc'] ?? '');
        $rute         = (($_POST['rute'] ?? 'O') === 'P') ? 'P' : 'O';
        $kd_bangsal   = trim($_POST['kd_bangsal'] ?? '') ?: null;
        $kd_sps       = trim($_POST['kd_sps'] ?? '') ?: null;
        $kd_dokter    = trim($_POST['kd_dokter_dpjp'] ?? '') ?: null;
        $tgl_mulai    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['tgl_mulai_ab'] ?? '') ? $_POST['tgl_mulai_ab'] : null;
        $tgl_selesai  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['tgl_selesai_ab'] ?? '') ? $_POST['tgl_selesai_ab'] : null;
        $lama_hari    = (int)($_POST['lama_hari_ab'] ?? 0);
        $total_gram   = (float)($_POST['total_gram'] ?? 0);
        $total_ddd    = (float)($_POST['total_ddd'] ?? 0);

        $jenis_terapi = in_array($_POST['jenis_terapi'] ?? '', ['Empiris','Definitif','Profilaksis','Lainnya'], true) ? $_POST['jenis_terapi'] : 'Empiris';
        $diagnosa     = mb_substr(trim($_POST['diagnosa_utama'] ?? ''), 0, 255);
        $rekomendasi  = in_array($_POST['rekomendasi_ppra'] ?? '', ['Pertahankan','De-eskalasi','IV-to-Oral Switch','Sesuaikan Dosis/Interval','Stop Antibiotik','Lengkapi Rekam Medis','Lainnya'], true) ? $_POST['rekomendasi_ppra'] : 'Pertahankan';
        $catatan      = trim($_POST['catatan_klinis'] ?? '');
        $reviewer     = mb_substr(trim($_POST['nama_reviewer'] ?? ''), 0, 100);

        $q6  = (($_POST['q6_data_lengkap'] ?? 'Ya') === 'Tidak') ? 'Tidak' : 'Ya';
        $q5  = ($q6 === 'Tidak') ? null : ((($_POST['q5_ada_indikasi'] ?? 'Ya') === 'Tidak') ? 'Tidak' : 'Ya');
        $runLower = ($q6 === 'Ya' && $q5 === 'Ya');
        $q4a = $runLower ? ((($_POST['q4a_lebih_efektif'] ?? 'Tidak') === 'Ya') ? 'Ya' : 'Tidak') : null;
        $q4b = $runLower ? ((($_POST['q4b_lebih_aman'] ?? 'Tidak') === 'Ya') ? 'Ya' : 'Tidak') : null;
        $q4c = $runLower ? ((($_POST['q4c_lebih_murah'] ?? 'Tidak') === 'Ya') ? 'Ya' : 'Tidak') : null;
        $q4d = $runLower ? ((($_POST['q4d_spektrum_sempit'] ?? 'Tidak') === 'Ya') ? 'Ya' : 'Tidak') : null;
        $q3  = $runLower ? (in_array($_POST['q3_durasi'] ?? '', ['Tepat','Terlalu Lama','Terlalu Singkat'], true) ? $_POST['q3_durasi'] : 'Tepat') : null;
        $q2a = $runLower ? ((($_POST['q2a_dosis_tepat'] ?? 'Ya') === 'Tidak') ? 'Tidak' : 'Ya') : null;
        $q2b = $runLower ? ((($_POST['q2b_interval_tepat'] ?? 'Ya') === 'Tidak') ? 'Tidak' : 'Ya') : null;
        $q2c = $runLower ? ((($_POST['q2c_rute_tepat'] ?? 'Ya') === 'Tidak') ? 'Tidak' : 'Ya') : null;
        $q1  = $runLower ? ((($_POST['q1_timing_tepat'] ?? 'Ya') === 'Tidak') ? 'Tidak' : 'Ya') : null;

        $eval = evaluateGyssens([
            'q6_data_lengkap'     => $q6,
            'q5_ada_indikasi'     => $q5,
            'q4a_lebih_efektif'   => $q4a,
            'q4b_lebih_aman'      => $q4b,
            'q4c_lebih_murah'     => $q4c,
            'q4d_spektrum_sempit' => $q4d,
            'q3_durasi'           => $q3,
            'q2a_dosis_tepat'     => $q2a,
            'q2b_interval_tepat'  => $q2b,
            'q2c_rute_tepat'      => $q2c,
            'q1_timing_tepat'     => $q1,
        ]);

        if ($no_rawat === '' || $kode_atc === '' || $reviewer === '') {
            $flash = 'No. Rawat, Kode ATC, dan Nama Reviewer wajib diisi.';
            $flashType = 'danger';
        } else {
            $sqlSave = "INSERT INTO ppra_audit_gyssens (
                            no_rawat, no_rkm_medis, kode_atc, rute, kd_bangsal, kd_sps, kd_dokter_dpjp,
                            tgl_mulai_ab, tgl_selesai_ab, lama_hari_ab, total_gram, total_ddd,
                            jenis_terapi, diagnosa_utama,
                            q6_data_lengkap, q5_ada_indikasi, q4a_lebih_efektif, q4b_lebih_aman, q4c_lebih_murah, q4d_spektrum_sempit,
                            q3_durasi, q2a_dosis_tepat, q2b_interval_tepat, q2c_rute_tepat, q1_timing_tepat,
                            kategori_utama, kategori_semua, kesimpulan, rekomendasi_ppra, catatan_klinis, nama_reviewer
                        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                        ON DUPLICATE KEY UPDATE
                            kd_bangsal = VALUES(kd_bangsal), kd_sps = VALUES(kd_sps), kd_dokter_dpjp = VALUES(kd_dokter_dpjp),
                            tgl_mulai_ab = VALUES(tgl_mulai_ab), tgl_selesai_ab = VALUES(tgl_selesai_ab),
                            lama_hari_ab = VALUES(lama_hari_ab), total_gram = VALUES(total_gram), total_ddd = VALUES(total_ddd),
                            jenis_terapi = VALUES(jenis_terapi), diagnosa_utama = VALUES(diagnosa_utama),
                            q6_data_lengkap = VALUES(q6_data_lengkap), q5_ada_indikasi = VALUES(q5_ada_indikasi),
                            q4a_lebih_efektif = VALUES(q4a_lebih_efektif), q4b_lebih_aman = VALUES(q4b_lebih_aman),
                            q4c_lebih_murah = VALUES(q4c_lebih_murah), q4d_spektrum_sempit = VALUES(q4d_spektrum_sempit),
                            q3_durasi = VALUES(q3_durasi), q2a_dosis_tepat = VALUES(q2a_dosis_tepat),
                            q2b_interval_tepat = VALUES(q2b_interval_tepat), q2c_rute_tepat = VALUES(q2c_rute_tepat),
                            q1_timing_tepat = VALUES(q1_timing_tepat),
                            kategori_utama = VALUES(kategori_utama), kategori_semua = VALUES(kategori_semua),
                            kesimpulan = VALUES(kesimpulan), rekomendasi_ppra = VALUES(rekomendasi_ppra),
                            catatan_klinis = VALUES(catatan_klinis), nama_reviewer = VALUES(nama_reviewer)";
            $stmt = mysqli_prepare($koneksi, $sqlSave);
            mysqli_stmt_bind_param(
                $stmt,
                'sssssssssiddsssssssssssssssssss',
                $no_rawat, $no_rkm_medis, $kode_atc, $rute, $kd_bangsal, $kd_sps, $kd_dokter,
                $tgl_mulai, $tgl_selesai, $lama_hari, $total_gram, $total_ddd,
                $jenis_terapi, $diagnosa,
                $q6, $q5, $q4a, $q4b, $q4c, $q4d,
                $q3, $q2a, $q2b, $q2c, $q1,
                $eval['utama'], $eval['semua'], $eval['kesimpulan'], $rekomendasi, $catatan, $reviewer
            );
            if (mysqli_stmt_execute($stmt)) {
                $flash = "Audit Gyssens untuk <b>" . htmlspecialchars($no_rawat) . "</b> ($kode_atc / $rute) berhasil disimpan — Hasil: <b>Kategori {$eval['semua']} ({$eval['kesimpulan']})</b>.";
            } else {
                $flash = "Gagal menyimpan audit: " . htmlspecialchars(mysqli_error($koneksi));
                $flashType = 'danger';
            }
        }
    } elseif ($action === 'delete_audit') {
        $id_audit = (int)($_POST['id_audit'] ?? 0);
        if ($id_audit > 0) {
            $stmt = mysqli_prepare($koneksi, "DELETE FROM ppra_audit_gyssens WHERE id_audit = ?");
            mysqli_stmt_bind_param($stmt, 'i', $id_audit);
            mysqli_stmt_execute($stmt);
            $flash = "Data audit Gyssens #$id_audit berhasil dihapus.";
        }
    }
}

// =========================================================================
// PARAMETER FILTER ANTREAN & KASUS TERPILIH
// =========================================================================
$start      = isset($_GET['start']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['start']) ? $_GET['start'] : date('Y-m-01');
$end        = isset($_GET['end'])   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['end'])   ? $_GET['end']   : date('Y-m-d');
$kd_bangsal = trim($_GET['kd_bangsal'] ?? '');
$kd_sps     = trim($_GET['kd_sps'] ?? '');
$f_atc      = trim($_GET['f_atc'] ?? '');
$f_aware    = trim($_GET['f_aware'] ?? '');
$f_status   = $_GET['f_status'] ?? 'belum'; // belum | sudah | semua
$q_search   = trim($_GET['q'] ?? '');

$sel_rawat  = trim($_GET['no_rawat'] ?? ($_POST['no_rawat'] ?? ''));
$sel_atc    = trim($_GET['atc']      ?? ($_POST['kode_atc'] ?? ''));
$sel_rute   = trim($_GET['rute']     ?? ($_POST['rute'] ?? ''));

// Referensi Dropdown
$bangsalList = [];
$rBg = mysqli_query($koneksi, "SELECT DISTINCT b.kd_bangsal, b.nm_bangsal FROM bangsal b INNER JOIN kamar k ON b.kd_bangsal = k.kd_bangsal WHERE b.status='1' ORDER BY b.nm_bangsal");
while ($r = mysqli_fetch_assoc($rBg)) { $bangsalList[] = $r; }

$spsList = [];
$rSp = mysqli_query($koneksi, "SELECT kd_sps, nm_sps FROM spesialis WHERE kd_sps <> '-' ORDER BY nm_sps");
while ($r = mysqli_fetch_assoc($rSp)) { $spsList[] = $r; }

$atcList = [];
$rAtc = mysqli_query($koneksi, "SELECT kode_atc, rute, nama_generik, kategori_aware FROM ppra_master_atc_ddd ORDER BY nama_generik, rute");
while ($r = mysqli_fetch_assoc($rAtc)) { $atcList[] = $r; }

// Daftar saran reviewer (dokter & petugas)
$reviewerSuggest = [];
$rRev = mysqli_query($koneksi, "SELECT nm_dokter AS nama FROM dokter WHERE status='1' UNION SELECT nama FROM petugas WHERE status='1' ORDER BY nama LIMIT 300");
if ($rRev) { while ($r = mysqli_fetch_assoc($rRev)) { $reviewerSuggest[] = $r['nama']; } }

// =========================================================================
// LOAD DATA KASUS TERPILIH (JIKA SEDANG MEMBUKA SPLIT-SCREEN EVALUASI)
// =========================================================================
$case = null;
$existingAudit = null;
$diagnosaList = [];
$allAbPatient = [];
$dailyAbLogs = [];
$operasiList = [];
$labList = [];
$cpptList = [];
$resumeData = null;

if ($sel_rawat !== '' && $sel_atc !== '' && in_array($sel_rute, ['O', 'P'], true)) {
    // 1. Identitas Pasien & Ringkasan Episode Antibiotik yang Diaudit
    $sqlCase = "SELECT
                    dpo.no_rawat,
                    rp.no_rkm_medis,
                    ps.nm_pasien,
                    ps.jk,
                    ps.umur,
                    ps.tgl_lahir,
                    m.kode_atc,
                    m.rute,
                    a.nama_generik,
                    a.nilai_ddd,
                    a.kategori_aware,
                    MIN(dpo.tgl_perawatan) AS tgl_mulai_ab,
                    MAX(dpo.tgl_perawatan) AS tgl_selesai_ab,
                    COUNT(DISTINCT dpo.tgl_perawatan) AS lama_hari_ab,
                    ROUND(SUM(dpo.jml * m.gram_per_satuan), 4) AS total_gram,
                    ROUND(SUM(dpo.jml * m.gram_per_satuan) / a.nilai_ddd, 2) AS total_ddd,
                    (SELECT km2.kd_bangsal FROM kamar_inap ki2 INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar WHERE ki2.no_rawat = dpo.no_rawat ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) AS kd_bangsal,
                    (SELECT bg2.nm_bangsal FROM kamar_inap ki2 INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar INNER JOIN bangsal bg2 ON km2.kd_bangsal = bg2.kd_bangsal WHERE ki2.no_rawat = dpo.no_rawat ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) AS nm_bangsal,
                    (SELECT MIN(ki3.tgl_masuk) FROM kamar_inap ki3 WHERE ki3.no_rawat = dpo.no_rawat) AS tgl_masuk_rs,
                    (SELECT MAX(ki3.tgl_keluar) FROM kamar_inap ki3 WHERE ki3.no_rawat = dpo.no_rawat) AS tgl_keluar_rs,
                    (SELECT SUM(ki3.lama) FROM kamar_inap ki3 WHERE ki3.no_rawat = dpo.no_rawat) AS lama_inap_rs,
                    COALESCE((SELECT dr.kd_dokter FROM dpjp_ranap dr WHERE dr.no_rawat = dpo.no_rawat ORDER BY dr.kd_dokter ASC LIMIT 1), rp.kd_dokter) AS kd_dokter_dpjp
                FROM detail_pemberian_obat dpo
                INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
                INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
                INNER JOIN reg_periksa rp ON dpo.no_rawat = rp.no_rawat
                INNER JOIN pasien ps ON rp.no_rkm_medis = ps.no_rkm_medis
                WHERE dpo.no_rawat = ? AND m.kode_atc = ? AND m.rute = ? AND dpo.status = 'Ranap'
                GROUP BY dpo.no_rawat, rp.no_rkm_medis, ps.nm_pasien, ps.jk, ps.umur, ps.tgl_lahir, m.kode_atc, m.rute, a.nama_generik, a.nilai_ddd, a.kategori_aware, rp.kd_dokter";
    $stC = mysqli_prepare($koneksi, $sqlCase);
    mysqli_stmt_bind_param($stC, 'sss', $sel_rawat, $sel_atc, $sel_rute);
    mysqli_stmt_execute($stC);
    $case = mysqli_fetch_assoc(mysqli_stmt_get_result($stC));

    if ($case) {
        // Dokter & Spesialis DPJP
        $stDk = mysqli_prepare($koneksi, "SELECT d.nm_dokter, d.kd_sps, COALESCE(s.nm_sps, '-') AS nm_sps FROM dokter d LEFT JOIN spesialis s ON d.kd_sps = s.kd_sps WHERE d.kd_dokter = ?");
        mysqli_stmt_bind_param($stDk, 's', $case['kd_dokter_dpjp']);
        mysqli_stmt_execute($stDk);
        $dkRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stDk));
        $case['nm_dokter'] = $dkRow['nm_dokter'] ?? '-';
        $case['kd_sps']    = $dkRow['kd_sps'] ?? '';
        $case['nm_sps']    = $dkRow['nm_sps'] ?? '-';

        // Cek audit eksisting
        $stEx = mysqli_prepare($koneksi, "SELECT * FROM ppra_audit_gyssens WHERE no_rawat = ? AND kode_atc = ? AND rute = ?");
        mysqli_stmt_bind_param($stEx, 'sss', $sel_rawat, $sel_atc, $sel_rute);
        mysqli_stmt_execute($stEx);
        $existingAudit = mysqli_fetch_assoc(mysqli_stmt_get_result($stEx));

        // 2. Diagnosa ICD-10
        $stDx = mysqli_prepare($koneksi, "SELECT dp.kd_penyakit, p.nm_penyakit, dp.prioritas, dp.status
                                          FROM diagnosa_pasien dp
                                          INNER JOIN penyakit p ON dp.kd_penyakit = p.kd_penyakit
                                          WHERE dp.no_rawat = ?
                                          ORDER BY dp.status DESC, dp.prioritas ASC");
        mysqli_stmt_bind_param($stDx, 's', $sel_rawat);
        mysqli_stmt_execute($stDx);
        $resDx = mysqli_stmt_get_result($stDx);
        while ($r = mysqli_fetch_assoc($resDx)) { $diagnosaList[] = $r; }

        // 3. Semua Antibiotik Sistemik pada Episode Pasien Ini
        $stAllAb = mysqli_prepare($koneksi, "SELECT m.kode_atc, m.rute, a.nama_generik, a.kategori_aware,
                                                    MIN(dpo.tgl_perawatan) AS tgl_mulai, MAX(dpo.tgl_perawatan) AS tgl_selesai,
                                                    COUNT(DISTINCT dpo.tgl_perawatan) AS hari_ab,
                                                    ROUND(SUM(dpo.jml * m.gram_per_satuan), 3) AS total_gram,
                                                    ROUND(SUM(dpo.jml * m.gram_per_satuan) / a.nilai_ddd, 2) AS total_ddd,
                                                    (SELECT g.kategori_utama FROM ppra_audit_gyssens g WHERE g.no_rawat = dpo.no_rawat AND g.kode_atc = m.kode_atc AND g.rute = m.rute LIMIT 1) AS audit_kat
                                             FROM detail_pemberian_obat dpo
                                             INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
                                             INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
                                             WHERE dpo.no_rawat = ? AND dpo.status = 'Ranap'
                                             GROUP BY m.kode_atc, m.rute, a.nama_generik, a.kategori_aware, a.nilai_ddd
                                             ORDER BY tgl_mulai ASC");
        mysqli_stmt_bind_param($stAllAb, 's', $sel_rawat);
        mysqli_stmt_execute($stAllAb);
        $resAllAb = mysqli_stmt_get_result($stAllAb);
        while ($r = mysqli_fetch_assoc($resAllAb)) { $allAbPatient[] = $r; }

        // 4. Rincian Harian Pemberian Antibiotik Terpilih + Aturan Pakai
        $stLog = mysqli_prepare($koneksi, "SELECT dpo.tgl_perawatan, dpo.jam, b.nama_brng, dpo.jml, b.kode_sat,
                                                  ROUND(dpo.jml * m.gram_per_satuan, 3) AS gram,
                                                  (SELECT ap.aturan FROM aturan_pakai ap WHERE ap.no_rawat = dpo.no_rawat AND ap.kode_brng = dpo.kode_brng ORDER BY ap.tgl_perawatan DESC, ap.jam DESC LIMIT 1) AS aturan
                                           FROM detail_pemberian_obat dpo
                                           INNER JOIN databarang b ON dpo.kode_brng = b.kode_brng
                                           INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
                                           WHERE dpo.no_rawat = ? AND m.kode_atc = ? AND m.rute = ? AND dpo.status = 'Ranap'
                                           ORDER BY dpo.tgl_perawatan ASC, dpo.jam ASC");
        mysqli_stmt_bind_param($stLog, 'sss', $sel_rawat, $sel_atc, $sel_rute);
        mysqli_stmt_execute($stLog);
        $resLog = mysqli_stmt_get_result($stLog);
        while ($r = mysqli_fetch_assoc($resLog)) { $dailyAbLogs[] = $r; }

        // 5. Data Operasi
        $stOp = mysqli_prepare($koneksi, "SELECT o.tgl_operasi, o.kategori, o.jenis_anasthesi, COALESCE(po.nm_perawatan, o.kode_paket) AS nm_operasi
                                          FROM operasi o
                                          LEFT JOIN paket_operasi po ON o.kode_paket = po.kode_paket
                                          WHERE o.no_rawat = ?
                                          ORDER BY o.tgl_operasi ASC");
        mysqli_stmt_bind_param($stOp, 's', $sel_rawat);
        mysqli_stmt_execute($stOp);
        $resOp = mysqli_stmt_get_result($stOp);
        while ($r = mysqli_fetch_assoc($resOp)) { $operasiList[] = $r; }

        // 6. Hasil Lab & Kultur
        $stLab = mysqli_prepare($koneksi, "SELECT dpl.tgl_periksa, dpl.jam, tl.Pemeriksaan, dpl.nilai, tl.satuan, dpl.nilai_rujukan, dpl.keterangan
                                           FROM detail_periksa_lab dpl
                                           INNER JOIN template_laboratorium tl ON dpl.id_template = tl.id_template
                                           WHERE dpl.no_rawat = ? AND dpl.nilai <> ''
                                           ORDER BY dpl.tgl_periksa DESC, dpl.jam DESC, tl.urut ASC
                                           LIMIT 120");
        mysqli_stmt_bind_param($stLab, 's', $sel_rawat);
        mysqli_stmt_execute($stLab);
        $resLab = mysqli_stmt_get_result($stLab);
        while ($r = mysqli_fetch_assoc($resLab)) { $labList[] = $r; }

        // 7. CPPT Ranap (20 terbaru)
        $stCppt = mysqli_prepare($koneksi, "SELECT tgl_perawatan, jam_rawat, suhu_tubuh, tensi, nadi, respirasi, spo2, keluhan, pemeriksaan, penilaian, rtl, instruksi
                                            FROM pemeriksaan_ranap
                                            WHERE no_rawat = ?
                                            ORDER BY tgl_perawatan DESC, jam_rawat DESC
                                            LIMIT 20");
        mysqli_stmt_bind_param($stCppt, 's', $sel_rawat);
        mysqli_stmt_execute($stCppt);
        $resCppt = mysqli_stmt_get_result($stCppt);
        while ($r = mysqli_fetch_assoc($resCppt)) { $cpptList[] = $r; }

        // 8. Resume Medis Ranap
        $stRes = mysqli_prepare($koneksi, "SELECT diagnosa_awal, keluhan_utama, pemeriksaan_fisik, jalannya_penyakit, hasil_laborat, tindakan_dan_operasi, obat_di_rs, diagnosa_utama, kd_diagnosa_utama, diagnosa_sekunder, obat_pulang
                                           FROM resume_pasien_ranap WHERE no_rawat = ? LIMIT 1");
        mysqli_stmt_bind_param($stRes, 's', $sel_rawat);
        mysqli_stmt_execute($stRes);
        $resumeData = mysqli_fetch_assoc(mysqli_stmt_get_result($stRes));
    }
}

// =========================================================================
// DAFTAR ANTREAN KASUS UNTUK DIAUDIT
// =========================================================================
$sqlQueue = "SELECT
                dpo.no_rawat,
                rp.no_rkm_medis,
                ps.nm_pasien,
                m.kode_atc,
                m.rute,
                a.nama_generik,
                a.kategori_aware,
                MIN(dpo.tgl_perawatan) AS tgl_mulai,
                MAX(dpo.tgl_perawatan) AS tgl_selesai,
                COUNT(DISTINCT dpo.tgl_perawatan) AS hari_ab,
                ROUND(SUM(dpo.jml * m.gram_per_satuan) / a.nilai_ddd, 2) AS total_ddd,
                COALESCE(bg.nm_bangsal, '-') AS nm_bangsal,
                COALESCE(sp.nm_sps, '-') AS nm_sps,
                g.id_audit,
                g.kategori_utama,
                g.kategori_semua,
                g.kesimpulan,
                g.nama_reviewer
             FROM detail_pemberian_obat dpo
             INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
             INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
             INNER JOIN reg_periksa rp ON dpo.no_rawat = rp.no_rawat
             INNER JOIN pasien ps ON rp.no_rkm_medis = ps.no_rkm_medis
             LEFT JOIN (
                SELECT ki2.no_rawat, km.kd_bangsal
                FROM kamar_inap ki2
                INNER JOIN kamar km ON ki2.kd_kamar = km.kd_kamar
                INNER JOIN (
                    SELECT no_rawat, MAX(CONCAT(tgl_masuk, ' ', jam_masuk)) AS max_ts
                    FROM kamar_inap GROUP BY no_rawat
                ) mx ON ki2.no_rawat = mx.no_rawat AND CONCAT(ki2.tgl_masuk, ' ', ki2.jam_masuk) = mx.max_ts
                GROUP BY ki2.no_rawat
             ) lb ON dpo.no_rawat = lb.no_rawat
             LEFT JOIN bangsal bg ON lb.kd_bangsal = bg.kd_bangsal
             LEFT JOIN (SELECT no_rawat, MIN(kd_dokter) AS kd_dokter FROM dpjp_ranap GROUP BY no_rawat) dp ON dpo.no_rawat = dp.no_rawat
             LEFT JOIN dokter dk ON COALESCE(dp.kd_dokter, rp.kd_dokter) = dk.kd_dokter
             LEFT JOIN spesialis sp ON dk.kd_sps = sp.kd_sps
             LEFT JOIN ppra_audit_gyssens g ON dpo.no_rawat = g.no_rawat AND m.kode_atc = g.kode_atc AND m.rute = g.rute
             WHERE dpo.status = 'Ranap'
               AND dpo.tgl_perawatan BETWEEN ? AND ?";
$qTypes = 'ss';
$qParams = [$start, $end];

if ($kd_bangsal !== '') { $sqlQueue .= " AND lb.kd_bangsal = ?";       $qTypes .= 's'; $qParams[] = $kd_bangsal; }
if ($kd_sps !== '')     { $sqlQueue .= " AND dk.kd_sps = ?";           $qTypes .= 's'; $qParams[] = $kd_sps; }
if ($f_aware !== '')    { $sqlQueue .= " AND a.kategori_aware = ?";    $qTypes .= 's'; $qParams[] = $f_aware; }
if ($f_atc !== '') {
    $ap = explode('|', $f_atc);
    if (count($ap) === 2) {
        $sqlQueue .= " AND m.kode_atc = ? AND m.rute = ?";
        $qTypes .= 'ss';
        $qParams[] = $ap[0];
        $qParams[] = $ap[1];
    }
}
if ($f_status === 'belum') { $sqlQueue .= " AND g.id_audit IS NULL"; }
elseif ($f_status === 'sudah') { $sqlQueue .= " AND g.id_audit IS NOT NULL"; }

if ($q_search !== '') {
    $like = '%' . $q_search . '%';
    $sqlQueue .= " AND (dpo.no_rawat LIKE ? OR rp.no_rkm_medis LIKE ? OR ps.nm_pasien LIKE ?)";
    $qTypes .= 'sss';
    $qParams[] = $like; $qParams[] = $like; $qParams[] = $like;
}

$sqlQueue .= " GROUP BY dpo.no_rawat, rp.no_rkm_medis, ps.nm_pasien, m.kode_atc, m.rute, a.nama_generik, a.kategori_aware, a.nilai_ddd, bg.nm_bangsal, sp.nm_sps, g.id_audit, g.kategori_utama, g.kategori_semua, g.kesimpulan, g.nama_reviewer
               ORDER BY total_ddd DESC LIMIT 120";
$stQ = mysqli_prepare($koneksi, $sqlQueue);
mysqli_stmt_bind_param($stQ, $qTypes, ...$qParams);
mysqli_stmt_execute($stQ);
$resQ = mysqli_stmt_get_result($stQ);
$queueList = [];
while ($r = mysqli_fetch_assoc($resQ)) { $queueList[] = $r; }

// Prefill nilai form audit
$defDiagnosa = $existingAudit['diagnosa_utama'] ?? '';
if ($defDiagnosa === '' && !empty($diagnosaList)) {
    $defDiagnosa = $diagnosaList[0]['kd_penyakit'] . ' - ' . $diagnosaList[0]['nm_penyakit'];
} elseif ($defDiagnosa === '' && !empty($resumeData['diagnosa_utama'])) {
    $defDiagnosa = $resumeData['diagnosa_utama'];
}

$baseQs = http_build_query([
    'start' => $start, 'end' => $end, 'kd_bangsal' => $kd_bangsal, 'kd_sps' => $kd_sps,
    'f_atc' => $f_atc, 'f_aware' => $f_aware, 'f_status' => $f_status, 'q' => $q_search
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Workspace Audit Gyssens (PPRA) | RSUD Pringsewu</title>
    <style>
        :root {
            --primary: #0d6efd; --primary-dark: #0a58ca; --navy: #1a3b5d;
            --success: #198754; --warning: #fd7e14; --danger: #dc3545;
            --border: #dee2e6; --bg: #f4f6f9;
        }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', Arial, sans-serif; margin: 0; padding: 18px 24px; color: #212529; background: var(--bg); }
        .container { max-width: 1460px; margin: 0 auto; }

        .header {
            background: #fff; border: 1px solid var(--border); border-radius: 8px;
            padding: 16px 22px; margin-bottom: 14px;
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;
        }
        .header h1 { margin: 0 0 3px 0; font-size: 20px; color: var(--navy); }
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

        .alert { padding: 12px 16px; border-radius: 6px; margin-bottom: 14px; font-size: 13.5px; }
        .alert-success { background: #d1e7dd; border: 1px solid #badbcc; color: #0f5132; }
        .alert-danger  { background: #f8d7da; border: 1px solid #f5c2c7; color: #842029; }

        .card { background: #fff; border: 1px solid var(--border); border-radius: 8px; padding: 16px 20px; margin-bottom: 16px; }
        .card h2 { margin: 0 0 10px 0; font-size: 16px; color: var(--navy); }

        .filter-form { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; }
        .fg { display: flex; flex-direction: column; gap: 3px; }
        .fg label { font-size: 11.5px; font-weight: 600; color: #495057; }
        .fg input, .fg select { padding: 6px 9px; border: 1px solid #ced4da; border-radius: 5px; font-size: 12.5px; background: #fff; }

        /* Split-screen workspace */
        .split-grid { display: grid; grid-template-columns: 1.15fr 0.85fr; gap: 16px; align-items: start; margin-bottom: 18px; }
        @media (max-width: 1080px) { .split-grid { grid-template-columns: 1fr; } }

        .patient-banner {
            background: linear-gradient(135deg, #1a3b5d 0%, #1d4e89 100%);
            color: #fff; border-radius: 8px; padding: 14px 18px; margin-bottom: 12px;
        }
        .patient-banner h3 { margin: 0 0 4px 0; font-size: 17px; }
        .patient-meta { font-size: 12.5px; opacity: 0.92; display: flex; flex-wrap: wrap; gap: 14px; }

        .inner-tabs { display: flex; gap: 4px; border-bottom: 2px solid #e2e8f0; margin-bottom: 12px; flex-wrap: wrap; }
        .itab-btn {
            padding: 7px 12px; font-size: 12.5px; font-weight: 600; border: none; background: transparent;
            color: #64748b; cursor: pointer; border-bottom: 2px solid transparent; margin-bottom: -2px;
        }
        .itab-btn.active { color: var(--navy); border-bottom-color: var(--primary); background: #f8fafc; }
        .itab-pane { display: none; max-height: 540px; overflow-y: auto; }
        .itab-pane.active { display: block; }

        /* Gyssens Wizard */
        .live-result {
            border-radius: 8px; padding: 12px 16px; margin-bottom: 14px;
            display: flex; justify-content: space-between; align-items: center; gap: 10px;
            border: 1px solid #badbcc; background: #d1e7dd; color: #0f5132;
        }
        .live-result.res-bad  { border-color: #f5c2c7; background: #f8d7da; color: #842029; }
        .live-result.res-warn { border-color: #ffecb5; background: #fff3cd; color: #664d03; }
        .live-result.res-inc  { border-color: #d3d6d8; background: #e2e3e5; color: #41464b; }
        .live-kat { font-size: 22px; font-weight: 800; }

        .step-box {
            border: 1px solid #e2e8f0; border-radius: 7px; padding: 11px 14px; margin-bottom: 10px; background: #fcfdff;
        }
        .step-box.disabled { opacity: 0.42; pointer-events: none; background: #f1f5f9; }
        .step-head { font-size: 12.5px; font-weight: 700; color: var(--navy); margin-bottom: 7px; display: flex; justify-content: space-between; }
        .q-row { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 5px 0; border-top: 1px dashed #e9ecef; font-size: 12.5px; }
        .q-row:first-of-type { border-top: none; }
        .radio-grp { display: flex; gap: 10px; white-space: nowrap; }
        .radio-grp label { display: inline-flex; align-items: center; gap: 4px; cursor: pointer; font-weight: 600; font-size: 12px; }

        .form-field { margin-bottom: 10px; }
        .form-field label { display: block; font-size: 12px; font-weight: 600; color: #334155; margin-bottom: 4px; }
        .form-field input, .form-field select, .form-field textarea {
            width: 100%; padding: 7px 10px; border: 1px solid #ced4da; border-radius: 5px; font-size: 13px; font-family: inherit;
        }

        table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        th, td { border-bottom: 1px solid #e9ecef; padding: 7px 9px; text-align: left; }
        th { background: #f1f5f9; color: var(--navy); font-weight: 700; font-size: 11.5px; text-transform: uppercase; }
        tbody tr:hover { background: #f8fafc; }
        .num { text-align: right; font-variant-numeric: tabular-nums; }
        .center { text-align: center; }

        .badge { display: inline-block; padding: 2px 7px; border-radius: 10px; font-size: 11px; font-weight: 700; }
        .b-access  { background: #d1e7dd; color: #0f5132; }
        .b-watch   { background: #ffe5d0; color: #984c0c; }
        .b-reserve { background: #f8d7da; color: #842029; }
        .b-o       { background: #e7f1ff; color: #0a58ca; }
        .b-p       { background: #ede9fe; color: #5b21b6; }
        .b-kat0    { background: #198754; color: #fff; }
        .b-katbad  { background: #fd7e14; color: #fff; }
        .b-katv    { background: #dc3545; color: #fff; }
        .b-katvi   { background: #6c757d; color: #fff; }
        .b-pending { background: #e9ecef; color: #495057; }
        .lab-hi    { background: #fff3cd; font-weight: 700; }
        .cppt-item { border: 1px solid #e2e8f0; border-radius: 6px; padding: 9px 12px; margin-bottom: 8px; font-size: 12px; background: #fff; }
    </style>
</head>
<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Workspace Audit Kualitatif PPRA — Metode Gyssens</h1>
            <p>RSUD Pringsewu &bull; Evaluasi rasionalitas penggunaan antibiotik rawat inap terintegrasi Rekam Medis Elektronik (`sik`)</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="farmasi.php" class="btn btn-outline">&larr; Menu Farmasi</a>
            <a href="laporan_ppra_gyssens.php" class="btn btn-navy">Dashboard &amp; Laporan Gyssens</a>
            <a href="laporan_ppra_ddd.php" class="btn btn-outline">Laporan DDD</a>
            <a href="mapping_ppra_ddd.php" class="btn btn-outline">Mapping Obat DDD</a>
        </div>
    </div>

    <?php if ($flash !== ''): ?>
        <div class="alert alert-<?= $flashType ?>"><?= $flash ?></div>
    <?php endif; ?>

    <!-- =============================================================== -->
    <!-- SPLIT-SCREEN EVALUASI KASUS (MUNCUL JIKA 1 KASUS DIPILIH)        -->
    <!-- =============================================================== -->
    <?php if ($case): ?>
    <div class="split-grid">

        <!-- PANEL KIRI: RINGKASAN REKAM MEDIS OTOMATIS -->
        <div class="card" style="margin-bottom:0;">
            <div class="patient-banner">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;">
                    <div>
                        <h3><?= htmlspecialchars($case['nm_pasien']) ?> <small style="font-weight:400;opacity:0.85;">(RM: <?= htmlspecialchars($case['no_rkm_medis']) ?> | <?= htmlspecialchars($case['jk']) ?>, <?= htmlspecialchars($case['umur']) ?>)</small></h3>
                        <div class="patient-meta">
                            <span>No. Rawat: <b><?= htmlspecialchars($case['no_rawat']) ?></b></span>
                            <span>Bangsal: <b><?= htmlspecialchars($case['nm_bangsal'] ?? '-') ?></b></span>
                            <span>DPJP: <b><?= htmlspecialchars($case['nm_dokter']) ?></b> (<?= htmlspecialchars($case['nm_sps']) ?>)</span>
                            <span>Rawat: <b><?= htmlspecialchars($case['tgl_masuk_rs'] ?? '-') ?></b> s/d <b><?= htmlspecialchars($case['tgl_keluar_rs'] ?? '-') ?></b> (<?= (int)$case['lama_inap_rs'] ?> hr)</span>
                        </div>
                    </div>
                    <a href="audit_ppra_gyssens.php?<?= htmlspecialchars($baseQs) ?>" class="btn btn-sm btn-outline" style="background:rgba(255,255,255,0.15);color:#fff;border-color:rgba(255,255,255,0.4);">Tutup Kasus</a>
                </div>
            </div>

            <div class="inner-tabs">
                <button type="button" class="itab-btn active" onclick="showTab(this,'pane-ab')">Antibiotik &amp; Diagnosa</button>
                <button type="button" class="itab-btn" onclick="showTab(this,'pane-op')">Operasi (<?= count($operasiList) ?>)</button>
                <button type="button" class="itab-btn" onclick="showTab(this,'pane-lab')">Lab &amp; Kultur (<?= count($labList) ?>)</button>
                <button type="button" class="itab-btn" onclick="showTab(this,'pane-cppt')">CPPT Ranap (<?= count($cpptList) ?>)</button>
                <button type="button" class="itab-btn" onclick="showTab(this,'pane-resume')">Resume Medis</button>
            </div>

            <!-- TAB 1: ANTIBIOTIK & DIAGNOSA -->
            <div id="pane-ab" class="itab-pane active">
                <h4 style="margin:0 0 6px 0;font-size:13px;color:var(--navy);">Diagnosa ICD-10 Pasien</h4>
                <?php if (empty($diagnosaList)): ?>
                    <p style="font-size:12.5px;color:#888;margin-top:0;">Belum ada diagnosa ICD-10 tercatat di `diagnosa_pasien`.</p>
                <?php else: ?>
                    <ul style="margin:0 0 12px 0;padding-left:18px;font-size:12.5px;">
                        <?php foreach ($diagnosaList as $dx): ?>
                            <li><b><code><?= htmlspecialchars($dx['kd_penyakit']) ?></code> — <?= htmlspecialchars($dx['nm_penyakit']) ?></b> <small style="color:#666;">(<?= htmlspecialchars($dx['status']) ?>, P<?= (int)$dx['prioritas'] ?>)</small></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <h4 style="margin:10px 0 6px 0;font-size:13px;color:var(--navy);">Seluruh Antibiotik Sistemik pada Episode Ini</h4>
                <table style="margin-bottom:14px;">
                    <thead><tr><th>Antibiotik (ATC/Rute)</th><th>Periode AB</th><th class="num">Hari</th><th class="num">Gram</th><th class="num">DDD</th><th class="center">Gyssens</th></tr></thead>
                    <tbody>
                        <?php foreach ($allAbPatient as $abp):
                            $isCurr = ($abp['kode_atc'] === $sel_atc && $abp['rute'] === $sel_rute);
                        ?>
                        <tr style="<?= $isCurr ? 'background:#e7f1ff;font-weight:700;' : '' ?>">
                            <td>
                                <a href="?<?= htmlspecialchars($baseQs) ?>&no_rawat=<?= urlencode($sel_rawat) ?>&atc=<?= urlencode($abp['kode_atc']) ?>&rute=<?= urlencode($abp['rute']) ?>" style="color:var(--navy);text-decoration:none;">
                                    <?= htmlspecialchars($abp['nama_generik']) ?>
                                </a>
                                <span class="badge <?= $abp['rute'] === 'P' ? 'b-p' : 'b-o' ?>"><?= $abp['rute'] ?></span>
                                <?php if ($isCurr): ?><small style="color:#0d6efd;"> (Sedang diaudit)</small><?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($abp['tgl_mulai']) ?> s/d <?= htmlspecialchars($abp['tgl_selesai']) ?></td>
                            <td class="num"><?= (int)$abp['hari_ab'] ?> hr</td>
                            <td class="num"><?= $abp['total_gram'] ?></td>
                            <td class="num"><?= $abp['total_ddd'] ?></td>
                            <td class="center">
                                <?php if ($abp['audit_kat'] !== null): ?>
                                    <span class="badge <?= $abp['audit_kat'] === '0' ? 'b-kat0' : ($abp['audit_kat'] === 'V' ? 'b-katv' : ($abp['audit_kat'] === 'VI' ? 'b-katvi' : 'b-katbad')) ?>">Kat <?= htmlspecialchars($abp['audit_kat']) ?></span>
                                <?php else: ?>
                                    <span class="badge b-pending">Belum</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <h4 style="margin:10px 0 6px 0;font-size:13px;color:var(--navy);">Log Pemberian Harian — <?= htmlspecialchars($case['nama_generik']) ?> (<?= $case['rute'] === 'P' ? 'Parenteral' : 'Oral' ?>)</h4>
                <table>
                    <thead><tr><th>Tanggal</th><th>Jam</th><th>Nama Barang</th><th class="num">Jml</th><th class="num">Gram</th><th>Aturan Pakai</th></tr></thead>
                    <tbody>
                        <?php foreach ($dailyAbLogs as $lg): ?>
                        <tr>
                            <td><?= htmlspecialchars($lg['tgl_perawatan']) ?></td>
                            <td><?= htmlspecialchars($lg['jam']) ?></td>
                            <td><?= htmlspecialchars($lg['nama_brng']) ?></td>
                            <td class="num"><?= (float)$lg['jml'] ?> <?= htmlspecialchars($lg['kode_sat']) ?></td>
                            <td class="num"><?= $lg['gram'] ?> g</td>
                            <td><?= htmlspecialchars($lg['aturan'] ?? '-') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- TAB 2: DATA OPERASI -->
            <div id="pane-op" class="itab-pane">
                <?php if (empty($operasiList)): ?>
                    <p style="color:#777;font-size:13px;">Tidak ada catatan tindakan operasi pada episode rawat inap ini.</p>
                <?php else: ?>
                    <table>
                        <thead><tr><th>Waktu Operasi</th><th>Tindakan Operasi</th><th>Kategori</th><th>Anestesi</th></tr></thead>
                        <tbody>
                            <?php foreach ($operasiList as $op): ?>
                            <tr>
                                <td><b><?= htmlspecialchars($op['tgl_operasi']) ?></b></td>
                                <td><?= htmlspecialchars($op['nm_operasi']) ?></td>
                                <td><?= htmlspecialchars($op['kategori']) ?></td>
                                <td><?= htmlspecialchars($op['jenis_anasthesi']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p style="font-size:12px;color:#475569;margin-top:10px;">
                        <i>Catatan Gyssens Profilaksis Bedah: Bandingkan jam pemberian antibiotik pertama di tab "Antibiotik" dengan waktu operasi (ideal 30–60 menit sebelum insisi → Kategori I) serta durasi profilaksis (&le; 24 jam → Kategori IIIa).</i>
                    </p>
                <?php endif; ?>
            </div>

            <!-- TAB 3: HASIL LAB & KULTUR -->
            <div id="pane-lab" class="itab-pane">
                <?php if (empty($labList)): ?>
                    <p style="color:#777;font-size:13px;">Tidak ada hasil pemeriksaan laboratorium pada episode ini.</p>
                <?php else: ?>
                    <table>
                        <thead><tr><th>Tanggal</th><th>Pemeriksaan</th><th>Hasil</th><th>Rujukan</th><th>Ket</th></tr></thead>
                        <tbody>
                            <?php foreach ($labList as $lb):
                                $isKey = preg_match('/leuko|wbc|crp|procal|kreatinin|creatin|ureum|kultur|sensit|bta|gram|neutro|limfo|led/i', $lb['Pemeriksaan']);
                            ?>
                            <tr class="<?= $isKey ? 'lab-hi' : '' ?>">
                                <td style="white-space:nowrap;"><?= htmlspecialchars($lb['tgl_periksa']) ?> <small><?= substr($lb['jam'],0,5) ?></small></td>
                                <td><?= htmlspecialchars($lb['Pemeriksaan']) ?></td>
                                <td><b><?= htmlspecialchars($lb['nilai']) ?></b> <?= htmlspecialchars($lb['satuan']) ?></td>
                                <td><?= htmlspecialchars($lb['nilai_rujukan']) ?></td>
                                <td><?= htmlspecialchars($lb['keterangan']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <!-- TAB 4: CPPT RANAP -->
            <div id="pane-cppt" class="itab-pane">
                <?php if (empty($cpptList)): ?>
                    <p style="color:#777;font-size:13px;">Tidak ada catatan CPPT (`pemeriksaan_ranap`) untuk episode ini.</p>
                <?php else: foreach ($cpptList as $cp): ?>
                    <div class="cppt-item">
                        <div style="display:flex;justify-content:space-between;color:var(--navy);font-weight:700;margin-bottom:4px;">
                            <span><?= htmlspecialchars($cp['tgl_perawatan']) ?> <?= substr($cp['jam_rawat'],0,5) ?></span>
                            <span style="font-weight:500;color:#475569;">Suhu: <?= htmlspecialchars($cp['suhu_tubuh']) ?>&deg;C | TD: <?= htmlspecialchars($cp['tensi']) ?> | N: <?= htmlspecialchars($cp['nadi']) ?> | RR: <?= htmlspecialchars($cp['respirasi']) ?> | SpO2: <?= htmlspecialchars($cp['spo2']) ?>%</span>
                        </div>
                        <?php if ($cp['keluhan']): ?><div><b>S:</b> <?= nl2br(htmlspecialchars($cp['keluhan'])) ?></div><?php endif; ?>
                        <?php if ($cp['pemeriksaan']): ?><div><b>O:</b> <?= nl2br(htmlspecialchars($cp['pemeriksaan'])) ?></div><?php endif; ?>
                        <?php if ($cp['penilaian']): ?><div><b>A:</b> <?= nl2br(htmlspecialchars($cp['penilaian'])) ?></div><?php endif; ?>
                        <?php if ($cp['rtl']): ?><div><b>P:</b> <?= nl2br(htmlspecialchars($cp['rtl'])) ?></div><?php endif; ?>
                    </div>
                <?php endforeach; endif; ?>
            </div>

            <!-- TAB 5: RESUME MEDIS -->
            <div id="pane-resume" class="itab-pane">
                <?php if (!$resumeData): ?>
                    <p style="color:#777;font-size:13px;">Resume medis ranap belum diisi.</p>
                <?php else: ?>
                    <table>
                        <tbody>
                            <tr><th style="width:180px;">Diagnosa Utama</th><td><b><?= htmlspecialchars($resumeData['kd_diagnosa_utama'] . ' ' . $resumeData['diagnosa_utama']) ?></b></td></tr>
                            <tr><th>Diagnosa Sekunder</th><td><?= htmlspecialchars($resumeData['diagnosa_sekunder']) ?></td></tr>
                            <tr><th>Keluhan Utama</th><td><?= nl2br(htmlspecialchars($resumeData['keluhan_utama'])) ?></td></tr>
                            <tr><th>Jalannya Penyakit</th><td><?= nl2br(htmlspecialchars($resumeData['jalannya_penyakit'])) ?></td></tr>
                            <tr><th>Hasil Laborat</th><td><?= nl2br(htmlspecialchars($resumeData['hasil_laborat'])) ?></td></tr>
                            <tr><th>Tindakan &amp; Operasi</th><td><?= nl2br(htmlspecialchars($resumeData['tindakan_dan_operasi'])) ?></td></tr>
                            <tr><th>Obat di RS</th><td><?= nl2br(htmlspecialchars($resumeData['obat_di_rs'])) ?></td></tr>
                            <tr><th>Obat Pulang</th><td><?= nl2br(htmlspecialchars($resumeData['obat_pulang'])) ?></td></tr>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>

        <!-- PANEL KANAN: WIZARD ALUR KEPUTUSAN GYSSENS (VI -> 0) -->
        <div class="card" style="margin-bottom:0;">
            <form method="POST" id="gyssensForm">
                <input type="hidden" name="action" value="save_audit">
                <input type="hidden" name="no_rawat" value="<?= htmlspecialchars($case['no_rawat']) ?>">
                <input type="hidden" name="no_rkm_medis" value="<?= htmlspecialchars($case['no_rkm_medis']) ?>">
                <input type="hidden" name="kode_atc" value="<?= htmlspecialchars($case['kode_atc']) ?>">
                <input type="hidden" name="rute" value="<?= htmlspecialchars($case['rute']) ?>">
                <input type="hidden" name="kd_bangsal" value="<?= htmlspecialchars($case['kd_bangsal'] ?? '') ?>">
                <input type="hidden" name="kd_sps" value="<?= htmlspecialchars($case['kd_sps'] ?? '') ?>">
                <input type="hidden" name="kd_dokter_dpjp" value="<?= htmlspecialchars($case['kd_dokter_dpjp'] ?? '') ?>">
                <input type="hidden" name="tgl_mulai_ab" value="<?= htmlspecialchars($case['tgl_mulai_ab']) ?>">
                <input type="hidden" name="tgl_selesai_ab" value="<?= htmlspecialchars($case['tgl_selesai_ab']) ?>">
                <input type="hidden" name="lama_hari_ab" value="<?= (int)$case['lama_hari_ab'] ?>">
                <input type="hidden" name="total_gram" value="<?= (float)$case['total_gram'] ?>">
                <input type="hidden" name="total_ddd" value="<?= (float)$case['total_ddd'] ?>">

                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <h2 style="margin:0;">Alur Evaluasi Gyssens: <?= htmlspecialchars($case['nama_generik']) ?> (<?= $case['rute'] ?>)</h2>
                    <span class="badge <?= $case['kategori_aware'] === 'Access' ? 'b-access' : ($case['kategori_aware'] === 'Watch' ? 'b-watch' : 'b-reserve') ?>"><?= htmlspecialchars($case['kategori_aware']) ?></span>
                </div>

                <!-- LIVE RESULT BOX -->
                <div class="live-result" id="liveResultBox">
                    <div>
                        <div style="font-size:11px;text-transform:uppercase;font-weight:700;">Simpulan Otomatis Alur Gyssens</div>
                        <div id="liveSummaryText" style="font-size:13px;font-weight:600;">Rasional / Penggunaan Antibiotik Bijak</div>
                    </div>
                    <div class="live-kat" id="liveKatText">Kat 0</div>
                </div>

                <!-- KONTEKS KLINIS -->
                <div style="display:grid;grid-template-columns:1fr 1.6fr;gap:10px;margin-bottom:10px;">
                    <div class="form-field" style="margin:0;">
                        <label>Jenis Terapi Antibiotik</label>
                        <?php $jt = $existingAudit['jenis_terapi'] ?? 'Empiris'; ?>
                        <select name="jenis_terapi">
                            <option value="Empiris"     <?= $jt === 'Empiris'     ? 'selected' : '' ?>>Empiris</option>
                            <option value="Definitif"   <?= $jt === 'Definitif'   ? 'selected' : '' ?>>Definitif (Berbasis Kultur)</option>
                            <option value="Profilaksis" <?= $jt === 'Profilaksis' ? 'selected' : '' ?>>Profilaksis (Bedah/Medis)</option>
                            <option value="Lainnya"     <?= $jt === 'Lainnya'     ? 'selected' : '' ?>>Lainnya</option>
                        </select>
                    </div>
                    <div class="form-field" style="margin:0;">
                        <label>Diagnosa Utama / Indikasi Infeksi</label>
                        <input type="text" name="diagnosa_utama" value="<?= htmlspecialchars($defDiagnosa) ?>" placeholder="Diagnosa infeksi utama...">
                    </div>
                </div>

                <?php
                $v6  = $existingAudit['q6_data_lengkap'] ?? 'Ya';
                $v5  = $existingAudit['q5_ada_indikasi'] ?? 'Ya';
                $v4a = $existingAudit['q4a_lebih_efektif'] ?? 'Tidak';
                $v4b = $existingAudit['q4b_lebih_aman'] ?? 'Tidak';
                $v4c = $existingAudit['q4c_lebih_murah'] ?? 'Tidak';
                $v4d = $existingAudit['q4d_spektrum_sempit'] ?? 'Tidak';
                $v3  = $existingAudit['q3_durasi'] ?? 'Tepat';
                $v2a = $existingAudit['q2a_dosis_tepat'] ?? 'Ya';
                $v2b = $existingAudit['q2b_interval_tepat'] ?? 'Ya';
                $v2c = $existingAudit['q2c_rute_tepat'] ?? 'Ya';
                $v1  = $existingAudit['q1_timing_tepat'] ?? 'Ya';
                ?>

                <!-- SIMPUL VI -->
                <div class="step-box" id="box6">
                    <div class="step-head"><span>Simpul VI — Kelengkapan Data Rekam Medis</span><span style="color:#6c757d;">Tidak &rarr; Kat VI</span></div>
                    <div class="q-row">
                        <span>Apakah data rekam medis lengkap untuk dievaluasi?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q6_data_lengkap" value="Ya"    <?= $v6 === 'Ya' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya</label>
                            <label><input type="radio" name="q6_data_lengkap" value="Tidak" <?= $v6 === 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak (VI)</label>
                        </div>
                    </div>
                </div>

                <!-- SIMPUL V -->
                <div class="step-box" id="box5">
                    <div class="step-head"><span>Simpul V — Indikasi Pemberian Antibiotik</span><span style="color:#dc3545;">Tidak &rarr; Kat V</span></div>
                    <div class="q-row">
                        <span>Apakah pemberian antibiotik diindikasikan (ada bukti infeksi / profilaksis)?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q5_ada_indikasi" value="Ya"    <?= $v5 !== 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya</label>
                            <label><input type="radio" name="q5_ada_indikasi" value="Tidak" <?= $v5 === 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak (V)</label>
                        </div>
                    </div>
                </div>

                <!-- SIMPUL IV -->
                <div class="step-box" id="box4">
                    <div class="step-head"><span>Simpul IV — Pemilihan Alternatif Antibiotik</span><span style="color:#fd7e14;">Ya &rarr; Kat IVa–IVd</span></div>
                    <div class="q-row">
                        <span><b>IVa.</b> Apakah ada antibiotik lain yang <b>lebih efektif</b>?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q4a_lebih_efektif" value="Tidak" <?= $v4a !== 'Ya' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak</label>
                            <label><input type="radio" name="q4a_lebih_efektif" value="Ya"    <?= $v4a === 'Ya' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya (IVa)</label>
                        </div>
                    </div>
                    <div class="q-row">
                        <span><b>IVb.</b> Apakah ada alternatif yang <b>kurang toksik / lebih aman</b>?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q4b_lebih_aman" value="Tidak" <?= $v4b !== 'Ya' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak</label>
                            <label><input type="radio" name="q4b_lebih_aman" value="Ya"    <?= $v4b === 'Ya' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya (IVb)</label>
                        </div>
                    </div>
                    <div class="q-row">
                        <span><b>IVc.</b> Apakah ada alternatif yang <b>lebih murah</b>?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q4c_lebih_murah" value="Tidak" <?= $v4c !== 'Ya' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak</label>
                            <label><input type="radio" name="q4c_lebih_murah" value="Ya"    <?= $v4c === 'Ya' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya (IVc)</label>
                        </div>
                    </div>
                    <div class="q-row">
                        <span><b>IVd.</b> Apakah ada alternatif <b>spektrum lebih sempit</b>?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q4d_spektrum_sempit" value="Tidak" <?= $v4d !== 'Ya' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak</label>
                            <label><input type="radio" name="q4d_spektrum_sempit" value="Ya"    <?= $v4d === 'Ya' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya (IVd)</label>
                        </div>
                    </div>
                </div>

                <!-- SIMPUL III -->
                <div class="step-box" id="box3">
                    <div class="step-head"><span>Simpul III — Lama / Durasi Pemberian (<?= (int)$case['lama_hari_ab'] ?> hari)</span><span style="color:#fd7e14;">Kat IIIa / IIIb</span></div>
                    <div class="q-row">
                        <span>Ketepatan durasi pemberian antibiotik:</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q3_durasi" value="Tepat"           <?= $v3 === 'Tepat' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tepat</label>
                            <label><input type="radio" name="q3_durasi" value="Terlalu Lama"    <?= $v3 === 'Terlalu Lama' ? 'checked' : '' ?> onchange="recalcGyssens()"> Terlalu Lama (IIIa)</label>
                            <label><input type="radio" name="q3_durasi" value="Terlalu Singkat" <?= $v3 === 'Terlalu Singkat' ? 'checked' : '' ?> onchange="recalcGyssens()"> Terlalu Singkat (IIIb)</label>
                        </div>
                    </div>
                </div>

                <!-- SIMPUL II & I -->
                <div class="step-box" id="box21">
                    <div class="step-head"><span>Simpul II &amp; I — Dosis, Interval, Rute, &amp; Timing</span><span style="color:#fd7e14;">Tidak &rarr; Kat IIa–c / I</span></div>
                    <div class="q-row">
                        <span><b>IIa.</b> Apakah <b>dosis</b> pemberian sudah tepat?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q2a_dosis_tepat" value="Ya"    <?= $v2a !== 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya</label>
                            <label><input type="radio" name="q2a_dosis_tepat" value="Tidak" <?= $v2a === 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak (IIa)</label>
                        </div>
                    </div>
                    <div class="q-row">
                        <span><b>IIb.</b> Apakah <b>interval</b> pemberian sudah tepat?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q2b_interval_tepat" value="Ya"    <?= $v2b !== 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya</label>
                            <label><input type="radio" name="q2b_interval_tepat" value="Tidak" <?= $v2b === 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak (IIb)</label>
                        </div>
                    </div>
                    <div class="q-row">
                        <span><b>IIc.</b> Apakah <b>rute</b> pemberian sudah tepat?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q2c_rute_tepat" value="Ya"    <?= $v2c !== 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya</label>
                            <label><input type="radio" name="q2c_rute_tepat" value="Tidak" <?= $v2c === 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak (IIc)</label>
                        </div>
                    </div>
                    <div class="q-row">
                        <span><b>I.</b> Apakah <b>waktu pemberian (timing)</b> sudah tepat?</span>
                        <div class="radio-grp">
                            <label><input type="radio" name="q1_timing_tepat" value="Ya"    <?= $v1 !== 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Ya</label>
                            <label><input type="radio" name="q1_timing_tepat" value="Tidak" <?= $v1 === 'Tidak' ? 'checked' : '' ?> onchange="recalcGyssens()"> Tidak (I)</label>
                        </div>
                    </div>
                </div>

                <!-- REVIEWER & REKOMENDASI -->
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-field">
                        <label>Nama Reviewer PPRA *</label>
                        <input type="text" name="nama_reviewer" id="inpReviewer" list="reviewerList" required value="<?= htmlspecialchars($existingAudit['nama_reviewer'] ?? '') ?>" placeholder="Nama dokter / apoteker PPRA">
                        <datalist id="reviewerList">
                            <?php foreach ($reviewerSuggest as $rv): ?>
                                <option value="<?= htmlspecialchars($rv) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </div>
                    <div class="form-field">
                        <label>Rekomendasi Tindak Lanjut PPRA</label>
                        <?php $rek = $existingAudit['rekomendasi_ppra'] ?? 'Pertahankan'; ?>
                        <select name="rekomendasi_ppra">
                            <?php foreach (['Pertahankan','De-eskalasi','IV-to-Oral Switch','Sesuaikan Dosis/Interval','Stop Antibiotik','Lengkapi Rekam Medis','Lainnya'] as $opt): ?>
                                <option value="<?= $opt ?>" <?= $rek === $opt ? 'selected' : '' ?>><?= $opt ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-field">
                    <label>Catatan Klinis / Dasar Pertimbangan</label>
                    <textarea name="catatan_klinis" rows="2" placeholder="Opsional: catatan kultur, fungsi ginjal, saran penggantian obat, dll."><?= htmlspecialchars($existingAudit['catatan_klinis'] ?? '') ?></textarea>
                </div>

                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:8px;">
                    <button type="submit" class="btn btn-success" style="flex:1;justify-content:center;padding:10px;">Simpan Hasil Audit Gyssens</button>
                    <?php if ($existingAudit): ?>
                        <button type="button" class="btn btn-danger" onclick="if(confirm('Hapus hasil audit ini?')){document.getElementById('delAuditForm').submit();}">Hapus</button>
                    <?php endif; ?>
                </div>
            </form>
            <?php if ($existingAudit): ?>
            <form method="POST" id="delAuditForm" style="display:none;">
                <input type="hidden" name="action" value="delete_audit">
                <input type="hidden" name="id_audit" value="<?= (int)$existingAudit['id_audit'] ?>">
            </form>
            <?php endif; ?>
        </div>

    </div>
    <?php endif; ?>

    <!-- =============================================================== -->
    <!-- FILTER & DAFTAR ANTREAN PASIEN RAWAT INAP PENGGUNA ANTIBIOTIK    -->
    <!-- =============================================================== -->
    <div class="card">
        <h2>Daftar Kasus Antibiotik Rawat Inap (Antrean Audit Gyssens)</h2>
        <form method="GET" class="filter-form" style="margin-bottom:14px;">
            <div class="fg"><label>Tgl Awal</label><input type="date" name="start" value="<?= htmlspecialchars($start) ?>"></div>
            <div class="fg"><label>Tgl Akhir</label><input type="date" name="end" value="<?= htmlspecialchars($end) ?>"></div>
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
                <label>Antibiotik (ATC)</label>
                <select name="f_atc" style="max-width:200px;">
                    <option value="">Semua Antibiotik</option>
                    <?php foreach ($atcList as $a): $val = $a['kode_atc'].'|'.$a['rute']; ?>
                        <option value="<?= htmlspecialchars($val) ?>" <?= $f_atc === $val ? 'selected' : '' ?>><?= htmlspecialchars($a['nama_generik'].' ('.$a['rute'].')') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fg">
                <label>AWaRe</label>
                <select name="f_aware">
                    <option value="">Semua</option>
                    <option value="Access"  <?= $f_aware === 'Access'  ? 'selected' : '' ?>>Access</option>
                    <option value="Watch"   <?= $f_aware === 'Watch'   ? 'selected' : '' ?>>Watch</option>
                    <option value="Reserve" <?= $f_aware === 'Reserve' ? 'selected' : '' ?>>Reserve</option>
                </select>
            </div>
            <div class="fg">
                <label>Status Audit</label>
                <select name="f_status">
                    <option value="belum" <?= $f_status === 'belum' ? 'selected' : '' ?>>Belum Diaudit</option>
                    <option value="sudah" <?= $f_status === 'sudah' ? 'selected' : '' ?>>Sudah Diaudit</option>
                    <option value="semua" <?= $f_status === 'semua' ? 'selected' : '' ?>>Semua</option>
                </select>
            </div>
            <div class="fg"><label>Cari Pasien / No. Rawat</label><input type="text" name="q" value="<?= htmlspecialchars($q_search) ?>" placeholder="Nama / RM / No.Rawat"></div>
            <button type="submit" class="btn btn-primary">Filter</button>
        </form>

        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>No. Rawat / RM</th><th>Nama Pasien</th><th>Bangsal &amp; KSM</th>
                        <th>Antibiotik (ATC/Rute)</th><th class="center">AWaRe</th>
                        <th class="num">Hari AB</th><th class="num">DDD</th>
                        <th class="center">Status Gyssens</th><th class="center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($queueList)): ?>
                        <tr><td colspan="9" class="center" style="padding:22px;color:#777;">Tidak ada kasus yang cocok dengan filter ini.</td></tr>
                    <?php else: foreach ($queueList as $q):
                        $awC = $q['kategori_aware'] === 'Access' ? 'b-access' : ($q['kategori_aware'] === 'Watch' ? 'b-watch' : 'b-reserve');
                        $openUrl = "audit_ppra_gyssens.php?" . $baseQs . "&no_rawat=" . urlencode($q['no_rawat']) . "&atc=" . urlencode($q['kode_atc']) . "&rute=" . urlencode($q['rute']);
                    ?>
                    <tr style="<?= ($q['no_rawat'] === $sel_rawat && $q['kode_atc'] === $sel_atc && $q['rute'] === $sel_rute) ? 'background:#e7f1ff;' : '' ?>">
                        <td><code><?= htmlspecialchars($q['no_rawat']) ?></code><br><small style="color:#666;">RM: <?= htmlspecialchars($q['no_rkm_medis']) ?></small></td>
                        <td><b><?= htmlspecialchars($q['nm_pasien']) ?></b></td>
                        <td><?= htmlspecialchars($q['nm_bangsal']) ?><br><small style="color:#666;"><?= htmlspecialchars($q['nm_sps']) ?></small></td>
                        <td>
                            <b><?= htmlspecialchars($q['nama_generik']) ?></b>
                            <span class="badge <?= $q['rute'] === 'P' ? 'b-p' : 'b-o' ?>"><?= $q['rute'] ?></span>
                            <br><small style="color:#666;"><?= htmlspecialchars($q['tgl_mulai']) ?> s/d <?= htmlspecialchars($q['tgl_selesai']) ?></small>
                        </td>
                        <td class="center"><span class="badge <?= $awC ?>"><?= htmlspecialchars($q['kategori_aware']) ?></span></td>
                        <td class="num"><?= (int)$q['hari_ab'] ?> hr</td>
                        <td class="num"><b><?= $q['total_ddd'] ?></b></td>
                        <td class="center">
                            <?php if ($q['id_audit']):
                                $kc = $q['kategori_utama'] === '0' ? 'b-kat0' : ($q['kategori_utama'] === 'V' ? 'b-katv' : ($q['kategori_utama'] === 'VI' ? 'b-katvi' : 'b-katbad'));
                            ?>
                                <span class="badge <?= $kc ?>">Kat <?= htmlspecialchars($q['kategori_semua']) ?></span>
                                <br><small style="color:#666;"><?= htmlspecialchars($q['nama_reviewer']) ?></small>
                            <?php else: ?>
                                <span class="badge b-pending">Belum Diaudit</span>
                            <?php endif; ?>
                        </td>
                        <td class="center">
                            <a href="<?= htmlspecialchars($openUrl) ?>" class="btn btn-sm <?= $q['id_audit'] ? 'btn-outline' : 'btn-primary' ?>">
                                <?= $q['id_audit'] ? 'Lihat / Edit' : 'Audit Gyssens' ?>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<script>
function showTab(btn, paneId) {
    document.querySelectorAll('.itab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.itab-pane').forEach(p => p.classList.remove('active'));
    btn.classList.add('active');
    const p = document.getElementById(paneId);
    if (p) p.classList.add('active');
}

function getRadio(name) {
    const el = document.querySelector(`input[name="${name}"]:checked`);
    return el ? el.value : '';
}

function recalcGyssens() {
    const box5 = document.getElementById('box5');
    if (!box5) return;
    const box4 = document.getElementById('box4');
    const box3 = document.getElementById('box3');
    const box21 = document.getElementById('box21');
    const resBox = document.getElementById('liveResultBox');
    const katEl  = document.getElementById('liveKatText');
    const sumEl  = document.getElementById('liveSummaryText');

    const q6 = getRadio('q6_data_lengkap');
    const q5 = getRadio('q5_ada_indikasi');

    if (q6 === 'Tidak') {
        box5.classList.add('disabled'); box4.classList.add('disabled');
        box3.classList.add('disabled'); box21.classList.add('disabled');
        resBox.className = 'live-result res-inc';
        katEl.textContent = 'Kat VI';
        sumEl.textContent = 'Data Rekam Medis Tidak Lengkap (Tidak Dapat Dievaluasi)';
        return;
    }
    box5.classList.remove('disabled');

    if (q5 === 'Tidak') {
        box4.classList.add('disabled'); box3.classList.add('disabled'); box21.classList.add('disabled');
        resBox.className = 'live-result res-bad';
        katEl.textContent = 'Kat V';
        sumEl.textContent = 'Tidak Rasional — Tidak Ada Indikasi Pemberian Antibiotik';
        return;
    }
    box4.classList.remove('disabled'); box3.classList.remove('disabled'); box21.classList.remove('disabled');

    const found = [];
    if (getRadio('q4a_lebih_efektif') === 'Ya')   found.push('IVa');
    if (getRadio('q4b_lebih_aman') === 'Ya')      found.push('IVb');
    if (getRadio('q4c_lebih_murah') === 'Ya')     found.push('IVc');
    if (getRadio('q4d_spektrum_sempit') === 'Ya') found.push('IVd');

    const q3 = getRadio('q3_durasi');
    if (q3 === 'Terlalu Lama')    found.push('IIIa');
    if (q3 === 'Terlalu Singkat') found.push('IIIb');

    if (getRadio('q2a_dosis_tepat') === 'Tidak')    found.push('IIa');
    if (getRadio('q2b_interval_tepat') === 'Tidak') found.push('IIb');
    if (getRadio('q2c_rute_tepat') === 'Tidak')     found.push('IIc');
    if (getRadio('q1_timing_tepat') === 'Tidak')    found.push('I');

    if (found.length === 0) {
        resBox.className = 'live-result';
        katEl.textContent = 'Kat 0';
        sumEl.textContent = 'Rasional — Penggunaan Antibiotik Tepat & Bijak';
    } else {
        resBox.className = 'live-result res-warn';
        katEl.textContent = 'Kat ' + found.join(', ');
        sumEl.textContent = 'Tidak Rasional — Kategori Utama: ' + found[0];
    }
}

// Ingat nama reviewer di localStorage agar tidak mengetik ulang setiap kasus
const revInp = document.getElementById('inpReviewer');
if (revInp) {
    if (!revInp.value && localStorage.getItem('ppra_reviewer_name')) {
        revInp.value = localStorage.getItem('ppra_reviewer_name');
    }
    revInp.addEventListener('change', () => {
        if (revInp.value.trim()) localStorage.setItem('ppra_reviewer_name', revInp.value.trim());
    });
}
recalcGyssens();
</script>
</body>
</html>
