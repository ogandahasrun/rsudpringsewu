<?php
require_once 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// =========================================================================
// PARAMETER FILTER
// =========================================================================
$start      = isset($_GET['start']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['start']) ? $_GET['start'] : date('Y-m-01');
$end        = isset($_GET['end'])   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['end'])   ? $_GET['end']   : date('Y-m-d');
$metode     = (isset($_GET['metode']) && $_GET['metode'] === 'pulang') ? 'pulang' : 'periodik';
$kd_bangsal = isset($_GET['kd_bangsal']) ? trim($_GET['kd_bangsal']) : '';
$kd_sps     = isset($_GET['kd_sps'])     ? trim($_GET['kd_sps'])     : '';
$export     = isset($_GET['export'])     ? $_GET['export']           : '';

// =========================================================================
// AJAX ENDPOINT: DRILL-DOWN DAFTAR PASIEN PEMAKAI ANTIBIOTIK (UNTUK AUDIT GYSSENS)
// =========================================================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'detail_pasien') {
    header('Content-Type: application/json; charset=utf-8');
    $atc  = isset($_GET['atc'])  ? trim($_GET['atc'])  : '';
    $rute = isset($_GET['rute']) ? trim($_GET['rute']) : '';
    if ($atc === '' || !in_array($rute, ['O', 'P'], true)) {
        echo json_encode(['error' => 'Parameter ATC/Rute tidak valid']);
        exit;
    }

    $whereExtra = "";
    $params = [];
    $types  = "";

    if ($metode === 'pulang') {
        $sqlDet = "SELECT
                        dpo.no_rawat,
                        rp.no_rkm_medis,
                        ps.nm_pasien,
                        DISTINCT_LAMA.tgl_masuk AS tgl_masuk,
                        ki_pul.tgl_keluar AS tgl_keluar,
                        DISTINCT_LAMA.total_lama AS lama_rawat,
                        COALESCE(bg.nm_bangsal, '-') AS nm_bangsal,
                        COALESCE(sp.nm_sps, '-') AS nm_sps,
                        COALESCE(dk.nm_dokter, '-') AS nm_dokter,
                        ROUND(SUM(dpo.jml * m.gram_per_satuan), 3) AS total_gram,
                        ROUND(SUM(dpo.jml * m.gram_per_satuan) / a.nilai_ddd, 2) AS total_ddd,
                        COUNT(DISTINCT dpo.tgl_perawatan) AS hari_ab
                   FROM (
                        SELECT no_rawat, MAX(tgl_keluar) AS tgl_keluar
                        FROM kamar_inap
                        WHERE tgl_keluar BETWEEN ? AND ?
                          AND stts_pulang <> 'Pindah Kamar'
                        GROUP BY no_rawat
                   ) ki_pul
                   INNER JOIN (
                        SELECT no_rawat, MIN(tgl_masuk) AS tgl_masuk, GREATEST(1, SUM(lama)) AS total_lama
                        FROM kamar_inap
                        GROUP BY no_rawat
                   ) DISTINCT_LAMA ON ki_pul.no_rawat = DISTINCT_LAMA.no_rawat
                   INNER JOIN detail_pemberian_obat dpo ON dpo.no_rawat = ki_pul.no_rawat AND dpo.status = 'Ranap'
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
                            FROM kamar_inap
                            GROUP BY no_rawat
                        ) mx ON ki2.no_rawat = mx.no_rawat AND CONCAT(ki2.tgl_masuk, ' ', ki2.jam_masuk) = mx.max_ts
                        GROUP BY ki2.no_rawat
                   ) last_b ON dpo.no_rawat = last_b.no_rawat
                   LEFT JOIN bangsal bg ON last_b.kd_bangsal = bg.kd_bangsal
                   LEFT JOIN (
                        SELECT no_rawat, MIN(kd_dokter) AS kd_dokter
                        FROM dpjp_ranap
                        GROUP BY no_rawat
                   ) dp ON dpo.no_rawat = dp.no_rawat
                   LEFT JOIN dokter dk ON COALESCE(dp.kd_dokter, rp.kd_dokter) = dk.kd_dokter
                   LEFT JOIN spesialis sp ON dk.kd_sps = sp.kd_sps
                   WHERE m.kode_atc = ? AND m.rute = ?";
        $types = 'ssss';
        $params = [$start, $end, $atc, $rute];
        if ($kd_bangsal !== '') { $sqlDet .= " AND last_b.kd_bangsal = ?"; $types .= 's'; $params[] = $kd_bangsal; }
        if ($kd_sps !== '')     { $sqlDet .= " AND dk.kd_sps = ?";         $types .= 's'; $params[] = $kd_sps; }
        $sqlDet .= " GROUP BY dpo.no_rawat, rp.no_rkm_medis, ps.nm_pasien, bg.nm_bangsal, sp.nm_sps, dk.nm_dokter, a.nilai_ddd, DISTINCT_LAMA.total_lama
                     ORDER BY total_ddd DESC LIMIT 200";
    } else {
        $sqlDet = "SELECT
                        dpo.no_rawat,
                        rp.no_rkm_medis,
                        ps.nm_pasien,
                        MIN(dpo.tgl_perawatan) AS tgl_masuk,
                        MAX(dpo.tgl_perawatan) AS tgl_keluar,
                        COALESCE(los_p.lama_periode, 1) AS lama_rawat,
                        COALESCE(bg.nm_bangsal, '-') AS nm_bangsal,
                        COALESCE(sp.nm_sps, '-') AS nm_sps,
                        COALESCE(dk.nm_dokter, '-') AS nm_dokter,
                        ROUND(SUM(dpo.jml * m.gram_per_satuan), 3) AS total_gram,
                        ROUND(SUM(dpo.jml * m.gram_per_satuan) / a.nilai_ddd, 2) AS total_ddd,
                        COUNT(DISTINCT dpo.tgl_perawatan) AS hari_ab
                   FROM detail_pemberian_obat dpo
                   INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
                   INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
                   INNER JOIN reg_periksa rp ON dpo.no_rawat = rp.no_rawat
                   INNER JOIN pasien ps ON rp.no_rkm_medis = ps.no_rkm_medis
                   LEFT JOIN (
                        SELECT ki.no_rawat,
                               SUM(GREATEST(1, DATEDIFF(
                                   LEAST(IF(ki.tgl_keluar = '0000-00-00' OR ki.tgl_keluar IS NULL, ?, ki.tgl_keluar), ?),
                                   GREATEST(ki.tgl_masuk, ?)
                               ))) AS lama_periode
                        FROM kamar_inap ki
                        WHERE ki.tgl_masuk <= ?
                          AND (ki.tgl_keluar = '0000-00-00' OR ki.tgl_keluar IS NULL OR ki.tgl_keluar >= ?)
                        GROUP BY ki.no_rawat
                   ) los_p ON dpo.no_rawat = los_p.no_rawat
                   LEFT JOIN (
                        SELECT ki2.no_rawat, km.kd_bangsal
                        FROM kamar_inap ki2
                        INNER JOIN kamar km ON ki2.kd_kamar = km.kd_kamar
                        INNER JOIN (
                            SELECT no_rawat, MAX(CONCAT(tgl_masuk, ' ', jam_masuk)) AS max_ts
                            FROM kamar_inap
                            GROUP BY no_rawat
                        ) mx ON ki2.no_rawat = mx.no_rawat AND CONCAT(ki2.tgl_masuk, ' ', ki2.jam_masuk) = mx.max_ts
                        GROUP BY ki2.no_rawat
                   ) last_b ON dpo.no_rawat = last_b.no_rawat
                   LEFT JOIN bangsal bg ON last_b.kd_bangsal = bg.kd_bangsal
                   LEFT JOIN (
                        SELECT no_rawat, MIN(kd_dokter) AS kd_dokter
                        FROM dpjp_ranap
                        GROUP BY no_rawat
                   ) dp ON dpo.no_rawat = dp.no_rawat
                   LEFT JOIN dokter dk ON COALESCE(dp.kd_dokter, rp.kd_dokter) = dk.kd_dokter
                   LEFT JOIN spesialis sp ON dk.kd_sps = sp.kd_sps
                   WHERE dpo.status = 'Ranap'
                     AND dpo.tgl_perawatan BETWEEN ? AND ?
                     AND m.kode_atc = ? AND m.rute = ?";
        $types = 'sssssssss';
        $params = [$end, $end, $start, $end, $start, $start, $end, $atc, $rute];
        if ($kd_bangsal !== '') { $sqlDet .= " AND last_b.kd_bangsal = ?"; $types .= 's'; $params[] = $kd_bangsal; }
        if ($kd_sps !== '')     { $sqlDet .= " AND dk.kd_sps = ?";         $types .= 's'; $params[] = $kd_sps; }
        $sqlDet .= " GROUP BY dpo.no_rawat, rp.no_rkm_medis, ps.nm_pasien, bg.nm_bangsal, sp.nm_sps, dk.nm_dokter, a.nilai_ddd, los_p.lama_periode
                     ORDER BY total_ddd DESC LIMIT 200";
    }

    $stmt = mysqli_prepare($koneksi, $sqlDet);
    if (!$stmt) {
        echo json_encode(['error' => mysqli_error($koneksi)]);
        exit;
    }
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $list = [];
    while ($r = mysqli_fetch_assoc($res)) {
        $list[] = $r;
    }
    echo json_encode(['data' => $list], JSON_UNESCAPED_UNICODE);
    exit;
}

// =========================================================================
// REFERENSI FILTER: BANGSAL RAWAT INAP & KSM / SPESIALIS
// =========================================================================
$bangsalList = [];
$rBg = mysqli_query($koneksi, "SELECT DISTINCT b.kd_bangsal, b.nm_bangsal
                               FROM bangsal b
                               INNER JOIN kamar k ON b.kd_bangsal = k.kd_bangsal
                               WHERE b.status = '1'
                               ORDER BY b.nm_bangsal ASC");
while ($r = mysqli_fetch_assoc($rBg)) { $bangsalList[] = $r; }

$spsList = [];
$rSp = mysqli_query($koneksi, "SELECT kd_sps, nm_sps FROM spesialis WHERE kd_sps <> '-' ORDER BY nm_sps ASC");
while ($r = mysqli_fetch_assoc($rSp)) { $spsList[] = $r; }

// =========================================================================
// HELPER QUERY: BANGUN DENOMINATOR (HARI RAWAT / LOS) & KONSUMSI ANTIBIOTIK
// =========================================================================
// Untuk konsistensi tinggi, setiap episode rawat inap dipetakan ke 1 bangsal terakhir & 1 DPJP utama
if ($metode === 'pulang') {
    // --- METODE KOHORT PASIEN PULANG PADA PERIODE ---
    $sqlLosTotal = "SELECT
                        COUNT(DISTINCT ep.no_rawat) AS jml_pasien,
                        COALESCE(SUM(ep.lama_rawat), 0) AS total_los
                    FROM (
                        SELECT
                            ki.no_rawat,
                            GREATEST(1, SUM(ki.lama)) AS lama_rawat,
                            (SELECT km2.kd_bangsal
                             FROM kamar_inap ki2
                             INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar
                             WHERE ki2.no_rawat = ki.no_rawat
                             ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) AS kd_bangsal,
                            COALESCE(
                                (SELECT dk2.kd_sps FROM dpjp_ranap dr2 INNER JOIN dokter dk2 ON dr2.kd_dokter = dk2.kd_dokter WHERE dr2.no_rawat = ki.no_rawat ORDER BY dr2.kd_dokter ASC LIMIT 1),
                                dk_reg.kd_sps
                            ) AS kd_sps
                        FROM kamar_inap ki
                        INNER JOIN (
                            SELECT DISTINCT no_rawat
                            FROM kamar_inap
                            WHERE tgl_keluar BETWEEN ? AND ?
                              AND stts_pulang <> 'Pindah Kamar'
                        ) pul ON ki.no_rawat = pul.no_rawat
                        INNER JOIN reg_periksa rp ON ki.no_rawat = rp.no_rawat
                        LEFT JOIN dokter dk_reg ON rp.kd_dokter = dk_reg.kd_dokter
                        GROUP BY ki.no_rawat, dk_reg.kd_sps
                    ) ep
                    WHERE 1=1";
    $typesLos = 'ss';
    $paramsLos = [$start, $end];
    if ($kd_bangsal !== '') { $sqlLosTotal .= " AND ep.kd_bangsal = ?"; $typesLos .= 's'; $paramsLos[] = $kd_bangsal; }
    if ($kd_sps !== '')     { $sqlLosTotal .= " AND ep.kd_sps = ?";     $typesLos .= 's'; $paramsLos[] = $kd_sps; }

    $stmtLos = mysqli_prepare($koneksi, $sqlLosTotal);
    mysqli_stmt_bind_param($stmtLos, $typesLos, ...$paramsLos);
    mysqli_stmt_execute($stmtLos);
    $losSummary = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLos));
    $totalLos    = (float)($losSummary['total_los'] ?? 0);
    $totalPasien = (int)($losSummary['jml_pasien'] ?? 0);

    // Query DDD per Antibiotik (Kohort Pulang)
    $sqlAb = "SELECT
                  m.kode_atc,
                  m.rute,
                  a.nama_generik,
                  a.kategori_aware,
                  a.nilai_ddd,
                  COUNT(DISTINCT dpo.no_rawat) AS jml_pasien_ab,
                  SUM(dpo.jml) AS total_satuan,
                  ROUND(SUM(dpo.jml * m.gram_per_satuan), 3) AS total_gram,
                  ROUND(SUM(dpo.jml * m.gram_per_satuan) / a.nilai_ddd, 2) AS total_ddd
              FROM (
                  SELECT
                      pul.no_rawat,
                      (SELECT km2.kd_bangsal
                       FROM kamar_inap ki2
                       INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar
                       WHERE ki2.no_rawat = pul.no_rawat
                       ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) AS kd_bangsal,
                      COALESCE(
                          (SELECT dk2.kd_sps FROM dpjp_ranap dr2 INNER JOIN dokter dk2 ON dr2.kd_dokter = dk2.kd_dokter WHERE dr2.no_rawat = pul.no_rawat ORDER BY dr2.kd_dokter ASC LIMIT 1),
                          dk_reg.kd_sps
                      ) AS kd_sps
                  FROM (
                      SELECT DISTINCT no_rawat
                      FROM kamar_inap
                      WHERE tgl_keluar BETWEEN ? AND ?
                        AND stts_pulang <> 'Pindah Kamar'
                  ) pul
                  INNER JOIN reg_periksa rp ON pul.no_rawat = rp.no_rawat
                  LEFT JOIN dokter dk_reg ON rp.kd_dokter = dk_reg.kd_dokter
              ) ep
              INNER JOIN detail_pemberian_obat dpo ON dpo.no_rawat = ep.no_rawat AND dpo.status = 'Ranap'
              INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
              INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
              WHERE 1=1";
    $typesAb = 'ss';
    $paramsAb = [$start, $end];
    if ($kd_bangsal !== '') { $sqlAb .= " AND ep.kd_bangsal = ?"; $typesAb .= 's'; $paramsAb[] = $kd_bangsal; }
    if ($kd_sps !== '')     { $sqlAb .= " AND ep.kd_sps = ?";     $typesAb .= 's'; $paramsAb[] = $kd_sps; }
    $sqlAb .= " GROUP BY m.kode_atc, m.rute, a.nama_generik, a.kategori_aware, a.nilai_ddd
                ORDER BY total_ddd DESC";

    // Query Breakdown per Bangsal (Kohort Pulang)
    $sqlByBangsal = "SELECT
                        COALESCE(bg.nm_bangsal, 'Tidak Diketahui') AS nm_bangsal,
                        ep.kd_bangsal,
                        COUNT(DISTINCT ep.no_rawat) AS jml_pasien,
                        SUM(ep.lama_rawat) AS total_los,
                        COALESCE(SUM(ab.tot_ddd), 0) AS total_ddd
                     FROM (
                        SELECT
                            ki.no_rawat,
                            GREATEST(1, SUM(ki.lama)) AS lama_rawat,
                            (SELECT km2.kd_bangsal
                             FROM kamar_inap ki2
                             INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar
                             WHERE ki2.no_rawat = ki.no_rawat
                             ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) AS kd_bangsal,
                            COALESCE(
                                (SELECT dk2.kd_sps FROM dpjp_ranap dr2 INNER JOIN dokter dk2 ON dr2.kd_dokter = dk2.kd_dokter WHERE dr2.no_rawat = ki.no_rawat ORDER BY dr2.kd_dokter ASC LIMIT 1),
                                dk_reg.kd_sps
                            ) AS kd_sps
                        FROM kamar_inap ki
                        INNER JOIN (
                            SELECT DISTINCT no_rawat
                            FROM kamar_inap
                            WHERE tgl_keluar BETWEEN ? AND ?
                              AND stts_pulang <> 'Pindah Kamar'
                        ) pul ON ki.no_rawat = pul.no_rawat
                        INNER JOIN reg_periksa rp ON ki.no_rawat = rp.no_rawat
                        LEFT JOIN dokter dk_reg ON rp.kd_dokter = dk_reg.kd_dokter
                        GROUP BY ki.no_rawat, dk_reg.kd_sps
                     ) ep
                     LEFT JOIN bangsal bg ON ep.kd_bangsal = bg.kd_bangsal
                     LEFT JOIN (
                        SELECT dpo.no_rawat, SUM((dpo.jml * m.gram_per_satuan) / a.nilai_ddd) AS tot_ddd
                        FROM detail_pemberian_obat dpo
                        INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
                        INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
                        WHERE dpo.status = 'Ranap'
                        GROUP BY dpo.no_rawat
                     ) ab ON ep.no_rawat = ab.no_rawat
                     WHERE 1=1";
    $typesBg = 'ss';
    $paramsBg = [$start, $end];
    if ($kd_bangsal !== '') { $sqlByBangsal .= " AND ep.kd_bangsal = ?"; $typesBg .= 's'; $paramsBg[] = $kd_bangsal; }
    if ($kd_sps !== '')     { $sqlByBangsal .= " AND ep.kd_sps = ?";     $typesBg .= 's'; $paramsBg[] = $kd_sps; }
    $sqlByBangsal .= " GROUP BY ep.kd_bangsal, bg.nm_bangsal ORDER BY (COALESCE(SUM(ab.tot_ddd),0)*100/NULLIF(SUM(ep.lama_rawat),0)) DESC";

    // Query Breakdown per KSM / Spesialis (Kohort Pulang)
    $sqlByKsm = "SELECT
                    COALESCE(sp.nm_sps, 'Lainnya / Belum Diisi') AS nm_sps,
                    ep.kd_sps,
                    COUNT(DISTINCT ep.no_rawat) AS jml_pasien,
                    SUM(ep.lama_rawat) AS total_los,
                    COALESCE(SUM(ab.tot_ddd), 0) AS total_ddd
                 FROM (
                    SELECT
                        ki.no_rawat,
                        GREATEST(1, SUM(ki.lama)) AS lama_rawat,
                        (SELECT km2.kd_bangsal
                         FROM kamar_inap ki2
                         INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar
                         WHERE ki2.no_rawat = ki.no_rawat
                         ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) AS kd_bangsal,
                        COALESCE(
                            (SELECT dk2.kd_sps FROM dpjp_ranap dr2 INNER JOIN dokter dk2 ON dr2.kd_dokter = dk2.kd_dokter WHERE dr2.no_rawat = ki.no_rawat ORDER BY dr2.kd_dokter ASC LIMIT 1),
                            dk_reg.kd_sps
                        ) AS kd_sps
                    FROM kamar_inap ki
                    INNER JOIN (
                        SELECT DISTINCT no_rawat
                        FROM kamar_inap
                        WHERE tgl_keluar BETWEEN ? AND ?
                          AND stts_pulang <> 'Pindah Kamar'
                    ) pul ON ki.no_rawat = pul.no_rawat
                    INNER JOIN reg_periksa rp ON ki.no_rawat = rp.no_rawat
                    LEFT JOIN dokter dk_reg ON rp.kd_dokter = dk_reg.kd_dokter
                    GROUP BY ki.no_rawat, dk_reg.kd_sps
                 ) ep
                 LEFT JOIN spesialis sp ON ep.kd_sps = sp.kd_sps
                 LEFT JOIN (
                    SELECT dpo.no_rawat, SUM((dpo.jml * m.gram_per_satuan) / a.nilai_ddd) AS tot_ddd
                    FROM detail_pemberian_obat dpo
                    INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
                    INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
                    WHERE dpo.status = 'Ranap'
                    GROUP BY dpo.no_rawat
                 ) ab ON ep.no_rawat = ab.no_rawat
                 WHERE 1=1";
    $typesKsm = 'ss';
    $paramsKsm = [$start, $end];
    if ($kd_bangsal !== '') { $sqlByKsm .= " AND ep.kd_bangsal = ?"; $typesKsm .= 's'; $paramsKsm[] = $kd_bangsal; }
    if ($kd_sps !== '')     { $sqlByKsm .= " AND ep.kd_sps = ?";     $typesKsm .= 's'; $paramsKsm[] = $kd_sps; }
    $sqlByKsm .= " GROUP BY ep.kd_sps, sp.nm_sps ORDER BY (COALESCE(SUM(ab.tot_ddd),0)*100/NULLIF(SUM(ep.lama_rawat),0)) DESC";

} else {
    // --- METODE PERIODIK (CUT-OFF TANGGAL PEMBERIAN & HARI RAWAT PADA PERIODE) ---
    $sqlLosTotal = "SELECT
                        COUNT(DISTINCT ep.no_rawat) AS jml_pasien,
                        COALESCE(SUM(ep.lama_periode), 0) AS total_los
                    FROM (
                        SELECT
                            ki.no_rawat,
                            SUM(GREATEST(1, DATEDIFF(
                                LEAST(IF(ki.tgl_keluar = '0000-00-00' OR ki.tgl_keluar IS NULL, ?, ki.tgl_keluar), ?),
                                GREATEST(ki.tgl_masuk, ?)
                            ))) AS lama_periode,
                            (SELECT km2.kd_bangsal
                             FROM kamar_inap ki2
                             INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar
                             WHERE ki2.no_rawat = ki.no_rawat
                             ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) AS kd_bangsal,
                            COALESCE(
                                (SELECT dk2.kd_sps FROM dpjp_ranap dr2 INNER JOIN dokter dk2 ON dr2.kd_dokter = dk2.kd_dokter WHERE dr2.no_rawat = ki.no_rawat ORDER BY dr2.kd_dokter ASC LIMIT 1),
                                dk_reg.kd_sps
                            ) AS kd_sps
                        FROM kamar_inap ki
                        INNER JOIN reg_periksa rp ON ki.no_rawat = rp.no_rawat
                        LEFT JOIN dokter dk_reg ON rp.kd_dokter = dk_reg.kd_dokter
                        WHERE ki.tgl_masuk <= ?
                          AND (ki.tgl_keluar = '0000-00-00' OR ki.tgl_keluar IS NULL OR ki.tgl_keluar >= ?)
                        GROUP BY ki.no_rawat, dk_reg.kd_sps
                    ) ep
                    WHERE 1=1";
    $typesLos = 'sssss';
    $paramsLos = [$end, $end, $start, $end, $start];
    if ($kd_bangsal !== '') { $sqlLosTotal .= " AND ep.kd_bangsal = ?"; $typesLos .= 's'; $paramsLos[] = $kd_bangsal; }
    if ($kd_sps !== '')     { $sqlLosTotal .= " AND ep.kd_sps = ?";     $typesLos .= 's'; $paramsLos[] = $kd_sps; }

    $stmtLos = mysqli_prepare($koneksi, $sqlLosTotal);
    mysqli_stmt_bind_param($stmtLos, $typesLos, ...$paramsLos);
    mysqli_stmt_execute($stmtLos);
    $losSummary = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLos));
    $totalLos    = (float)($losSummary['total_los'] ?? 0);
    $totalPasien = (int)($losSummary['jml_pasien'] ?? 0);

    // Query DDD per Antibiotik (Periodik)
    $sqlAb = "SELECT
                  m.kode_atc,
                  m.rute,
                  a.nama_generik,
                  a.kategori_aware,
                  a.nilai_ddd,
                  COUNT(DISTINCT dpo.no_rawat) AS jml_pasien_ab,
                  SUM(dpo.jml) AS total_satuan,
                  ROUND(SUM(dpo.jml * m.gram_per_satuan), 3) AS total_gram,
                  ROUND(SUM(dpo.jml * m.gram_per_satuan) / a.nilai_ddd, 2) AS total_ddd
              FROM detail_pemberian_obat dpo
              INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
              INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
              INNER JOIN reg_periksa rp ON dpo.no_rawat = rp.no_rawat
              LEFT JOIN dokter dk_reg ON rp.kd_dokter = dk_reg.kd_dokter
              WHERE dpo.status = 'Ranap'
                AND dpo.tgl_perawatan BETWEEN ? AND ?";
    $typesAb = 'ss';
    $paramsAb = [$start, $end];
    if ($kd_bangsal !== '') {
        $sqlAb .= " AND (SELECT km2.kd_bangsal FROM kamar_inap ki2 INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar WHERE ki2.no_rawat = dpo.no_rawat ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) = ?";
        $typesAb .= 's';
        $paramsAb[] = $kd_bangsal;
    }
    if ($kd_sps !== '') {
        $sqlAb .= " AND COALESCE((SELECT dk2.kd_sps FROM dpjp_ranap dr2 INNER JOIN dokter dk2 ON dr2.kd_dokter = dk2.kd_dokter WHERE dr2.no_rawat = dpo.no_rawat ORDER BY dr2.kd_dokter ASC LIMIT 1), dk_reg.kd_sps) = ?";
        $typesAb .= 's';
        $paramsAb[] = $kd_sps;
    }
    $sqlAb .= " GROUP BY m.kode_atc, m.rute, a.nama_generik, a.kategori_aware, a.nilai_ddd
                ORDER BY total_ddd DESC";

    // Query Breakdown per Bangsal (Periodik)
    $sqlByBangsal = "SELECT
                        COALESCE(bg.nm_bangsal, 'Tidak Diketahui') AS nm_bangsal,
                        ep.kd_bangsal,
                        COUNT(DISTINCT ep.no_rawat) AS jml_pasien,
                        SUM(ep.lama_periode) AS total_los,
                        COALESCE(SUM(ab.tot_ddd), 0) AS total_ddd
                     FROM (
                        SELECT
                            ki.no_rawat,
                            SUM(GREATEST(1, DATEDIFF(
                                LEAST(IF(ki.tgl_keluar = '0000-00-00' OR ki.tgl_keluar IS NULL, ?, ki.tgl_keluar), ?),
                                GREATEST(ki.tgl_masuk, ?)
                            ))) AS lama_periode,
                            (SELECT km2.kd_bangsal
                             FROM kamar_inap ki2
                             INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar
                             WHERE ki2.no_rawat = ki.no_rawat
                             ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) AS kd_bangsal,
                            COALESCE(
                                (SELECT dk2.kd_sps FROM dpjp_ranap dr2 INNER JOIN dokter dk2 ON dr2.kd_dokter = dk2.kd_dokter WHERE dr2.no_rawat = ki.no_rawat ORDER BY dr2.kd_dokter ASC LIMIT 1),
                                dk_reg.kd_sps
                            ) AS kd_sps
                        FROM kamar_inap ki
                        INNER JOIN reg_periksa rp ON ki.no_rawat = rp.no_rawat
                        LEFT JOIN dokter dk_reg ON rp.kd_dokter = dk_reg.kd_dokter
                        WHERE ki.tgl_masuk <= ?
                          AND (ki.tgl_keluar = '0000-00-00' OR ki.tgl_keluar IS NULL OR ki.tgl_keluar >= ?)
                        GROUP BY ki.no_rawat, dk_reg.kd_sps
                     ) ep
                     LEFT JOIN bangsal bg ON ep.kd_bangsal = bg.kd_bangsal
                     LEFT JOIN (
                        SELECT dpo.no_rawat, SUM((dpo.jml * m.gram_per_satuan) / a.nilai_ddd) AS tot_ddd
                        FROM detail_pemberian_obat dpo
                        INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
                        INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
                        WHERE dpo.status = 'Ranap' AND dpo.tgl_perawatan BETWEEN ? AND ?
                        GROUP BY dpo.no_rawat
                     ) ab ON ep.no_rawat = ab.no_rawat
                     WHERE 1=1";
    $typesBg = 'sssssss';
    $paramsBg = [$end, $end, $start, $end, $start, $start, $end];
    if ($kd_bangsal !== '') { $sqlByBangsal .= " AND ep.kd_bangsal = ?"; $typesBg .= 's'; $paramsBg[] = $kd_bangsal; }
    if ($kd_sps !== '')     { $sqlByBangsal .= " AND ep.kd_sps = ?";     $typesBg .= 's'; $paramsBg[] = $kd_sps; }
    $sqlByBangsal .= " GROUP BY ep.kd_bangsal, bg.nm_bangsal ORDER BY (COALESCE(SUM(ab.tot_ddd),0)*100/NULLIF(SUM(ep.lama_periode),0)) DESC";

    // Query Breakdown per KSM / Spesialis (Periodik)
    $sqlByKsm = "SELECT
                    COALESCE(sp.nm_sps, 'Lainnya / Belum Diisi') AS nm_sps,
                    ep.kd_sps,
                    COUNT(DISTINCT ep.no_rawat) AS jml_pasien,
                    SUM(ep.lama_periode) AS total_los,
                    COALESCE(SUM(ab.tot_ddd), 0) AS total_ddd
                 FROM (
                    SELECT
                        ki.no_rawat,
                        SUM(GREATEST(1, DATEDIFF(
                            LEAST(IF(ki.tgl_keluar = '0000-00-00' OR ki.tgl_keluar IS NULL, ?, ki.tgl_keluar), ?),
                            GREATEST(ki.tgl_masuk, ?)
                        ))) AS lama_periode,
                        (SELECT km2.kd_bangsal
                         FROM kamar_inap ki2
                         INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar
                         WHERE ki2.no_rawat = ki.no_rawat
                         ORDER BY ki2.tgl_masuk DESC, ki2.jam_masuk DESC LIMIT 1) AS kd_bangsal,
                        COALESCE(
                            (SELECT dk2.kd_sps FROM dpjp_ranap dr2 INNER JOIN dokter dk2 ON dr2.kd_dokter = dk2.kd_dokter WHERE dr2.no_rawat = ki.no_rawat ORDER BY dr2.kd_dokter ASC LIMIT 1),
                            dk_reg.kd_sps
                        ) AS kd_sps
                    FROM kamar_inap ki
                    INNER JOIN reg_periksa rp ON ki.no_rawat = rp.no_rawat
                    LEFT JOIN dokter dk_reg ON rp.kd_dokter = dk_reg.kd_dokter
                    WHERE ki.tgl_masuk <= ?
                      AND (ki.tgl_keluar = '0000-00-00' OR ki.tgl_keluar IS NULL OR ki.tgl_keluar >= ?)
                    GROUP BY ki.no_rawat, dk_reg.kd_sps
                 ) ep
                 LEFT JOIN spesialis sp ON ep.kd_sps = sp.kd_sps
                 LEFT JOIN (
                    SELECT dpo.no_rawat, SUM((dpo.jml * m.gram_per_satuan) / a.nilai_ddd) AS tot_ddd
                    FROM detail_pemberian_obat dpo
                    INNER JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng AND m.aktif = 'true'
                    INNER JOIN ppra_master_atc_ddd a ON m.kode_atc = a.kode_atc AND m.rute = a.rute
                    WHERE dpo.status = 'Ranap' AND dpo.tgl_perawatan BETWEEN ? AND ?
                    GROUP BY dpo.no_rawat
                 ) ab ON ep.no_rawat = ab.no_rawat
                 WHERE 1=1";
    $typesKsm = 'sssssss';
    $paramsKsm = [$end, $end, $start, $end, $start, $start, $end];
    if ($kd_bangsal !== '') { $sqlByKsm .= " AND ep.kd_bangsal = ?"; $typesKsm .= 's'; $paramsKsm[] = $kd_bangsal; }
    if ($kd_sps !== '')     { $sqlByKsm .= " AND ep.kd_sps = ?";     $typesKsm .= 's'; $paramsKsm[] = $kd_sps; }
    $sqlByKsm .= " GROUP BY ep.kd_sps, sp.nm_sps ORDER BY (COALESCE(SUM(ab.tot_ddd),0)*100/NULLIF(SUM(ep.lama_periode),0)) DESC";
}

// Eksekusi Query Utama (Antibiotik)
$stmtAb = mysqli_prepare($koneksi, $sqlAb);
mysqli_stmt_bind_param($stmtAb, $typesAb, ...$paramsAb);
mysqli_stmt_execute($stmtAb);
$resAb = mysqli_stmt_get_result($stmtAb);

$dataAb = [];
$grandTotalDdd = 0.0;
$awareTotals = ['Access' => 0.0, 'Watch' => 0.0, 'Reserve' => 0.0, 'Lainnya' => 0.0];

while ($row = mysqli_fetch_assoc($resAb)) {
    $totDdd = (float)$row['total_ddd'];
    $ddd100 = $totalLos > 0 ? round(($totDdd * 100) / $totalLos, 2) : 0.0;
    $row['ddd_100'] = $ddd100;
    $grandTotalDdd += $totDdd;
    $aw = $row['kategori_aware'];
    if (!isset($awareTotals[$aw])) { $awareTotals[$aw] = 0.0; }
    $awareTotals[$aw] += $totDdd;
    $dataAb[] = $row;
}

$grandDdd100 = $totalLos > 0 ? round(($grandTotalDdd * 100) / $totalLos, 2) : 0.0;

// Hitung % Share & Segmen DU90% (Drug Utilization 90%)
$cumPct = 0.0;
$du90Count = 0;
foreach ($dataAb as &$row) {
    $share = $grandTotalDdd > 0 ? ((float)$row['total_ddd'] / $grandTotalDdd) * 100 : 0.0;
    $prevCum = $cumPct;
    $cumPct += $share;
    $row['pct_share'] = round($share, 2);
    $row['cum_pct']   = round($cumPct, 2);
    // Termasuk DU90% jika kumulatif sebelumnya masih < 90%
    $row['is_du90']   = ($prevCum < 90.0 && $grandTotalDdd > 0);
    if ($row['is_du90']) { $du90Count++; }
}
unset($row);

$pctAccess  = $grandTotalDdd > 0 ? round(($awareTotals['Access']  / $grandTotalDdd) * 100, 1) : 0.0;
$pctWatch   = $grandTotalDdd > 0 ? round(($awareTotals['Watch']   / $grandTotalDdd) * 100, 1) : 0.0;
$pctReserve = $grandTotalDdd > 0 ? round(($awareTotals['Reserve'] / $grandTotalDdd) * 100, 1) : 0.0;

// Eksekusi Breakdown Bangsal
$stmtBg = mysqli_prepare($koneksi, $sqlByBangsal);
mysqli_stmt_bind_param($stmtBg, $typesBg, ...$paramsBg);
mysqli_stmt_execute($stmtBg);
$resBg = mysqli_stmt_get_result($stmtBg);
$dataBangsal = [];
while ($r = mysqli_fetch_assoc($resBg)) {
    $los = (float)$r['total_los'];
    $ddd = (float)$r['total_ddd'];
    $r['total_ddd'] = round($ddd, 2);
    $r['ddd_100']   = $los > 0 ? round(($ddd * 100) / $los, 2) : 0.0;
    $dataBangsal[] = $r;
}

// Eksekusi Breakdown KSM
$stmtKsm = mysqli_prepare($koneksi, $sqlByKsm);
mysqli_stmt_bind_param($stmtKsm, $typesKsm, ...$paramsKsm);
mysqli_stmt_execute($stmtKsm);
$resKsm = mysqli_stmt_get_result($stmtKsm);
$dataKsm = [];
while ($r = mysqli_fetch_assoc($resKsm)) {
    $los = (float)$r['total_los'];
    $ddd = (float)$r['total_ddd'];
    $r['total_ddd'] = round($ddd, 2);
    $r['ddd_100']   = $los > 0 ? round(($ddd * 100) / $los, 2) : 0.0;
    $dataKsm[] = $r;
}

// Cek apakah ada antibiotik golongan 'AB' (non-topikal) terpakai di periode ini tapi belum ter-mapping
$sqlUnmap = "SELECT d.kode_brng, d.nama_brng, SUM(dpo.jml) AS jml
             FROM detail_pemberian_obat dpo
             INNER JOIN databarang d ON dpo.kode_brng = d.kode_brng
             LEFT JOIN ppra_mapping_obat_ddd m ON dpo.kode_brng = m.kode_brng
             WHERE d.kode_golongan = 'AB'
               AND dpo.status = 'Ranap'
               AND dpo.tgl_perawatan BETWEEN ? AND ?
               AND m.kode_brng IS NULL
               AND d.nama_brng NOT REGEXP 'SK$|SM$|TM$|TT$|Salep|Tetes|MDS|Ovula'
             GROUP BY d.kode_brng, d.nama_brng";
$stmtUn = mysqli_prepare($koneksi, $sqlUnmap);
mysqli_stmt_bind_param($stmtUn, 'ss', $start, $end);
mysqli_stmt_execute($stmtUn);
$resUn = mysqli_stmt_get_result($stmtUn);
$unmappedAlert = [];
while ($u = mysqli_fetch_assoc($resUn)) { $unmappedAlert[] = $u; }

// =========================================================================
// EXPORT EXCEL (.XLS)
// =========================================================================
if ($export === 'excel') {
    $filename = "Laporan_PPRA_DDD_{$start}_sd_{$end}.xls";
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    echo "\xEF\xBB\xBF";
    ?>
    <html><head><meta charset="UTF-8"><style>
        table { border-collapse: collapse; width: 100%; font-family: Arial, sans-serif; font-size: 11pt; }
        th, td { border: 1px solid #444; padding: 6px; }
        th { background-color: #1a3b5d; color: #fff; }
        .num { text-align: right; }
        .du90 { background-color: #fff3cd; }
    </style></head><body>
    <h2>LAPORAN KUANTITATIF PPRA — DDD PER 100 PATIENT-DAYS</h2>
    <p>RSUD Pringsewu | Periode: <?= htmlspecialchars($start) ?> s/d <?= htmlspecialchars($end) ?> | Metode: <?= $metode === 'pulang' ? 'Kohort Pasien Pulang' : 'Periodik (Cut-off Tanggal)' ?></p>
    <p>Total Pasien Ranap: <b><?= $totalPasien ?></b> | Total Hari Rawat (LOS): <b><?= number_format($totalLos, 0) ?></b> | Total DDD: <b><?= number_format($grandTotalDdd, 2) ?></b> | <b>Total DDD / 100 Patient-Days: <?= number_format($grandDdd100, 2) ?></b></p>
    <p>Proporsi WHO AWaRe: Access <b><?= $pctAccess ?>%</b> | Watch <b><?= $pctWatch ?>%</b> | Reserve <b><?= $pctReserve ?>%</b></p>

    <h3>1. Rekapitulasi DDD per Jenis Antibiotik (DU90%)</h3>
    <table>
        <thead>
            <tr>
                <th>No</th><th>Kode ATC</th><th>Rute</th><th>Nama Generik</th><th>Kategori AWaRe</th>
                <th>DDD WHO (g)</th><th>Jml Pasien</th><th>Total Gram</th><th>Total DDD</th>
                <th>DDD / 100 PD</th><th>% Share</th><th>Kumulatif %</th><th>Segmen</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($dataAb as $i => $r): ?>
            <tr class="<?= $r['is_du90'] ? 'du90' : '' ?>">
                <td><?= $i + 1 ?></td>
                <td><?= htmlspecialchars($r['kode_atc']) ?></td>
                <td><?= $r['rute'] === 'P' ? 'Parenteral' : 'Oral' ?></td>
                <td><?= htmlspecialchars($r['nama_generik']) ?></td>
                <td><?= htmlspecialchars($r['kategori_aware']) ?></td>
                <td class="num"><?= $r['nilai_ddd'] ?></td>
                <td class="num"><?= $r['jml_pasien_ab'] ?></td>
                <td class="num"><?= $r['total_gram'] ?></td>
                <td class="num"><?= $r['total_ddd'] ?></td>
                <td class="num"><b><?= $r['ddd_100'] ?></b></td>
                <td class="num"><?= $r['pct_share'] ?>%</td>
                <td class="num"><?= $r['cum_pct'] ?>%</td>
                <td><?= $r['is_du90'] ? 'DU90%' : '10% Lainnya' ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h3>2. Rekapitulasi DDD / 100 Patient-Days per Bangsal</h3>
    <table>
        <thead><tr><th>No</th><th>Bangsal</th><th>Jml Pasien</th><th>Total Hari Rawat</th><th>Total DDD</th><th>DDD / 100 PD</th></tr></thead>
        <tbody>
            <?php foreach ($dataBangsal as $i => $b): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= htmlspecialchars($b['nm_bangsal']) ?></td>
                <td class="num"><?= $b['jml_pasien'] ?></td>
                <td class="num"><?= $b['total_los'] ?></td>
                <td class="num"><?= $b['total_ddd'] ?></td>
                <td class="num"><b><?= $b['ddd_100'] ?></b></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h3>3. Rekapitulasi DDD / 100 Patient-Days per KSM / Spesialis</h3>
    <table>
        <thead><tr><th>No</th><th>KSM / Spesialis</th><th>Jml Pasien</th><th>Total Hari Rawat</th><th>Total DDD</th><th>DDD / 100 PD</th></tr></thead>
        <tbody>
            <?php foreach ($dataKsm as $i => $k): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= htmlspecialchars($k['nm_sps']) ?></td>
                <td class="num"><?= $k['jml_pasien'] ?></td>
                <td class="num"><?= $k['total_los'] ?></td>
                <td class="num"><?= $k['total_ddd'] ?></td>
                <td class="num"><b><?= $k['ddd_100'] ?></b></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </body></html>
    <?php
    exit;
}

// Data Chart.js (Top 12 Antibiotik)
$topChart = array_slice($dataAb, 0, 12);
$chLabels = [];
$chValues = [];
$chColors = [];
foreach ($topChart as $item) {
    $chLabels[] = $item['nama_generik'] . ' (' . $item['rute'] . ')';
    $chValues[] = (float)$item['ddd_100'];
    if ($item['kategori_aware'] === 'Access')       $chColors[] = '#198754';
    elseif ($item['kategori_aware'] === 'Watch')    $chColors[] = '#fd7e14';
    elseif ($item['kategori_aware'] === 'Reserve')  $chColors[] = '#dc3545';
    else                                            $chColors[] = '#6c757d';
}
$qsExport = http_build_query([
    'start' => $start, 'end' => $end, 'metode' => $metode,
    'kd_bangsal' => $kd_bangsal, 'kd_sps' => $kd_sps, 'export' => 'excel'
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan PPRA — DDD per 100 Patient-Days | RSUD Pringsewu</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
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
        .report-header {
            background: #fff; border: 1px solid var(--border); border-radius: 8px;
            padding: 18px 24px; margin-bottom: 16px;
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px;
        }
        .report-title h1 { margin: 0 0 4px 0; font-size: 21px; color: var(--navy); }
        .report-title p  { margin: 0; font-size: 13px; color: #555; }
        .toolbar-actions { display: flex; gap: 8px; flex-wrap: wrap; }

        .btn {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 7px 13px; font-size: 13px; font-weight: 600;
            border-radius: 5px; border: 1px solid transparent; cursor: pointer; text-decoration: none;
        }
        .btn-primary { background: var(--primary); color: #fff; }
        .btn-primary:hover { background: var(--primary-dark); }
        .btn-success { background: var(--success); color: #fff; }
        .btn-success:hover { background: #146c43; }
        .btn-navy    { background: var(--navy); color: #fff; }
        .btn-navy:hover { background: #122a44; }
        .btn-outline { background: #fff; border-color: #6c757d; color: #333; }
        .btn-outline:hover { background: #e9ecef; }
        .btn-sm { padding: 4px 9px; font-size: 12px; }

        .filter-card {
            background: #fff; border: 1px solid var(--border); border-radius: 8px;
            padding: 14px 20px; margin-bottom: 16px;
        }
        .filter-form { display: flex; align-items: flex-end; gap: 12px; flex-wrap: wrap; margin: 0; }
        .filter-group { display: flex; flex-direction: column; gap: 4px; }
        .filter-group label { font-size: 12px; font-weight: 600; color: #495057; }
        .filter-group input, .filter-group select {
            padding: 6px 10px; border: 1px solid #ced4da; border-radius: 5px; font-size: 13px; background: #fff;
        }

        .alert-warn {
            background: #fff3cd; border: 1px solid #ffecb5; color: #664d03;
            border-radius: 6px; padding: 12px 16px; margin-bottom: 16px; font-size: 13px;
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;
        }

        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 14px; margin-bottom: 18px; }
        .kpi-card {
            background: #fff; border: 1px solid var(--border); border-left: 4px solid var(--primary);
            border-radius: 8px; padding: 15px 18px;
        }
        .kpi-card.kpi-success { border-left-color: var(--success); }
        .kpi-card.kpi-warning { border-left-color: var(--warning); }
        .kpi-card.kpi-navy    { border-left-color: var(--navy); }
        .kpi-label { font-size: 12px; font-weight: 600; color: #6c757d; text-transform: uppercase; letter-spacing: 0.3px; }
        .kpi-value { font-size: 26px; font-weight: 700; color: var(--navy); margin: 4px 0; }
        .kpi-sub   { font-size: 12.5px; color: #555; }

        .charts-grid { display: grid; grid-template-columns: 2fr 1fr; gap: 16px; margin-bottom: 18px; }
        @media (max-width: 960px) { .charts-grid { grid-template-columns: 1fr; } }

        .card { background: #fff; border: 1px solid var(--border); border-radius: 8px; padding: 18px 20px; margin-bottom: 18px; }
        .card h2 { margin: 0 0 4px 0; font-size: 16.5px; color: var(--navy); }
        .card .card-desc { margin: 0 0 14px 0; font-size: 12.5px; color: #6c757d; }

        .two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
        @media (max-width: 960px) { .two-col { grid-template-columns: 1fr; } }

        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { border-bottom: 1px solid #e9ecef; padding: 8px 10px; text-align: left; }
        th { background: #f1f5f9; color: var(--navy); font-weight: 700; font-size: 12px; text-transform: uppercase; }
        tbody tr:hover { background: #f8fafc; }
        .num { text-align: right; font-variant-numeric: tabular-nums; }
        .center { text-align: center; }
        tr.row-du90 { background: #fffbeb; }
        tr.row-du90:hover { background: #fef3c7; }

        .badge {
            display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: 700;
        }
        .badge-access  { background: #d1e7dd; color: #0f5132; }
        .badge-watch   { background: #ffe5d0; color: #984c0c; }
        .badge-reserve { background: #f8d7da; color: #842029; }
        .badge-other   { background: #e2e3e5; color: #41464b; }
        .badge-o       { background: #e7f1ff; color: #0a58ca; }
        .badge-p       { background: #ede9fe; color: #5b21b6; }
        .badge-du90    { background: #fef08a; color: #854d0e; }

        /* Modal */
        .modal-backdrop {
            display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55);
            z-index: 1000; align-items: center; justify-content: center; padding: 20px;
        }
        .modal-backdrop.open { display: flex; }
        .modal-box {
            background: #fff; border-radius: 10px; width: 100%; max-width: 1060px; max-height: 86vh;
            display: flex; flex-direction: column; box-shadow: 0 20px 50px rgba(0,0,0,0.25);
        }
        .modal-head {
            padding: 15px 20px; border-bottom: 1px solid var(--border);
            display: flex; justify-content: space-between; align-items: center;
        }
        .modal-head h3 { margin: 0; font-size: 16px; color: var(--navy); }
        .modal-body { padding: 16px 20px; overflow-y: auto; }
        .close-btn { background: none; border: none; font-size: 22px; cursor: pointer; color: #666; }

        @media print {
            body { background: #fff; padding: 0; }
            .no-print { display: none !important; }
            .card, .kpi-card { break-inside: avoid; box-shadow: none; }
        }
    </style>
</head>
<body>
<div class="container">

    <div class="report-header">
        <div class="report-title">
            <h1>Laporan Kuantitatif PPRA — DDD per 100 Patient-Days</h1>
            <p>RSUD Pringsewu &bull; Standar WHO ATC/DDD &amp; AWaRe &bull; Periode <b><?= htmlspecialchars($start) ?></b> s/d <b><?= htmlspecialchars($end) ?></b></p>
        </div>
        <div class="toolbar-actions no-print">
            <a href="farmasi.php" class="btn btn-outline">&larr; Menu Farmasi</a>
            <a href="audit_ppra_gyssens.php" class="btn btn-primary">Audit Gyssens</a>
            <a href="laporan_ppra_gyssens.php" class="btn btn-navy">Laporan Gyssens</a>
            <a href="mapping_ppra_ddd.php" class="btn btn-outline">Mapping Obat DDD</a>
            <a href="laporan_ppra_penggunaan_antibiotik.php" class="btn btn-outline">Laporan Durasi AB</a>
            <a href="?<?= htmlspecialchars($qsExport) ?>" class="btn btn-success">Export Excel</a>
            <button type="button" onclick="window.print()" class="btn btn-outline">Cetak / PDF</button>
        </div>
    </div>

    <div class="filter-card no-print">
        <form method="GET" class="filter-form">
            <div class="filter-group">
                <label>Tanggal Awal</label>
                <input type="date" name="start" value="<?= htmlspecialchars($start) ?>" required>
            </div>
            <div class="filter-group">
                <label>Tanggal Akhir</label>
                <input type="date" name="end" value="<?= htmlspecialchars($end) ?>" required>
            </div>
            <div class="filter-group">
                <label>Metode Hitung</label>
                <select name="metode">
                    <option value="periodik" <?= $metode === 'periodik' ? 'selected' : '' ?>>Periodik (Cut-off Tanggal Pemberian)</option>
                    <option value="pulang"   <?= $metode === 'pulang'   ? 'selected' : '' ?>>Kohort Pasien Pulang</option>
                </select>
            </div>
            <div class="filter-group">
                <label>Bangsal Rawat Inap</label>
                <select name="kd_bangsal">
                    <option value="">— Semua Bangsal —</option>
                    <?php foreach ($bangsalList as $b): ?>
                        <option value="<?= htmlspecialchars($b['kd_bangsal']) ?>" <?= $kd_bangsal === $b['kd_bangsal'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($b['nm_bangsal']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>KSM / Spesialis</label>
                <select name="kd_sps">
                    <option value="">— Semua KSM —</option>
                    <?php foreach ($spsList as $s): ?>
                        <option value="<?= htmlspecialchars($s['kd_sps']) ?>" <?= $kd_sps === $s['kd_sps'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($s['nm_sps']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Tampilkan Laporan</button>
            <a href="laporan_ppra_ddd.php" class="btn btn-outline">Reset</a>
        </form>
    </div>

    <?php if (!empty($unmappedAlert)): ?>
    <div class="alert-warn no-print">
        <div>
            <b>Perhatian:</b> Ditemukan <b><?= count($unmappedAlert) ?> item</b> golongan <code>AB</code> yang terpakai di Ranap periode ini namun belum masuk tabel mapping DDD:
            <?= htmlspecialchars(implode(', ', array_map(function($x){ return $x['nama_brng']; }, array_slice($unmappedAlert, 0, 4)))) ?>
            <?= count($unmappedAlert) > 4 ? '...' : '' ?>
        </div>
        <a href="mapping_ppra_ddd.php?tab=unmapped" class="btn btn-sm btn-navy">Lengkapi Mapping</a>
    </div>
    <?php endif; ?>

    <!-- KPI CARDS -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-label">Total DDD / 100 Patient-Days</div>
            <div class="kpi-value"><?= number_format($grandDdd100, 2, ',', '.') ?></div>
            <div class="kpi-sub">Total absolut: <b><?= number_format($grandTotalDdd, 2, ',', '.') ?> DDD</b> (<?= count($dataAb) ?> jenis ATC/rute)</div>
        </div>
        <div class="kpi-card kpi-navy">
            <div class="kpi-label">Total Hari Rawat (LOS)</div>
            <div class="kpi-value"><?= number_format($totalLos, 0, ',', '.') ?> <span style="font-size:15px;font-weight:500;">hari</span></div>
            <div class="kpi-sub">Dari <b><?= number_format($totalPasien, 0, ',', '.') ?> pasien</b> rawat inap</div>
        </div>
        <div class="kpi-card kpi-success">
            <div class="kpi-label">Proporsi WHO AWaRe</div>
            <div class="kpi-value" style="font-size:20px;line-height:1.4;">
                <span style="color:#198754;">A: <?= $pctAccess ?>%</span> &middot;
                <span style="color:#fd7e14;">W: <?= $pctWatch ?>%</span> &middot;
                <span style="color:#dc3545;">R: <?= $pctReserve ?>%</span>
            </div>
            <div class="kpi-sub">Target rekomendasi WHO: <b>Access &ge; 60%</b></div>
        </div>
        <div class="kpi-card kpi-warning">
            <div class="kpi-label">Segmen DU90%</div>
            <div class="kpi-value"><?= $du90Count ?> <span style="font-size:15px;font-weight:500;">jenis obat</span></div>
            <div class="kpi-sub">Menyumbang 90% total konsumsi DDD periode ini</div>
        </div>
    </div>

    <!-- CHARTS -->
    <div class="charts-grid">
        <div class="card">
            <h2>12 Besar Antibiotik berdasarkan DDD / 100 Patient-Days</h2>
            <p class="card-desc">Warna batang menunjukkan klasifikasi WHO AWaRe: Hijau (Access), Oranye (Watch), Merah (Reserve)</p>
            <div style="height: 310px;"><canvas id="chartTopDdd"></canvas></div>
        </div>
        <div class="card">
            <h2>Komposisi WHO AWaRe (Berdasarkan Total DDD)</h2>
            <p class="card-desc">Distribusi konsumsi antibiotik Access, Watch, dan Reserve</p>
            <div style="height: 310px;"><canvas id="chartAware"></canvas></div>
        </div>
    </div>

    <!-- TABEL 1: REKAP PER ANTIBIOTIK -->
    <div class="card">
        <h2>1. Rekapitulasi DDD per Jenis Antibiotik (Analisis DU90%)</h2>
        <p class="card-desc">Baris berlatar kuning lembut termasuk dalam segmen <b>DU90%</b>. Klik <b>Detail Pasien</b> untuk melihat daftar pasien pemakai (siap digunakan sebagai sampel audit Gyssens).</p>
        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th class="center">No</th>
                        <th>Kode ATC</th>
                        <th class="center">Rute</th>
                        <th>Nama Generik</th>
                        <th class="center">AWaRe</th>
                        <th class="num">DDD WHO (g)</th>
                        <th class="num">Pasien</th>
                        <th class="num">Total Gram</th>
                        <th class="num">Total DDD</th>
                        <th class="num">DDD / 100 PD</th>
                        <th class="num">% Share</th>
                        <th class="num">Kumulatif</th>
                        <th class="center no-print">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($dataAb)): ?>
                        <tr><td colspan="13" class="center" style="padding:24px;color:#777;">Tidak ada data pemberian antibiotik pada periode/filter ini.</td></tr>
                    <?php else: foreach ($dataAb as $i => $r):
                        $awClass = 'badge-other';
                        if ($r['kategori_aware'] === 'Access')  $awClass = 'badge-access';
                        if ($r['kategori_aware'] === 'Watch')   $awClass = 'badge-watch';
                        if ($r['kategori_aware'] === 'Reserve') $awClass = 'badge-reserve';
                    ?>
                    <tr class="<?= $r['is_du90'] ? 'row-du90' : '' ?>">
                        <td class="center"><?= $i + 1 ?></td>
                        <td><code><?= htmlspecialchars($r['kode_atc']) ?></code></td>
                        <td class="center"><span class="badge <?= $r['rute'] === 'P' ? 'badge-p' : 'badge-o' ?>"><?= $r['rute'] === 'P' ? 'Parenteral' : 'Oral' ?></span></td>
                        <td>
                            <b><?= htmlspecialchars($r['nama_generik']) ?></b>
                            <?php if ($r['is_du90']): ?> <span class="badge badge-du90">DU90%</span><?php endif; ?>
                        </td>
                        <td class="center"><span class="badge <?= $awClass ?>"><?= htmlspecialchars($r['kategori_aware']) ?></span></td>
                        <td class="num"><?= number_format((float)$r['nilai_ddd'], 2, ',', '.') ?></td>
                        <td class="num"><?= number_format((int)$r['jml_pasien_ab'], 0, ',', '.') ?></td>
                        <td class="num"><?= number_format((float)$r['total_gram'], 2, ',', '.') ?></td>
                        <td class="num"><?= number_format((float)$r['total_ddd'], 2, ',', '.') ?></td>
                        <td class="num"><b><?= number_format((float)$r['ddd_100'], 2, ',', '.') ?></b></td>
                        <td class="num"><?= number_format((float)$r['pct_share'], 2, ',', '.') ?>%</td>
                        <td class="num"><?= number_format((float)$r['cum_pct'], 1, ',', '.') ?>%</td>
                        <td class="center no-print">
                            <button type="button" class="btn btn-sm btn-outline"
                                onclick="openDetail('<?= htmlspecialchars($r['kode_atc'], ENT_QUOTES) ?>','<?= htmlspecialchars($r['rute'], ENT_QUOTES) ?>','<?= htmlspecialchars($r['nama_generik'], ENT_QUOTES) ?>')">
                                Detail Pasien
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
                <?php if (!empty($dataAb)): ?>
                <tfoot>
                    <tr style="background:#e9f2ff;font-weight:700;">
                        <td colspan="8" class="num">TOTAL KESELURUHAN</td>
                        <td class="num"><?= number_format($grandTotalDdd, 2, ',', '.') ?></td>
                        <td class="num"><?= number_format($grandDdd100, 2, ',', '.') ?></td>
                        <td class="num">100,00%</td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>

    <!-- TABEL 2 & 3: BREAKDOWN BANGSAL & KSM -->
    <div class="two-col">
        <div class="card">
            <h2>2. Rekap DDD / 100 Patient-Days per Bangsal</h2>
            <p class="card-desc">Diurutkan dari nilai DDD / 100 hari rawat tertinggi</p>
            <div style="overflow-x:auto;">
                <table>
                    <thead>
                        <tr><th>Bangsal</th><th class="num">Pasien</th><th class="num">Hari Rawat</th><th class="num">Total DDD</th><th class="num">DDD/100 PD</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dataBangsal as $b): ?>
                        <tr>
                            <td><?= htmlspecialchars($b['nm_bangsal']) ?></td>
                            <td class="num"><?= number_format((int)$b['jml_pasien'], 0, ',', '.') ?></td>
                            <td class="num"><?= number_format((float)$b['total_los'], 0, ',', '.') ?></td>
                            <td class="num"><?= number_format((float)$b['total_ddd'], 2, ',', '.') ?></td>
                            <td class="num"><b><?= number_format((float)$b['ddd_100'], 2, ',', '.') ?></b></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <h2>3. Rekap DDD / 100 Patient-Days per KSM / Spesialis</h2>
            <p class="card-desc">Berdasarkan DPJP utama rawat inap (`dpjp_ranap`)</p>
            <div style="overflow-x:auto;">
                <table>
                    <thead>
                        <tr><th>KSM / Spesialis</th><th class="num">Pasien</th><th class="num">Hari Rawat</th><th class="num">Total DDD</th><th class="num">DDD/100 PD</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dataKsm as $k): ?>
                        <tr>
                            <td><?= htmlspecialchars($k['nm_sps']) ?></td>
                            <td class="num"><?= number_format((int)$k['jml_pasien'], 0, ',', '.') ?></td>
                            <td class="num"><?= number_format((float)$k['total_los'], 0, ',', '.') ?></td>
                            <td class="num"><?= number_format((float)$k['total_ddd'], 2, ',', '.') ?></td>
                            <td class="num"><b><?= number_format((float)$k['ddd_100'], 2, ',', '.') ?></b></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

</div>

<!-- MODAL DRILL-DOWN PASIEN -->
<div class="modal-backdrop" id="detailModal">
    <div class="modal-box">
        <div class="modal-head">
            <h3 id="modalTitle">Daftar Pasien Pemakai Antibiotik</h3>
            <button type="button" class="close-btn" onclick="closeModal()">&times;</button>
        </div>
        <div class="modal-body" id="modalBody">Memuat data...</div>
    </div>
</div>

<script>
const chLabels = <?= json_encode($chLabels, JSON_UNESCAPED_UNICODE) ?>;
const chValues = <?= json_encode($chValues) ?>;
const chColors = <?= json_encode($chColors) ?>;

new Chart(document.getElementById('chartTopDdd'), {
    type: 'bar',
    data: {
        labels: chLabels,
        datasets: [{
            label: 'DDD / 100 Patient-Days',
            data: chValues,
            backgroundColor: chColors,
            borderRadius: 4
        }]
    },
    options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { x: { beginAtZero: true, title: { display: true, text: 'DDD / 100 Hari Rawat' } } }
    }
});

new Chart(document.getElementById('chartAware'), {
    type: 'doughnut',
    data: {
        labels: ['Access (<?= $pctAccess ?>%)', 'Watch (<?= $pctWatch ?>%)', 'Reserve (<?= $pctReserve ?>%)'],
        datasets: [{
            data: [<?= round($awareTotals['Access'], 2) ?>, <?= round($awareTotals['Watch'], 2) ?>, <?= round($awareTotals['Reserve'], 2) ?>],
            backgroundColor: ['#198754', '#fd7e14', '#dc3545'],
            borderWidth: 2
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { position: 'bottom' } }
    }
});

function openDetail(atc, rute, nama) {
    const modal = document.getElementById('detailModal');
    const title = document.getElementById('modalTitle');
    const body  = document.getElementById('modalBody');
    title.textContent = `Daftar Pasien — ${nama} (${atc} / ${rute === 'P' ? 'Parenteral' : 'Oral'})`;
    body.innerHTML = '<p style="color:#666;">Memuat daftar pasien...</p>';
    modal.classList.add('open');

    const params = new URLSearchParams({
        ajax: 'detail_pasien',
        atc: atc,
        rute: rute,
        start: '<?= htmlspecialchars($start, ENT_QUOTES) ?>',
        end: '<?= htmlspecialchars($end, ENT_QUOTES) ?>',
        metode: '<?= htmlspecialchars($metode, ENT_QUOTES) ?>',
        kd_bangsal: '<?= htmlspecialchars($kd_bangsal, ENT_QUOTES) ?>',
        kd_sps: '<?= htmlspecialchars($kd_sps, ENT_QUOTES) ?>'
    });
    fetch('laporan_ppra_ddd.php?' + params.toString())
        .then(r => r.json())
        .then(res => {
            if (res.error) { body.innerHTML = `<p style="color:#dc3545;">Error: ${res.error}</p>`; return; }
            if (!res.data || !res.data.length) { body.innerHTML = '<p>Tidak ada data pasien.</p>'; return; }
            let html = `<table><thead><tr>
                <th>No</th><th>No. Rawat</th><th>No. RM</th><th>Nama Pasien</th>
                <th>Bangsal</th><th>KSM / DPJP</th><th class="num">Hari AB</th>
                <th class="num">Gram</th><th class="num">Total DDD</th><th class="center">Audit</th>
            </tr></thead><tbody>`;
            res.data.forEach((p, idx) => {
                const gyssensUrl = `audit_ppra_gyssens.php?no_rawat=${encodeURIComponent(p.no_rawat)}&atc=${encodeURIComponent(atc)}&rute=${encodeURIComponent(rute)}&start=<?= htmlspecialchars($start, ENT_QUOTES) ?>&end=<?= htmlspecialchars($end, ENT_QUOTES) ?>`;
                html += `<tr>
                    <td>${idx + 1}</td>
                    <td><code>${esc(p.no_rawat)}</code></td>
                    <td>${esc(p.no_rkm_medis)}</td>
                    <td><b>${esc(p.nm_pasien)}</b></td>
                    <td>${esc(p.nm_bangsal)}</td>
                    <td>${esc(p.nm_sps)}<br><small style="color:#666;">${esc(p.nm_dokter)}</small></td>
                    <td class="num">${p.hari_ab} hr</td>
                    <td class="num">${p.total_gram}</td>
                    <td class="num"><b>${p.total_ddd}</b></td>
                    <td class="center"><a href="${gyssensUrl}" class="btn btn-sm btn-primary">Audit Gyssens</a></td>
                </tr>`;
            });
            html += '</tbody></table>';
            body.innerHTML = html;
        })
        .catch(() => { body.innerHTML = '<p style="color:#dc3545;">Gagal memuat data.</p>'; });
}

function closeModal() { document.getElementById('detailModal').classList.remove('open'); }
document.getElementById('detailModal').addEventListener('click', e => { if (e.target.id === 'detailModal') closeModal(); });
function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}
</script>
</body>
</html>
