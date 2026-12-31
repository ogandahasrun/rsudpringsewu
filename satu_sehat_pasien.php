<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
date_default_timezone_set('Asia/Jakarta');
require_once 'koneksi.php';

// Cek Login Pengguna
if (!isset($_SESSION['username'])) {
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Sesi Anda telah berakhir. Silakan login kembali.']);
        exit();
    }
    header('Location: login.php');
    exit();
}

// ============================================================
// HELPER API SATUSEHAT (OAuth2 + FHIR R4 Patient)
// ============================================================
function ssPasienGetToken() {
    global $URLAUTHSATUSEHAT, $CLIENTID, $CLIENTSECRET;

    if (
        isset($_SESSION['satu_sehat_token'], $_SESSION['satu_sehat_token_expires'])
        && $_SESSION['satu_sehat_token_expires'] > time() + 60
    ) {
        return [
            'success' => true,
            'token' => $_SESSION['satu_sehat_token'],
            'cached' => true,
        ];
    }

    $url = rtrim($URLAUTHSATUSEHAT, '/') . '/accesstoken?grant_type=client_credentials';
    $postData = http_build_query([
        'client_id' => $CLIENTID,
        'client_secret' => $CLIENTSECRET,
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postData,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_TIMEOUT => 30,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['success' => false, 'message' => 'cURL Error: ' . $err];
    }
    $data = json_decode($raw, true);
    if (isset($data['access_token'])) {
        $_SESSION['satu_sehat_token'] = $data['access_token'];
        $expiresIn = isset($data['expires_in']) ? (int)$data['expires_in'] : 3600;
        $_SESSION['satu_sehat_token_expires'] = time() + $expiresIn;
        return [
            'success' => true,
            'token' => $data['access_token'],
            'cached' => false,
        ];
    }
    return [
        'success' => false,
        'message' => "Gagal mendapatkan token SATUSEHAT (HTTP {$httpCode}).",
        'response' => $data ?: $raw,
    ];
}

function ssPasienFhirGet($token, $queryString) {
    global $URLFHIRSATUSEHAT;
    $url = rtrim($URLFHIRSATUSEHAT, '/') . '/Patient?' . $queryString;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ],
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_TIMEOUT => 30,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['success' => false, 'http_code' => 0, 'message' => 'cURL Error: ' . $err];
    }
    $data = json_decode($raw, true);
    if ($httpCode >= 200 && $httpCode < 300 && is_array($data)) {
        $entries = [];
        if (!empty($data['entry']) && is_array($data['entry'])) {
            foreach ($data['entry'] as $ent) {
                $res = $ent['resource'] ?? [];
                $ihs = $res['id'] ?? '';
                $name = '';
                if (!empty($res['name'][0]['text'])) {
                    $name = $res['name'][0]['text'];
                } elseif (!empty($res['name'][0]['given'])) {
                    $name = implode(' ', (array)$res['name'][0]['given']) . ' ' . ($res['name'][0]['family'] ?? '');
                }
                $entries[] = [
                    'ihs_number' => $ihs,
                    'name' => trim($name),
                    'gender' => $res['gender'] ?? '-',
                    'birthDate' => $res['birthDate'] ?? '-',
                    'active' => isset($res['active']) ? (bool)$res['active'] : true,
                    'resource' => $res,
                ];
            }
        }
        return [
            'success' => true,
            'http_code' => $httpCode,
            'total' => isset($data['total']) ? (int)$data['total'] : count($entries),
            'entries' => $entries,
            'request_url' => $url,
            'response' => $data,
        ];
    }
    $diag = $data['issue'][0]['diagnostics'] ?? ($data['fault']['faultstring'] ?? "HTTP {$httpCode}");
    return [
        'success' => false,
        'http_code' => $httpCode,
        'message' => 'Gagal mencari pasien di SATUSEHAT: ' . $diag,
        'request_url' => $url,
        'response' => $data ?: $raw,
    ];
}

function ssPasienFhirPost($token, $payload) {
    global $URLFHIRSATUSEHAT;
    $url = rtrim($URLFHIRSATUSEHAT, '/') . '/Patient';
    $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $jsonBody,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_TIMEOUT => 30,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['success' => false, 'http_code' => 0, 'message' => 'cURL Error: ' . $err];
    }
    $data = json_decode($raw, true);
    if (($httpCode === 200 || $httpCode === 201) && is_array($data)) {
        $ihsId = $data['data']['patient_id'] ?? ($data['id'] ?? '');
        return [
            'success' => true,
            'http_code' => $httpCode,
            'ihs_number' => $ihsId,
            'message' => 'Data Pasien berhasil dikirim ke SATUSEHAT' . ($ihsId !== '' ? " (IHS: {$ihsId})" : '') . '.',
            'response' => $data,
        ];
    }

    $diag = $data['issue'][0]['diagnostics'] ?? ($data['message'] ?? "HTTP {$httpCode}");
    return [
        'success' => false,
        'http_code' => $httpCode,
        'message' => "Gagal mengirim pasien ke SATUSEHAT (HTTP {$httpCode}): {$diag}",
        'response' => $data ?: $raw,
    ];
}

// ============================================================
// HANDLE AJAX ENDPOINTS
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $action = $_POST['action'];

    // 1. Cari pasien di DB SIMRS lokal
    if ($action === 'cari_simrs') {
        $q = trim($_POST['q'] ?? '');
        $tgl = trim($_POST['tgl'] ?? '');
        $where = ["1=1"];
        if ($q !== '') {
            $qEsc = mysqli_real_escape_string($koneksi, $q);
            $where[] = "(p.no_rkm_medis LIKE '%{$qEsc}%' OR p.nm_pasien LIKE '%{$qEsc}%' OR p.no_ktp LIKE '%{$qEsc}%')";
        } elseif ($tgl !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
            $tEsc = mysqli_real_escape_string($koneksi, $tgl);
            $where[] = "EXISTS (SELECT 1 FROM reg_periksa rp WHERE rp.no_rkm_medis = p.no_rkm_medis AND rp.tgl_registrasi = '{$tEsc}')";
        } else {
            $where[] = "p.tgl_daftar >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)";
        }

        $sql = "SELECT
                    p.no_rkm_medis,
                    p.nm_pasien,
                    p.no_ktp,
                    p.jk,
                    p.tmp_lahir,
                    p.tgl_lahir,
                    p.nm_ibu,
                    p.alamat,
                    p.stts_nikah,
                    p.no_tlp,
                    p.email,
                    p.tgl_daftar,
                    COALESCE(kl.nm_kel, '') AS nm_kel,
                    COALESCE(kc.nm_kec, '') AS nm_kec,
                    COALESCE(kb.nm_kab, '') AS nm_kab,
                    COALESCE(pr.nm_prop, '') AS nm_prop
                FROM pasien p
                LEFT JOIN kelurahan kl ON p.kd_kel = kl.kd_kel
                LEFT JOIN kecamatan kc ON p.kd_kec = kc.kd_kec
                LEFT JOIN kabupaten kb ON p.kd_kab = kb.kd_kab
                LEFT JOIN propinsi pr ON p.kd_prop = pr.kd_prop
                WHERE " . implode(' AND ', $where) . "
                ORDER BY p.tgl_daftar DESC, p.no_rkm_medis DESC
                LIMIT 50";

        $rows = [];
        if ($res = mysqli_query($koneksi, $sql)) {
            while ($r = mysqli_fetch_assoc($res)) {
                $rows[] = $r;
            }
        }
        echo json_encode(['success' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // 2. Cek IHS Pasien di SATUSEHAT (NIK / NIK Ibu / Nama+TglLahir+Gender)
    if ($action === 'cek_satusehat') {
        $mode = trim($_POST['mode'] ?? 'nik');
        $tokenRes = ssPasienGetToken();
        if (!$tokenRes['success']) {
            echo json_encode(['success' => false, 'message' => $tokenRes['message'], 'response' => $tokenRes['response'] ?? null]);
            exit();
        }
        $token = $tokenRes['token'];

        if ($mode === 'nik') {
            $nik = preg_replace('/\D/', '', trim($_POST['nik'] ?? ''));
            if (strlen($nik) !== 16) {
                echo json_encode(['success' => false, 'message' => 'NIK pasien harus terdiri dari 16 digit angka.']);
                exit();
            }
            $qs = 'identifier=' . rawurlencode('https://fhir.kemkes.go.id/id/nik|' . $nik);
            echo json_encode(ssPasienFhirGet($token, $qs), JSON_UNESCAPED_UNICODE);
            exit();
        }

        if ($mode === 'nik_ibu') {
            $nikIbu = preg_replace('/\D/', '', trim($_POST['nik_ibu'] ?? ''));
            if (strlen($nikIbu) !== 16) {
                echo json_encode(['success' => false, 'message' => 'NIK Ibu harus terdiri dari 16 digit angka.']);
                exit();
            }
            $qs = 'identifier=' . rawurlencode('https://fhir.kemkes.go.id/id/nik-ibu|' . $nikIbu);
            echo json_encode(ssPasienFhirGet($token, $qs), JSON_UNESCAPED_UNICODE);
            exit();
        }

        if ($mode === 'demografi') {
            $nama = trim($_POST['nama'] ?? '');
            $tglLahir = trim($_POST['tgl_lahir'] ?? '');
            $gender = trim($_POST['gender'] ?? '');
            if ($nama === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglLahir) || !in_array($gender, ['male', 'female'], true)) {
                echo json_encode(['success' => false, 'message' => 'Nama, Tanggal Lahir (YYYY-MM-DD), dan Jenis Kelamin wajib diisi.']);
                exit();
            }
            $qs = http_build_query([
                'name' => $nama,
                'birthdate' => $tglLahir,
                'gender' => $gender,
            ]);
            echo json_encode(ssPasienFhirGet($token, $qs), JSON_UNESCAPED_UNICODE);
            exit();
        }

        echo json_encode(['success' => false, 'message' => 'Mode pencarian tidak dikenal.']);
        exit();
    }

    // 3. Kirim / Daftarkan Pasien Baru ke SATUSEHAT (POST /Patient)
    if ($action === 'kirim_pasien') {
        $payloadRaw = $_POST['payload'] ?? '';
        $payload = json_decode($payloadRaw, true);
        if (!is_array($payload) || ($payload['resourceType'] ?? '') !== 'Patient') {
            echo json_encode(['success' => false, 'message' => 'Payload JSON tidak valid atau resourceType bukan Patient.']);
            exit();
        }

        $tokenRes = ssPasienGetToken();
        if (!$tokenRes['success']) {
            echo json_encode(['success' => false, 'message' => $tokenRes['message'], 'response' => $tokenRes['response'] ?? null]);
            exit();
        }

        $postRes = ssPasienFhirPost($tokenRes['token'], $payload);
        $postRes['token_cached'] = $tokenRes['cached'] ?? false;
        echo json_encode($postRes, JSON_UNESCAPED_UNICODE);
        exit();
    }

    // 4. Tes & Refresh Token SATUSEHAT
    if ($action === 'test_token') {
        unset($_SESSION['satu_sehat_token'], $_SESSION['satu_sehat_token_expires']);
        $res = ssPasienGetToken();
        echo json_encode([
            'success' => $res['success'],
            'message' => $res['success'] ? 'Berhasil terhubung & mendapatkan Access Token SATUSEHAT.' : $res['message'],
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenali.']);
    exit();
}

// ============================================================
// DATA INSTANSI & WILAYAH DEFAULT DARI koneksi.php
// ============================================================
$nama_instansi = 'RSUD PRINGSEWU';
$logo_src = 'images/logo.png';
if ($resInst = mysqli_query($koneksi, "SELECT nama_instansi, logo FROM setting LIMIT 1")) {
    if ($rInst = mysqli_fetch_assoc($resInst)) {
        if (!empty($rInst['nama_instansi'])) $nama_instansi = $rInst['nama_instansi'];
        if (!empty($rInst['logo'])) $logo_src = 'data:image/png;base64,' . base64_encode($rInst['logo']);
    }
}

$defaultWilayah = [
    'prop' => isset($PROPINSISATUSEHAT) ? $PROPINSISATUSEHAT : '18',
    'kab' => isset($KABUPATENSATUSEHAT) ? $KABUPATENSATUSEHAT : '1810',
    'kec' => isset($KECAMATANSATUSEHAT) ? $KECAMATANSATUSEHAT : '1810030',
    'kel' => isset($KELURAHANSATUSEHAT) ? $KELURAHANSATUSEHAT : '1810030007',
    'kodepos' => isset($KODEPOSSATUSEHAT) ? $KODEPOSSATUSEHAT : '35375',
];
$today = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pasien SATUSEHAT (Cek IHS &amp; Kirim Pasien) - <?php echo htmlspecialchars($nama_instansi); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --ss-primary: #0d9488;
            --ss-dark: #0f766e;
            --ss-light: #f0fdfa;
            --bg-body: #f1f5f9;
            --surface: #ffffff;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --border: #e2e8f0;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            background: var(--bg-body);
            color: var(--text-main);
            padding: 18px 16px 40px;
        }
        .container { max-width: 1360px; margin: 0 auto; }
        .top-bar {
            display: flex; justify-content: space-between; align-items: center;
            flex-wrap: wrap; gap: 10px; margin-bottom: 16px;
        }
        .btn-nav {
            display: inline-flex; align-items: center; gap: 7px;
            padding: 8px 15px; border-radius: 999px; font-size: 13px; font-weight: 500;
            text-decoration: none; background: var(--surface); color: var(--text-main);
            border: 1px solid var(--border); box-shadow: 0 1px 2px rgba(0,0,0,0.05);
            cursor: pointer; font-family: inherit;
        }
        .btn-nav:hover { background: #f8fafc; }

        .header-card {
            background: linear-gradient(135deg, #0f766e 0%, #0284c7 100%);
            color: #fff; border-radius: 14px; padding: 20px 24px;
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 14px; margin-bottom: 18px;
            box-shadow: 0 6px 18px rgba(15,118,110,0.2);
        }
        .header-left { display: flex; align-items: center; gap: 14px; }
        .header-logo { width: 46px; height: 46px; border-radius: 10px; background: #fff; padding: 4px; object-fit: contain; }
        .header-card h1 { font-size: 20px; font-weight: 700; }
        .header-card p { font-size: 12.5px; opacity: 0.92; margin-top: 2px; }

        .tabs-nav { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 16px; }
        .tab-btn {
            flex: 1; min-width: 240px; padding: 13px 18px; border-radius: 12px;
            border: 2px solid var(--border); background: #fff; cursor: pointer;
            text-align: left; font-family: inherit; transition: all 0.15s ease;
        }
        .tab-btn .t-title { font-size: 14px; font-weight: 700; color: #334155; display: flex; align-items: center; gap: 8px; }
        .tab-btn .t-sub { font-size: 11.5px; color: #64748b; margin-top: 2px; }
        .tab-btn.active { border-color: var(--ss-primary); background: var(--ss-light); }
        .tab-btn.active .t-title { color: var(--ss-dark); }

        .card {
            background: #fff; border-radius: 12px; border: 1px solid var(--border);
            padding: 18px 20px; margin-bottom: 16px; box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        }
        .card-title {
            font-size: 14.5px; font-weight: 700; color: #0f172a;
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 8px; margin-bottom: 14px; padding-bottom: 9px;
            border-bottom: 1px solid var(--border);
        }

        .grid-2 { display: grid; grid-template-columns: 1.1fr 1fr; gap: 16px; align-items: start; }
        .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 11px; }
        .form-group { display: flex; flex-direction: column; gap: 4px; }
        .form-group.full { grid-column: 1 / -1; }
        label { font-size: 12px; font-weight: 600; color: #334155; }
        .form-control {
            padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px;
            font-size: 12.5px; font-family: inherit; width: 100%; background: #fff;
        }
        textarea.form-control { font-family: Consolas, monospace; font-size: 12px; min-height: 310px; line-height: 1.45; }

        .btn {
            border: none; border-radius: 8px; padding: 8px 14px; font-size: 12.5px;
            font-weight: 600; font-family: inherit; cursor: pointer;
            display: inline-flex; align-items: center; gap: 6px; transition: opacity 0.15s;
        }
        .btn:disabled { opacity: 0.55; cursor: not-allowed; }
        .btn-primary { background: var(--ss-primary); color: #fff; }
        .btn-primary:hover:not(:disabled) { background: var(--ss-dark); }
        .btn-info { background: #0284c7; color: #fff; }
        .btn-info:hover:not(:disabled) { background: #0369a1; }
        .btn-outline { background: #fff; color: #334155; border: 1px solid #cbd5e1; }
        .btn-outline:hover:not(:disabled) { background: #f8fafc; }
        .btn-sm { padding: 5px 9px; font-size: 11.5px; }

        .table-wrap { max-height: 410px; overflow-y: auto; border: 1px solid var(--border); border-radius: 8px; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; }
        th, td { padding: 8px 9px; border-bottom: 1px solid #f1f5f9; text-align: left; vertical-align: middle; }
        thead th {
            position: sticky; top: 0; background: #f8fafc; color: #334155;
            font-weight: 700; border-bottom: 2px solid var(--border); font-size: 11px; text-transform: uppercase;
        }
        tbody tr:hover td { background: #f8fafc; }

        .badge { display: inline-block; padding: 2px 7px; border-radius: 999px; font-size: 10.5px; font-weight: 600; }
        .b-ok { background: #dcfce7; color: #166534; }
        .b-warn { background: #fef3c7; color: #92400e; }
        .b-err { background: #fee2e2; color: #991b1b; }

        .result-box {
            margin-top: 12px; padding: 13px 15px; border-radius: 10px;
            font-size: 12.5px; line-height: 1.55; display: none;
        }
        .result-box.ok { background: #ecfdf5; border: 1px solid #6ee7b7; color: #065f46; display: block; }
        .result-box.warn { background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; display: block; }
        .result-box.err { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; display: block; }

        .json-pre {
            margin-top: 10px; background: #0f172a; color: #e2e8f0; border-radius: 8px;
            padding: 12px; font-family: Consolas, monospace; font-size: 11.5px;
            max-height: 260px; overflow: auto; white-space: pre-wrap; word-break: break-word;
        }
        .empty-state { text-align: center; padding: 24px; color: #94a3b8; }
        .hidden { display: none !important; }

        @media (max-width: 1024px) { .grid-2 { grid-template-columns: 1fr; } }
        @media (max-width: 640px) { .form-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="container">
    <div class="top-bar">
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="satusehat.php" class="btn-nav"><i class="fa-solid fa-arrow-left"></i> Menu SATUSEHAT</a>
            <a href="index.php" class="btn-nav"><i class="fa-solid fa-house"></i> Beranda</a>
        </div>
        <button type="button" class="btn-nav" onclick="testToken()" id="btnTestToken">
            <i class="fa-solid fa-key" style="color:#0d9488;"></i> Tes / Refresh Token SATUSEHAT
        </button>
    </div>

    <div class="header-card">
        <div class="header-left">
            <img src="<?php echo htmlspecialchars($logo_src); ?>" alt="Logo" class="header-logo">
            <div>
                <h1><i class="fa-solid fa-hospital-user"></i> Pasien SATUSEHAT (Patient FHIR R4)</h1>
                <p><?php echo htmlspecialchars($nama_instansi); ?> — Cek IHS Number Pasien (<code>GET /Patient</code>) &amp; Daftarkan Pasien Baru (<code>POST /Patient</code>)</p>
            </div>
        </div>
        <div style="font-size:12px;text-align:right;opacity:0.92;">
            <div>Org ID: <b><?php echo htmlspecialchars($ORGANIZATIONID ?? '-'); ?></b></div>
            <div>Endpoint: <code>/fhir-r4/v1/Patient</code></div>
        </div>
    </div>

    <div id="tokenAlert" class="result-box" style="margin-top:0;margin-bottom:14px;"></div>

    <!-- PILIHAN PASIEN SIMRS (SHARED UNTUK KEDUA TAB) -->
    <div class="card">
        <div class="card-title">
            <span><i class="fa-solid fa-database"></i> 1. Cari Pasien dari Database SIMRS</span>
            <span style="font-size:12px;font-weight:400;color:#64748b;">Klik <b>Cek IHS</b> untuk verifikasi ke SATUSEHAT, atau <b>Isi Form Kirim</b> untuk daftar pasien baru</span>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;align-items:center;">
            <input type="text" id="simrsQ" class="form-control" style="flex:1;min-width:220px;"
                   placeholder="Cari No. RM, Nama Pasien, atau NIK (16 digit)..."
                   onkeydown="if(event.key==='Enter'){event.preventDefault();cariSimrs();}">
            <input type="date" id="simrsTgl" class="form-control" style="width:auto;" value="<?php echo htmlspecialchars($today); ?>" title="Filter pasien yang mendaftar/berkunjung pada tanggal ini (jika kolom pencarian kosong)">
            <button type="button" class="btn btn-primary" onclick="cariSimrs()"><i class="fa-solid fa-search"></i> Cari Pasien SIMRS</button>
        </div>

        <div class="table-wrap" style="max-height:260px;">
            <table>
                <thead>
                    <tr>
                        <th>No. RM</th>
                        <th>Nama Pasien</th>
                        <th>NIK (No. KTP)</th>
                        <th>JK / Tgl Lahir</th>
                        <th>Alamat</th>
                        <th style="width:205px;text-align:center;">Aksi SATUSEHAT</th>
                    </tr>
                </thead>
                <tbody id="tbodySimrs">
                    <tr><td colspan="6" class="empty-state">Memuat daftar pasien SIMRS...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- 2 TAB AKSI SATUSEHAT -->
    <div class="tabs-nav">
        <button type="button" id="tabBtnCek" class="tab-btn active" onclick="switchTab('cek')">
            <div class="t-title"><i class="fa-solid fa-magnifying-glass"></i> Tab 1: Cek / Cari IHS Pasien (GET /Patient)</div>
            <div class="t-sub">Verifikasi pasien di SATUSEHAT lewat NIK, NIK Ibu (Bayi), atau Nama + Tgl Lahir + Gender</div>
        </button>
        <button type="button" id="tabBtnKirim" class="tab-btn" onclick="switchTab('kirim')">
            <div class="t-title"><i class="fa-solid fa-paper-plane"></i> Tab 2: Kirim / Daftarkan Pasien Baru (POST /Patient)</div>
            <div class="t-sub">Kirim resource FHIR <code>Patient</code> (NIK atau Bayi NIK Ibu) bila pasien belum terdaftar di SATUSEHAT</div>
        </button>
    </div>

    <!-- TAB 1: CEK IHS -->
    <div id="panelCek" class="card">
        <div class="card-title">
            <span><i class="fa-solid fa-id-card"></i> Cek IHS Number Pasien di SATUSEHAT</span>
        </div>

        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
            <label style="display:inline-flex;align-items:center;gap:5px;cursor:pointer;">
                <input type="radio" name="cekMode" value="nik" checked onchange="toggleCekMode()"> Berdasarkan NIK (16 digit)
            </label>
            <label style="display:inline-flex;align-items:center;gap:5px;cursor:pointer;">
                <input type="radio" name="cekMode" value="nik_ibu" onchange="toggleCekMode()"> Berdasarkan NIK Ibu (Bayi Baru Lahir)
            </label>
            <label style="display:inline-flex;align-items:center;gap:5px;cursor:pointer;">
                <input type="radio" name="cekMode" value="demografi" onchange="toggleCekMode()"> Berdasarkan Nama + Tgl Lahir + Gender
            </label>
        </div>

        <div id="cekBoxNik" style="display:flex;gap:8px;flex-wrap:wrap;">
            <input type="text" id="cekNik" class="form-control" style="max-width:340px;" maxlength="20" placeholder="Masukkan 16 digit NIK pasien...">
            <button type="button" class="btn btn-primary" onclick="runCekSatuSehat()"><i class="fa-solid fa-search"></i> Cek IHS via NIK</button>
        </div>

        <div id="cekBoxNikIbu" class="hidden" style="display:flex;gap:8px;flex-wrap:wrap;">
            <input type="text" id="cekNikIbu" class="form-control" style="max-width:340px;" maxlength="20" placeholder="Masukkan 16 digit NIK Ibu...">
            <button type="button" class="btn btn-primary" onclick="runCekSatuSehat()"><i class="fa-solid fa-baby"></i> Cek IHS via NIK Ibu</button>
        </div>

        <div id="cekBoxDemo" class="hidden" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <input type="text" id="cekNama" class="form-control" style="max-width:260px;" placeholder="Nama lengkap pasien...">
            <input type="date" id="cekTglLahir" class="form-control" style="width:auto;">
            <select id="cekGender" class="form-control" style="width:auto;">
                <option value="male">Laki-laki (male)</option>
                <option value="female">Perempuan (female)</option>
            </select>
            <button type="button" class="btn btn-primary" onclick="runCekSatuSehat()"><i class="fa-solid fa-search"></i> Cek IHS via Demografi</button>
        </div>

        <div id="cekResultBox" class="result-box"></div>
        <pre id="cekJsonPre" class="json-pre hidden"></pre>
    </div>

    <!-- TAB 2: KIRIM PASIEN BARU (POST /Patient) -->
    <div id="panelKirim" class="hidden">
        <div class="grid-2">
            <div class="card">
                <div class="card-title">
                    <span><i class="fa-solid fa-user-plus"></i> Data Pasien (FHIR R4 Patient)</span>
                    <button type="button" class="btn btn-outline btn-sm" onclick="buildPatientPayload()">
                        <i class="fa-solid fa-arrows-rotate"></i> Perbarui JSON
                    </button>
                </div>

                <div class="form-grid">
                    <div class="form-group full">
                        <label for="fJenis">Jenis Pendaftaran Pasien SATUSEHAT</label>
                        <select id="fJenis" class="form-control" onchange="onJenisChange()">
                            <option value="nik">Pasien Umum / Dewasa — menggunakan NIK (https://fhir.kemkes.go.id/id/nik)</option>
                            <option value="nik_ibu">Bayi Baru Lahir — menggunakan NIK Ibu (https://fhir.kemkes.go.id/id/nik-ibu)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="fNik" id="lblNik">NIK Pasien (16 digit)</label>
                        <input type="text" id="fNik" class="form-control" maxlength="20" placeholder="16 digit angka..." oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fNama">Nama Lengkap Pasien</label>
                        <input type="text" id="fNama" class="form-control" placeholder="Nama sesuai KTP / Akta..." oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fGender">Jenis Kelamin</label>
                        <select id="fGender" class="form-control" onchange="buildPatientPayload()">
                            <option value="male">Laki-laki (male)</option>
                            <option value="female">Perempuan (female)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="fTglLahir">Tanggal Lahir</label>
                        <input type="date" id="fTglLahir" class="form-control" onchange="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fTmpLahir">Tempat Lahir</label>
                        <input type="text" id="fTmpLahir" class="form-control" placeholder="Contoh: Pringsewu" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fNikah">Status Pernikahan</label>
                        <select id="fNikah" class="form-control" onchange="buildPatientPayload()">
                            <option value="M">Menikah (M - Married)</option>
                            <option value="U">Belum Menikah (U - Unmarried)</option>
                            <option value="W">Janda / Duda (W - Widowed)</option>
                            <option value="D">Cerai (D - Divorced)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="fTelp">No. Telepon / HP</label>
                        <input type="text" id="fTelp" class="form-control" placeholder="08xxxxxxxxxx" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fEmail">Email (opsional)</label>
                        <input type="text" id="fEmail" class="form-control" placeholder="email@contoh.com" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group full">
                        <label for="fAlamat">Alamat Jalan / Dusun</label>
                        <input type="text" id="fAlamat" class="form-control" placeholder="Alamat lengkap pasien..." oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fKota">Kota / Kabupaten</label>
                        <input type="text" id="fKota" class="form-control" value="Pringsewu" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fKodePos">Kode Pos</label>
                        <input type="text" id="fKodePos" class="form-control" value="<?php echo htmlspecialchars($defaultWilayah['kodepos']); ?>" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fProp">Kode Provinsi (Kemendagri)</label>
                        <input type="text" id="fProp" class="form-control" value="<?php echo htmlspecialchars($defaultWilayah['prop']); ?>" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fKab">Kode Kabupaten (Kemendagri)</label>
                        <input type="text" id="fKab" class="form-control" value="<?php echo htmlspecialchars($defaultWilayah['kab']); ?>" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fKec">Kode Kecamatan (Kemendagri)</label>
                        <input type="text" id="fKec" class="form-control" value="<?php echo htmlspecialchars($defaultWilayah['kec']); ?>" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fKel">Kode Kelurahan/Desa (Kemendagri)</label>
                        <input type="text" id="fKel" class="form-control" value="<?php echo htmlspecialchars($defaultWilayah['kel']); ?>" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fRt">RT</label>
                        <input type="text" id="fRt" class="form-control" value="001" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group">
                        <label for="fRw">RW</label>
                        <input type="text" id="fRw" class="form-control" value="001" oninput="buildPatientPayload()">
                    </div>
                    <div class="form-group full hidden" id="grpBirthOrder">
                        <label for="fBirthOrder">Urutan Kelahiran Bayi (<code>multipleBirthInteger</code>, isi 0 jika tunggal atau 1, 2, dst. jika kembar)</label>
                        <input type="number" id="fBirthOrder" class="form-control" min="0" value="0" oninput="buildPatientPayload()">
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-title">
                    <span><i class="fa-solid fa-code"></i> Pratinjau Payload JSON (<code>POST /Patient</code>)</span>
                    <button type="button" id="btnKirimPasien" class="btn btn-primary" onclick="kirimPasienSatuSehat()">
                        <i class="fa-solid fa-paper-plane"></i> Kirim ke SATUSEHAT
                    </button>
                </div>

                <textarea id="txtPayload" class="form-control"></textarea>

                <div id="kirimResultBox" class="result-box"></div>
                <pre id="kirimJsonPre" class="json-pre hidden"></pre>
            </div>
        </div>
    </div>
</div>

<script>
const DEFAULT_WILAYAH = <?php echo json_encode($defaultWilayah, JSON_UNESCAPED_UNICODE); ?>;
let simrsRows = [];

function escHtml(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function switchTab(tab) {
    document.getElementById('tabBtnCek').classList.toggle('active', tab === 'cek');
    document.getElementById('tabBtnKirim').classList.toggle('active', tab === 'kirim');
    document.getElementById('panelCek').classList.toggle('hidden', tab !== 'cek');
    document.getElementById('panelKirim').classList.toggle('hidden', tab !== 'kirim');
    if (tab === 'kirim') buildPatientPayload();
}

function toggleCekMode() {
    const mode = document.querySelector('input[name="cekMode"]:checked').value;
    document.getElementById('cekBoxNik').classList.toggle('hidden', mode !== 'nik');
    document.getElementById('cekBoxNikIbu').classList.toggle('hidden', mode !== 'nik_ibu');
    document.getElementById('cekBoxDemo').classList.toggle('hidden', mode !== 'demografi');
}

function onJenisChange() {
    const jenis = document.getElementById('fJenis').value;
    document.getElementById('lblNik').textContent = jenis === 'nik_ibu' ? 'NIK Ibu (16 digit)' : 'NIK Pasien (16 digit)';
    document.getElementById('grpBirthOrder').classList.toggle('hidden', jenis !== 'nik_ibu');
    buildPatientPayload();
}

async function testToken() {
    const btn = document.getElementById('btnTestToken');
    const box = document.getElementById('tokenAlert');
    btn.disabled = true;
    box.className = 'result-box warn';
    box.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Menghubungi OAuth2 SATUSEHAT...';
    try {
        const fd = new FormData();
        fd.append('action', 'test_token');
        const r = await fetch('satu_sehat_pasien.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} });
        const d = await r.json();
        box.className = 'result-box ' + (d.success ? 'ok' : 'err');
        box.innerHTML = (d.success ? '<i class="fa-solid fa-circle-check"></i> ' : '<i class="fa-solid fa-circle-xmark"></i> ') + escHtml(d.message);
    } catch (e) {
        box.className = 'result-box err';
        box.textContent = 'Kesalahan jaringan saat menguji token SATUSEHAT.';
    } finally {
        btn.disabled = false;
    }
}

async function cariSimrs() {
    const q = document.getElementById('simrsQ').value.trim();
    const tgl = document.getElementById('simrsTgl').value;
    const tbody = document.getElementById('tbodySimrs');
    tbody.innerHTML = '<tr><td colspan="6" class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i> Mencari pasien SIMRS...</td></tr>';

    try {
        const fd = new FormData();
        fd.append('action', 'cari_simrs');
        fd.append('q', q);
        fd.append('tgl', tgl);
        const r = await fetch('satu_sehat_pasien.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} });
        const d = await r.json();
        simrsRows = d.rows || [];
        if (simrsRows.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Tidak ada pasien SIMRS ditemukan.</td></tr>';
            return;
        }
        let html = '';
        simrsRows.forEach((p, idx) => {
            const nikClean = (p.no_ktp || '').replace(/\D/g, '');
            const nikBadge = nikClean.length === 16
                ? `<span class="badge b-ok">${escHtml(nikClean)}</span>`
                : `<span class="badge b-warn">${escHtml(p.no_ktp || '-')}</span>`;
            const alamatFull = [p.alamat, p.nm_kel, p.nm_kec, p.nm_kab].filter(x => x && x !== '-').join(', ');
            html += `<tr>
                <td><code><b>${escHtml(p.no_rkm_medis)}</b></code></td>
                <td><b>${escHtml(p.nm_pasien)}</b></td>
                <td>${nikBadge}</td>
                <td>${escHtml(p.jk)} / ${escHtml(p.tgl_lahir)}</td>
                <td style="font-size:11.5px;color:#475569;">${escHtml(alamatFull)}</td>
                <td style="text-align:center;white-space:nowrap;">
                    <button type="button" class="btn btn-info btn-sm" onclick="quickCekIhs(${idx})" title="Cek IHS Pasien ini di SATUSEHAT">
                        <i class="fa-solid fa-magnifying-glass"></i> Cek IHS
                    </button>
                    <button type="button" class="btn btn-primary btn-sm" onclick="fillFormFromSimrs(${idx})" title="Muat data ke Form Kirim Pasien Baru">
                        <i class="fa-solid fa-paper-plane"></i> Form Kirim
                    </button>
                </td>
            </tr>`;
        });
        tbody.innerHTML = html;
    } catch (e) {
        tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Gagal mengambil data SIMRS.</td></tr>';
    }
}

function quickCekIhs(idx) {
    const p = simrsRows[idx];
    if (!p) return;
    switchTab('cek');
    const nikClean = (p.no_ktp || '').replace(/\D/g, '');
    if (nikClean.length === 16) {
        document.querySelector('input[name="cekMode"][value="nik"]').checked = true;
        toggleCekMode();
        document.getElementById('cekNik').value = nikClean;
    } else {
        document.querySelector('input[name="cekMode"][value="demografi"]').checked = true;
        toggleCekMode();
        document.getElementById('cekNama').value = p.nm_pasien || '';
        document.getElementById('cekTglLahir').value = p.tgl_lahir || '';
        document.getElementById('cekGender').value = p.jk === 'P' ? 'female' : 'male';
    }
    runCekSatuSehat();
}

function fillFormFromSimrs(idx) {
    const p = simrsRows[idx];
    if (!p) return;
    switchTab('kirim');
    document.getElementById('fJenis').value = 'nik';
    onJenisChange();
    document.getElementById('fNik').value = (p.no_ktp || '').replace(/\D/g, '');
    document.getElementById('fNama').value = p.nm_pasien || '';
    document.getElementById('fGender').value = p.jk === 'P' ? 'female' : 'male';
    document.getElementById('fTglLahir').value = (p.tgl_lahir && p.tgl_lahir !== '0000-00-00') ? p.tgl_lahir : '';
    document.getElementById('fTmpLahir').value = (p.tmp_lahir && p.tmp_lahir !== '-') ? p.tmp_lahir : 'Pringsewu';
    document.getElementById('fTelp').value = (p.no_tlp && p.no_tlp !== '-') ? p.no_tlp : '';
    document.getElementById('fEmail').value = (p.email && p.email !== '-') ? p.email : '';
    document.getElementById('fAlamat').value = (p.alamat && p.alamat !== '-') ? p.alamat : '';
    document.getElementById('fKota').value = (p.nm_kab && p.nm_kab !== '-') ? p.nm_kab : 'Pringsewu';

    const stts = (p.stts_nikah || '').toUpperCase();
    if (stts === 'MENIKAH') document.getElementById('fNikah').value = 'M';
    else if (stts === 'JANDA' || stts === 'DUDHA') document.getElementById('fNikah').value = 'W';
    else document.getElementById('fNikah').value = 'U';

    buildPatientPayload();
}

async function runCekSatuSehat() {
    const mode = document.querySelector('input[name="cekMode"]:checked').value;
    const box = document.getElementById('cekResultBox');
    const pre = document.getElementById('cekJsonPre');
    box.className = 'result-box warn';
    box.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Mencari data pasien di SATUSEHAT...';
    pre.classList.add('hidden');

    const fd = new FormData();
    fd.append('action', 'cek_satusehat');
    fd.append('mode', mode);
    if (mode === 'nik') fd.append('nik', document.getElementById('cekNik').value.trim());
    else if (mode === 'nik_ibu') fd.append('nik_ibu', document.getElementById('cekNikIbu').value.trim());
    else {
        fd.append('nama', document.getElementById('cekNama').value.trim());
        fd.append('tgl_lahir', document.getElementById('cekTglLahir').value);
        fd.append('gender', document.getElementById('cekGender').value);
    }

    try {
        const r = await fetch('satu_sehat_pasien.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} });
        const d = await r.json();
        if (d.response) {
            pre.textContent = JSON.stringify(d.response, null, 2);
            pre.classList.remove('hidden');
        }
        if (!d.success) {
            box.className = 'result-box err';
            box.innerHTML = '<i class="fa-solid fa-circle-xmark"></i> ' + escHtml(d.message || 'Gagal mencari pasien.');
            return;
        }
        if (!d.entries || d.entries.length === 0) {
            box.className = 'result-box warn';
            box.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> <b>Pasien belum ditemukan di SATUSEHAT (0 hasil).</b> Anda dapat mendaftarkannya lewat <b>Tab 2: Kirim / Daftarkan Pasien Baru</b>.';
            return;
        }
        let html = `<i class="fa-solid fa-circle-check"></i> <b>Ditemukan ${d.entries.length} data pasien di SATUSEHAT:</b><br>`;
        d.entries.forEach((e, i) => {
            html += `<div style="margin-top:6px;padding:8px 10px;background:#fff;border-radius:6px;border:1px solid #a7f3d0;">
                <b>${i+1}. IHS Number: <code>${escHtml(e.ihs_number)}</code></b><br>
                Nama: <b>${escHtml(e.name || '-')}</b> | Gender: ${escHtml(e.gender)} | Tgl Lahir: ${escHtml(e.birthDate)}
            </div>`;
        });
        box.className = 'result-box ok';
        box.innerHTML = html;
    } catch (e) {
        box.className = 'result-box err';
        box.textContent = 'Terjadi kesalahan jaringan saat menghubungi server.';
    }
}

function buildPatientPayload() {
    const jenis = document.getElementById('fJenis').value;
    const nik = document.getElementById('fNik').value.replace(/\D/g, '');
    const nama = document.getElementById('fNama').value.trim();
    const gender = document.getElementById('fGender').value;
    const tglLahir = document.getElementById('fTglLahir').value;
    const tmpLahir = document.getElementById('fTmpLahir').value.trim() || 'Pringsewu';
    const nikahCode = document.getElementById('fNikah').value;
    const telp = document.getElementById('fTelp').value.trim();
    const email = document.getElementById('fEmail').value.trim();
    const alamat = document.getElementById('fAlamat').value.trim() || '-';
    const kota = document.getElementById('fKota').value.trim() || 'Pringsewu';
    const kodePos = document.getElementById('fKodePos').value.trim() || DEFAULT_WILAYAH.kodepos;
    const prop = document.getElementById('fProp').value.trim() || DEFAULT_WILAYAH.prop;
    const kab = document.getElementById('fKab').value.trim() || DEFAULT_WILAYAH.kab;
    const kec = document.getElementById('fKec').value.trim() || DEFAULT_WILAYAH.kec;
    const kel = document.getElementById('fKel').value.trim() || DEFAULT_WILAYAH.kel;
    const rt = document.getElementById('fRt').value.trim() || '001';
    const rw = document.getElementById('fRw').value.trim() || '001';

    const maritalMap = {
        'M': 'Married',
        'U': 'unmarried',
        'W': 'Widowed',
        'D': 'Divorced'
    };

    const telecom = [];
    if (telp !== '') telecom.push({ system: 'phone', value: telp, use: 'mobile' });
    if (email !== '') telecom.push({ system: 'email', value: email, use: 'home' });

    const payload = {
        resourceType: 'Patient',
        meta: {
            profile: ['https://fhir.kemkes.go.id/r4/StructureDefinition/Patient']
        },
        identifier: [
            {
                use: 'official',
                system: jenis === 'nik_ibu' ? 'https://fhir.kemkes.go.id/id/nik-ibu' : 'https://fhir.kemkes.go.id/id/nik',
                value: nik
            }
        ],
        active: true,
        name: [
            {
                use: 'official',
                text: nama
            }
        ],
        gender: gender,
        birthDate: tglLahir,
        deceasedBoolean: false,
        address: [
            {
                use: 'home',
                line: [alamat],
                city: kota,
                postalCode: kodePos,
                country: 'ID',
                extension: [
                    {
                        url: 'https://fhir.kemkes.go.id/r4/StructureDefinition/administrativeCode',
                        extension: [
                            { url: 'province', valueCode: prop },
                            { url: 'city', valueCode: kab },
                            { url: 'district', valueCode: kec },
                            { url: 'village', valueCode: kel },
                            { url: 'rt', valueCode: rt },
                            { url: 'rw', valueCode: rw }
                        ]
                    }
                ]
            }
        ],
        maritalStatus: {
            coding: [
                {
                    system: 'http://terminology.hl7.org/CodeSystem/v3-MaritalStatus',
                    code: nikahCode,
                    display: maritalMap[nikahCode] || 'unmarried'
                }
            ],
            text: maritalMap[nikahCode] || 'unmarried'
        },
        communication: [
            {
                language: {
                    coding: [
                        {
                            system: 'urn:ietf:bcp:47',
                            code: 'id-ID',
                            display: 'Indonesian'
                        }
                    ],
                    text: 'Indonesian'
                },
                preferred: true
            }
        ],
        extension: [
            {
                url: 'https://fhir.kemkes.go.id/r4/StructureDefinition/birthPlace',
                valueAddress: {
                    city: tmpLahir,
                    country: 'ID'
                }
            },
            {
                url: 'https://fhir.kemkes.go.id/r4/StructureDefinition/citizenshipStatus',
                valueCode: 'WNI'
            }
        ]
    };

    if (telecom.length > 0) {
        payload.telecom = telecom;
    }

    if (jenis === 'nik_ibu') {
        const order = parseInt(document.getElementById('fBirthOrder').value || '0', 10);
        if (order > 0) {
            payload.multipleBirthInteger = order;
        } else {
            payload.multipleBirthBoolean = false;
        }
    } else {
        payload.multipleBirthInteger = 0;
    }

    document.getElementById('txtPayload').value = JSON.stringify(payload, null, 2);
}

async function kirimPasienSatuSehat() {
    const payloadStr = document.getElementById('txtPayload').value.trim();
    if (!payloadStr) return;
    if (!confirm('Kirim data Pasien ini ke server Production SATUSEHAT (POST /Patient)?')) return;

    const btn = document.getElementById('btnKirimPasien');
    const box = document.getElementById('kirimResultBox');
    const pre = document.getElementById('kirimJsonPre');
    btn.disabled = true;
    box.className = 'result-box warn';
    box.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Mengirim data pasien ke SATUSEHAT...';
    pre.classList.add('hidden');

    try {
        const fd = new FormData();
        fd.append('action', 'kirim_pasien');
        fd.append('payload', payloadStr);
        const r = await fetch('satu_sehat_pasien.php', { method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'} });
        const d = await r.json();
        if (d.response) {
            pre.textContent = JSON.stringify(d.response, null, 2);
            pre.classList.remove('hidden');
        }
        box.className = 'result-box ' + (d.success ? 'ok' : 'err');
        box.innerHTML = (d.success ? '<i class="fa-solid fa-circle-check"></i> ' : '<i class="fa-solid fa-circle-xmark"></i> ')
            + '<b>' + escHtml(d.message || 'Selesai') + '</b>'
            + (d.ihs_number ? `<br>IHS Number Pasien: <code><b>${escHtml(d.ihs_number)}</b></code>` : '');
    } catch (e) {
        box.className = 'result-box err';
        box.textContent = 'Terjadi kesalahan jaringan saat mengirim ke SATUSEHAT.';
    } finally {
        btn.disabled = false;
    }
}

window.addEventListener('DOMContentLoaded', () => {
    cariSimrs();
    buildPatientPayload();
});
</script>
</body>
</html>
