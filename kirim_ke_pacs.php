<?php
include 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// =========================================================================
// HELPER FUNCTIONS
// =========================================================================

function formatYmd($date) {
    if (empty($date) || $date === '0000-00-00') return '';
    return preg_replace('/[^0-9]/', '', substr($date, 0, 10));
}

function formatYmdHis($date, $time) {
    $d = formatYmd($date);
    if ($d === '') return '';
    $t = (!empty($time) && $time !== '00:00:00') ? preg_replace('/[^0-9]/', '', substr($time, 0, 8)) : '000000';
    $t = str_pad(substr($t, 0, 6), 6, '0');
    return $d . $t;
}

function mapSex($jk) {
    $jk = strtoupper(trim((string)$jk));
    if ($jk === 'L') return 'M';
    if ($jk === 'P') return 'F';
    return 'O';
}

function mapPatientClass($status) {
    $s = strtolower(trim((string)$status));
    return ($s === 'ranap') ? 'I' : 'O';
}

function detectModality($nm_perawatan, $english_name = '') {
    $text = strtoupper($nm_perawatan . ' ' . $english_name);
    if (preg_match('/\b(MSCT|CTSCAN|CT\s*SCAN|CT)\b/', $text) || strpos($text, 'CT-') !== false) {
        return 'CT';
    }
    if (preg_match('/\b(USG|ULTRASONO|DOPPLER|ECHO|US)\b/', $text)) {
        return 'US';
    }
    if (preg_match('/\b(MRI|MRA|MR)\b/', $text)) {
        return 'MR';
    }
    if (preg_match('/\b(PANORAMIC|CEPHALO|DENTAL)\b/', $text)) {
        return 'PX';
    }
    if (strpos($text, 'MAMMO') !== false) {
        return 'MG';
    }
    if (preg_match('/\b(FLUORO|C-ARM|IVP|BNO\s*IVP|HSG)\b/', $text)) {
        return 'RF';
    }
    return 'CR';
}

function cleanPhone($phone) {
    $p = preg_replace('/[^0-9+]/', '', (string)$phone);
    return substr($p, 0, 20);
}

function cutStr($str, $len) {
    return mb_substr(trim((string)$str), 0, $len, 'UTF-8');
}

function buildAccessionNumber($noorder, $kd_jenis_prw) {
    $clean_order = preg_replace('/^PR/i', '', trim((string)$noorder));
    return $clean_order . trim((string)$kd_jenis_prw);
}

function getDefaultRadiologist($koneksi) {
    $res = mysqli_query($koneksi, "SELECT s.kd_dokterrad AS kd_dokter, d.nm_dokter FROM set_pjlab s LEFT JOIN dokter d ON s.kd_dokterrad = d.kd_dokter LIMIT 1");
    if ($res && $row = mysqli_fetch_assoc($res)) {
        return [
            'kd_dokter' => $row['kd_dokter'] ?? '',
            'nm_dokter' => $row['nm_dokter'] ?? ''
        ];
    }
    return ['kd_dokter' => '', 'nm_dokter' => ''];
}

function getRadiologistList($koneksi) {
    $list = [];
    $sql = "SELECT kd_dokter, nm_dokter FROM dokter
            WHERE status = '1'
            ORDER BY (CASE WHEN nm_dokter LIKE '%Sp.Rad%' OR nm_dokter LIKE '%Rad%' THEN 0 ELSE 1 END), nm_dokter ASC";
    $res = mysqli_query($koneksi, $sql);
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $list[] = $row;
        }
    }
    return $list;
}

// Ambil detail lengkap satu permintaan radiologi untuk dipetakan ke order_table
function buildOrderPayload($koneksi, $noorder, $kd_jenis_prw, $attending_id = '', $modality_override = '', $accession_override = '') {
    $sql = "SELECT
                pr.noorder,
                pr.no_rawat,
                pr.tgl_permintaan,
                pr.jam_permintaan,
                pr.dokter_perujuk,
                pr.status AS status_permintaan,
                pr.informasi_tambahan,
                pr.diagnosa_klinis,
                ppr.kd_jenis_prw,
                jpr.nm_perawatan,
                rp.tgl_registrasi,
                rp.jam_reg,
                rp.kd_poli,
                rp.status_lanjut,
                pol.nm_poli,
                p.no_rkm_medis,
                p.nm_pasien,
                p.tgl_lahir,
                p.jk,
                p.no_tlp,
                d_ref.nm_dokter AS nm_dokter_perujuk,
                ssmr.display AS english_display,
                mmr.modality AS mapped_modality,
                (
                    SELECT b.nm_bangsal
                    FROM kamar_inap ki
                    INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                    INNER JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
                    WHERE ki.no_rawat = pr.no_rawat
                    ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                    LIMIT 1
                ) AS nm_bangsal_inap,
                (
                    SELECT k.kelas
                    FROM kamar_inap ki
                    INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                    WHERE ki.no_rawat = pr.no_rawat
                    ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                    LIMIT 1
                ) AS kelas_inap,
                (
                    SELECT COUNT(*)
                    FROM permintaan_pemeriksaan_radiologi ppr2
                    WHERE ppr2.noorder = pr.noorder
                ) AS jml_item_order,
                (
                    SELECT COUNT(*)
                    FROM permintaan_pemeriksaan_radiologi ppr3
                    WHERE ppr3.noorder = pr.noorder AND ppr3.kd_jenis_prw <= ppr.kd_jenis_prw
                ) AS urut_item_order,
                (
                    SELECT per.kd_dokter
                    FROM periksa_radiologi per
                    WHERE per.no_rawat = pr.no_rawat AND per.kd_jenis_prw = ppr.kd_jenis_prw
                    ORDER BY per.tgl_periksa DESC, per.jam DESC
                    LIMIT 1
                ) AS kd_dokter_periksa
            FROM permintaan_radiologi pr
            INNER JOIN permintaan_pemeriksaan_radiologi ppr ON pr.noorder = ppr.noorder
            INNER JOIN jns_perawatan_radiologi jpr ON ppr.kd_jenis_prw = jpr.kd_jenis_prw
            INNER JOIN reg_periksa rp ON pr.no_rawat = rp.no_rawat
            INNER JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
            LEFT JOIN poliklinik pol ON rp.kd_poli = pol.kd_poli
            LEFT JOIN dokter d_ref ON pr.dokter_perujuk = d_ref.kd_dokter
            LEFT JOIN satu_sehat_mapping_radiologi ssmr ON ppr.kd_jenis_prw = ssmr.kd_jenis_prw
            LEFT JOIN mapping_modality_radiologi mmr ON ppr.kd_jenis_prw = mmr.kd_jenis_prw
            WHERE pr.noorder = ? AND ppr.kd_jenis_prw = ?
            LIMIT 1";

    $stmt = mysqli_prepare($koneksi, $sql);
    if (!$stmt) return null;
    mysqli_stmt_bind_param($stmt, 'ss', $noorder, $kd_jenis_prw);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    if (!$row) return null;

    // Tentukan dokter penanggung jawab radiologi
    $doc_id = trim((string)$attending_id);
    if ($doc_id === '' && !empty($row['kd_dokter_periksa']) && $row['kd_dokter_periksa'] !== '-') {
        $doc_id = $row['kd_dokter_periksa'];
    }
    $doc_name = '';
    if ($doc_id === '') {
        $def = getDefaultRadiologist($koneksi);
        $doc_id = $def['kd_dokter'];
        $doc_name = $def['nm_dokter'];
    } else {
        $sd = mysqli_prepare($koneksi, "SELECT nm_dokter FROM dokter WHERE kd_dokter = ? LIMIT 1");
        if ($sd) {
            mysqli_stmt_bind_param($sd, 's', $doc_id);
            mysqli_stmt_execute($sd);
            $rd = mysqli_stmt_get_result($sd);
            if ($rd && $dr = mysqli_fetch_assoc($rd)) {
                $doc_name = $dr['nm_dokter'];
            }
            mysqli_stmt_close($sd);
        }
    }

    // Accession number: noorder tanpa awalan "PR" + kd_jenis_prw (contoh: PR20261211022 + 24001 => 2026121102224001)
    if (trim((string)$accession_override) !== '') {
        $accession = trim((string)$accession_override);
    } else {
        $accession = buildAccessionNumber($row['noorder'], $row['kd_jenis_prw']);
    }

    // Patient class & organisasi pengirim
    $is_ranap = (strtolower($row['status_permintaan']) === 'ranap' || strtolower($row['status_lanjut']) === 'ranap');
    $patient_class = $is_ranap ? 'I' : 'O';
    $entering_org = ($is_ranap && !empty($row['nm_bangsal_inap']))
        ? $row['nm_bangsal_inap']
        : ($row['nm_poli'] ?: $row['kd_poli']);

    // Ambulatory status (Emergency Y/N)
    $poli_upper = strtoupper(($row['kd_poli'] ?? '') . ' ' . ($row['nm_poli'] ?? ''));
    $ambulatory = (strpos($poli_upper, 'IGD') !== false || strpos($poli_upper, 'UGD') !== false) ? 'Y' : 'N';

    // VIP Indicator (Y/N)
    $kelas_upper = strtoupper((string)($row['kelas_inap'] ?? ''));
    $vip = (strpos($kelas_upper, 'VIP') !== false) ? 'Y' : 'N';

    // Relevant clinical info
    $clinical_parts = [];
    if (!empty(trim((string)$row['diagnosa_klinis'])) && trim((string)$row['diagnosa_klinis']) !== '-') {
        $clinical_parts[] = trim($row['diagnosa_klinis']);
    }
    if (!empty(trim((string)$row['informasi_tambahan'])) && trim((string)$row['informasi_tambahan']) !== '-') {
        $clinical_parts[] = trim($row['informasi_tambahan']);
    }
    $relevant_clinical = implode(' - ', $clinical_parts);

    // Procedure English name & Modality (prioritas: override dropdown -> mapping_modality_radiologi -> detectModality)
    $proc_name = trim((string)$row['nm_perawatan']);
    $proc_eng = !empty($row['english_display']) ? trim((string)$row['english_display']) : $proc_name;
    $mapped_mod = strtoupper(trim((string)($row['mapped_modality'] ?? '')));
    if (trim((string)$modality_override) !== '') {
        $modality = strtoupper(trim((string)$modality_override));
    } elseif ($mapped_mod !== '') {
        $modality = $mapped_mod;
    } else {
        $modality = detectModality($proc_name, $proc_eng);
    }

    return [
        'no_rawat'                 => cutStr($row['no_rawat'], 17),
        'pid'                      => cutStr($row['no_rkm_medis'], 10),
        'name'                     => cutStr($row['nm_pasien'], 100),
        'accessionnumber'          => cutStr($accession, 225),
        'namealias'                => cutStr($row['nm_pasien'], 100),
        'birthdate'                => cutStr(formatYmd($row['tgl_lahir']), 15),
        'sex'                      => mapSex($row['jk']),
        'patientclass'             => $patient_class,
        'attendingdoctorid'        => cutStr($doc_id, 11),
        'attendingdoctorname'      => cutStr($doc_name, 50),
        'referringdoctorid'        => cutStr($row['dokter_perujuk'], 11),
        'referringdoctorname'      => cutStr($row['nm_dokter_perujuk'] ?: $row['dokter_perujuk'], 100),
        'ambulatorystatus'         => $ambulatory,
        'vipindicator'             => $vip,
        'admitdate'                => formatYmdHis($row['tgl_registrasi'], $row['jam_reg']),
        'status'                   => 'NW',
        'effectivedate'            => formatYmdHis($row['tgl_permintaan'], $row['jam_permintaan']),
        'relevantclinicalinfo'     => cutStr($relevant_clinical, 2048),
        'procedure'                => cutStr($row['kd_jenis_prw'], 50),
        'procedurename'            => cutStr($proc_name, 1024),
        'procedureenglishname'     => cutStr($proc_eng, 1024),
        'modality'                 => cutStr($modality, 50),
        'enteringoganization'      => cutStr($entering_org, 100),
        'specifiedradiologistid'   => $doc_id !== '' ? cutStr($doc_id, 11) : null,
        'specifiedradiologistname' => $doc_name !== '' ? cutStr($doc_name, 100) : null,
        'phonenumber'              => cleanPhone($row['no_tlp']),
        'servicerequest'           => 1
    ];
}

function insertOrderToPacs($koneksi, $payload) {
    // Cek duplikat berdasarkan (no_rawat + procedure) atau accessionnumber
    $chk = mysqli_prepare($koneksi, "SELECT id, accessionnumber, status FROM order_table WHERE (no_rawat = ? AND `procedure` = ?) OR accessionnumber = ? LIMIT 1");
    if (!$chk) {
        return ['ok' => false, 'msg' => 'Gagal prepare cek duplikat: ' . mysqli_error($koneksi)];
    }
    mysqli_stmt_bind_param($chk, 'sss', $payload['no_rawat'], $payload['procedure'], $payload['accessionnumber']);
    mysqli_stmt_execute($chk);
    $res_chk = mysqli_stmt_get_result($chk);
    if ($res_chk && $dup = mysqli_fetch_assoc($res_chk)) {
        mysqli_stmt_close($chk);
        return ['ok' => false, 'duplicate' => true, 'msg' => "Sudah pernah dikirim (ID #{$dup['id']}, Accession: {$dup['accessionnumber']}, Status: {$dup['status']})."];
    }
    mysqli_stmt_close($chk);

    mysqli_begin_transaction($koneksi);
    try {
        // Generate ID urut berikutnya secara aman
        $q_max = mysqli_query($koneksi, "SELECT COALESCE(MAX(id), 0) AS max_id FROM order_table FOR UPDATE");
        if (!$q_max) {
            throw new Exception('Gagal mengambil ID terakhir: ' . mysqli_error($koneksi));
        }
        $r_max = mysqli_fetch_assoc($q_max);
        $next_id = ((int)$r_max['max_id']) + 1;

        $sql_ins = "INSERT INTO order_table (
                        id,
                        no_rawat,
                        pid,
                        name,
                        accessionnumber,
                        namealias,
                        birthdate,
                        sex,
                        patientclass,
                        attendingdoctorid,
                        attendingdoctorname,
                        referringdoctorid,
                        referringdoctorname,
                        ambulatorystatus,
                        vipindicator,
                        admitdate,
                        status,
                        effectivedate,
                        relevantclinicalinfo,
                        `procedure`,
                        procedurename,
                        procedureenglishname,
                        modality,
                        enteringoganization,
                        specifiedradiologistid,
                        specifiedradiologistname,
                        phonenumber,
                        servicerequest
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $stmt = mysqli_prepare($koneksi, $sql_ins);
        if (!$stmt) {
            throw new Exception('Gagal prepare insert: ' . mysqli_error($koneksi));
        }

        $types = 'i' . str_repeat('s', 26) . 'i';
        mysqli_stmt_bind_param(
            $stmt,
            $types,
            $next_id,
            $payload['no_rawat'],
            $payload['pid'],
            $payload['name'],
            $payload['accessionnumber'],
            $payload['namealias'],
            $payload['birthdate'],
            $payload['sex'],
            $payload['patientclass'],
            $payload['attendingdoctorid'],
            $payload['attendingdoctorname'],
            $payload['referringdoctorid'],
            $payload['referringdoctorname'],
            $payload['ambulatorystatus'],
            $payload['vipindicator'],
            $payload['admitdate'],
            $payload['status'],
            $payload['effectivedate'],
            $payload['relevantclinicalinfo'],
            $payload['procedure'],
            $payload['procedurename'],
            $payload['procedureenglishname'],
            $payload['modality'],
            $payload['enteringoganization'],
            $payload['specifiedradiologistid'],
            $payload['specifiedradiologistname'],
            $payload['phonenumber'],
            $payload['servicerequest']
        );

        if (!mysqli_stmt_execute($stmt)) {
            $err = mysqli_stmt_error($stmt);
            mysqli_stmt_close($stmt);
            throw new Exception('Gagal menyimpan ke order_table: ' . $err);
        }
        mysqli_stmt_close($stmt);
        mysqli_commit($koneksi);

        return ['ok' => true, 'id' => $next_id, 'accessionnumber' => $payload['accessionnumber']];
    } catch (Exception $e) {
        mysqli_rollback($koneksi);
        return ['ok' => false, 'msg' => $e->getMessage()];
    }
}

// =========================================================================
// AJAX ENDPOINTS
// =========================================================================
if (isset($_REQUEST['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $ajax = $_REQUEST['ajax'];

    // 1. Preview payload 42 field sebelum dikirim
    if ($ajax === 'preview') {
        $noorder = $_GET['noorder'] ?? '';
        $kd_jenis_prw = $_GET['kd_jenis_prw'] ?? '';
        $attending_id = $_GET['attending_id'] ?? '';
        $modality = $_GET['modality'] ?? '';

        $payload = buildOrderPayload($koneksi, $noorder, $kd_jenis_prw, $attending_id, $modality);
        if (!$payload) {
            echo json_encode(['ok' => false, 'msg' => 'Data permintaan radiologi tidak ditemukan.']);
            exit;
        }

        // Hitung preview next ID
        $q_max = mysqli_query($koneksi, "SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM order_table");
        $next_id = ($q_max && $rm = mysqli_fetch_assoc($q_max)) ? (int)$rm['next_id'] : 1;

        echo json_encode(['ok' => true, 'next_id' => $next_id, 'payload' => $payload]);
        exit;
    }

    // 2. Kirim 1 item ke order_table
    if ($ajax === 'kirim_satu' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $noorder = $_POST['noorder'] ?? '';
        $kd_jenis_prw = $_POST['kd_jenis_prw'] ?? '';
        $attending_id = $_POST['attending_id'] ?? '';
        $modality = $_POST['modality'] ?? '';
        $accession = $_POST['accessionnumber'] ?? '';

        $payload = buildOrderPayload($koneksi, $noorder, $kd_jenis_prw, $attending_id, $modality, $accession);
        if (!$payload) {
            echo json_encode(['ok' => false, 'msg' => 'Data permintaan tidak ditemukan di database.']);
            exit;
        }
        $res = insertOrderToPacs($koneksi, $payload);
        echo json_encode($res);
        exit;
    }

    // 3. Kirim banyak (batch) ke order_table
    if ($ajax === 'kirim_batch' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $items_json = $_POST['items'] ?? '[]';
        $attending_id = $_POST['attending_id'] ?? '';
        $items = json_decode($items_json, true);

        if (!is_array($items) || count($items) === 0) {
            echo json_encode(['ok' => false, 'msg' => 'Tidak ada item yang dipilih.']);
            exit;
        }

        $berhasil = 0;
        $duplikat = 0;
        $gagal = 0;
        $errors = [];

        foreach ($items as $it) {
            $noorder = $it['noorder'] ?? '';
            $kd_jenis_prw = $it['kd_jenis_prw'] ?? '';
            $modality = $it['modality'] ?? '';
            if ($noorder === '' || $kd_jenis_prw === '') continue;

            $payload = buildOrderPayload($koneksi, $noorder, $kd_jenis_prw, $attending_id, $modality);
            if (!$payload) {
                $gagal++;
                $errors[] = "$noorder / $kd_jenis_prw: data tidak ditemukan";
                continue;
            }
            $res = insertOrderToPacs($koneksi, $payload);
            if ($res['ok']) {
                $berhasil++;
            } elseif (!empty($res['duplicate'])) {
                $duplikat++;
            } else {
                $gagal++;
                $errors[] = "$noorder / $kd_jenis_prw: " . ($res['msg'] ?? 'error');
            }
        }

        echo json_encode([
            'ok' => true,
            'berhasil' => $berhasil,
            'duplikat' => $duplikat,
            'gagal' => $gagal,
            'errors' => $errors
        ]);
        exit;
    }

    // 4. Detail baris di order_table
    if ($ajax === 'detail_order') {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $stmt = mysqli_prepare($koneksi, "SELECT * FROM order_table WHERE id = ? LIMIT 1");
        if (!$stmt) {
            echo json_encode(['ok' => false, 'msg' => mysqli_error($koneksi)]);
            exit;
        }
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);

        if (!$row) {
            echo json_encode(['ok' => false, 'msg' => 'Data order_table tidak ditemukan.']);
            exit;
        }
        echo json_encode(['ok' => true, 'data' => $row]);
        exit;
    }

    // 5. Hapus baris dari order_table
    if ($ajax === 'hapus_order' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $stmt = mysqli_prepare($koneksi, "DELETE FROM order_table WHERE id = ? LIMIT 1");
        if (!$stmt) {
            echo json_encode(['ok' => false, 'msg' => mysqli_error($koneksi)]);
            exit;
        }
        mysqli_stmt_bind_param($stmt, 'i', $id);
        $ok = mysqli_stmt_execute($stmt);
        $affected = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);

        echo json_encode([
            'ok' => ($ok && $affected > 0),
            'msg' => ($ok && $affected > 0) ? 'Data order berhasil dihapus.' : 'Data gagal dihapus atau sudah tidak ada.'
        ]);
        exit;
    }

    echo json_encode(['ok' => false, 'msg' => 'Aksi tidak dikenal.']);
    exit;
}

// =========================================================================
// FILTER & DATA LOADING UNTUK HALAMAN UTAMA
// =========================================================================
$tgl_awal = isset($_GET['tgl_awal']) && $_GET['tgl_awal'] !== '' ? $_GET['tgl_awal'] : date('Y-m-d');
$tgl_akhir = isset($_GET['tgl_akhir']) && $_GET['tgl_akhir'] !== '' ? $_GET['tgl_akhir'] : date('Y-m-d');
$filter_status = isset($_GET['status']) ? $_GET['status'] : '';
$filter_kirim = isset($_GET['status_kirim']) ? $_GET['status_kirim'] : '';
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';
$active_tab = isset($_GET['tab']) && $_GET['tab'] === 'terkirim' ? 'terkirim' : 'permintaan';

$default_rad = getDefaultRadiologist($koneksi);
$selected_rad = isset($_GET['dokter_rad']) ? $_GET['dokter_rad'] : $default_rad['kd_dokter'];
$radiologist_list = getRadiologistList($koneksi);

// Query daftar permintaan radiologi
$where = ["pr.tgl_permintaan BETWEEN ? AND ?"];
$params = [$tgl_awal, $tgl_akhir];
$types = 'ss';

if ($filter_status === 'ralan' || $filter_status === 'ranap') {
    $where[] = "pr.status = ?";
    $params[] = $filter_status;
    $types .= 's';
}

if ($keyword !== '') {
    $kw = '%' . $keyword . '%';
    $where[] = "(pr.noorder LIKE ? OR pr.no_rawat LIKE ? OR p.no_rkm_medis LIKE ? OR p.nm_pasien LIKE ? OR jpr.nm_perawatan LIKE ?)";
    array_push($params, $kw, $kw, $kw, $kw, $kw);
    $types .= 'sssss';
}

$sql_list = "SELECT
                pr.noorder,
                pr.no_rawat,
                pr.tgl_permintaan,
                pr.jam_permintaan,
                pr.dokter_perujuk,
                pr.status AS status_permintaan,
                pr.informasi_tambahan,
                pr.diagnosa_klinis,
                ppr.kd_jenis_prw,
                jpr.nm_perawatan,
                rp.kd_poli,
                rp.status_lanjut,
                pol.nm_poli,
                p.no_rkm_medis,
                p.nm_pasien,
                p.tgl_lahir,
                p.jk,
                p.no_tlp,
                d_ref.nm_dokter AS nm_dokter_perujuk,
                ssmr.display AS english_display,
                mmr.modality AS mapped_modality,
                (
                    SELECT b.nm_bangsal
                    FROM kamar_inap ki
                    INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                    INNER JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
                    WHERE ki.no_rawat = pr.no_rawat
                    ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                    LIMIT 1
                ) AS nm_bangsal_inap,
                (
                    SELECT k.kelas
                    FROM kamar_inap ki
                    INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                    WHERE ki.no_rawat = pr.no_rawat
                    ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                    LIMIT 1
                ) AS kelas_inap,
                ot.id AS pacs_id,
                ot.accessionnumber AS pacs_accession,
                ot.status AS pacs_status,
                ot.modality AS pacs_modality,
                ot.approver AS pacs_approver,
                mmr.modality AS mapped_modality
            FROM permintaan_radiologi pr
            INNER JOIN permintaan_pemeriksaan_radiologi ppr ON pr.noorder = ppr.noorder
            INNER JOIN jns_perawatan_radiologi jpr ON ppr.kd_jenis_prw = jpr.kd_jenis_prw
            INNER JOIN reg_periksa rp ON pr.no_rawat = rp.no_rawat
            INNER JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
            LEFT JOIN poliklinik pol ON rp.kd_poli = pol.kd_poli
            LEFT JOIN dokter d_ref ON pr.dokter_perujuk = d_ref.kd_dokter
            LEFT JOIN satu_sehat_mapping_radiologi ssmr ON ppr.kd_jenis_prw = ssmr.kd_jenis_prw
            LEFT JOIN mapping_modality_radiologi mmr ON ppr.kd_jenis_prw = mmr.kd_jenis_prw
            LEFT JOIN order_table ot ON ot.no_rawat = pr.no_rawat AND ot.`procedure` = ppr.kd_jenis_prw
            WHERE " . implode(' AND ', $where) . "
            ORDER BY pr.tgl_permintaan DESC, pr.jam_permintaan DESC, pr.noorder DESC
            LIMIT 500";

$permintaan_rows = [];
$stmt_list = mysqli_prepare($koneksi, $sql_list);
if ($stmt_list) {
    mysqli_stmt_bind_param($stmt_list, $types, ...$params);
    mysqli_stmt_execute($stmt_list);
    $res_list = mysqli_stmt_get_result($stmt_list);
    if ($res_list) {
        while ($r = mysqli_fetch_assoc($res_list)) {
            $is_sent = !empty($r['pacs_id']);
            if ($filter_kirim === 'belum' && $is_sent) continue;
            if ($filter_kirim === 'sudah' && !$is_sent) continue;
            $permintaan_rows[] = $r;
        }
    }
    mysqli_stmt_close($stmt_list);
}

$total_permintaan = count($permintaan_rows);
$total_sudah = 0;
$total_belum = 0;
foreach ($permintaan_rows as $pr_item) {
    if (!empty($pr_item['pacs_id'])) $total_sudah++;
    else $total_belum++;
}

// Query monitoring order_table
$ot_where = [];
$ot_params = [];
$ot_types = '';

$tgl_awal_ymd = formatYmd($tgl_awal) . '000000';
$tgl_akhir_ymd = formatYmd($tgl_akhir) . '235959';
$ot_where[] = "((effectivedate BETWEEN ? AND ?) OR (effectivedate IS NULL OR effectivedate = ''))";
$ot_params[] = $tgl_awal_ymd;
$ot_params[] = $tgl_akhir_ymd;
$ot_types .= 'ss';

if ($keyword !== '') {
    $kw = '%' . $keyword . '%';
    $ot_where[] = "(no_rawat LIKE ? OR pid LIKE ? OR name LIKE ? OR accessionnumber LIKE ? OR procedurename LIKE ?)";
    array_push($ot_params, $kw, $kw, $kw, $kw, $kw);
    $ot_types .= 'sssss';
}

$sql_ot = "SELECT * FROM order_table WHERE " . implode(' AND ', $ot_where) . " ORDER BY id DESC LIMIT 500";
$order_table_rows = [];
$stmt_ot = mysqli_prepare($koneksi, $sql_ot);
if ($stmt_ot) {
    mysqli_stmt_bind_param($stmt_ot, $ot_types, ...$ot_params);
    mysqli_stmt_execute($stmt_ot);
    $res_ot = mysqli_stmt_get_result($stmt_ot);
    if ($res_ot) {
        while ($r = mysqli_fetch_assoc($res_ot)) {
            $order_table_rows[] = $r;
        }
    }
    mysqli_stmt_close($stmt_ot);
}

$modality_options = ['DX', 'CR', 'CT', 'US', 'MR', 'PX', 'MG', 'RF', 'XA', 'OT'];
if ($res_mod = @mysqli_query($koneksi, "SELECT DISTINCT UPPER(TRIM(modality)) AS m FROM mapping_modality_radiologi WHERE modality IS NOT NULL AND TRIM(modality) <> '' ORDER BY m ASC")) {
    while ($rm = mysqli_fetch_assoc($res_mod)) {
        if (!in_array($rm['m'], $modality_options, true)) {
            $modality_options[] = $rm['m'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kirim Order Radiologi ke PACS - RSUD Pringsewu</title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            margin: 0;
            padding: 16px;
            background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%);
            min-height: 100vh;
            color: #1e293b;
        }
        .container {
            max-width: 1500px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 12px 35px rgba(0,0,0,0.28);
            overflow: hidden;
        }
        .header {
            background: linear-gradient(45deg, #0284c7, #0369a1);
            color: white;
            padding: 22px 28px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .header h1 { margin: 0; font-size: 24px; }
        .header p { margin: 4px 0 0; opacity: 0.9; font-size: 13.5px; }
        .btn-back {
            background: rgba(255,255,255,0.18);
            color: white;
            padding: 9px 16px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            font-size: 13px;
            border: 1px solid rgba(255,255,255,0.3);
        }
        .btn-back:hover { background: rgba(255,255,255,0.28); }
        .content { padding: 22px 26px; }

        /* Summary Cards */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 14px;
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
        .stat-total { background: linear-gradient(45deg, #2563eb, #1d4ed8); }
        .stat-belum { background: linear-gradient(45deg, #d97706, #b45309); }
        .stat-sudah { background: linear-gradient(45deg, #059669, #047857); }
        .stat-ot { background: linear-gradient(45deg, #4f46e5, #4338ca); }
        .stat-label { font-size: 12.5px; opacity: 0.92; }
        .stat-value { font-size: 26px; font-weight: 800; margin-top: 2px; }
        .stat-icon { font-size: 30px; opacity: 0.85; }

        /* Filter Bar */
        .filter-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 18px;
            margin-bottom: 18px;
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
            border-color: #0284c7;
        }

        /* Tabs */
        .tabs {
            display: flex;
            gap: 8px;
            border-bottom: 2px solid #e2e8f0;
            margin-bottom: 16px;
        }
        .tab-btn {
            padding: 11px 20px;
            border: none;
            background: transparent;
            font-size: 14px;
            font-weight: 700;
            color: #64748b;
            cursor: pointer;
            border-bottom: 3px solid transparent;
            margin-bottom: -2px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .tab-btn.active {
            color: #0284c7;
            border-bottom-color: #0284c7;
        }
        .tab-badge {
            background: #e2e8f0;
            color: #334155;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 11.5px;
        }
        .tab-btn.active .tab-badge {
            background: #e0f2fe;
            color: #0369a1;
        }

        /* Toolbar */
        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 12px;
        }

        /* Buttons */
        .btn {
            padding: 9px 16px;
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
        .btn:disabled { opacity: 0.55; cursor: not-allowed; transform: none; }
        .btn-primary { background: #0284c7; color: white; }
        .btn-success { background: #059669; color: white; }
        .btn-warning { background: #d97706; color: white; }
        .btn-danger { background: #dc2626; color: white; }
        .btn-secondary { background: #64748b; color: white; }
        .btn-outline { background: #fff; color: #0284c7; border: 1.5px solid #0284c7; }
        .btn-sm { padding: 6px 10px; font-size: 12px; }

        /* Table */
        .table-wrap {
            overflow-x: auto;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            max-height: 64vh;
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
        tbody tr:hover { background: #eff6ff; }

        .badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }
        .badge-ralan { background: #dbeafe; color: #1d4ed8; }
        .badge-ranap { background: #fef3c7; color: #b45309; }
        .badge-igd { background: #fee2e2; color: #b91c1c; }
        .badge-vip { background: #f3e8ff; color: #7e22ce; }
        .badge-nw { background: #dcfce7; color: #15803d; }
        .badge-ap { background: #e0e7ff; color: #3730a3; }
        .badge-pending { background: #ffedd5; color: #c2410c; }

        .select-modality {
            padding: 5px 7px;
            border: 1.5px solid #94a3b8;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
            background: #fff;
        }
        .no-data {
            text-align: center;
            padding: 40px 20px;
            color: #64748b;
            font-style: italic;
        }

        /* Modal */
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
            max-width: 820px;
            max-height: 88vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 20px 50px rgba(0,0,0,0.35);
        }
        .modal-header {
            background: linear-gradient(45deg, #0284c7, #0369a1);
            color: white;
            padding: 15px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-header h3 { margin: 0; font-size: 16px; }
        .modal-close {
            background: transparent;
            border: none;
            color: white;
            font-size: 22px;
            cursor: pointer;
            line-height: 1;
        }
        .modal-body {
            padding: 18px 20px;
            overflow-y: auto;
        }
        .modal-footer {
            padding: 12px 20px;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }
        .kv-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        .kv-table th, .kv-table td { padding: 7px 10px; border: 1px solid #e2e8f0; text-align: left; }
        .kv-table th { background: #f1f5f9; color: #334155; width: 35%; }
        .kv-empty { color: #94a3b8; font-style: italic; }

        /* Toast */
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
            box-shadow: 0 8px 24px rgba(0,0,0,0.25);
            display: none;
            max-width: 420px;
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h1>📡 Bridge SIMRS ➔ PACS (order_table)</h1>
            <p>Kirim permintaan pemeriksaan radiologi dari SIMRS ke tabel jembatan <strong>order_table</strong> & pantau status dari PACS</p>
        </div>
        <a href="index.php" class="btn-back">← Kembali ke Menu Utama</a>
    </div>

    <div class="content">
        <!-- Ringkasan -->
        <div class="stats-grid">
            <div class="stat-card stat-total">
                <div>
                    <div class="stat-label">Total Permintaan (Filter)</div>
                    <div class="stat-value"><?= number_format($total_permintaan) ?></div>
                </div>
                <div class="stat-icon">📋</div>
            </div>
            <div class="stat-card stat-belum">
                <div>
                    <div class="stat-label">Belum Dikirim ke PACS</div>
                    <div class="stat-value"><?= number_format($total_belum) ?></div>
                </div>
                <div class="stat-icon">⏳</div>
            </div>
            <div class="stat-card stat-sudah">
                <div>
                    <div class="stat-label">Sudah Dikirim ke PACS</div>
                    <div class="stat-value"><?= number_format($total_sudah) ?></div>
                </div>
                <div class="stat-icon">✅</div>
            </div>
            <div class="stat-card stat-ot">
                <div>
                    <div class="stat-label">Data di order_table</div>
                    <div class="stat-value"><?= number_format(count($order_table_rows)) ?></div>
                </div>
                <div class="stat-icon">🗄️</div>
            </div>
        </div>

        <!-- Filter Form -->
        <form method="GET" class="filter-box" id="filterForm">
            <input type="hidden" name="tab" id="inputTab" value="<?= htmlspecialchars($active_tab) ?>">
            <div class="filter-grid">
                <div class="form-group">
                    <label for="tgl_awal">📅 Tanggal Awal</label>
                    <input type="date" id="tgl_awal" name="tgl_awal" value="<?= htmlspecialchars($tgl_awal) ?>">
                </div>
                <div class="form-group">
                    <label for="tgl_akhir">📅 Tanggal Akhir</label>
                    <input type="date" id="tgl_akhir" name="tgl_akhir" value="<?= htmlspecialchars($tgl_akhir) ?>">
                </div>
                <div class="form-group">
                    <label for="status">🏥 Rawat Jalan / Inap</label>
                    <select id="status" name="status">
                        <option value="">-- Semua --</option>
                        <option value="ralan" <?= $filter_status === 'ralan' ? 'selected' : '' ?>>Rawat Jalan (O)</option>
                        <option value="ranap" <?= $filter_status === 'ranap' ? 'selected' : '' ?>>Rawat Inap (I)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="status_kirim">📡 Status Kirim PACS</label>
                    <select id="status_kirim" name="status_kirim">
                        <option value="">-- Semua --</option>
                        <option value="belum" <?= $filter_kirim === 'belum' ? 'selected' : '' ?>>Belum Dikirim</option>
                        <option value="sudah" <?= $filter_kirim === 'sudah' ? 'selected' : '' ?>>Sudah Dikirim</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="keyword">🔎 Cari Pasien / Order / Tindakan</label>
                    <input type="text" id="keyword" name="keyword" placeholder="No.Order, No.Rawat, RM, Nama..." value="<?= htmlspecialchars($keyword) ?>">
                </div>
                <div class="form-group">
                    <label for="dokter_rad">👨‍⚕️ Dokter PJ Radiologi (Default)</label>
                    <select id="dokter_rad" name="dokter_rad">
                        <option value="">-- Otomatis (Setting PJ Rad) --</option>
                        <?php foreach ($radiologist_list as $doc): ?>
                            <option value="<?= htmlspecialchars($doc['kd_dokter']) ?>" <?= $selected_rad === $doc['kd_dokter'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($doc['kd_dokter'] . ' - ' . $doc['nm_dokter']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <button type="submit" class="btn btn-primary" style="justify-content:center;">🔍 Tampilkan</button>
                </div>
            </div>
        </form>

        <!-- Tabs -->
        <div class="tabs">
            <?php
            $q_base = http_build_query([
                'tgl_awal' => $tgl_awal,
                'tgl_akhir' => $tgl_akhir,
                'status' => $filter_status,
                'status_kirim' => $filter_kirim,
                'keyword' => $keyword,
                'dokter_rad' => $selected_rad
            ]);
            ?>
            <a href="kirim_ke_pacs.php?<?= $q_base ?>&tab=permintaan" class="tab-btn <?= $active_tab === 'permintaan' ? 'active' : '' ?>">
                📤 Permintaan Radiologi (Siap Kirim) <span class="tab-badge"><?= $total_permintaan ?></span>
            </a>
            <a href="kirim_ke_pacs.php?<?= $q_base ?>&tab=terkirim" class="tab-btn <?= $active_tab === 'terkirim' ? 'active' : '' ?>">
                🗄️ Monitoring order_table (PACS) <span class="tab-badge"><?= count($order_table_rows) ?></span>
            </a>
        </div>

        <!-- TAB 1: DAFTAR PERMINTAAN RADIOLOGI -->
        <?php if ($active_tab === 'permintaan'): ?>
            <div class="toolbar">
                <div style="font-size:13px; color:#475569;">
                    Centang baris yang belum dikirim lalu tekan <strong>Kirim Terpilih ke PACS</strong>, atau kirim satu per satu.
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="btn btn-success" id="btnKirimBatch" onclick="kirimTerpilih()">🚀 Kirim Terpilih ke PACS (<span id="selectedCount">0</span>)</button>
                </div>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th style="text-align:center; width:36px;">
                                <input type="checkbox" id="checkAll" title="Pilih semua yang belum dikirim">
                            </th>
                            <th>No. Order / Waktu</th>
                            <th>No. Rawat & Pasien</th>
                            <th>Kelas & Pengirim</th>
                            <th>Dokter Perujuk</th>
                            <th>Pemeriksaan & Klinis</th>
                            <th>Modality</th>
                            <th>Status PACS</th>
                            <th style="text-align:center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($permintaan_rows)): ?>
                        <tr><td colspan="9" class="no-data">Tidak ada data permintaan radiologi sesuai filter tanggal/kriteria.</td></tr>
                    <?php else: ?>
                        <?php foreach ($permintaan_rows as $r):
                            $is_sent = !empty($r['pacs_id']);
                            $is_ranap = (strtolower($r['status_permintaan']) === 'ranap' || strtolower($r['status_lanjut']) === 'ranap');
                            $entering_org = ($is_ranap && !empty($r['nm_bangsal_inap'])) ? $r['nm_bangsal_inap'] : ($r['nm_poli'] ?: $r['kd_poli']);
                            $poli_upper = strtoupper(($r['kd_poli'] ?? '') . ' ' . ($r['nm_poli'] ?? ''));
                            $is_igd = (strpos($poli_upper, 'IGD') !== false || strpos($poli_upper, 'UGD') !== false);
                            $is_vip = (strpos(strtoupper((string)($r['kelas_inap'] ?? '')), 'VIP') !== false);
                            $mapped_mod = strtoupper(trim((string)($r['mapped_modality'] ?? '')));
                            $is_from_mapping = ($mapped_mod !== '');
                            if (!empty($r['pacs_modality'])) {
                                $auto_mod = strtoupper(trim((string)$r['pacs_modality']));
                            } elseif ($is_from_mapping) {
                                $auto_mod = $mapped_mod;
                            } else {
                                $auto_mod = detectModality($r['nm_perawatan'], $r['english_display'] ?? '');
                            }
                            $row_key = htmlspecialchars($r['noorder'] . '|' . $r['kd_jenis_prw']);
                        ?>
                        <tr data-noorder="<?= htmlspecialchars($r['noorder']) ?>" data-kd="<?= htmlspecialchars($r['kd_jenis_prw']) ?>">
                            <td style="text-align:center;">
                                <?php if (!$is_sent): ?>
                                    <input type="checkbox" class="row-check" value="<?= $row_key ?>">
                                <?php else: ?>
                                    ✅
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;">
                                <strong><?= htmlspecialchars($r['noorder']) ?></strong><br>
                                <small style="color:#64748b;"><?= htmlspecialchars($r['tgl_permintaan'] . ' ' . $r['jam_permintaan']) ?></small>
                            </td>
                            <td>
                                <div style="font-weight:700; color:#0f172a;"><?= htmlspecialchars($r['nm_pasien']) ?></div>
                                <div style="font-size:12px; color:#0369a1; font-family:monospace;">
                                    RM: <?= htmlspecialchars($r['no_rkm_medis']) ?> | <?= htmlspecialchars($r['no_rawat']) ?>
                                </div>
                                <small style="color:#64748b;">
                                    <?= mapSex($r['jk']) ?> • Lahir: <?= htmlspecialchars($r['tgl_lahir']) ?>
                                    <?= !empty($r['no_tlp']) ? ' • HP: ' . htmlspecialchars($r['no_tlp']) : '' ?>
                                </small>
                            </td>
                            <td>
                                <span class="badge <?= $is_ranap ? 'badge-ranap' : 'badge-ralan' ?>">
                                    <?= $is_ranap ? 'I - Ranap' : 'O - Ralan' ?>
                                </span>
                                <?php if ($is_igd): ?>
                                    <span class="badge badge-igd">IGD (Y)</span>
                                <?php endif; ?>
                                <?php if ($is_vip): ?>
                                    <span class="badge badge-vip">VIP (Y)</span>
                                <?php endif; ?>
                                <div style="margin-top:4px; font-size:12px; color:#334155;">
                                    <?= htmlspecialchars($entering_org) ?>
                                </div>
                            </td>
                            <td>
                                <strong><?= htmlspecialchars($r['nm_dokter_perujuk'] ?: '-') ?></strong><br>
                                <small style="color:#64748b;">Kode: <?= htmlspecialchars($r['dokter_perujuk']) ?></small>
                            </td>
                            <td>
                                <strong><?= htmlspecialchars($r['nm_perawatan']) ?></strong>
                                <div style="font-size:11.5px; color:#64748b;">Kode: <?= htmlspecialchars($r['kd_jenis_prw']) ?></div>
                                <?php if (!empty($r['diagnosa_klinis']) || !empty($r['informasi_tambahan'])): ?>
                                    <div style="font-size:11.5px; color:#475569; margin-top:3px;">
                                        <em>Klinis: <?= htmlspecialchars(trim($r['diagnosa_klinis'] . ' ' . $r['informasi_tambahan'])) ?></em>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!$is_sent): ?>
                                    <select class="select-modality" data-row-mod>
                                        <?php foreach ($modality_options as $mo): ?>
                                            <option value="<?= htmlspecialchars($mo) ?>" <?= $auto_mod === $mo ? 'selected' : '' ?>><?= htmlspecialchars($mo) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div style="font-size:10.5px; margin-top:3px; color:<?= $is_from_mapping ? '#059669' : '#d97706' ?>;">
                                        <?= $is_from_mapping ? '✓ Mapping DB' : '⚠ Auto (belum dimap)' ?>
                                    </div>
                                <?php else: ?>
                                    <span class="badge badge-ap"><?= htmlspecialchars($auto_mod) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($is_sent): ?>
                                    <span class="badge <?= strtoupper((string)$r['pacs_status']) === 'AP' ? 'badge-ap' : 'badge-nw' ?>">
                                        <?= htmlspecialchars($r['pacs_status'] ?: 'NW') ?> (ID #<?= (int)$r['pacs_id'] ?>)
                                    </span>
                                    <div style="font-size:11px; color:#475569; margin-top:3px;">Acc: <?= htmlspecialchars($r['pacs_accession']) ?></div>
                                <?php else: ?>
                                    <span class="badge badge-pending">Belum Dikirim</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center; white-space:nowrap;">
                                <button type="button" class="btn btn-outline btn-sm"
                                        onclick="previewOrder(this)"
                                        title="Lihat detail field yang akan dikirim">
                                    👁️ Preview
                                </button>
                                <?php if (!$is_sent): ?>
                                    <button type="button" class="btn btn-success btn-sm"
                                            onclick="kirimSatu(this)">
                                        🚀 Kirim
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-primary btn-sm"
                                            onclick="lihatOrderTable(<?= (int)$r['pacs_id'] ?>)">
                                        📄 Order
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <!-- TAB 2: MONITORING ORDER_TABLE -->
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Status</th>
                            <th>Accession No.</th>
                            <th>No. Rawat & Pasien</th>
                            <th>Pemeriksaan & Modality</th>
                            <th>Pengirim & Dokter</th>
                            <th>Waktu Order</th>
                            <th>Balasan PACS (Study / Approve / URL)</th>
                            <th style="text-align:center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($order_table_rows)): ?>
                        <tr><td colspan="9" class="no-data">Belum ada data pada `order_table` untuk rentang tanggal ini.</td></tr>
                    <?php else: ?>
                        <?php foreach ($order_table_rows as $ot): ?>
                        <tr>
                            <td><strong>#<?= (int)$ot['id'] ?></strong></td>
                            <td>
                                <span class="badge <?= strtoupper((string)$ot['status']) === 'AP' ? 'badge-ap' : 'badge-nw' ?>">
                                    <?= htmlspecialchars($ot['status'] ?: '-') ?>
                                </span>
                            </td>
                            <td style="font-family:monospace; font-weight:700;"><?= htmlspecialchars($ot['accessionnumber']) ?></td>
                            <td>
                                <strong><?= htmlspecialchars($ot['name']) ?></strong><br>
                                <small style="color:#0369a1; font-family:monospace;">RM: <?= htmlspecialchars($ot['pid']) ?> | <?= htmlspecialchars($ot['no_rawat']) ?></small><br>
                                <small style="color:#64748b;"><?= htmlspecialchars($ot['sex']) ?> • <?= htmlspecialchars($ot['birthdate']) ?> • Class: <?= htmlspecialchars($ot['patientclass']) ?></small>
                            </td>
                            <td>
                                <strong><?= htmlspecialchars($ot['procedurename']) ?></strong><br>
                                <span class="badge badge-ap"><?= htmlspecialchars($ot['modality']) ?></span>
                                <small style="color:#64748b;">Kode: <?= htmlspecialchars($ot['procedure']) ?></small>
                            </td>
                            <td>
                                <div><small><strong>Ruang:</strong> <?= htmlspecialchars($ot['enteringoganization'] ?: '-') ?></small></div>
                                <div><small><strong>Perujuk:</strong> <?= htmlspecialchars($ot['referringdoctorname'] ?: '-') ?></small></div>
                                <div><small><strong>PJ Rad:</strong> <?= htmlspecialchars($ot['attendingdoctorname'] ?: '-') ?></small></div>
                            </td>
                            <td style="font-family:monospace; font-size:12px;">
                                <div>Eff: <?= htmlspecialchars($ot['effectivedate'] ?: '-') ?></div>
                                <div style="color:#64748b;">Adm: <?= htmlspecialchars($ot['admitdate'] ?: '-') ?></div>
                            </td>
                            <td>
                                <?php if (!empty($ot['approvedate']) || !empty($ot['approver']) || !empty($ot['report'])): ?>
                                    <div><small><strong>Approver:</strong> <?= htmlspecialchars($ot['approver'] ?: '-') ?> (<?= htmlspecialchars($ot['approvedate'] . ' ' . $ot['approvetime']) ?>)</small></div>
                                    <?php if (!empty($ot['publicurl'])): ?>
                                        <div><a href="<?= htmlspecialchars($ot['publicurl']) ?>" target="_blank" style="font-size:12px;">🔗 Public URL</a></div>
                                    <?php endif; ?>
                                    <?php if (!empty($ot['url'])): ?>
                                        <div><a href="<?= htmlspecialchars($ot['url']) ?>" target="_blank" style="font-size:12px;">🔗 URL Report</a></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span style="color:#94a3b8; font-size:12px; font-style:italic;">Menunggu respon PACS...</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center; white-space:nowrap;">
                                <button type="button" class="btn btn-outline btn-sm" onclick="lihatOrderTable(<?= (int)$ot['id'] ?>)">👁️ 42 Field</button>
                                <button type="button" class="btn btn-danger btn-sm" onclick="hapusOrder(<?= (int)$ot['id'] ?>, '<?= htmlspecialchars($ot['accessionnumber'], ENT_QUOTES) ?>')">🗑️</button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Modal Preview / Detail -->
<div class="modal-overlay" id="detailModal">
    <div class="modal-card">
        <div class="modal-header">
            <h3 id="modalTitle">Detail Field order_table</h3>
            <button type="button" class="modal-close" onclick="closeModal()">&times;</button>
        </div>
        <div class="modal-body" id="modalBody">
            Memuat...
        </div>
        <div class="modal-footer" id="modalFooter">
            <button type="button" class="btn btn-secondary" onclick="closeModal()">Tutup</button>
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
    window._toastTimer = setTimeout(() => { t.style.display = 'none'; }, 3800);
}

function escapeHtml(val) {
    if (val === null || val === undefined || val === '') return '<span class="kv-empty">(kosong / diisi PACS)</span>';
    return String(val)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function closeModal() {
    document.getElementById('detailModal').classList.remove('show');
}

document.getElementById('detailModal').addEventListener('click', function(e) {
    if (e.target === this) closeModal();
});

// Checkbox logic
const checkAll = document.getElementById('checkAll');
function updateSelectedCount() {
    const checked = document.querySelectorAll('.row-check:checked');
    const el = document.getElementById('selectedCount');
    if (el) el.textContent = checked.length;
}
if (checkAll) {
    checkAll.addEventListener('change', function() {
        document.querySelectorAll('.row-check').forEach(cb => cb.checked = checkAll.checked);
        updateSelectedCount();
    });
    document.querySelectorAll('.row-check').forEach(cb => {
        cb.addEventListener('change', updateSelectedCount);
    });
}

function getSelectedRadiologist() {
    const sel = document.getElementById('dokter_rad');
    return sel ? sel.value : '';
}

const fieldOrder = [
    ['id', '1. ID'],
    ['no_rawat', '2. NO_RAWAT'],
    ['pid', '3. PID (No. RM)'],
    ['name', '4. NAME'],
    ['accessionnumber', '5. ACCESSIONNUMBER'],
    ['namealias', '6. NAMEALIAS'],
    ['birthdate', '7. BIRTHDATE (YYYYMMDD)'],
    ['sex', '8. SEX'],
    ['patientclass', '9. PATIENTCLASS (O/I)'],
    ['attendingdoctorid', '10. ATTENDINGDOCTORID'],
    ['attendingdoctorname', '11. ATTENDINGDOCTORNAME'],
    ['referringdoctorid', '12. REFERRINGDOCTORID'],
    ['referringdoctorname', '13. REFERRINGDOCTORNAME'],
    ['ambulatorystatus', '14. AMBULATORYSTATUS (Y/N)'],
    ['vipindicator', '15. VIPINDICATOR (Y/N)'],
    ['admitdate', '16. ADMITDATE'],
    ['status', '17. STATUS'],
    ['effectivedate', '18. EFFECTIVEDATE'],
    ['relevantclinicalinfo', '19. RELEVANTCLINICALINFO'],
    ['procedure', '20. PROCEDURE'],
    ['procedurename', '21. PROCEDURENAME'],
    ['procedureenglishname', '22. PROCEDUREENGLISHNAME'],
    ['modality', '23. MODALITY'],
    ['report', '24. REPORT (PACS)'],
    ['assignedpatientlocation', '25. ASSIGNEDPATIENTLOCATION (PACS)'],
    ['enteringoganization', '26. ENTERINGOGANIZATION'],
    ['approvetime', '27. APPROVETIME (PACS)'],
    ['approver', '28. APPROVER (PACS)'],
    ['approvedate', '29. APPROVEDATE (PACS)'],
    ['publicurl', '30. PUBLICURL (PACS)'],
    ['url', '31. URL (PACS)'],
    ['jpegurl', '32. JPEGURL (PACS)'],
    ['publicjpegurl', '33. PUBLICJPEGURL (PACS)'],
    ['aetitle', '34. AETITLE (PACS)'],
    ['specifiedradiologistid', '35. SPECIFIEDRADIOLOGISTID'],
    ['specifiedradiologistname', '36. SPECIFIEDRADIOLOGISTNAME'],
    ['studydate', '37. STUDYDATE (PACS)'],
    ['studytime', '38. STUDYTIME (PACS)'],
    ['qrlink', '39. QRLINK (PACS)'],
    ['bodypart', '40. BODYPART (PACS)'],
    ['phonenumber', '41. PHONENUMBER'],
    ['servicerequest', '42. SERVICEREQUEST']
];

function renderKvTable(dataObj) {
    let html = '<table class="kv-table"><tbody>';
    fieldOrder.forEach(([key, label]) => {
        html += `<tr><th>${label}</th><td>${escapeHtml(dataObj[key])}</td></tr>`;
    });
    html += '</tbody></table>';
    return html;
}

function previewOrder(btn) {
    const tr = btn.closest('tr');
    const noorder = tr.dataset.noorder;
    const kd = tr.dataset.kd;
    const modSel = tr.querySelector('[data-row-mod]');
    const modality = modSel ? modSel.value : '';
    const rad = getSelectedRadiologist();

    document.getElementById('modalTitle').textContent = `Preview Mapping ke order_table (${noorder})`;
    document.getElementById('modalBody').innerHTML = 'Memuat data preview...';
    document.getElementById('modalFooter').innerHTML = '<button type="button" class="btn btn-secondary" onclick="closeModal()">Tutup</button>';
    document.getElementById('detailModal').classList.add('show');

    const qs = new URLSearchParams({ ajax: 'preview', noorder, kd_jenis_prw: kd, attending_id: rad, modality });
    fetch('kirim_ke_pacs.php?' + qs.toString())
        .then(r => r.json())
        .then(res => {
            if (!res.ok) {
                document.getElementById('modalBody').innerHTML = `<p style="color:#dc2626;">${escapeHtml(res.msg)}</p>`;
                return;
            }
            const data = Object.assign({ id: res.next_id + ' (otomatis)' }, res.payload);
            document.getElementById('modalBody').innerHTML = renderKvTable(data);
        })
        .catch(() => {
            document.getElementById('modalBody').innerHTML = '<p style="color:#dc2626;">Gagal memuat preview.</p>';
        });
}

function kirimSatu(btn) {
    const tr = btn.closest('tr');
    const noorder = tr.dataset.noorder;
    const kd = tr.dataset.kd;
    const modSel = tr.querySelector('[data-row-mod]');
    const modality = modSel ? modSel.value : '';
    const rad = getSelectedRadiologist();

    btn.disabled = true;
    btn.textContent = '⏳ Mengirim...';

    const body = new URLSearchParams({
        ajax: 'kirim_satu',
        noorder,
        kd_jenis_prw: kd,
        attending_id: rad,
        modality
    });

    fetch('kirim_ke_pacs.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                showToast(`✅ Berhasil dikirim ke order_table (ID #${res.id}, Acc: ${res.accessionnumber})`);
                setTimeout(() => location.reload(), 900);
            } else {
                showToast('⚠️ ' + (res.msg || 'Gagal mengirim'), true);
                btn.disabled = false;
                btn.textContent = '🚀 Kirim';
            }
        })
        .catch(() => {
            showToast('❌ Terjadi kesalahan koneksi.', true);
            btn.disabled = false;
            btn.textContent = '🚀 Kirim';
        });
}

function kirimTerpilih() {
    const checked = document.querySelectorAll('.row-check:checked');
    if (checked.length === 0) {
        showToast('⚠️ Pilih minimal satu permintaan radiologi terlebih dahulu.', true);
        return;
    }
    if (!confirm(`Kirim ${checked.length} pemeriksaan terpilih ke tabel order_table (PACS)?`)) return;

    const items = [];
    checked.forEach(cb => {
        const tr = cb.closest('tr');
        const modSel = tr.querySelector('[data-row-mod]');
        items.push({
            noorder: tr.dataset.noorder,
            kd_jenis_prw: tr.dataset.kd,
            modality: modSel ? modSel.value : ''
        });
    });

    const btn = document.getElementById('btnKirimBatch');
    btn.disabled = true;

    const body = new URLSearchParams({
        ajax: 'kirim_batch',
        attending_id: getSelectedRadiologist(),
        items: JSON.stringify(items)
    });

    fetch('kirim_ke_pacs.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                showToast(`✅ Selesai! Berhasil: ${res.berhasil}, Duplikat dilewati: ${res.duplikat}, Gagal: ${res.gagal}`, res.gagal > 0);
                setTimeout(() => location.reload(), 1200);
            } else {
                showToast('❌ ' + (res.msg || 'Gagal mengirim batch'), true);
                btn.disabled = false;
            }
        })
        .catch(() => {
            showToast('❌ Terjadi kesalahan koneksi.', true);
            btn.disabled = false;
        });
}

function lihatOrderTable(id) {
    document.getElementById('modalTitle').textContent = `Detail Data order_table (ID #${id})`;
    document.getElementById('modalBody').innerHTML = 'Memuat data...';
    document.getElementById('modalFooter').innerHTML = '<button type="button" class="btn btn-secondary" onclick="closeModal()">Tutup</button>';
    document.getElementById('detailModal').classList.add('show');

    fetch('kirim_ke_pacs.php?ajax=detail_order&id=' + encodeURIComponent(id))
        .then(r => r.json())
        .then(res => {
            if (!res.ok) {
                document.getElementById('modalBody').innerHTML = `<p style="color:#dc2626;">${escapeHtml(res.msg)}</p>`;
                return;
            }
            document.getElementById('modalBody').innerHTML = renderKvTable(res.data);
        })
        .catch(() => {
            document.getElementById('modalBody').innerHTML = '<p style="color:#dc2626;">Gagal memuat detail.</p>';
        });
}

function hapusOrder(id, acc) {
    if (!confirm(`Hapus order ID #${id} (Accession: ${acc}) dari order_table?`)) return;
    const body = new URLSearchParams({ ajax: 'hapus_order', id });
    fetch('kirim_ke_pacs.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                showToast('✅ ' + res.msg);
                setTimeout(() => location.reload(), 800);
            } else {
                showToast('❌ ' + (res.msg || 'Gagal menghapus'), true);
            }
        })
        .catch(() => showToast('❌ Terjadi kesalahan koneksi.', true));
}
</script>
</body>
</html>
