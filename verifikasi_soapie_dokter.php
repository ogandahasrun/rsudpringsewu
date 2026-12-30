<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'koneksi.php';

// ============================================================================
// 1. AUTENTIKASI & OTORISASI KETAT: HANYA DOKTER UMUM AKTIF (kd_sps = 'UMUM')
// ============================================================================
$isAjax = (isset($_REQUEST['ajax']) && $_REQUEST['ajax'] === '1');

if (!isset($_SESSION['username']) || trim((string)$_SESSION['username']) === '') {
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Sesi login telah habis. Silakan login kembali.']);
        exit;
    }
    header('Location: login.php');
    exit;
}

$sessionUser = trim((string)$_SESSION['username']);

// Cek apakah user login adalah Dokter Umum aktif (dokter.kd_sps = 'UMUM' AND status = '1')
$dokterAuth = null;
$stAuth = $koneksi->prepare("
    SELECT d.kd_dokter, d.nm_dokter, d.kd_sps, IFNULL(s.nm_sps, d.kd_sps) AS nm_sps, d.status
    FROM dokter d
    LEFT JOIN spesialis s ON s.kd_sps = d.kd_sps
    WHERE d.kd_dokter = ? AND d.kd_sps = 'UMUM' AND d.status = '1'
    LIMIT 1
");
if ($stAuth) {
    $stAuth->bind_param('s', $sessionUser);
    $stAuth->execute();
    $dokterAuth = $stAuth->get_result()->fetch_assoc();
    $stAuth->close();
}

// Ambil info instansi & nama user (untuk tampilan header / halaman 403)
$nama_instansi = 'RSUD PRINGSEWU';
$logo_src = 'images/logo.png';
$resInst = mysqli_query($koneksi, "SELECT nama_instansi, logo FROM setting LIMIT 1");
if ($resInst && ($rowInst = mysqli_fetch_assoc($resInst))) {
    $nama_instansi = $rowInst['nama_instansi'];
    if (!empty($rowInst['logo'])) {
        $logo_src = 'data:image/png;base64,' . base64_encode($rowInst['logo']);
    }
}

// Tolak akses jika bukan Dokter Umum aktif
if (!$dokterAuth) {
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Akses ditolak. Sesuai SOP Pelimpahan Wewenang, hanya akun Dokter Umum aktif (kd_sps = UMUM) yang berwenang melakukan koreksi.'
        ]);
        exit;
    }

    $namaPegawai = $sessionUser;
    $stP = $koneksi->prepare("SELECT nama FROM pegawai WHERE nik = ? LIMIT 1");
    if ($stP) {
        $stP->bind_param('s', $sessionUser);
        $stP->execute();
        $rp = $stP->get_result()->fetch_assoc();
        if ($rp && !empty($rp['nama'])) $namaPegawai = $rp['nama'];
        $stP->close();
    }
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Akses Ditolak - Verifikasi SOAPIE &amp; TTV</title>
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
        <style>
            body { font-family: 'Segoe UI', Tahoma, sans-serif; background: #f1f5f9; margin: 0; display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 20px; }
            .box { max-width: 520px; background: #fff; border-radius: 14px; padding: 32px; box-shadow: 0 10px 30px rgba(0,0,0,0.08); text-align: center; border-top: 5px solid #dc2626; }
            .icon { width: 64px; height: 64px; border-radius: 50%; background: #fee2e2; color: #dc2626; display: inline-flex; align-items: center; justify-content: center; font-size: 28px; margin-bottom: 16px; }
            h2 { margin: 0 0 10px; color: #0f172a; }
            p { color: #475569; font-size: 14px; line-height: 1.6; margin: 0 0 14px; }
            .badge { display: inline-block; background: #f1f5f9; padding: 6px 12px; border-radius: 8px; font-size: 13px; color: #334155; margin-bottom: 20px; }
            .btns { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }
            a { text-decoration: none; padding: 9px 18px; border-radius: 8px; font-size: 13.5px; font-weight: 600; }
            .btn-home { background: #0f766e; color: #fff; }
            .btn-out { background: #fee2e2; color: #b91c1c; }
        </style>
    </head>
    <body>
        <div class="box">
            <div class="icon"><i class="fas fa-user-shield"></i></div>
            <h2>Akses Dibatasi (Khusus Dokter Umum)</h2>
            <p>Sesuai SK &amp; SOP Pelimpahan Wewenang Verifikasi Rekam Medis <strong><?php echo htmlspecialchars($nama_instansi); ?></strong>, halaman ini hanya dapat diakses oleh akun <strong>Dokter Umum aktif</strong> (<code>dokter.kd_sps = 'UMUM'</code>).</p>
            <div class="badge">Akun saat ini: <strong><?php echo htmlspecialchars($namaPegawai); ?></strong> (<code><?php echo htmlspecialchars($sessionUser); ?></code>)</div>
            <div class="btns">
                <a href="casemix.php" class="btn-home"><i class="fas fa-arrow-left"></i> Kembali ke Menu Casemix</a>
                <a href="index.php" class="btn-home" style="background:#334155;"><i class="fas fa-home"></i> Beranda</a>
                <a href="logout.php" class="btn-out"><i class="fas fa-sign-out-alt"></i> Ganti Akun</a>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// ============================================================================
// 2. KONSTANTA & ENGINE DETEKSI ANOMALI TTV / SOAPIE (SADAR USIA)
// ============================================================================
$KESADARAN_ENUM = [
    'Compos Mentis', 'Somnolence', 'Sopor', 'Coma',
    'Alert', 'Confusion', 'Voice', 'Pain',
    'Unresponsive', 'Apatis', 'Delirium', 'Meninggal'
];

function vso_parse_num(string $raw): ?float
{
    $s = trim($raw);
    if ($s === '' || $s === '-' || $s === '.') return null;
    $norm = str_replace(',', '.', $s);
    if (!preg_match('/^-?\d+(\.\d+)?$/', $norm)) return null;
    return (float)$norm;
}

function vso_is_blank_text(?string $raw): bool
{
    $s = trim((string)$raw);
    return ($s === '' || $s === '-' || $s === '.' || $s === '--');
}

function vso_age_group($umurDaftar, $sttsUmur): string
{
    $u = (int)$umurDaftar;
    $st = strtoupper(trim((string)$sttsUmur));
    if ($st === 'HR' || ($st === 'BL' && $u < 12)) return 'infant'; // < 1 tahun
    if ($st === 'TH' && $u < 15) return 'child';                     // 1 - 14 tahun
    return 'adult';                                                  // >= 15 tahun
}

/**
 * Menganalisis 1 baris pemeriksaan_ralan / pemeriksaan_ranap dan mengembalikan:
 * - severity: 'none' | 'warn' | 'critical'
 * - issues: array of ['field' => ..., 'level' => 'critical'|'warn', 'msg' => ...]
 */
function vso_detect_anomalies(array $row): array
{
    $issues = [];
    $ageGrp = vso_age_group($row['umurdaftar'] ?? 30, $row['sttsumur'] ?? 'Th');

    $add = function (string $field, string $level, string $msg) use (&$issues) {
        $issues[] = ['field' => $field, 'level' => $level, 'msg' => $msg];
    };

    // 1. Suhu Tubuh
    $suhuRaw = trim((string)($row['suhu_tubuh'] ?? ''));
    if ($suhuRaw !== '' && $suhuRaw !== '-') {
        $suhu = vso_parse_num($suhuRaw);
        if ($suhu === null) {
            $add('suhu_tubuh', 'critical', "Suhu '{$suhuRaw}' bukan angka valid");
        } elseif ($suhu < 30 || $suhu > 43) {
            $hint = ($suhu >= 300 && $suhu <= 430) ? ' (lupa titik desimal?)' : '';
            $add('suhu_tubuh', 'critical', "Suhu {$suhuRaw}°C di luar batas biologis{$hint}");
        } elseif ($suhu < 35 || $suhu > 41) {
            $add('suhu_tubuh', 'warn', "Suhu ekstrem {$suhuRaw}°C");
        }
    }

    // 2. Tensi (Sistolik/Diastolik)
    $tensiRaw = trim((string)($row['tensi'] ?? ''));
    if ($tensiRaw !== '' && $tensiRaw !== '-') {
        if (!preg_match('/^(\d{1,3})\s*\/\s*(\d{1,3})$/', $tensiRaw, $m)) {
            $add('tensi', 'critical', "Format tensi '{$tensiRaw}' tidak sesuai (harus Sistolik/Diastolik)");
        } else {
            $sys = (int)$m[1];
            $dia = (int)$m[2];
            if ($sys < 40 || $sys > 300 || $dia < 20 || $dia > 200) {
                $add('tensi', 'critical', "Tensi {$tensiRaw} di luar batas biologis");
            } elseif ($sys <= $dia) {
                $add('tensi', 'critical', "Tensi {$tensiRaw} (Sistolik <= Diastolik / terbalik)");
            } elseif ($ageGrp === 'adult' && ($sys > 220 || $sys < 70 || $dia > 130 || $dia < 40)) {
                $add('tensi', 'warn', "Tensi ekstrem {$tensiRaw} mmHg");
            }
        }
    }

    // 3. Nadi
    $nadiRaw = trim((string)($row['nadi'] ?? ''));
    if ($nadiRaw !== '' && $nadiRaw !== '-') {
        if (!preg_match('/^\d+$/', $nadiRaw)) {
            $add('nadi', 'critical', "Nadi '{$nadiRaw}' bukan angka bulat");
        } else {
            $nadi = (int)$nadiRaw;
            if ($nadi < 20 || $nadi > 240) {
                $add('nadi', 'critical', "Nadi {$nadi}/mnt di luar batas biologis");
            } else {
                $minN = ($ageGrp === 'infant') ? 80 : (($ageGrp === 'child') ? 50 : 40);
                $maxN = ($ageGrp === 'infant') ? 210 : (($ageGrp === 'child') ? 190 : 170);
                if ($nadi < $minN || $nadi > $maxN) {
                    $add('nadi', 'warn', "Nadi ekstrem {$nadi}/mnt");
                }
            }
        }
    }

    // 4. Respirasi
    $rrRaw = trim((string)($row['respirasi'] ?? ''));
    if ($rrRaw !== '' && $rrRaw !== '-') {
        if (!preg_match('/^\d+$/', $rrRaw)) {
            $add('respirasi', 'critical', "RR '{$rrRaw}' bukan angka bulat");
        } else {
            $rr = (int)$rrRaw;
            if ($rr < 4 || $rr > 90) {
                $add('respirasi', 'critical', "Respirasi {$rr}/mnt di luar batas biologis");
            } else {
                $minR = ($ageGrp === 'infant') ? 20 : (($ageGrp === 'child') ? 12 : 8);
                $maxR = ($ageGrp === 'infant') ? 75 : (($ageGrp === 'child') ? 55 : 45);
                if ($rr < $minR || $rr > $maxR) {
                    $add('respirasi', 'warn', "Respirasi ekstrem {$rr}/mnt");
                }
            }
        }
    }

    // 5. SpO2
    $spo2Raw = trim((string)($row['spo2'] ?? ''));
    if ($spo2Raw !== '' && $spo2Raw !== '-') {
        $spo2 = vso_parse_num($spo2Raw);
        if ($spo2 === null) {
            $add('spo2', 'critical', "SpO2 '{$spo2Raw}' bukan angka valid");
        } elseif ($spo2 > 100 || $spo2 < 40) {
            $add('spo2', 'critical', "SpO2 {$spo2Raw}% di luar batas (harus 40-100%)");
        } elseif ($spo2 < 85) {
            $add('spo2', 'warn', "SpO2 rendah {$spo2Raw}%");
        }
    }

    // 6. Tinggi Badan
    $tbRaw = trim((string)($row['tinggi'] ?? ''));
    if ($tbRaw !== '' && $tbRaw !== '-') {
        $tb = vso_parse_num($tbRaw);
        if ($tb === null) {
            $add('tinggi', 'critical', "TB '{$tbRaw}' bukan angka valid");
        } elseif ($tb <= 0 || $tb > 250) {
            $add('tinggi', 'critical', "TB {$tbRaw} cm di luar batas biologis");
        } elseif ($ageGrp === 'adult' && $tb < 100) {
            $add('tinggi', 'warn', "TB {$tbRaw} cm tidak lazim untuk dewasa (lupa 1 digit?)");
        }
    }

    // 7. Berat Badan
    $bbRaw = trim((string)($row['berat'] ?? ''));
    if ($bbRaw !== '' && $bbRaw !== '-') {
        $bb = vso_parse_num($bbRaw);
        if ($bb === null) {
            $add('berat', 'critical', "BB '{$bbRaw}' bukan angka valid");
        } elseif ($bb <= 0 || $bb > 300) {
            $add('berat', 'critical', "BB {$bbRaw} kg di luar batas biologis");
        } elseif ($ageGrp === 'adult' && ($bb < 20 || $bb > 180)) {
            $add('berat', 'warn', "BB {$bbRaw} kg ekstrem untuk dewasa");
        }
    }

    // 8. Kelengkapan SOAPIE dasar (kuning jika keempat komponen utama kosong semua)
    if (
        vso_is_blank_text($row['keluhan'] ?? '') &&
        vso_is_blank_text($row['pemeriksaan'] ?? '') &&
        vso_is_blank_text($row['penilaian'] ?? '') &&
        vso_is_blank_text($row['rtl'] ?? '')
    ) {
        $add('keluhan', 'warn', 'SOAP (S/O/A/P) seluruhnya kosong');
    }

    $severity = 'none';
    foreach ($issues as $it) {
        if ($it['level'] === 'critical') {
            $severity = 'critical';
            break;
        }
        $severity = 'warn';
    }

    return ['severity' => $severity, 'issues' => $issues];
}

function vso_client_ip(): string
{
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    if (strpos($ip, ',') !== false) {
        $ip = trim(explode(',', $ip)[0]);
    }
    return substr($ip, 0, 45);
}

function vso_trunc($val, int $max): string
{
    $s = trim((string)$val);
    if (mb_strlen($s, 'UTF-8') > $max) {
        $s = mb_substr($s, 0, $max, 'UTF-8');
    }
    return $s;
}

// ============================================================================
// 3. AJAX API ENDPOINTS
// ============================================================================
if ($isAjax) {
    header('Content-Type: application/json; charset=utf-8');
    $action = trim((string)($_REQUEST['action'] ?? ''));

    try {
        // 3A. Muat daftar pemeriksaan_ralan / pemeriksaan_ranap + deteksi anomali
        if ($action === 'load_data') {
            $sumber  = ($_GET['sumber'] ?? 'ralan') === 'ranap' ? 'ranap' : 'ralan';
            $tgl1    = trim((string)($_GET['tgl1'] ?? date('Y-m-d')));
            $tgl2    = trim((string)($_GET['tgl2'] ?? date('Y-m-d')));
            $anomali = trim((string)($_GET['anomali'] ?? 'all')); // all | any | critical
            $unit    = trim((string)($_GET['unit'] ?? ''));
            $search  = trim((string)($_GET['search'] ?? ''));

            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl1)) $tgl1 = date('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl2)) $tgl2 = date('Y-m-d');

            $types = 'ss';
            $params = [$tgl1, $tgl2];
            $extraWhere = '';

            if ($sumber === 'ralan') {
                if ($unit !== '') {
                    $extraWhere .= " AND rp.kd_poli = ?";
                    $types .= 's';
                    $params[] = $unit;
                }
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $extraWhere .= " AND (pr.no_rawat LIKE ? OR rp.no_rkm_medis LIKE ? OR pas.nm_pasien LIKE ? OR IFNULL(peg.nama,'') LIKE ? OR pr.nip LIKE ?)";
                    $types .= 'sssss';
                    array_push($params, $like, $like, $like, $like, $like);
                }

                $sql = "SELECT pr.no_rawat, pr.tgl_perawatan, pr.jam_rawat,
                               pr.suhu_tubuh, pr.tensi, pr.nadi, pr.respirasi,
                               pr.tinggi, pr.berat, pr.spo2, pr.gcs, pr.kesadaran,
                               pr.keluhan, pr.pemeriksaan, pr.alergi, pr.lingkar_perut,
                               pr.penilaian, pr.rtl, pr.instruksi, pr.evaluasi, pr.nip,
                               rp.no_rkm_medis, rp.umurdaftar, rp.sttsumur,
                               pas.nm_pasien, pas.jk,
                               IFNULL(pol.nm_poli, rp.kd_poli) AS nm_unit,
                               IFNULL(peg.nama, pr.nip) AS nm_pengisi,
                               IFNULL(dpjp.nm_dokter, rp.kd_dokter) AS nm_dpjp
                        FROM pemeriksaan_ralan pr
                        INNER JOIN reg_periksa rp ON rp.no_rawat = pr.no_rawat
                        INNER JOIN pasien pas ON pas.no_rkm_medis = rp.no_rkm_medis
                        LEFT JOIN poliklinik pol ON pol.kd_poli = rp.kd_poli
                        LEFT JOIN pegawai peg ON peg.nik = pr.nip
                        LEFT JOIN dokter dpjp ON dpjp.kd_dokter = rp.kd_dokter
                        WHERE pr.tgl_perawatan BETWEEN ? AND ? {$extraWhere}
                        ORDER BY pr.tgl_perawatan DESC, pr.jam_rawat DESC
                        LIMIT 1000";
            } else {
                if ($unit !== '') {
                    $extraWhere .= " AND EXISTS (
                        SELECT 1 FROM kamar_inap ki2
                        INNER JOIN kamar km2 ON km2.kd_kamar = ki2.kd_kamar
                        WHERE ki2.no_rawat = pr.no_rawat AND km2.kd_bangsal = ?
                    )";
                    $types .= 's';
                    $params[] = $unit;
                }
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $extraWhere .= " AND (pr.no_rawat LIKE ? OR rp.no_rkm_medis LIKE ? OR pas.nm_pasien LIKE ? OR IFNULL(peg.nama,'') LIKE ? OR pr.nip LIKE ?)";
                    $types .= 'sssss';
                    array_push($params, $like, $like, $like, $like, $like);
                }

                $sql = "SELECT pr.no_rawat, pr.tgl_perawatan, pr.jam_rawat,
                               pr.suhu_tubuh, pr.tensi, pr.nadi, pr.respirasi,
                               pr.tinggi, pr.berat, pr.spo2, pr.gcs, pr.kesadaran,
                               pr.keluhan, pr.pemeriksaan, pr.alergi, '' AS lingkar_perut,
                               pr.penilaian, pr.rtl, pr.instruksi, pr.evaluasi, pr.nip,
                               rp.no_rkm_medis, rp.umurdaftar, rp.sttsumur,
                               pas.nm_pasien, pas.jk,
                               IFNULL((
                                   SELECT b.nm_bangsal
                                   FROM kamar_inap ki
                                   INNER JOIN kamar km ON km.kd_kamar = ki.kd_kamar
                                   INNER JOIN bangsal b ON b.kd_bangsal = km.kd_bangsal
                                   WHERE ki.no_rawat = pr.no_rawat
                                   ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                                   LIMIT 1
                               ), 'Rawat Inap') AS nm_unit,
                               IFNULL(peg.nama, pr.nip) AS nm_pengisi,
                               IFNULL(dpjp.nm_dokter, rp.kd_dokter) AS nm_dpjp
                        FROM pemeriksaan_ranap pr
                        INNER JOIN reg_periksa rp ON rp.no_rawat = pr.no_rawat
                        INNER JOIN pasien pas ON pas.no_rkm_medis = rp.no_rkm_medis
                        LEFT JOIN pegawai peg ON peg.nik = pr.nip
                        LEFT JOIN dokter dpjp ON dpjp.kd_dokter = rp.kd_dokter
                        WHERE pr.tgl_perawatan BETWEEN ? AND ? {$extraWhere}
                        ORDER BY pr.tgl_perawatan DESC, pr.jam_rawat DESC
                        LIMIT 1000";
            }

            $st = $koneksi->prepare($sql);
            if (!$st) {
                throw new RuntimeException('Query gagal disiapkan: ' . $koneksi->error);
            }
            $st->bind_param($types, ...$params);
            $st->execute();
            $res = $st->get_result();

            $summary = ['total' => 0, 'critical' => 0, 'warn' => 0, 'normal' => 0];
            $rows = [];
            while ($r = $res->fetch_assoc()) {
                $det = vso_detect_anomalies($r);
                $r['sumber']   = $sumber;
                $r['severity'] = $det['severity'];
                $r['issues']   = $det['issues'];

                $summary['total']++;
                if ($det['severity'] === 'critical') $summary['critical']++;
                elseif ($det['severity'] === 'warn') $summary['warn']++;
                else $summary['normal']++;

                if ($anomali === 'critical' && $det['severity'] !== 'critical') continue;
                if ($anomali === 'any' && $det['severity'] === 'none') continue;

                $rows[] = $r;
            }
            $st->close();

            // Prioritaskan critical di atas, lalu warn, lalu normal
            if ($anomali !== 'all') {
                usort($rows, function ($a, $b) {
                    $rank = ['critical' => 0, 'warn' => 1, 'none' => 2];
                    $ra = $rank[$a['severity']] ?? 2;
                    $rb = $rank[$b['severity']] ?? 2;
                    if ($ra !== $rb) return $ra <=> $rb;
                    return strcmp($b['tgl_perawatan'] . ' ' . $b['jam_rawat'], $a['tgl_perawatan'] . ' ' . $a['jam_rawat']);
                });
            }

            echo json_encode([
                'success' => true,
                'summary' => $summary,
                'count_shown' => count($rows),
                'rows'    => $rows,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 3B. Simpan koreksi (STRICT UPDATE-ONLY, NIP ASLI TERKUNCI, WAJIB LOG trackersql)
        if ($action === 'save_edit') {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                throw new RuntimeException('Method harus POST.');
            }

            $sumber        = ($_POST['sumber'] ?? '') === 'ranap' ? 'ranap' : (($_POST['sumber'] ?? '') === 'ralan' ? 'ralan' : '');
            $no_rawat      = trim((string)($_POST['no_rawat'] ?? ''));
            $tgl_perawatan = trim((string)($_POST['tgl_perawatan'] ?? ''));
            $jam_rawat     = trim((string)($_POST['jam_rawat'] ?? ''));
            $alasan        = trim((string)($_POST['alasan'] ?? ''));

            if ($sumber === '' || $no_rawat === '' || $tgl_perawatan === '' || $jam_rawat === '') {
                throw new RuntimeException('Kunci baris (sumber, no_rawat, tgl_perawatan, jam_rawat) tidak lengkap.');
            }
            if (mb_strlen($alasan, 'UTF-8') < 3) {
                throw new RuntimeException('Alasan koreksi wajib diisi (minimal 3 karakter) untuk jejak audit trackersql.');
            }

            $table = ($sumber === 'ranap') ? 'pemeriksaan_ranap' : 'pemeriksaan_ralan';

            // 1. Pastikan baris SUDAH ADA (STRICT UPDATE-ONLY!) dan snapshot nilai lama + NIP asli
            $stOld = $koneksi->prepare("SELECT * FROM `{$table}` WHERE no_rawat = ? AND tgl_perawatan = ? AND jam_rawat = ? LIMIT 1");
            $stOld->bind_param('sss', $no_rawat, $tgl_perawatan, $jam_rawat);
            $stOld->execute();
            $oldRow = $stOld->get_result()->fetch_assoc();
            $stOld->close();

            if (!$oldRow) {
                throw new RuntimeException('Data pemeriksaan tidak ditemukan. Sesuai SOP, fitur ini hanya boleh mengedit data yang sudah ada (tidak bisa input baru).');
            }

            // 2. Sanitasi & validasi panjang sesuai schema DB
            $kesadaran = trim((string)($_POST['kesadaran'] ?? $oldRow['kesadaran']));
            if (!in_array($kesadaran, $KESADARAN_ENUM, true)) {
                throw new RuntimeException("Nilai kesadaran '{$kesadaran}' tidak valid.");
            }

            $newVals = [
                'suhu_tubuh'  => vso_trunc($_POST['suhu_tubuh'] ?? '', 5),
                'tensi'       => vso_trunc($_POST['tensi'] ?? '', 8),
                'nadi'        => vso_trunc($_POST['nadi'] ?? '', 3),
                'respirasi'   => vso_trunc($_POST['respirasi'] ?? '', 3),
                'tinggi'      => vso_trunc($_POST['tinggi'] ?? '', 5),
                'berat'       => vso_trunc($_POST['berat'] ?? '', 5),
                'spo2'        => vso_trunc($_POST['spo2'] ?? '', 3),
                'gcs'         => vso_trunc($_POST['gcs'] ?? '', 10),
                'kesadaran'   => $kesadaran,
                'keluhan'     => vso_trunc($_POST['keluhan'] ?? '', 2000),
                'pemeriksaan' => vso_trunc($_POST['pemeriksaan'] ?? '', 2000),
                'alergi'      => vso_trunc($_POST['alergi'] ?? '', 80),
                'penilaian'   => vso_trunc($_POST['penilaian'] ?? '', 2000),
                'rtl'         => vso_trunc($_POST['rtl'] ?? '', 2000),
                'instruksi'   => vso_trunc($_POST['instruksi'] ?? '', 2000),
                'evaluasi'    => vso_trunc($_POST['evaluasi'] ?? '', 2000),
            ];
            if ($sumber === 'ralan') {
                $newVals['lingkar_perut'] = vso_trunc($_POST['lingkar_perut'] ?? '', 5);
            }

            // 3. Bandingkan perubahan (before -> after) agar hanya benar-benar ada perubahan yg disimpan
            $diffs = [];
            foreach ($newVals as $col => $valBaru) {
                $valLama = trim((string)($oldRow[$col] ?? ''));
                if ($valLama !== $valBaru) {
                    $shortLama = mb_strlen($valLama, 'UTF-8') > 80 ? mb_substr($valLama, 0, 80, 'UTF-8') . '...' : $valLama;
                    $shortBaru = mb_strlen($valBaru, 'UTF-8') > 80 ? mb_substr($valBaru, 0, 80, 'UTF-8') . '...' : $valBaru;
                    $diffs[] = "{$col}: [{$shortLama}] -> [{$shortBaru}]";
                }
            }
            if (empty($diffs)) {
                throw new RuntimeException('Tidak ada perubahan data yang disimpan.');
            }

            // 4. Jalankan UPDATE (TANPA MENYENTUH KOLOM `nip`!) + INSERT `trackersql` dalam 1 transaksi atomik
            mysqli_begin_transaction($koneksi);
            try {
                if ($sumber === 'ralan') {
                    $stUpd = $koneksi->prepare("
                        UPDATE pemeriksaan_ralan
                        SET suhu_tubuh = ?, tensi = ?, nadi = ?, respirasi = ?,
                            tinggi = ?, berat = ?, spo2 = ?, gcs = ?, kesadaran = ?,
                            keluhan = ?, pemeriksaan = ?, alergi = ?, lingkar_perut = ?,
                            penilaian = ?, rtl = ?, instruksi = ?, evaluasi = ?
                        WHERE no_rawat = ? AND tgl_perawatan = ? AND jam_rawat = ?
                    ");
                    $stUpd->bind_param(
                        'ssssssssssssssssssss',
                        $newVals['suhu_tubuh'], $newVals['tensi'], $newVals['nadi'], $newVals['respirasi'],
                        $newVals['tinggi'], $newVals['berat'], $newVals['spo2'], $newVals['gcs'], $newVals['kesadaran'],
                        $newVals['keluhan'], $newVals['pemeriksaan'], $newVals['alergi'], $newVals['lingkar_perut'],
                        $newVals['penilaian'], $newVals['rtl'], $newVals['instruksi'], $newVals['evaluasi'],
                        $no_rawat, $tgl_perawatan, $jam_rawat
                    );
                } else {
                    $stUpd = $koneksi->prepare("
                        UPDATE pemeriksaan_ranap
                        SET suhu_tubuh = ?, tensi = ?, nadi = ?, respirasi = ?,
                            tinggi = ?, berat = ?, spo2 = ?, gcs = ?, kesadaran = ?,
                            keluhan = ?, pemeriksaan = ?, alergi = ?,
                            penilaian = ?, rtl = ?, instruksi = ?, evaluasi = ?
                        WHERE no_rawat = ? AND tgl_perawatan = ? AND jam_rawat = ?
                    ");
                    $stUpd->bind_param(
                        'sssssssssssssssssss',
                        $newVals['suhu_tubuh'], $newVals['tensi'], $newVals['nadi'], $newVals['respirasi'],
                        $newVals['tinggi'], $newVals['berat'], $newVals['spo2'], $newVals['gcs'], $newVals['kesadaran'],
                        $newVals['keluhan'], $newVals['pemeriksaan'], $newVals['alergi'],
                        $newVals['penilaian'], $newVals['rtl'], $newVals['instruksi'], $newVals['evaluasi'],
                        $no_rawat, $tgl_perawatan, $jam_rawat
                    );
                }

                if (!$stUpd->execute()) {
                    throw new RuntimeException('Gagal mengupdate data: ' . $stUpd->error);
                }
                $stUpd->close();

                // Susun log trackersql mengikuti konvensi Khanza + detail before->after & NIP asli
                $clientIp = vso_client_ip();
                $nipAsli  = (string)$oldRow['nip'];
                $usere    = substr((string)$dokterAuth['kd_dokter'], 0, 20);
                $diffText = str_replace(["\r", "\n"], ' ', implode('; ', $diffs));
                $alasanClean = str_replace(["\r", "\n", "*/"], ' ', $alasan);

                $setPairs = [];
                foreach ($newVals as $k => $v) {
                    $cleanV = str_replace(["\r", "\n"], ' ', $v);
                    if (mb_strlen($cleanV, 'UTF-8') > 120) {
                        $cleanV = mb_substr($cleanV, 0, 120, 'UTF-8') . '...';
                    }
                    $setPairs[] = "{$k}='{$cleanV}'";
                }
                $sqle = "{$clientIp} update {$table} set " . implode(', ', $setPairs)
                      . " where no_rawat='{$no_rawat}' and tgl_perawatan='{$tgl_perawatan}' and jam_rawat='{$jam_rawat}'"
                      . " /* VERIFIKASI_SOAPIE_DOKTER_UMUM | pengedit={$usere} ({$dokterAuth['nm_dokter']}) | nip_asli={$nipAsli} | alasan={$alasanClean} | diff={$diffText} */";

                $stTrk = $koneksi->prepare("INSERT INTO trackersql (tanggal, sqle, usere) VALUES (NOW(), ?, ?)");
                $stTrk->bind_param('ss', $sqle, $usere);
                if (!$stTrk->execute()) {
                    throw new RuntimeException('Gagal mencatat audit trail trackersql: ' . $stTrk->error);
                }
                $stTrk->close();

                mysqli_commit($koneksi);
            } catch (Throwable $txErr) {
                mysqli_rollback($koneksi);
                throw $txErr;
            }

            echo json_encode([
                'success' => true,
                'message' => "Koreksi berhasil disimpan pada {$table} (NIP pengisi asli '{$oldRow['nip']}' tetap terjaga) dan tercatat di trackersql atas nama {$dokterAuth['kd_dokter']}.",
                'diffs'   => $diffs,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 3C. Riwayat koreksi dari trackersql
        if ($action === 'load_history') {
            $tgl1   = trim((string)($_GET['tgl1'] ?? date('Y-m-d', strtotime('-7 days'))));
            $tgl2   = trim((string)($_GET['tgl2'] ?? date('Y-m-d')));
            $search = trim((string)($_GET['search'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl1)) $tgl1 = date('Y-m-d', strtotime('-7 days'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl2)) $tgl2 = date('Y-m-d');

            $sql = "SELECT t.tanggal, t.usere, IFNULL(d.nm_dokter, IFNULL(p.nama, t.usere)) AS nm_pengedit, t.sqle
                    FROM trackersql t
                    LEFT JOIN dokter d ON d.kd_dokter = t.usere
                    LEFT JOIN pegawai p ON p.nik = t.usere
                    WHERE DATE(t.tanggal) BETWEEN ? AND ?
                      AND t.sqle LIKE '%VERIFIKASI_SOAPIE_DOKTER_UMUM%'";
            $types = 'ss';
            $params = [$tgl1, $tgl2];
            if ($search !== '') {
                $like = '%' . $search . '%';
                $sql .= " AND (t.usere LIKE ? OR t.sqle LIKE ? OR IFNULL(d.nm_dokter,'') LIKE ?)";
                $types .= 'sss';
                array_push($params, $like, $like, $like);
            }
            $sql .= " ORDER BY t.tanggal DESC LIMIT 200";

            $st = $koneksi->prepare($sql);
            $st->bind_param($types, ...$params);
            $st->execute();
            $res = $st->get_result();
            $rows = [];
            while ($r = $res->fetch_assoc()) {
                $sqle = (string)$r['sqle'];
                $parsed = [
                    'tanggal'     => $r['tanggal'],
                    'usere'       => $r['usere'],
                    'nm_pengedit' => $r['nm_pengedit'],
                    'tabel'       => preg_match('/update\s+(pemeriksaan_(?:ralan|ranap))/i', $sqle, $mt) ? $mt[1] : '-',
                    'no_rawat'    => preg_match("/no_rawat='([^']+)'/", $sqle, $mn) ? $mn[1] : '-',
                    'nip_asli'    => preg_match('/nip_asli=([^|]+)/', $sqle, $ma) ? trim($ma[1]) : '-',
                    'alasan'      => preg_match('/alasan=([^|]+)/', $sqle, $mal) ? trim($mal[1]) : '-',
                    'diff'        => preg_match('/diff=(.*?)\s*\*\//', $sqle, $md) ? trim($md[1]) : $sqle,
                ];
                $rows[] = $parsed;
            }
            $st->close();

            echo json_encode(['success' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 3D. Riwayat lengkap SOAPIE & TTV untuk 1 nomor rawat (gabungan Ralan + Ranap + Diagnosa)
        if ($action === 'load_patient_history') {
            $no_rawat = trim((string)($_GET['no_rawat'] ?? ''));
            if ($no_rawat === '') {
                throw new RuntimeException('Parameter no_rawat wajib diisi.');
            }

            // Info kunjungan & pasien
            $stInfo = $koneksi->prepare("
                SELECT rp.no_rawat, rp.tgl_registrasi, rp.jam_reg, rp.status_lanjut,
                       rp.no_rkm_medis, rp.umurdaftar, rp.sttsumur,
                       pas.nm_pasien, pas.jk, pas.tgl_lahir,
                       IFNULL(pol.nm_poli, rp.kd_poli) AS nm_poli,
                       IFNULL(dpjp.nm_dokter, rp.kd_dokter) AS nm_dpjp,
                       IFNULL(pj.png_jawab, '-') AS nm_penjab,
                       IFNULL((
                           SELECT CONCAT(b.nm_bangsal, ' (', ki.kd_kamar, ') — Masuk ', ki.tgl_masuk)
                           FROM kamar_inap ki
                           INNER JOIN kamar km ON km.kd_kamar = ki.kd_kamar
                           INNER JOIN bangsal b ON b.kd_bangsal = km.kd_bangsal
                           WHERE ki.no_rawat = rp.no_rawat
                           ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                           LIMIT 1
                       ), '') AS info_ranap
                FROM reg_periksa rp
                INNER JOIN pasien pas ON pas.no_rkm_medis = rp.no_rkm_medis
                LEFT JOIN poliklinik pol ON pol.kd_poli = rp.kd_poli
                LEFT JOIN dokter dpjp ON dpjp.kd_dokter = rp.kd_dokter
                LEFT JOIN penjab pj ON pj.kd_pj = rp.kd_pj
                WHERE rp.no_rawat = ?
                LIMIT 1
            ");
            $stInfo->bind_param('s', $no_rawat);
            $stInfo->execute();
            $info = $stInfo->get_result()->fetch_assoc();
            $stInfo->close();
            if (!$info) {
                throw new RuntimeException("Data kunjungan '{$no_rawat}' tidak ditemukan.");
            }

            // Diagnosa pasien untuk konteks klinis
            $diagnosa = [];
            $stDiag = $koneksi->prepare("
                SELECT dp.kd_penyakit, IFNULL(py.nm_penyakit, '') AS nm_penyakit, dp.status, dp.prioritas
                FROM diagnosa_pasien dp
                LEFT JOIN penyakit py ON py.kd_penyakit = dp.kd_penyakit
                WHERE dp.no_rawat = ?
                ORDER BY dp.status DESC, dp.prioritas ASC
                LIMIT 10
            ");
            if ($stDiag) {
                $stDiag->bind_param('s', $no_rawat);
                $stDiag->execute();
                $rd = $stDiag->get_result();
                while ($d = $rd->fetch_assoc()) $diagnosa[] = $d;
                $stDiag->close();
            }

            // Ambil semua pemeriksaan_ralan & pemeriksaan_ranap untuk no_rawat ini
            $entries = [];
            $queries = [
                'ralan' => "SELECT pr.no_rawat, pr.tgl_perawatan, pr.jam_rawat,
                                   pr.suhu_tubuh, pr.tensi, pr.nadi, pr.respirasi,
                                   pr.tinggi, pr.berat, pr.spo2, pr.gcs, pr.kesadaran,
                                   pr.keluhan, pr.pemeriksaan, pr.alergi, pr.lingkar_perut,
                                   pr.penilaian, pr.rtl, pr.instruksi, pr.evaluasi, pr.nip,
                                   IFNULL(peg.nama, pr.nip) AS nm_pengisi,
                                   IFNULL(peg.jbtn, '') AS jbtn_pengisi
                            FROM pemeriksaan_ralan pr
                            LEFT JOIN pegawai peg ON peg.nik = pr.nip
                            WHERE pr.no_rawat = ?",
                'ranap' => "SELECT pr.no_rawat, pr.tgl_perawatan, pr.jam_rawat,
                                   pr.suhu_tubuh, pr.tensi, pr.nadi, pr.respirasi,
                                   pr.tinggi, pr.berat, pr.spo2, pr.gcs, pr.kesadaran,
                                   pr.keluhan, pr.pemeriksaan, pr.alergi, '' AS lingkar_perut,
                                   pr.penilaian, pr.rtl, pr.instruksi, pr.evaluasi, pr.nip,
                                   IFNULL(peg.nama, pr.nip) AS nm_pengisi,
                                   IFNULL(peg.jbtn, '') AS jbtn_pengisi
                            FROM pemeriksaan_ranap pr
                            LEFT JOIN pegawai peg ON peg.nik = pr.nip
                            WHERE pr.no_rawat = ?",
            ];

            $counts = ['total' => 0, 'ralan' => 0, 'ranap' => 0, 'critical' => 0, 'warn' => 0];
            foreach ($queries as $src => $qSql) {
                $stE = $koneksi->prepare($qSql);
                $stE->bind_param('s', $no_rawat);
                $stE->execute();
                $re = $stE->get_result();
                while ($row = $re->fetch_assoc()) {
                    $row['umurdaftar']   = $info['umurdaftar'];
                    $row['sttsumur']     = $info['sttsumur'];
                    $row['no_rkm_medis'] = $info['no_rkm_medis'];
                    $row['nm_pasien']    = $info['nm_pasien'];
                    $row['jk']           = $info['jk'];
                    $row['sumber']       = $src;
                    $det = vso_detect_anomalies($row);
                    $row['severity'] = $det['severity'];
                    $row['issues']   = $det['issues'];
                    $entries[] = $row;

                    $counts['total']++;
                    $counts[$src]++;
                    if ($det['severity'] === 'critical') $counts['critical']++;
                    elseif ($det['severity'] === 'warn') $counts['warn']++;
                }
                $stE->close();
            }

            // Urutkan kronologis naik (awal -> terbaru) sebagai default
            usort($entries, function ($a, $b) {
                return strcmp($a['tgl_perawatan'] . ' ' . $a['jam_rawat'], $b['tgl_perawatan'] . ' ' . $b['jam_rawat']);
            });

            echo json_encode([
                'success'  => true,
                'info'     => $info,
                'diagnosa' => $diagnosa,
                'counts'   => $counts,
                'entries'  => $entries,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        throw new RuntimeException("Action '{$action}' tidak dikenal.");
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// Ambil master poli & bangsal untuk dropdown filter
$poliList = [];
$rpQ = mysqli_query($koneksi, "SELECT kd_poli, nm_poli FROM poliklinik WHERE status='1' ORDER BY nm_poli");
while ($rpQ && ($r = mysqli_fetch_assoc($rpQ))) $poliList[] = $r;

$bangsalList = [];
$rbQ = mysqli_query($koneksi, "SELECT kd_bangsal, nm_bangsal FROM bangsal WHERE status='1' ORDER BY nm_bangsal");
while ($rbQ && ($r = mysqli_fetch_assoc($rbQ))) $bangsalList[] = $r;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Kualitas SOAPIE &amp; TTV - <?php echo htmlspecialchars($nama_instansi); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --primary: #0f766e;
            --primary-dark: #115e59;
            --blue: #2563eb;
            --red: #dc2626;
            --amber: #d97706;
            --green: #16a34a;
            --bg: #f1f5f9;
            --card: #ffffff;
            --border: #e2e8f0;
            --text: #0f172a;
            --muted: #64748b;
        }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; background: var(--bg); color: var(--text); margin: 0; padding: 0; }

        .topbar {
            background: linear-gradient(135deg, #0f766e 0%, #0d9488 100%);
            color: #fff;
            padding: 14px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            box-shadow: 0 2px 10px rgba(15, 118, 110, 0.25);
        }
        .topbar-brand { display: flex; align-items: center; gap: 12px; }
        .topbar-brand img { height: 42px; width: auto; background: #fff; padding: 3px; border-radius: 8px; }
        .topbar-brand h1 { font-size: 17px; margin: 0; font-weight: 700; }
        .topbar-brand small { font-size: 12px; opacity: 0.9; display: block; }
        .topbar-right { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .user-pill {
            background: rgba(255,255,255,0.16);
            border: 1px solid rgba(255,255,255,0.28);
            padding: 6px 12px;
            border-radius: 999px;
            font-size: 12.5px;
            display: inline-flex;
            align-items: center;
            gap: 7px;
        }
        .nav-link {
            color: #fff;
            text-decoration: none;
            background: rgba(0,0,0,0.16);
            padding: 7px 12px;
            border-radius: 8px;
            font-size: 12.5px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .nav-link:hover { background: rgba(0,0,0,0.28); }

        .wrap { max-width: 1440px; margin: 18px auto 40px; padding: 0 18px; }

        .sop-banner {
            background: #f0fdfa;
            border: 1px solid #99f6e4;
            border-left: 4px solid var(--primary);
            border-radius: 10px;
            padding: 12px 16px;
            margin-bottom: 16px;
            font-size: 12.8px;
            color: #134e4a;
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px; margin-bottom: 16px; }
        .kpi-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 14px 16px;
            display: flex;
            align-items: center;
            gap: 12px;
            cursor: pointer;
            transition: transform 0.15s, box-shadow 0.15s;
        }
        .kpi-card:hover { transform: translateY(-2px); box-shadow: 0 4px 14px rgba(0,0,0,0.06); }
        .kpi-icon { width: 42px; height: 42px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0; }
        .kpi-val { font-size: 22px; font-weight: 700; line-height: 1.1; }
        .kpi-lbl { font-size: 12px; color: var(--muted); margin-top: 2px; }

        .tabs { display: flex; gap: 6px; border-bottom: 2px solid var(--border); margin-bottom: 14px; }
        .tab-btn {
            background: none;
            border: none;
            border-bottom: 2px solid transparent;
            margin-bottom: -2px;
            padding: 10px 18px;
            font-size: 13.5px;
            font-weight: 600;
            color: var(--muted);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 7px;
        }
        .tab-btn.active { color: var(--primary); border-bottom-color: var(--primary); }
        .tab-pane { display: none; }
        .tab-pane.active { display: block; }

        .toolbar {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 14px 16px;
            margin-bottom: 14px;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: flex-end;
        }
        .f-grp { display: flex; flex-direction: column; gap: 4px; }
        .f-grp label { font-size: 11.5px; font-weight: 600; color: #475569; }
        .ctrl {
            padding: 8px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 13px;
            font-family: inherit;
            background: #fff;
            color: var(--text);
        }
        .ctrl:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(15,118,110,0.12); }

        .btn {
            padding: 8px 14px;
            border-radius: 8px;
            border: 1px solid transparent;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-family: inherit;
        }
        .btn:disabled { opacity: 0.55; cursor: not-allowed; }
        .btn-primary { background: var(--primary); color: #fff; }
        .btn-primary:hover:not(:disabled) { background: var(--primary-dark); }
        .btn-blue { background: var(--blue); color: #fff; }
        .btn-blue:hover:not(:disabled) { background: #1d4ed8; }
        .btn-outline { background: #fff; border-color: #cbd5e1; color: #334155; }
        .btn-outline:hover:not(:disabled) { background: #f8fafc; }
        .btn-sm { padding: 5px 10px; font-size: 12px; }

        .table-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 1px 4px rgba(0,0,0,0.04);
        }
        .table-scroll { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 12.6px; }
        th {
            background: #f8fafc;
            color: #475569;
            font-weight: 700;
            text-align: left;
            padding: 11px 12px;
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
        }
        td { padding: 10px 12px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
        tbody tr:hover { background: #f8fafc; }
        tr.row-critical { background: #fff5f5; }
        tr.row-critical:hover { background: #fee2e2; }
        tr.row-warn { background: #fffbeb; }

        .pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }
        .pill-red   { background: #fee2e2; color: #b91c1c; }
        .pill-amber { background: #fef3c7; color: #b45309; }
        .pill-green { background: #dcfce7; color: #15803d; }
        .pill-slate { background: #f1f5f9; color: #475569; }
        .pill-teal  { background: #ccfbf1; color: #0f766e; }

        .ttv-grid { display: flex; flex-wrap: wrap; gap: 4px; max-width: 310px; }
        .ttv-chip {
            font-size: 11.5px;
            padding: 2px 6px;
            border-radius: 5px;
            background: #f1f5f9;
            color: #334155;
            white-space: nowrap;
        }
        .ttv-chip.bad { background: #fee2e2; color: #991b1b; font-weight: 700; border: 1px solid #fca5a5; }
        .ttv-chip.wrn { background: #fef3c7; color: #92400e; font-weight: 700; border: 1px solid #fcd34d; }

        .soapie-snippet { max-width: 300px; font-size: 11.8px; color: #334155; line-height: 1.45; }
        .soapie-snippet b { color: #0f766e; }

        .issue-list { display: flex; flex-direction: column; gap: 4px; max-width: 240px; }

        /* Modal */
        .modal-bg {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.58);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .modal-bg.open { display: flex; }
        .modal-box {
            background: #fff;
            border-radius: 14px;
            width: 100%;
            max-width: 960px;
            max-height: 93vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 24px 60px rgba(0,0,0,0.28);
        }
        .modal-hd {
            padding: 14px 20px;
            background: #f8fafc;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .modal-hd h3 { margin: 0; font-size: 15.5px; color: #0f172a; }
        .modal-bd { padding: 18px 20px; overflow-y: auto; flex: 1; }
        .modal-ft {
            padding: 12px 20px;
            background: #f8fafc;
            border-top: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .meta-strip {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 10px;
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 12px 14px;
            margin-bottom: 14px;
            font-size: 12.5px;
        }
        .meta-strip small { display: block; color: var(--muted); font-size: 11px; }
        .meta-strip strong { color: #0f172a; }

        .section-lbl {
            font-size: 12.5px;
            font-weight: 700;
            color: var(--primary);
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin: 14px 0 8px;
            padding-bottom: 4px;
            border-bottom: 1px solid #e2e8f0;
        }
        .grid-ttv { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; }
        .grid-soapie { display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; }
        @media (max-width: 720px) { .grid-soapie { grid-template-columns: 1fr; } }

        .fg label { display: flex; justify-content: space-between; font-size: 12px; font-weight: 600; color: #334155; margin-bottom: 4px; }
        .fg input, .fg select, .fg textarea {
            width: 100%;
            padding: 8px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 13px;
            font-family: inherit;
        }
        .fg textarea { min-height: 76px; resize: vertical; }
        .fg input.field-err, .fg textarea.field-err { border-color: #dc2626; background: #fef2f2; }
        .fg input.field-wrn, .fg textarea.field-wrn { border-color: #d97706; background: #fffbeb; }
        .field-hint { font-size: 11px; margin-top: 3px; min-height: 14px; }
        .field-hint.err { color: #dc2626; font-weight: 600; }
        .field-hint.wrn { color: #b45309; font-weight: 600; }

        .alasan-box {
            background: #fffbeb;
            border: 1px solid #fcd34d;
            border-radius: 10px;
            padding: 12px 14px;
            margin-top: 14px;
        }
        .quick-reasons { display: flex; flex-wrap: wrap; gap: 6px; margin: 6px 0 8px; }
        .q-chip {
            background: #fff;
            border: 1px solid #fbbf24;
            color: #92400e;
            padding: 4px 9px;
            border-radius: 999px;
            font-size: 11.5px;
            cursor: pointer;
        }
        .q-chip:hover { background: #fef3c7; }

        .toast-wrap { position: fixed; right: 18px; bottom: 18px; z-index: 10050; display: flex; flex-direction: column; gap: 8px; }
        .toast {
            padding: 11px 16px;
            border-radius: 10px;
            color: #fff;
            font-size: 13px;
            font-weight: 600;
            box-shadow: 0 8px 24px rgba(0,0,0,0.2);
            max-width: 440px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .toast-ok  { background: #059669; }
        .toast-err { background: #dc2626; }

        /* Patient History Timeline Modal */
        .patient-link {
            color: #0f172a;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            border-bottom: 1px dashed #0f766e;
        }
        .patient-link:hover { color: var(--primary); }
        .modal-wide { max-width: 1120px; }
        .hist-controls {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 12px;
        }
        .hist-pills { display: flex; flex-wrap: wrap; gap: 6px; }
        .h-pill {
            padding: 5px 11px;
            border-radius: 999px;
            border: 1px solid #cbd5e1;
            background: #fff;
            font-size: 12px;
            font-weight: 600;
            color: #475569;
            cursor: pointer;
        }
        .h-pill.active { background: var(--primary); color: #fff; border-color: var(--primary); }

        .trend-wrap {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow: hidden;
            margin-bottom: 14px;
        }
        .trend-hd {
            background: #f0fdfa;
            padding: 8px 14px;
            font-size: 12.5px;
            font-weight: 700;
            color: #0f766e;
            display: flex;
            align-items: center;
            justify-content: space-between;
            cursor: pointer;
        }
        .trend-tbl { width: 100%; border-collapse: collapse; font-size: 12px; }
        .trend-tbl th { background: #f8fafc; padding: 7px 10px; font-size: 11.5px; }
        .trend-tbl td { padding: 6px 10px; border-bottom: 1px solid #f1f5f9; }

        .timeline-list { display: flex; flex-direction: column; gap: 12px; }
        .tl-card {
            background: #fff;
            border: 1px solid var(--border);
            border-left: 4px solid #0f766e;
            border-radius: 10px;
            padding: 13px 16px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
        }
        .tl-card.is-critical { border-left-color: #dc2626; background: #fffafa; }
        .tl-card.is-warn     { border-left-color: #d97706; background: #fffdf5; }
        .tl-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            padding-bottom: 8px;
            margin-bottom: 8px;
            border-bottom: 1px solid #f1f5f9;
        }
        .tl-soapie {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 8px 16px;
            margin-top: 8px;
            font-size: 12.5px;
            line-height: 1.5;
        }
        @media (max-width: 720px) { .tl-soapie { grid-template-columns: 1fr; } }
        .tl-soapie .s-blk { background: #f8fafc; padding: 7px 10px; border-radius: 7px; border: 1px solid #eef2f7; }
        .tl-soapie .s-lbl { font-size: 11px; font-weight: 700; color: #0f766e; text-transform: uppercase; margin-bottom: 2px; }
        .tl-soapie .s-txt { color: #1e293b; white-space: pre-wrap; word-break: break-word; }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-brand">
        <img src="<?php echo htmlspecialchars($logo_src); ?>" alt="Logo">
        <div>
            <h1>Verifikasi &amp; Koreksi Kualitas SOAPIE / TTV</h1>
            <small><?php echo htmlspecialchars($nama_instansi); ?> &middot; Mode Uji Coba (Ralan &amp; Ranap &middot; Strict Update-Only)</small>
        </div>
    </div>
    <div class="topbar-right">
        <div class="user-pill">
            <i class="fas fa-user-md"></i>
            <span><strong><?php echo htmlspecialchars($dokterAuth['nm_dokter']); ?></strong> (<?php echo htmlspecialchars($dokterAuth['kd_dokter']); ?> &middot; <?php echo htmlspecialchars($dokterAuth['nm_sps']); ?>)</span>
        </div>
        <a href="casemix.php" class="nav-link"><i class="fas fa-th-large"></i> Casemix</a>
        <a href="index.php" class="nav-link"><i class="fas fa-home"></i> Beranda</a>
    </div>
</header>

<div class="wrap">
    <div class="sop-banner">
        <i class="fas fa-shield-halved" style="font-size:18px;"></i>
        <div>
            <strong>Kepatuhan SOP Pelimpahan Wewenang:</strong>
            Halaman ini <b>hanya mengizinkan koreksi (UPDATE)</b> pada baris <code>pemeriksaan_ralan</code> &amp; <code>pemeriksaan_ranap</code> yang sudah ada (tanpa tambah/hapus data).
            <b>NIP pengisi asli tidak akan berubah</b>, dan setiap koreksi otomatis tercatat di <code>trackersql</code> atas nama akun Anda (<code><?php echo htmlspecialchars($dokterAuth['kd_dokter']); ?></code>).
        </div>
    </div>

    <!-- KPI Cards -->
    <div class="kpi-grid">
        <div class="kpi-card" onclick="setAnomaliFilter('all')">
            <div class="kpi-icon" style="background:#eff6ff;color:#2563eb;"><i class="fas fa-clipboard-list"></i></div>
            <div>
                <div class="kpi-val" id="kpiTotal">-</div>
                <div class="kpi-lbl">Total Baris Dipindai</div>
            </div>
        </div>
        <div class="kpi-card" onclick="setAnomaliFilter('critical')">
            <div class="kpi-icon" style="background:#fee2e2;color:#dc2626;"><i class="fas fa-triangle-exclamation"></i></div>
            <div>
                <div class="kpi-val" id="kpiCritical" style="color:#dc2626;">-</div>
                <div class="kpi-lbl">Typo Kritis / Mustahil (Merah)</div>
            </div>
        </div>
        <div class="kpi-card" onclick="setAnomaliFilter('any')">
            <div class="kpi-icon" style="background:#fef3c7;color:#d97706;"><i class="fas fa-circle-exclamation"></i></div>
            <div>
                <div class="kpi-val" id="kpiWarn" style="color:#d97706;">-</div>
                <div class="kpi-lbl">Peringatan / Perlu Cek (Kuning)</div>
            </div>
        </div>
        <div class="kpi-card" onclick="setAnomaliFilter('all')">
            <div class="kpi-icon" style="background:#dcfce7;color:#16a34a;"><i class="fas fa-circle-check"></i></div>
            <div>
                <div class="kpi-val" id="kpiNormal" style="color:#16a34a;">-</div>
                <div class="kpi-lbl">Normal / Wajar</div>
            </div>
        </div>
    </div>

    <!-- Tabs -->
    <div class="tabs">
        <button class="tab-btn active" id="tabBtnData" onclick="switchTab('data')">
            <i class="fas fa-stethoscope"></i> Daftar Pemeriksaan (Ralan &amp; Ranap)
        </button>
        <button class="tab-btn" id="tabBtnHistory" onclick="switchTab('history')">
            <i class="fas fa-clock-rotate-left"></i> Riwayat Koreksi (<code>trackersql</code>)
        </button>
    </div>

    <!-- TAB 1: DATA PEMERIKSAAN -->
    <div class="tab-pane active" id="paneData">
        <div class="toolbar">
            <div class="f-grp">
                <label>Sumber Data</label>
                <select id="fSumber" class="ctrl" onchange="onSumberChange()">
                    <option value="ralan">Rawat Jalan (pemeriksaan_ralan)</option>
                    <option value="ranap">Rawat Inap (pemeriksaan_ranap)</option>
                </select>
            </div>
            <div class="f-grp">
                <label>Tanggal Mulai</label>
                <input type="date" id="fTgl1" class="ctrl" value="<?php echo date('Y-m-d'); ?>">
            </div>
            <div class="f-grp">
                <label>Tanggal Akhir</label>
                <input type="date" id="fTgl2" class="ctrl" value="<?php echo date('Y-m-d'); ?>">
            </div>
            <div class="f-grp">
                <label>Filter Tampilan</label>
                <select id="fAnomali" class="ctrl" onchange="loadData()">
                    <option value="all">Semua Data (Normal + Anomali)</option>
                    <option value="any">Hanya Anomali (Merah + Kuning)</option>
                    <option value="critical">Hanya Typo Kritis (Merah)</option>
                </select>
            </div>
            <div class="f-grp" id="grpPoli">
                <label>Poliklinik</label>
                <select id="fPoli" class="ctrl" onchange="loadData()">
                    <option value="">Semua Poliklinik</option>
                    <?php foreach ($poliList as $p): ?>
                        <option value="<?php echo htmlspecialchars($p['kd_poli']); ?>"><?php echo htmlspecialchars($p['nm_poli']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="f-grp" id="grpBangsal" style="display:none;">
                <label>Bangsal / Ruang</label>
                <select id="fBangsal" class="ctrl" onchange="loadData()">
                    <option value="">Semua Bangsal</option>
                    <?php foreach ($bangsalList as $b): ?>
                        <option value="<?php echo htmlspecialchars($b['kd_bangsal']); ?>"><?php echo htmlspecialchars($b['nm_bangsal']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="f-grp" style="flex:1;min-width:210px;">
                <label>Cari Pasien / No. Rawat / Pengisi</label>
                <input type="text" id="fSearch" class="ctrl" placeholder="No. Rawat, No. RM, Nama Pasien, NIP/Nama pengisi..." onkeydown="if(event.key==='Enter') loadData()">
            </div>
            <div class="f-grp">
                <button class="btn btn-primary" onclick="loadData()"><i class="fas fa-search"></i> Tampilkan</button>
            </div>
        </div>

        <div class="table-card">
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Waktu &amp; Pasien</th>
                            <th>Unit &amp; Pengisi Asli (NIP)</th>
                            <th>Tanda-Tanda Vital (TTV)</th>
                            <th>Ringkasan SOAPIE</th>
                            <th>Status / Deteksi Anomali</th>
                            <th style="text-align:right;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyData">
                        <tr><td colspan="6" style="text-align:center;padding:30px;color:#64748b;">Memuat data pemeriksaan...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 2: RIWAYAT KOREKSI TRACKERSQL -->
    <div class="tab-pane" id="paneHistory">
        <div class="toolbar">
            <div class="f-grp">
                <label>Tanggal Mulai</label>
                <input type="date" id="hTgl1" class="ctrl" value="<?php echo date('Y-m-d', strtotime('-7 days')); ?>">
            </div>
            <div class="f-grp">
                <label>Tanggal Akhir</label>
                <input type="date" id="hTgl2" class="ctrl" value="<?php echo date('Y-m-d'); ?>">
            </div>
            <div class="f-grp" style="flex:1;min-width:220px;">
                <label>Cari No. Rawat / Dokter Pengedit / Alasan</label>
                <input type="text" id="hSearch" class="ctrl" placeholder="Cari di riwayat trackersql..." onkeydown="if(event.key==='Enter') loadHistory()">
            </div>
            <div class="f-grp">
                <button class="btn btn-primary" onclick="loadHistory()"><i class="fas fa-sync-alt"></i> Muat Riwayat</button>
            </div>
        </div>
        <div class="table-card">
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Waktu Edit</th>
                            <th>Dokter Pengedit (<code>usere</code>)</th>
                            <th>Tabel &amp; No. Rawat</th>
                            <th>NIP Pengisi Asli</th>
                            <th>Alasan Koreksi</th>
                            <th>Perubahan (Before &rarr; After)</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyHistory">
                        <tr><td colspan="6" style="text-align:center;padding:30px;color:#64748b;">Klik tab ini untuk memuat riwayat koreksi...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- MODAL RIWAYAT PERKEMBANGAN SOAPIE PER NO. RAWAT -->
<div class="modal-bg" id="modalPatientHistory" style="z-index:9990;">
    <div class="modal-box modal-wide">
        <div class="modal-hd">
            <h3 id="phTitle"><i class="fas fa-timeline" style="color:var(--primary);"></i> Riwayat Perkembangan SOAPIE &amp; TTV</h3>
            <button class="btn btn-outline btn-sm" onclick="closePatientHistory()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-bd">
            <div class="meta-strip" id="phMeta"></div>
            <div id="phDiagBox" style="display:none;margin-bottom:12px;font-size:12.5px;"></div>

            <div class="hist-controls">
                <div class="hist-pills" id="phFilterPills">
                    <button class="h-pill active" onclick="setPhFilter('all', this)">Semua (<span id="phCntAll">0</span>)</button>
                    <button class="h-pill" onclick="setPhFilter('ranap', this)">Rawat Inap (<span id="phCntRanap">0</span>)</button>
                    <button class="h-pill" onclick="setPhFilter('ralan', this)">Rawat Jalan (<span id="phCntRalan">0</span>)</button>
                    <button class="h-pill" onclick="setPhFilter('anomali', this)">Hanya Anomali (<span id="phCntAnom">0</span>)</button>
                </div>
                <div style="display:flex;gap:8px;align-items:center;">
                    <button class="btn btn-outline btn-sm" id="btnPhSort" onclick="togglePhSort()">
                        <i class="fas fa-arrow-up-short-wide"></i> Urutan: Kronologis (Awal &rarr; Terbaru)
                    </button>
                </div>
            </div>

            <!-- Tabel Tren TTV ringkas -->
            <div class="trend-wrap" id="phTrendWrap" style="display:none;">
                <div class="trend-hd" onclick="toggleTrendTable()">
                    <span><i class="fas fa-chart-line"></i> Ringkasan Tren Tanda-Tanda Vital (TTV) Selama Perawatan</span>
                    <i class="fas fa-chevron-down" id="phTrendChevron"></i>
                </div>
                <div id="phTrendBody" style="overflow-x:auto;"></div>
            </div>

            <!-- Timeline Kartu SOAPIE -->
            <div class="timeline-list" id="phTimeline">
                <div style="text-align:center;padding:30px;color:#64748b;">Memuat riwayat pasien...</div>
            </div>
        </div>
        <div class="modal-ft">
            <small style="color:#64748b;"><i class="fas fa-info-circle"></i> Klik tombol <b>Koreksi</b> pada entri mana saja untuk memperbaiki data SOAPIE/TTV (NIP pengisi asli tetap terjaga).</small>
            <button type="button" class="btn btn-outline" onclick="closePatientHistory()">Tutup</button>
        </div>
    </div>
</div>

<!-- MODAL EDIT KOREKSI -->
<div class="modal-bg" id="modalEdit" style="z-index:10010;">
    <div class="modal-box">
        <div class="modal-hd">
            <h3><i class="fas fa-pen-to-square" style="color:var(--primary);"></i> Koreksi Pemeriksaan (Update-Only)</h3>
            <button class="btn btn-outline btn-sm" onclick="closeEditModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-bd">
            <div class="meta-strip">
                <div><small>Pasien &amp; No. RM</small><strong id="mPasien">-</strong></div>
                <div><small>No. Rawat &amp; Waktu Pemeriksaan</small><strong id="mRawat">-</strong></div>
                <div><small>Pengisi Asli (NIP Terkunci)</small><strong id="mPengisi" style="color:#0f766e;">-</strong></div>
                <div><small>Dokter Pengedit (Dicatat di trackersql)</small><strong style="color:#2563eb;"><?php echo htmlspecialchars($dokterAuth['nm_dokter'] . ' (' . $dokterAuth['kd_dokter'] . ')'); ?></strong></div>
            </div>

            <div id="mIssueBanner" style="display:none;background:#fef2f2;border:1px solid #fca5a5;border-radius:8px;padding:10px 12px;margin-bottom:12px;font-size:12.5px;color:#991b1b;"></div>

            <form id="formEdit" onsubmit="return false;">
                <input type="hidden" id="eSumber">
                <input type="hidden" id="eNoRawat">
                <input type="hidden" id="eTgl">
                <input type="hidden" id="eJam">

                <div class="section-lbl"><i class="fas fa-heart-pulse"></i> Tanda-Tanda Vital (TTV)</div>
                <div class="grid-ttv">
                    <div class="fg">
                        <label>Suhu (°C) <small>maks 5</small></label>
                        <input type="text" id="eSuhu" maxlength="5" oninput="liveValidateTTV()">
                        <div class="field-hint" id="hSuhu"></div>
                    </div>
                    <div class="fg">
                        <label>Tensi (mmHg) <small>maks 8</small></label>
                        <input type="text" id="eTensi" maxlength="8" placeholder="120/80" oninput="liveValidateTTV()">
                        <div class="field-hint" id="hTensi"></div>
                    </div>
                    <div class="fg">
                        <label>Nadi (/mnt) <small>maks 3</small></label>
                        <input type="text" id="eNadi" maxlength="3" oninput="liveValidateTTV()">
                        <div class="field-hint" id="hNadi"></div>
                    </div>
                    <div class="fg">
                        <label>Respirasi (/mnt) <small>maks 3</small></label>
                        <input type="text" id="eRr" maxlength="3" oninput="liveValidateTTV()">
                        <div class="field-hint" id="hRr"></div>
                    </div>
                    <div class="fg">
                        <label>SpO2 (%) <small>maks 3</small></label>
                        <input type="text" id="eSpo2" maxlength="3" oninput="liveValidateTTV()">
                        <div class="field-hint" id="hSpo2"></div>
                    </div>
                    <div class="fg">
                        <label>Tinggi (cm) <small>maks 5</small></label>
                        <input type="text" id="eTinggi" maxlength="5" oninput="liveValidateTTV()">
                        <div class="field-hint" id="hTinggi"></div>
                    </div>
                    <div class="fg">
                        <label>Berat (kg) <small>maks 5</small></label>
                        <input type="text" id="eBerat" maxlength="5" oninput="liveValidateTTV()">
                        <div class="field-hint" id="hBerat"></div>
                    </div>
                    <div class="fg">
                        <label>GCS <small>maks 10</small></label>
                        <input type="text" id="eGcs" maxlength="10">
                        <div class="field-hint"></div>
                    </div>
                    <div class="fg" id="fgLingkar">
                        <label>Lingkar Perut <small>maks 5</small></label>
                        <input type="text" id="eLingkar" maxlength="5">
                        <div class="field-hint"></div>
                    </div>
                    <div class="fg">
                        <label>Kesadaran</label>
                        <select id="eKesadaran">
                            <?php foreach ($KESADARAN_ENUM as $k): ?>
                                <option value="<?php echo htmlspecialchars($k); ?>"><?php echo htmlspecialchars($k); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="field-hint"></div>
                    </div>
                    <div class="fg" style="grid-column: span 2;">
                        <label>Alergi <small>maks 80</small></label>
                        <input type="text" id="eAlergi" maxlength="80">
                        <div class="field-hint"></div>
                    </div>
                </div>

                <div class="section-lbl"><i class="fas fa-notes-medical"></i> Catatan SOAPIE</div>
                <div class="grid-soapie">
                    <div class="fg">
                        <label>Subjektif / Keluhan (<code>keluhan</code>)</label>
                        <textarea id="eKeluhan" maxlength="2000"></textarea>
                    </div>
                    <div class="fg">
                        <label>Objektif / Pemeriksaan (<code>pemeriksaan</code>)</label>
                        <textarea id="ePemeriksaan" maxlength="2000"></textarea>
                    </div>
                    <div class="fg">
                        <label>Asesmen / Penilaian (<code>penilaian</code>)</label>
                        <textarea id="ePenilaian" maxlength="2000"></textarea>
                    </div>
                    <div class="fg">
                        <label>Plan / RTL (<code>rtl</code>)</label>
                        <textarea id="eRtl" maxlength="2000"></textarea>
                    </div>
                    <div class="fg">
                        <label>Instruksi (<code>instruksi</code>)</label>
                        <textarea id="eInstruksi" maxlength="2000"></textarea>
                    </div>
                    <div class="fg">
                        <label>Evaluasi (<code>evaluasi</code>)</label>
                        <textarea id="eEvaluasi" maxlength="2000"></textarea>
                    </div>
                </div>

                <div class="alasan-box">
                    <label style="font-size:12.5px;font-weight:700;color:#92400e;display:block;">
                        <i class="fas fa-file-signature"></i> Alasan Koreksi (Wajib — tercatat di <code>trackersql</code>) *
                    </label>
                    <div class="quick-reasons">
                        <span class="q-chip" onclick="setAlasan('Typo angka TTV (salah ketik digit)')">Typo angka TTV</span>
                        <span class="q-chip" onclick="setAlasan('Perbaikan format suhu / lupa titik desimal')">Lupa titik desimal suhu</span>
                        <span class="q-chip" onclick="setAlasan('Perbaikan format tensi Sistolik/Diastolik')">Format tensi salah</span>
                        <span class="q-chip" onclick="setAlasan('Perbaikan ejaan / kejelasan redaksi SOAPIE')">Redaksi SOAPIE</span>
                        <span class="q-chip" onclick="setAlasan('Verifikasi mutu RME sesuai SOP pelimpahan wewenang')">Verifikasi mutu RME</span>
                    </div>
                    <input type="text" id="eAlasan" class="ctrl" style="width:100%;" placeholder="Tulis alasan koreksi secara jelas..." required>
                </div>
            </form>
        </div>
        <div class="modal-ft">
            <small style="color:#64748b;"><i class="fas fa-lock"></i> NIP pengisi asli tidak berubah &middot; Tercatat otomatis di <code>trackersql</code></small>
            <div style="display:flex;gap:8px;">
                <button type="button" class="btn btn-outline" onclick="closeEditModal()">Batal</button>
                <button type="button" class="btn btn-primary" id="btnSaveEdit" onclick="submitEdit()">
                    <i class="fas fa-save"></i> Simpan Koreksi
                </button>
            </div>
        </div>
    </div>
</div>

<div class="toast-wrap" id="toastWrap"></div>

<script>
const SELF_URL = 'verifikasi_soapie_dokter.php';
let rowCache = [];
let editingRow = null;

function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function showToast(msg, type = 'ok') {
    const w = document.getElementById('toastWrap');
    const el = document.createElement('div');
    el.className = 'toast toast-' + type;
    el.innerHTML = `<i class="fas ${type === 'ok' ? 'fa-check-circle' : 'fa-times-circle'}"></i><span>${esc(msg)}</span>`;
    w.appendChild(el);
    setTimeout(() => el.remove(), 4800);
}

function switchTab(t) {
    document.getElementById('tabBtnData').classList.toggle('active', t === 'data');
    document.getElementById('tabBtnHistory').classList.toggle('active', t === 'history');
    document.getElementById('paneData').classList.toggle('active', t === 'data');
    document.getElementById('paneHistory').classList.toggle('active', t === 'history');
    if (t === 'history') loadHistory();
}

function onSumberChange() {
    const s = document.getElementById('fSumber').value;
    document.getElementById('grpPoli').style.display    = (s === 'ralan') ? 'flex' : 'none';
    document.getElementById('grpBangsal').style.display = (s === 'ranap') ? 'flex' : 'none';
    loadData();
}

function setAnomaliFilter(val) {
    switchTab('data');
    document.getElementById('fAnomali').value = val;
    loadData();
}

async function loadData() {
    const sumber  = document.getElementById('fSumber').value;
    const tgl1    = document.getElementById('fTgl1').value;
    const tgl2    = document.getElementById('fTgl2').value;
    const anomali = document.getElementById('fAnomali').value;
    const unit    = (sumber === 'ralan') ? document.getElementById('fPoli').value : document.getElementById('fBangsal').value;
    const search  = document.getElementById('fSearch').value.trim();

    const tbody = document.getElementById('tbodyData');
    tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:30px;color:#64748b;"><i class="fas fa-spinner fa-spin"></i> Memindai data pemeriksaan...</td></tr>';

    try {
        const qs = new URLSearchParams({ ajax: '1', action: 'load_data', sumber, tgl1, tgl2, anomali, unit, search });
        const resp = await fetch(`${SELF_URL}?${qs}`);
        const json = await resp.json();
        if (!json.success) throw new Error(json.message || 'Gagal memuat data.');

        document.getElementById('kpiTotal').textContent    = json.summary.total.toLocaleString('id-ID');
        document.getElementById('kpiCritical').textContent = json.summary.critical.toLocaleString('id-ID');
        document.getElementById('kpiWarn').textContent     = json.summary.warn.toLocaleString('id-ID');
        document.getElementById('kpiNormal').textContent   = json.summary.normal.toLocaleString('id-ID');

        rowCache = json.rows || [];
        if (!rowCache.length) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:32px;color:#16a34a;"><i class="fas fa-check-circle"></i> Tidak ditemukan data sesuai filter (atau tidak ada anomali pada periode ini).</td></tr>';
            return;
        }

        tbody.innerHTML = rowCache.map((r, idx) => {
            const issueByField = {};
            (r.issues || []).forEach(it => {
                if (!issueByField[it.field] || it.level === 'critical') issueByField[it.field] = it.level;
            });
            const chip = (label, val, field) => {
                if (val === null || val === undefined || String(val).trim() === '') return '';
                const lvl = issueByField[field] || '';
                const cls = lvl === 'critical' ? 'bad' : (lvl === 'warn' ? 'wrn' : '');
                return `<span class="ttv-chip ${cls}">${label}: ${esc(val)}</span>`;
            };

            const trCls = r.severity === 'critical' ? 'row-critical' : (r.severity === 'warn' ? 'row-warn' : '');
            const statusHtml = (r.issues && r.issues.length)
                ? `<div class="issue-list">${r.issues.map(it => `<span class="pill ${it.level === 'critical' ? 'pill-red' : 'pill-amber'}">${esc(it.msg)}</span>`).join('')}</div>`
                : `<span class="pill pill-green"><i class="fas fa-check"></i> Wajar</span>`;

            const clip = s => {
                const t = String(s || '').trim();
                return t.length > 65 ? t.substring(0, 65) + '…' : (t || '-');
            };

            return `<tr class="${trCls}">
                <td>
                    <div>
                        <a href="javascript:void(0)" class="patient-link" title="Klik untuk melihat riwayat perkembangan SOAPIE & TTV lengkap pasien ini" onclick="openPatientHistory('${esc(r.no_rawat)}')">${esc(r.nm_pasien)}</a>
                        <span class="pill pill-slate">${esc(r.umurdaftar)} ${esc(r.sttsumur)} / ${esc(r.jk)}</span>
                    </div>
                    <div style="font-size:11.5px;color:#475569;margin-top:2px;">RM: <b>${esc(r.no_rkm_medis)}</b> &middot; <a href="javascript:void(0)" style="color:#0f766e;text-decoration:none;" onclick="openPatientHistory('${esc(r.no_rawat)}')">${esc(r.no_rawat)}</a></div>
                    <div style="font-size:11.5px;color:#64748b;margin-top:2px;"><i class="far fa-clock"></i> ${esc(r.tgl_perawatan)} ${esc(r.jam_rawat)}</div>
                </td>
                <td>
                    <span class="pill pill-teal">${esc(r.nm_unit)}</span>
                    <div style="margin-top:4px;font-weight:600;color:#0f172a;">${esc(r.nm_pengisi)}</div>
                    <div style="font-size:11px;color:#64748b;">NIP Asli: <code>${esc(r.nip)}</code></div>
                </td>
                <td>
                    <div class="ttv-grid">
                        ${chip('Suhu', r.suhu_tubuh, 'suhu_tubuh')}
                        ${chip('TD', r.tensi, 'tensi')}
                        ${chip('Nadi', r.nadi, 'nadi')}
                        ${chip('RR', r.respirasi, 'respirasi')}
                        ${chip('SpO2', r.spo2, 'spo2')}
                        ${chip('TB', r.tinggi, 'tinggi')}
                        ${chip('BB', r.berat, 'berat')}
                        ${chip('GCS', r.gcs, 'gcs')}
                    </div>
                </td>
                <td>
                    <div class="soapie-snippet">
                        <div><b>S:</b> ${esc(clip(r.keluhan))}</div>
                        <div><b>O:</b> ${esc(clip(r.pemeriksaan))}</div>
                        <div><b>A:</b> ${esc(clip(r.penilaian))}</div>
                        <div><b>P:</b> ${esc(clip(r.rtl))}</div>
                    </div>
                </td>
                <td>${statusHtml}</td>
                <td style="text-align:right;white-space:nowrap;">
                    <div style="display:inline-flex;gap:5px;">
                        <button class="btn btn-outline btn-sm" title="Lihat Riwayat Perkembangan SOAPIE per No. Rawat" onclick="openPatientHistory('${esc(r.no_rawat)}')">
                            <i class="fas fa-timeline"></i> Riwayat
                        </button>
                        <button class="btn btn-blue btn-sm" onclick="openEditModal(${idx})">
                            <i class="fas fa-pen"></i> Koreksi
                        </button>
                    </div>
                </td>
            </tr>`;
        }).join('');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:28px;color:#dc2626;">Error: ${esc(e.message)}</td></tr>`;
    }
}

function openEditModal(idx) {
    const r = rowCache[idx];
    if (!r) return;
    openEditModalFromRow(r);
}

function openEditModalFromRow(r) {
    if (!r) return;
    editingRow = r;

    document.getElementById('mPasien').textContent  = `${r.nm_pasien} (RM: ${r.no_rkm_medis} · ${r.umurdaftar} ${r.sttsumur})`;
    document.getElementById('mRawat').textContent   = `${r.no_rawat} · ${r.tgl_perawatan} ${r.jam_rawat} (${r.sumber.toUpperCase()})`;
    document.getElementById('mPengisi').textContent = `${r.nm_pengisi} (${r.nip})`;

    const ban = document.getElementById('mIssueBanner');
    if (r.issues && r.issues.length) {
        ban.style.display = 'block';
        ban.innerHTML = '<strong><i class="fas fa-triangle-exclamation"></i> Anomali Terdeteksi:</strong> ' +
            r.issues.map(i => esc(i.msg)).join(' &bull; ');
    } else {
        ban.style.display = 'none';
    }

    document.getElementById('eSumber').value      = r.sumber;
    document.getElementById('eNoRawat').value     = r.no_rawat;
    document.getElementById('eTgl').value         = r.tgl_perawatan;
    document.getElementById('eJam').value         = r.jam_rawat;
    document.getElementById('eSuhu').value        = r.suhu_tubuh || '';
    document.getElementById('eTensi').value       = r.tensi || '';
    document.getElementById('eNadi').value        = r.nadi || '';
    document.getElementById('eRr').value          = r.respirasi || '';
    document.getElementById('eSpo2').value        = r.spo2 || '';
    document.getElementById('eTinggi').value      = r.tinggi || '';
    document.getElementById('eBerat').value       = r.berat || '';
    document.getElementById('eGcs').value         = r.gcs || '';
    document.getElementById('eLingkar').value     = r.lingkar_perut || '';
    document.getElementById('fgLingkar').style.display = (r.sumber === 'ralan') ? 'block' : 'none';
    document.getElementById('eKesadaran').value   = r.kesadaran || 'Compos Mentis';
    document.getElementById('eAlergi').value      = r.alergi || '';
    document.getElementById('eKeluhan').value     = r.keluhan || '';
    document.getElementById('ePemeriksaan').value = r.pemeriksaan || '';
    document.getElementById('ePenilaian').value   = r.penilaian || '';
    document.getElementById('eRtl').value         = r.rtl || '';
    document.getElementById('eInstruksi').value   = r.instruksi || '';
    document.getElementById('eEvaluasi').value    = r.evaluasi || '';
    document.getElementById('eAlasan').value      = '';

    liveValidateTTV();
    document.getElementById('modalEdit').classList.add('open');
}

function closeEditModal() {
    document.getElementById('modalEdit').classList.remove('open');
    editingRow = null;
}

function setAlasan(txt) {
    document.getElementById('eAlasan').value = txt;
}

function markField(inputId, hintId, level, msg) {
    const inp = document.getElementById(inputId);
    const hnt = document.getElementById(hintId);
    inp.classList.remove('field-err', 'field-wrn');
    hnt.className = 'field-hint';
    hnt.textContent = msg || '';
    if (level === 'err') { inp.classList.add('field-err'); hnt.classList.add('err'); }
    else if (level === 'wrn') { inp.classList.add('field-wrn'); hnt.classList.add('wrn'); }
}

function liveValidateTTV() {
    const num = v => {
        const s = v.trim();
        if (!s || s === '-') return null;
        const n = s.replace(',', '.');
        return /^-?\d+(\.\d+)?$/.test(n) ? parseFloat(n) : NaN;
    };

    // Suhu
    const sVal = document.getElementById('eSuhu').value;
    const sNum = num(sVal);
    if (Number.isNaN(sNum)) markField('eSuhu', 'hSuhu', 'err', 'Harus angka (mis. 36.5)');
    else if (sNum !== null && (sNum < 30 || sNum > 43)) markField('eSuhu', 'hSuhu', 'err', 'Di luar batas 30–43°C');
    else if (sNum !== null && (sNum < 35 || sNum > 41)) markField('eSuhu', 'hSuhu', 'wrn', 'Suhu ekstrem, pastikan benar');
    else markField('eSuhu', 'hSuhu', '', '');

    // Tensi
    const tVal = document.getElementById('eTensi').value.trim();
    if (tVal && tVal !== '-') {
        const m = tVal.match(/^(\d{1,3})\s*\/\s*(\d{1,3})$/);
        if (!m) markField('eTensi', 'hTensi', 'err', 'Format harus Sistolik/Diastolik');
        else {
            const sys = +m[1], dia = +m[2];
            if (sys < 40 || sys > 300 || dia < 20 || dia > 200) markField('eTensi', 'hTensi', 'err', 'Di luar batas biologis');
            else if (sys <= dia) markField('eTensi', 'hTensi', 'err', 'Sistolik harus > Diastolik');
            else if (sys > 220 || sys < 70 || dia > 130 || dia < 40) markField('eTensi', 'hTensi', 'wrn', 'Tensi ekstrem');
            else markField('eTensi', 'hTensi', '', '');
        }
    } else markField('eTensi', 'hTensi', '', '');

    // Nadi
    const nVal = document.getElementById('eNadi').value.trim();
    if (nVal && nVal !== '-') {
        if (!/^\d+$/.test(nVal)) markField('eNadi', 'hNadi', 'err', 'Harus angka bulat');
        else if (+nVal < 20 || +nVal > 240) markField('eNadi', 'hNadi', 'err', 'Di luar batas 20–240/mnt');
        else if (+nVal < 40 || +nVal > 180) markField('eNadi', 'hNadi', 'wrn', 'Nadi ekstrem');
        else markField('eNadi', 'hNadi', '', '');
    } else markField('eNadi', 'hNadi', '', '');

    // Respirasi
    const rVal = document.getElementById('eRr').value.trim();
    if (rVal && rVal !== '-') {
        if (!/^\d+$/.test(rVal)) markField('eRr', 'hRr', 'err', 'Harus angka bulat');
        else if (+rVal < 4 || +rVal > 90) markField('eRr', 'hRr', 'err', 'Di luar batas 4–90/mnt');
        else if (+rVal < 8 || +rVal > 50) markField('eRr', 'hRr', 'wrn', 'RR ekstrem');
        else markField('eRr', 'hRr', '', '');
    } else markField('eRr', 'hRr', '', '');

    // SpO2
    const spNum = num(document.getElementById('eSpo2').value);
    if (Number.isNaN(spNum)) markField('eSpo2', 'hSpo2', 'err', 'Harus angka');
    else if (spNum !== null && (spNum > 100 || spNum < 40)) markField('eSpo2', 'hSpo2', 'err', 'Harus 40–100%');
    else if (spNum !== null && spNum < 85) markField('eSpo2', 'hSpo2', 'wrn', 'SpO2 rendah');
    else markField('eSpo2', 'hSpo2', '', '');

    // Tinggi
    const tbNum = num(document.getElementById('eTinggi').value);
    if (Number.isNaN(tbNum)) markField('eTinggi', 'hTinggi', 'err', 'Harus angka');
    else if (tbNum !== null && (tbNum <= 0 || tbNum > 250)) markField('eTinggi', 'hTinggi', 'err', 'Harus 1–250 cm');
    else markField('eTinggi', 'hTinggi', '', '');

    // Berat
    const bbNum = num(document.getElementById('eBerat').value);
    if (Number.isNaN(bbNum)) markField('eBerat', 'hBerat', 'err', 'Harus angka');
    else if (bbNum !== null && (bbNum <= 0 || bbNum > 300)) markField('eBerat', 'hBerat', 'err', 'Harus 1–300 kg');
    else markField('eBerat', 'hBerat', '', '');
}

async function submitEdit() {
    const alasan = document.getElementById('eAlasan').value.trim();
    if (alasan.length < 3) {
        showToast('Alasan koreksi wajib diisi (minimal 3 karakter).', 'err');
        document.getElementById('eAlasan').focus();
        return;
    }

    const fd = new FormData();
    fd.append('ajax', '1');
    fd.append('action', 'save_edit');
    fd.append('sumber',        document.getElementById('eSumber').value);
    fd.append('no_rawat',      document.getElementById('eNoRawat').value);
    fd.append('tgl_perawatan', document.getElementById('eTgl').value);
    fd.append('jam_rawat',     document.getElementById('eJam').value);
    fd.append('suhu_tubuh',    document.getElementById('eSuhu').value);
    fd.append('tensi',         document.getElementById('eTensi').value);
    fd.append('nadi',          document.getElementById('eNadi').value);
    fd.append('respirasi',     document.getElementById('eRr').value);
    fd.append('spo2',          document.getElementById('eSpo2').value);
    fd.append('tinggi',        document.getElementById('eTinggi').value);
    fd.append('berat',         document.getElementById('eBerat').value);
    fd.append('gcs',           document.getElementById('eGcs').value);
    fd.append('lingkar_perut', document.getElementById('eLingkar').value);
    fd.append('kesadaran',     document.getElementById('eKesadaran').value);
    fd.append('alergi',        document.getElementById('eAlergi').value);
    fd.append('keluhan',       document.getElementById('eKeluhan').value);
    fd.append('pemeriksaan',   document.getElementById('ePemeriksaan').value);
    fd.append('penilaian',     document.getElementById('ePenilaian').value);
    fd.append('rtl',           document.getElementById('eRtl').value);
    fd.append('instruksi',     document.getElementById('eInstruksi').value);
    fd.append('evaluasi',      document.getElementById('eEvaluasi').value);
    fd.append('alasan',        alasan);

    const btn = document.getElementById('btnSaveEdit');
    btn.disabled = true;
    try {
        const resp = await fetch(SELF_URL, { method: 'POST', body: fd });
        const json = await resp.json();
        if (!json.success) throw new Error(json.message);
        showToast(json.message, 'ok');
        closeEditModal();
        loadData();
        if (currentHistoryNoRawat) {
            openPatientHistory(currentHistoryNoRawat);
        }
    } catch (e) {
        showToast(e.message, 'err');
    } finally {
        btn.disabled = false;
    }
}

async function loadHistory() {
    const tgl1   = document.getElementById('hTgl1').value;
    const tgl2   = document.getElementById('hTgl2').value;
    const search = document.getElementById('hSearch').value.trim();
    const tbody  = document.getElementById('tbodyHistory');
    tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:28px;color:#64748b;"><i class="fas fa-spinner fa-spin"></i> Memuat riwayat trackersql...</td></tr>';

    try {
        const qs = new URLSearchParams({ ajax: '1', action: 'load_history', tgl1, tgl2, search });
        const resp = await fetch(`${SELF_URL}?${qs}`);
        const json = await resp.json();
        if (!json.success) throw new Error(json.message);

        if (!json.rows.length) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:30px;color:#64748b;">Belum ada riwayat koreksi pada rentang tanggal ini.</td></tr>';
            return;
        }
        tbody.innerHTML = json.rows.map(r => `<tr>
            <td style="white-space:nowrap;">${esc(r.tanggal)}</td>
            <td><strong>${esc(r.nm_pengedit)}</strong><div style="font-size:11px;color:#64748b;"><code>${esc(r.usere)}</code></div></td>
            <td><span class="pill pill-teal">${esc(r.tabel)}</span><div style="font-size:12px;margin-top:3px;font-weight:600;">${esc(r.no_rawat)}</div></td>
            <td><code>${esc(r.nip_asli)}</code></td>
            <td>${esc(r.alasan)}</td>
            <td style="font-size:11.8px;color:#334155;max-width:380px;word-break:break-word;">${esc(r.diff)}</td>
        </tr>`).join('');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:28px;color:#dc2626;">Error: ${esc(e.message)}</td></tr>`;
    }
}

// ============================================================
// RIWAYAT PERKEMBANGAN SOAPIE & TTV PER NOMOR RAWAT
// ============================================================
let currentHistoryNoRawat = '';
let phEntries = [];
let phFilter = 'all';
let phSortAsc = true; // true = kronologis awal -> terbaru

async function openPatientHistory(noRawat) {
    currentHistoryNoRawat = noRawat;
    document.getElementById('modalPatientHistory').classList.add('open');
    document.getElementById('phTitle').innerHTML = `<i class="fas fa-timeline" style="color:var(--primary);"></i> Riwayat Perkembangan SOAPIE &amp; TTV — ${esc(noRawat)}`;
    document.getElementById('phMeta').innerHTML = '<div style="color:#64748b;">Memuat informasi pasien...</div>';
    document.getElementById('phDiagBox').style.display = 'none';
    document.getElementById('phTrendWrap').style.display = 'none';
    document.getElementById('phTimeline').innerHTML = '<div style="text-align:center;padding:32px;color:#64748b;"><i class="fas fa-spinner fa-spin"></i> Memuat kronologi SOAPIE &amp; TTV pasien...</div>';

    try {
        const qs = new URLSearchParams({ ajax: '1', action: 'load_patient_history', no_rawat: noRawat });
        const resp = await fetch(`${SELF_URL}?${qs}`);
        const json = await resp.json();
        if (!json.success) throw new Error(json.message);

        const info = json.info;
        document.getElementById('phMeta').innerHTML = `
            <div><small>Pasien &amp; No. RM</small><strong>${esc(info.nm_pasien)} (${esc(info.no_rkm_medis)})</strong><div style="font-size:11.5px;color:#475569;">${esc(info.umurdaftar)} ${esc(info.sttsumur)} &middot; ${esc(info.jk)} &middot; ${esc(info.nm_penjab)}</div></div>
            <div><small>No. Rawat &amp; Status</small><strong>${esc(info.no_rawat)}</strong><div style="font-size:11.5px;color:#475569;">Reg: ${esc(info.tgl_registrasi)} ${esc(info.jam_reg)} &middot; <span class="pill pill-teal">${esc(info.status_lanjut)}</span></div></div>
            <div><small>DPJP Utama</small><strong>${esc(info.nm_dpjp)}</strong><div style="font-size:11.5px;color:#475569;">Poli: ${esc(info.nm_poli)}</div></div>
            <div><small>Ruang Rawat Inap</small><strong>${esc(info.info_ranap || 'Tidak dirawat inap / Ralan')}</strong></div>
        `;

        const diagBox = document.getElementById('phDiagBox');
        if (json.diagnosa && json.diagnosa.length) {
            diagBox.style.display = 'block';
            diagBox.innerHTML = '<strong>Diagnosa (ICD-10):</strong> ' + json.diagnosa.map(d =>
                `<span class="pill pill-slate" style="margin:2px;"><b>${esc(d.kd_penyakit)}</b> ${esc(d.nm_penyakit)} (${esc(d.status)})</span>`
            ).join(' ');
        }

        const c = json.counts || {};
        document.getElementById('phCntAll').textContent   = c.total || 0;
        document.getElementById('phCntRanap').textContent = c.ranap || 0;
        document.getElementById('phCntRalan').textContent = c.ralan || 0;
        document.getElementById('phCntAnom').textContent  = (c.critical || 0) + (c.warn || 0);

        phEntries = json.entries || [];
        renderPatientHistory();
    } catch (e) {
        document.getElementById('phTimeline').innerHTML = `<div style="text-align:center;padding:28px;color:#dc2626;">Error: ${esc(e.message)}</div>`;
    }
}

function closePatientHistory() {
    document.getElementById('modalPatientHistory').classList.remove('open');
    currentHistoryNoRawat = '';
}

function setPhFilter(f, btn) {
    phFilter = f;
    document.querySelectorAll('#phFilterPills .h-pill').forEach(b => b.classList.remove('active'));
    if (btn) btn.classList.add('active');
    renderPatientHistory();
}

function togglePhSort() {
    phSortAsc = !phSortAsc;
    const btn = document.getElementById('btnPhSort');
    btn.innerHTML = phSortAsc
        ? '<i class="fas fa-arrow-up-short-wide"></i> Urutan: Kronologis (Awal &rarr; Terbaru)'
        : '<i class="fas fa-arrow-down-wide-short"></i> Urutan: Terbaru di Atas';
    renderPatientHistory();
}

function toggleTrendTable() {
    const body = document.getElementById('phTrendBody');
    const chv  = document.getElementById('phTrendChevron');
    const hidden = body.style.display === 'none';
    body.style.display = hidden ? 'block' : 'none';
    chv.className = hidden ? 'fas fa-chevron-down' : 'fas fa-chevron-right';
}

function renderPatientHistory() {
    let list = phEntries.filter(r => {
        if (phFilter === 'ranap') return r.sumber === 'ranap';
        if (phFilter === 'ralan') return r.sumber === 'ralan';
        if (phFilter === 'anomali') return r.severity !== 'none';
        return true;
    });
    if (!phSortAsc) list = [...list].reverse();

    // Render Ringkasan Tren TTV
    const trendWrap = document.getElementById('phTrendWrap');
    const trendBody = document.getElementById('phTrendBody');
    if (list.length > 0) {
        trendWrap.style.display = 'block';
        const tdCell = (val, field, issueMap) => {
            const lvl = issueMap[field] || '';
            const style = lvl === 'critical' ? 'background:#fee2e2;color:#991b1b;font-weight:700;' : (lvl === 'warn' ? 'background:#fef3c7;color:#92400e;font-weight:700;' : '');
            return `<td style="${style}">${esc(val || '-')}</td>`;
        };
        trendBody.innerHTML = `<table class="trend-tbl">
            <thead>
                <tr>
                    <th>Waktu</th><th>Sumber</th><th>Pengisi</th>
                    <th>Suhu</th><th>Tensi</th><th>Nadi</th><th>RR</th><th>SpO2</th><th>GCS</th><th>Kesadaran</th>
                </tr>
            </thead>
            <tbody>
                ${list.map(r => {
                    const im = {};
                    (r.issues || []).forEach(it => { if (!im[it.field] || it.level === 'critical') im[it.field] = it.level; });
                    return `<tr>
                        <td style="white-space:nowrap;">${esc(r.tgl_perawatan)} ${esc(r.jam_rawat)}</td>
                        <td><span class="pill ${r.sumber === 'ranap' ? 'pill-teal' : 'pill-slate'}">${r.sumber.toUpperCase()}</span></td>
                        <td>${esc(r.nm_pengisi)}</td>
                        ${tdCell(r.suhu_tubuh, 'suhu_tubuh', im)}
                        ${tdCell(r.tensi, 'tensi', im)}
                        ${tdCell(r.nadi, 'nadi', im)}
                        ${tdCell(r.respirasi, 'respirasi', im)}
                        ${tdCell(r.spo2, 'spo2', im)}
                        <td>${esc(r.gcs || '-')}</td>
                        <td>${esc(r.kesadaran || '-')}</td>
                    </tr>`;
                }).join('')}
            </tbody>
        </table>`;
    } else {
        trendWrap.style.display = 'none';
    }

    // Render Timeline Cards
    const tl = document.getElementById('phTimeline');
    if (!list.length) {
        tl.innerHTML = '<div style="text-align:center;padding:28px;color:#64748b;">Tidak ada catatan SOAPIE pada filter ini.</div>';
        return;
    }

    window._phVisible = list;
    tl.innerHTML = list.map((r, i) => {
        const im = {};
        (r.issues || []).forEach(it => { if (!im[it.field] || it.level === 'critical') im[it.field] = it.level; });
        const chip = (lbl, val, field) => {
            if (!val || String(val).trim() === '') return '';
            const lvl = im[field] || '';
            const cls = lvl === 'critical' ? 'bad' : (lvl === 'warn' ? 'wrn' : '');
            return `<span class="ttv-chip ${cls}">${lbl}: ${esc(val)}</span>`;
        };
        const cardCls = r.severity === 'critical' ? 'is-critical' : (r.severity === 'warn' ? 'is-warn' : '');
        const issueBadges = (r.issues && r.issues.length)
            ? `<div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:6px;">${r.issues.map(it => `<span class="pill ${it.level === 'critical' ? 'pill-red' : 'pill-amber'}">${esc(it.msg)}</span>`).join('')}</div>`
            : '';

        return `<div class="tl-card ${cardCls}">
            <div class="tl-head">
                <div>
                    <span class="pill ${r.sumber === 'ranap' ? 'pill-teal' : 'pill-slate'}">${r.sumber === 'ranap' ? 'RAWAT INAP' : 'RAWAT JALAN'}</span>
                    <strong style="margin-left:6px;"><i class="far fa-clock"></i> ${esc(r.tgl_perawatan)} ${esc(r.jam_rawat)}</strong>
                    <span style="margin-left:8px;font-size:12.5px;color:#334155;">oleh <b>${esc(r.nm_pengisi)}</b> <code style="font-size:11px;color:#64748b;">(${esc(r.nip)})</code>${r.jbtn_pengisi ? ' &middot; ' + esc(r.jbtn_pengisi) : ''}</span>
                </div>
                <button class="btn btn-blue btn-sm" onclick="openEditModalFromRow(window._phVisible[${i}])">
                    <i class="fas fa-pen"></i> Koreksi Entri Ini
                </button>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:5px;align-items:center;">
                ${chip('Suhu', r.suhu_tubuh, 'suhu_tubuh')}
                ${chip('TD', r.tensi, 'tensi')}
                ${chip('Nadi', r.nadi, 'nadi')}
                ${chip('RR', r.respirasi, 'respirasi')}
                ${chip('SpO2', r.spo2, 'spo2')}
                ${chip('TB', r.tinggi, 'tinggi')}
                ${chip('BB', r.berat, 'berat')}
                ${chip('GCS', r.gcs, 'gcs')}
                ${r.kesadaran ? `<span class="ttv-chip">Kesadaran: ${esc(r.kesadaran)}</span>` : ''}
                ${r.alergi ? `<span class="ttv-chip">Alergi: ${esc(r.alergi)}</span>` : ''}
            </div>
            ${issueBadges}
            <div class="tl-soapie">
                <div class="s-blk"><div class="s-lbl">S — Subjektif / Keluhan</div><div class="s-txt">${esc(r.keluhan || '-')}</div></div>
                <div class="s-blk"><div class="s-lbl">O — Objektif / Pemeriksaan</div><div class="s-txt">${esc(r.pemeriksaan || '-')}</div></div>
                <div class="s-blk"><div class="s-lbl">A — Asesmen / Penilaian</div><div class="s-txt">${esc(r.penilaian || '-')}</div></div>
                <div class="s-blk"><div class="s-lbl">P — Plan / RTL</div><div class="s-txt">${esc(r.rtl || '-')}</div></div>
                ${(r.instruksi && r.instruksi.trim() !== '') ? `<div class="s-blk"><div class="s-lbl">I — Instruksi</div><div class="s-txt">${esc(r.instruksi)}</div></div>` : ''}
                ${(r.evaluasi && r.evaluasi.trim() !== '') ? `<div class="s-blk"><div class="s-lbl">E — Evaluasi</div><div class="s-txt">${esc(r.evaluasi)}</div></div>` : ''}
            </div>
        </div>`;
    }).join('');
}

// Initial load
loadData();
</script>
</body>
</html>
