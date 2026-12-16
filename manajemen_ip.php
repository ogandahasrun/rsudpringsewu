<?php
require_once 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// Ambil nama instansi
$nama_instansi = 'RSUD Pringsewu';
$resInst = mysqli_query($koneksi, "SELECT nama_instansi FROM setting LIMIT 1");
if ($resInst && $rowInst = mysqli_fetch_assoc($resInst)) {
    if (!empty($rowInst['nama_instansi'])) {
        $nama_instansi = $rowInst['nama_instansi'];
    }
}

// Cek apakah semua tabel it_ip_* sudah tersedia di database
$requiredTables = ['it_ip_blok', 'it_ip_unit', 'it_ip_ruangan', 'it_ip_perangkat', 'it_ip_log_maintenance'];
$missingTables = [];
foreach ($requiredTables as $tbl) {
    $chk = mysqli_query($koneksi, "SHOW TABLES LIKE '" . mysqli_real_escape_string($koneksi, $tbl) . "'");
    if (!$chk || mysqli_num_rows($chk) === 0) {
        $missingTables[] = $tbl;
    }
}

$activeTab = isset($_REQUEST['tab']) ? $_REQUEST['tab'] : 'perangkat';
if (!in_array($activeTab, ['perangkat', 'topologi', 'peta_ip', 'blok', 'unit', 'ruangan'], true)) {
    $activeTab = 'perangkat';
}

$flashSuccess = '';
$flashError = '';

// Helper cek circular reference pada parent_id
function hasCircularParent($koneksi, $id_perangkat, $candidate_parent_id) {
    if ($id_perangkat <= 0 || $candidate_parent_id <= 0) return false;
    if ($id_perangkat === $candidate_parent_id) return true;
    $curr = $candidate_parent_id;
    $visited = [$id_perangkat => true];
    for ($depth = 0; $depth < 30; $depth++) {
        if (isset($visited[$curr])) return true;
        $visited[$curr] = true;
        $q = mysqli_prepare($koneksi, "SELECT parent_id FROM it_ip_perangkat WHERE id_perangkat = ? LIMIT 1");
        mysqli_stmt_bind_param($q, 'i', $curr);
        mysqli_stmt_execute($q);
        $res = mysqli_stmt_get_result($q);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($q);
        if (!$row || empty($row['parent_id'])) return false;
        $curr = (int)$row['parent_id'];
        if ($curr === $id_perangkat) return true;
    }
    return false;
}

// =========================================================================
// HANDLE EXPORT CSV (jika diminta)
// =========================================================================
if (empty($missingTables) && isset($_GET['export']) && $_GET['export'] === 'csv') {
    $f_blok    = isset($_GET['f_blok']) ? (int)$_GET['f_blok'] : 0;
    $f_unit    = isset($_GET['f_unit']) ? (int)$_GET['f_unit'] : 0;
    $f_ruangan = isset($_GET['f_ruangan']) ? (int)$_GET['f_ruangan'] : 0;
    $f_jenis   = isset($_GET['f_jenis']) ? trim($_GET['f_jenis']) : '';
    $f_status  = isset($_GET['f_status']) ? trim($_GET['f_status']) : '';
    $f_keyword = isset($_GET['f_keyword']) ? trim($_GET['f_keyword']) : '';

    $w = ['1=1'];
    $p = [];
    $t = '';
    if ($f_blok > 0)    { $w[] = 'r.id_blok = ?'; $p[] = $f_blok; $t .= 'i'; }
    if ($f_unit > 0)    { $w[] = 'r.id_unit = ?'; $p[] = $f_unit; $t .= 'i'; }
    if ($f_ruangan > 0) { $w[] = 'd.id_ruangan = ?'; $p[] = $f_ruangan; $t .= 'i'; }
    if ($f_jenis !== '')  { $w[] = 'd.jenis_perangkat = ?'; $p[] = $f_jenis; $t .= 's'; }
    if ($f_status !== '') { $w[] = 'd.status = ?'; $p[] = $f_status; $t .= 's'; }
    if ($f_keyword !== '') {
        $kw = '%' . $f_keyword . '%';
        $w[] = '(d.ip_address LIKE ? OR d.mac_address LIKE ? OR d.nama_komputer LIKE ? OR d.port_switch LIKE ? OR d.pengguna_pic LIKE ? OR r.nama_ruangan LIKE ? OR b.nama_blok LIKE ? OR u.nama_unit LIKE ?)';
        array_push($p, $kw, $kw, $kw, $kw, $kw, $kw, $kw, $kw);
        $t .= 'ssssssss';
    }

    $sqlExp = "SELECT
                   d.ip_address,
                   d.nama_komputer,
                   d.jenis_perangkat,
                   d.mac_address,
                   d.tipe_ip,
                   d.status,
                   b.kode_blok,
                   b.nama_blok,
                   b.subnet,
                   b.vlan_id,
                   u.nama_unit,
                   r.nama_ruangan,
                   r.lantai,
                   p2.nama_komputer AS uplink_nama,
                   p2.ip_address AS uplink_ip,
                   d.port_switch,
                   d.pengguna_pic,
                   d.keterangan
               FROM it_ip_perangkat d
               INNER JOIN it_ip_ruangan r ON d.id_ruangan = r.id_ruangan
               INNER JOIN it_ip_blok b ON r.id_blok = b.id_blok
               INNER JOIN it_ip_unit u ON r.id_unit = u.id_unit
               LEFT JOIN it_ip_perangkat p2 ON d.parent_id = p2.id_perangkat
               WHERE " . implode(' AND ', $w) . "
               ORDER BY d.ip_numeric ASC, d.ip_address ASC";

    $stmtExp = mysqli_prepare($koneksi, $sqlExp);
    if ($t !== '') {
        mysqli_stmt_bind_param($stmtExp, $t, ...$p);
    }
    mysqli_stmt_execute($stmtExp);
    $resExp = mysqli_stmt_get_result($stmtExp);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="daftar_ip_jaringan_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, [
        'No', 'IP Address', 'Nama Komputer', 'Jenis Perangkat', 'MAC Address',
        'Tipe IP', 'Status', 'Kode Blok', 'Nama Blok', 'Subnet', 'VLAN',
        'Unit / Instalasi', 'Ruangan', 'Lantai', 'Perangkat Induk (Uplink)', 'Port Switch', 'PIC / Pengguna', 'Keterangan'
    ]);
    $no = 1;
    while ($row = mysqli_fetch_assoc($resExp)) {
        $uplink = !empty($row['uplink_nama']) ? ($row['uplink_nama'] . ' (' . $row['uplink_ip'] . ')') : '';
        fputcsv($out, [
            $no++,
            $row['ip_address'],
            $row['nama_komputer'],
            $row['jenis_perangkat'],
            $row['mac_address'],
            $row['tipe_ip'],
            $row['status'],
            $row['kode_blok'],
            $row['nama_blok'],
            $row['subnet'],
            $row['vlan_id'],
            $row['nama_unit'],
            $row['nama_ruangan'],
            $row['lantai'],
            $uplink,
            $row['port_switch'],
            $row['pengguna_pic'],
            $row['keterangan']
        ]);
    }
    fclose($out);
    exit;
}

// =========================================================================
// HANDLE FORM POST ACTIONS (CRUD BLOK, UNIT, RUANGAN, PERANGKAT)
// =========================================================================
if (empty($missingTables) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // --- CRUD BLOK ---
    if ($action === 'save_blok') {
        $activeTab  = 'blok';
        $id_blok    = (int)($_POST['id_blok'] ?? 0);
        $kode_blok  = strtoupper(trim($_POST['kode_blok'] ?? ''));
        $nama_blok  = trim($_POST['nama_blok'] ?? '');
        $subnet     = trim($_POST['subnet'] ?? '');
        $gateway    = trim($_POST['gateway'] ?? '');
        $vlan_id    = trim($_POST['vlan_id'] ?? '');
        $keterangan = trim($_POST['keterangan'] ?? '');

        if ($kode_blok === '' || $nama_blok === '') {
            $flashError = 'Kode Blok dan Nama Blok wajib diisi.';
        } else {
            if ($id_blok > 0) {
                $stmt = mysqli_prepare($koneksi, "UPDATE it_ip_blok SET kode_blok=?, nama_blok=?, subnet=?, gateway=?, vlan_id=?, keterangan=? WHERE id_blok=?");
                mysqli_stmt_bind_param($stmt, 'ssssssi', $kode_blok, $nama_blok, $subnet, $gateway, $vlan_id, $keterangan, $id_blok);
            } else {
                $stmt = mysqli_prepare($koneksi, "INSERT INTO it_ip_blok (kode_blok, nama_blok, subnet, gateway, vlan_id, keterangan) VALUES (?, ?, ?, ?, ?, ?)");
                mysqli_stmt_bind_param($stmt, 'ssssss', $kode_blok, $nama_blok, $subnet, $gateway, $vlan_id, $keterangan);
            }
            if ($stmt && mysqli_stmt_execute($stmt)) {
                $flashSuccess = $id_blok > 0 ? 'Data Blok berhasil diperbarui.' : 'Data Blok berhasil ditambahkan.';
            } else {
                $flashError = 'Gagal menyimpan Blok: ' . mysqli_error($koneksi);
            }
            if ($stmt) mysqli_stmt_close($stmt);
        }
    }

    if ($action === 'delete_blok') {
        $activeTab = 'blok';
        $id_blok = (int)($_POST['id_blok'] ?? 0);
        $stmt = mysqli_prepare($koneksi, "DELETE FROM it_ip_blok WHERE id_blok=?");
        mysqli_stmt_bind_param($stmt, 'i', $id_blok);
        if ($stmt && mysqli_stmt_execute($stmt)) {
            $flashSuccess = 'Data Blok berhasil dihapus.';
        } else {
            $flashError = 'Blok tidak dapat dihapus karena masih digunakan oleh Ruangan.';
        }
        if ($stmt) mysqli_stmt_close($stmt);
    }

    // --- CRUD UNIT ---
    if ($action === 'save_unit') {
        $activeTab  = 'unit';
        $id_unit    = (int)($_POST['id_unit'] ?? 0);
        $kode_unit  = strtoupper(trim($_POST['kode_unit'] ?? ''));
        $nama_unit  = trim($_POST['nama_unit'] ?? '');
        $keterangan = trim($_POST['keterangan'] ?? '');

        if ($kode_unit === '' || $nama_unit === '') {
            $flashError = 'Kode Unit dan Nama Unit wajib diisi.';
        } else {
            if ($id_unit > 0) {
                $stmt = mysqli_prepare($koneksi, "UPDATE it_ip_unit SET kode_unit=?, nama_unit=?, keterangan=? WHERE id_unit=?");
                mysqli_stmt_bind_param($stmt, 'sssi', $kode_unit, $nama_unit, $keterangan, $id_unit);
            } else {
                $stmt = mysqli_prepare($koneksi, "INSERT INTO it_ip_unit (kode_unit, nama_unit, keterangan) VALUES (?, ?, ?)");
                mysqli_stmt_bind_param($stmt, 'sss', $kode_unit, $nama_unit, $keterangan);
            }
            if ($stmt && mysqli_stmt_execute($stmt)) {
                $flashSuccess = $id_unit > 0 ? 'Data Unit berhasil diperbarui.' : 'Data Unit berhasil ditambahkan.';
            } else {
                $flashError = 'Gagal menyimpan Unit: ' . mysqli_error($koneksi);
            }
            if ($stmt) mysqli_stmt_close($stmt);
        }
    }

    if ($action === 'delete_unit') {
        $activeTab = 'unit';
        $id_unit = (int)($_POST['id_unit'] ?? 0);
        $stmt = mysqli_prepare($koneksi, "DELETE FROM it_ip_unit WHERE id_unit=?");
        mysqli_stmt_bind_param($stmt, 'i', $id_unit);
        if ($stmt && mysqli_stmt_execute($stmt)) {
            $flashSuccess = 'Data Unit berhasil dihapus.';
        } else {
            $flashError = 'Unit tidak dapat dihapus karena masih digunakan oleh Ruangan.';
        }
        if ($stmt) mysqli_stmt_close($stmt);
    }

    // --- CRUD RUANGAN ---
    if ($action === 'save_ruangan') {
        $activeTab    = 'ruangan';
        $id_ruangan   = (int)($_POST['id_ruangan'] ?? 0);
        $id_blok      = (int)($_POST['id_blok'] ?? 0);
        $id_unit      = (int)($_POST['id_unit'] ?? 0);
        $nama_ruangan = trim($_POST['nama_ruangan'] ?? '');
        $lantai       = trim($_POST['lantai'] ?? '');
        $keterangan   = trim($_POST['keterangan'] ?? '');

        if ($id_blok <= 0 || $id_unit <= 0 || $nama_ruangan === '') {
            $flashError = 'Blok, Unit, dan Nama Ruangan wajib diisi.';
        } else {
            if ($id_ruangan > 0) {
                $stmt = mysqli_prepare($koneksi, "UPDATE it_ip_ruangan SET id_blok=?, id_unit=?, nama_ruangan=?, lantai=?, keterangan=? WHERE id_ruangan=?");
                mysqli_stmt_bind_param($stmt, 'iisssi', $id_blok, $id_unit, $nama_ruangan, $lantai, $keterangan, $id_ruangan);
            } else {
                $stmt = mysqli_prepare($koneksi, "INSERT INTO it_ip_ruangan (id_blok, id_unit, nama_ruangan, lantai, keterangan) VALUES (?, ?, ?, ?, ?)");
                mysqli_stmt_bind_param($stmt, 'iisss', $id_blok, $id_unit, $nama_ruangan, $lantai, $keterangan);
            }
            if ($stmt && mysqli_stmt_execute($stmt)) {
                $flashSuccess = $id_ruangan > 0 ? 'Data Ruangan berhasil diperbarui.' : 'Data Ruangan berhasil ditambahkan.';
            } else {
                $flashError = 'Gagal menyimpan Ruangan: ' . mysqli_error($koneksi);
            }
            if ($stmt) mysqli_stmt_close($stmt);
        }
    }

    if ($action === 'delete_ruangan') {
        $activeTab = 'ruangan';
        $id_ruangan = (int)($_POST['id_ruangan'] ?? 0);
        $stmt = mysqli_prepare($koneksi, "DELETE FROM it_ip_ruangan WHERE id_ruangan=?");
        mysqli_stmt_bind_param($stmt, 'i', $id_ruangan);
        if ($stmt && mysqli_stmt_execute($stmt)) {
            $flashSuccess = 'Data Ruangan berhasil dihapus.';
        } else {
            $flashError = 'Ruangan tidak dapat dihapus karena masih memiliki data Perangkat/IP.';
        }
        if ($stmt) mysqli_stmt_close($stmt);
    }

    // --- CRUD PERANGKAT / IP ---
    if ($action === 'save_perangkat') {
        $returnTab       = isset($_POST['return_tab']) && in_array($_POST['return_tab'], ['perangkat', 'topologi', 'peta_ip'], true) ? $_POST['return_tab'] : 'perangkat';
        $activeTab       = $returnTab;
        $id_perangkat    = (int)($_POST['id_perangkat'] ?? 0);
        $id_ruangan      = (int)($_POST['id_ruangan'] ?? 0);
        $parent_id_raw   = (int)($_POST['parent_id'] ?? 0);
        $parent_id       = $parent_id_raw > 0 ? $parent_id_raw : null;
        $ip_address      = trim($_POST['ip_address'] ?? '');
        $mac_address     = strtoupper(trim($_POST['mac_address'] ?? ''));
        $nama_komputer   = trim($_POST['nama_komputer'] ?? '');
        $jenis_perangkat = trim($_POST['jenis_perangkat'] ?? 'PC');
        $tipe_ip         = trim($_POST['tipe_ip'] ?? 'Static');
        $status          = trim($_POST['status'] ?? 'Aktif');
        $port_switch     = trim($_POST['port_switch'] ?? '');
        $pengguna_pic    = trim($_POST['pengguna_pic'] ?? '');
        $keterangan      = trim($_POST['keterangan'] ?? '');

        if ($id_ruangan <= 0 || $ip_address === '' || $nama_komputer === '') {
            $flashError = 'Ruangan, IP Address, dan Nama Komputer wajib diisi.';
        } elseif (!filter_var($ip_address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $flashError = 'Format IP Address tidak valid (harus IPv4, contoh: 192.168.10.25).';
        } elseif ($parent_id !== null && hasCircularParent($koneksi, $id_perangkat, $parent_id)) {
            $flashError = 'Perangkat Induk (Uplink) tidak valid karena mengarah ke diri sendiri atau membentuk loop melingkar.';
        } else {
            $ip_numeric = sprintf('%u', ip2long($ip_address));

            $oldData = null;
            if ($id_perangkat > 0) {
                $qOld = mysqli_prepare($koneksi, "SELECT ip_address, id_ruangan FROM it_ip_perangkat WHERE id_perangkat=?");
                mysqli_stmt_bind_param($qOld, 'i', $id_perangkat);
                mysqli_stmt_execute($qOld);
                $rOld = mysqli_stmt_get_result($qOld);
                $oldData = $rOld ? mysqli_fetch_assoc($rOld) : null;
                mysqli_stmt_close($qOld);

                $stmt = mysqli_prepare($koneksi, "UPDATE it_ip_perangkat
                    SET id_ruangan=?, parent_id=?, ip_address=?, ip_numeric=?, mac_address=?, nama_komputer=?,
                        jenis_perangkat=?, tipe_ip=?, status=?, port_switch=?, pengguna_pic=?, keterangan=?
                    WHERE id_perangkat=?");
                mysqli_stmt_bind_param(
                    $stmt, 'iisissssssssi',
                    $id_ruangan, $parent_id, $ip_address, $ip_numeric, $mac_address, $nama_komputer,
                    $jenis_perangkat, $tipe_ip, $status, $port_switch, $pengguna_pic, $keterangan, $id_perangkat
                );
            } else {
                $stmt = mysqli_prepare($koneksi, "INSERT INTO it_ip_perangkat
                    (id_ruangan, parent_id, ip_address, ip_numeric, mac_address, nama_komputer,
                     jenis_perangkat, tipe_ip, status, port_switch, pengguna_pic, keterangan)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                mysqli_stmt_bind_param(
                    $stmt, 'iisissssssss',
                    $id_ruangan, $parent_id, $ip_address, $ip_numeric, $mac_address, $nama_komputer,
                    $jenis_perangkat, $tipe_ip, $status, $port_switch, $pengguna_pic, $keterangan
                );
            }

            if ($stmt && mysqli_stmt_execute($stmt)) {
                $targetId = $id_perangkat > 0 ? $id_perangkat : mysqli_insert_id($koneksi);
                if ($id_perangkat === 0) {
                    $logStmt = mysqli_prepare($koneksi, "INSERT INTO it_ip_log_maintenance (id_perangkat, jenis_aktivitas, ip_baru, catatan) VALUES (?, 'Alokasi Baru', ?, ?)");
                    $cat = 'Registrasi awal perangkat ' . $nama_komputer;
                    mysqli_stmt_bind_param($logStmt, 'iss', $targetId, $ip_address, $cat);
                    mysqli_stmt_execute($logStmt);
                    mysqli_stmt_close($logStmt);
                } elseif ($oldData && ($oldData['ip_address'] !== $ip_address || (int)$oldData['id_ruangan'] !== $id_ruangan)) {
                    $jenisLog = ($oldData['ip_address'] !== $ip_address) ? 'Ganti IP' : 'Pindah Ruangan';
                    $cat = 'Update data perangkat ' . $nama_komputer;
                    $logStmt = mysqli_prepare($koneksi, "INSERT INTO it_ip_log_maintenance (id_perangkat, jenis_aktivitas, ip_lama, ip_baru, catatan) VALUES (?, ?, ?, ?, ?)");
                    mysqli_stmt_bind_param($logStmt, 'issss', $targetId, $jenisLog, $oldData['ip_address'], $ip_address, $cat);
                    mysqli_stmt_execute($logStmt);
                    mysqli_stmt_close($logStmt);
                }
                $flashSuccess = $id_perangkat > 0
                    ? "Data perangkat ({$ip_address}) berhasil diperbarui."
                    : "Perangkat ({$ip_address}) berhasil ditambahkan.";
            } else {
                $err = mysqli_error($koneksi);
                if (stripos($err, 'Duplicate') !== false) {
                    $flashError = "IP Address {$ip_address} sudah terdaftar pada perangkat lain (bentrok IP)!";
                } else {
                    $flashError = 'Gagal menyimpan perangkat: ' . $err;
                }
            }
            if ($stmt) mysqli_stmt_close($stmt);
        }
    }

    if ($action === 'delete_perangkat') {
        $activeTab = 'perangkat';
        $id_perangkat = (int)($_POST['id_perangkat'] ?? 0);
        $stmt = mysqli_prepare($koneksi, "DELETE FROM it_ip_perangkat WHERE id_perangkat=?");
        mysqli_stmt_bind_param($stmt, 'i', $id_perangkat);
        if ($stmt && mysqli_stmt_execute($stmt)) {
            $flashSuccess = 'Data perangkat/IP berhasil dihapus.';
        } else {
            $flashError = 'Gagal menghapus data perangkat.';
        }
        if ($stmt) mysqli_stmt_close($stmt);
    }
}

// =========================================================================
// LOAD DATA UNTUK TAMPILAN
// =========================================================================
$blokList = [];
$unitList = [];
$ruanganList = [];
$perangkatList = [];
$allPerangkatList = []; // Semua perangkat (unfiltered) untuk dropdown parent_id, Topologi, & Peta IP
$stats = ['total' => 0, 'aktif' => 0, 'cadangan' => 0, 'rusak_nonaktif' => 0];

$f_blok    = isset($_GET['f_blok']) ? (int)$_GET['f_blok'] : 0;
$f_unit    = isset($_GET['f_unit']) ? (int)$_GET['f_unit'] : 0;
$f_ruangan = isset($_GET['f_ruangan']) ? (int)$_GET['f_ruangan'] : 0;
$f_jenis   = isset($_GET['f_jenis']) ? trim($_GET['f_jenis']) : '';
$f_status  = isset($_GET['f_status']) ? trim($_GET['f_status']) : '';
$f_keyword = isset($_GET['f_keyword']) ? trim($_GET['f_keyword']) : '';

$jenisOptions  = ['PC', 'Laptop', 'IP Phone', 'Printer Jaringan', 'Server', 'Switch', 'Access Point', 'CCTV', 'Anjungan/Kiosk', 'Finger/Scanner', 'Lainnya'];
$tipeIpOptions = ['Static', 'DHCP Reservation', 'DHCP'];
$statusOptions = ['Aktif', 'Cadangan', 'Rusak', 'Nonaktif'];

if (empty($missingTables)) {
    // Load Blok
    $rBlok = mysqli_query($koneksi, "SELECT b.*,
        (SELECT COUNT(*) FROM it_ip_ruangan r WHERE r.id_blok = b.id_blok) AS jml_ruangan,
        (SELECT COUNT(*) FROM it_ip_perangkat d INNER JOIN it_ip_ruangan r ON d.id_ruangan = r.id_ruangan WHERE r.id_blok = b.id_blok) AS jml_perangkat
        FROM it_ip_blok b ORDER BY b.kode_blok ASC");
    if ($rBlok) while ($row = mysqli_fetch_assoc($rBlok)) $blokList[] = $row;

    // Load Unit
    $rUnit = mysqli_query($koneksi, "SELECT u.*,
        (SELECT COUNT(*) FROM it_ip_ruangan r WHERE r.id_unit = u.id_unit) AS jml_ruangan,
        (SELECT COUNT(*) FROM it_ip_perangkat d INNER JOIN it_ip_ruangan r ON d.id_ruangan = r.id_ruangan WHERE r.id_unit = u.id_unit) AS jml_perangkat
        FROM it_ip_unit u ORDER BY u.nama_unit ASC");
    if ($rUnit) while ($row = mysqli_fetch_assoc($rUnit)) $unitList[] = $row;

    // Load Ruangan
    $rRuang = mysqli_query($koneksi, "SELECT r.*, b.kode_blok, b.nama_blok, b.subnet, u.kode_unit, u.nama_unit,
        (SELECT COUNT(*) FROM it_ip_perangkat d WHERE d.id_ruangan = r.id_ruangan) AS jml_perangkat
        FROM it_ip_ruangan r
        INNER JOIN it_ip_blok b ON r.id_blok = b.id_blok
        INNER JOIN it_ip_unit u ON r.id_unit = u.id_unit
        ORDER BY b.kode_blok ASC, u.nama_unit ASC, r.nama_ruangan ASC");
    if ($rRuang) while ($row = mysqli_fetch_assoc($rRuang)) $ruanganList[] = $row;

    // Load Semua Perangkat (untuk dropdown uplink, topologi, dan peta IP)
    $rAllP = mysqli_query($koneksi, "SELECT d.*, r.id_blok, r.id_unit, r.nama_ruangan, r.lantai,
                                            b.kode_blok, b.nama_blok, b.subnet, b.gateway, b.vlan_id,
                                            u.kode_unit, u.nama_unit,
                                            p2.nama_komputer AS parent_nama, p2.ip_address AS parent_ip, p2.jenis_perangkat AS parent_jenis
                                     FROM it_ip_perangkat d
                                     INNER JOIN it_ip_ruangan r ON d.id_ruangan = r.id_ruangan
                                     INNER JOIN it_ip_blok b ON r.id_blok = b.id_blok
                                     INNER JOIN it_ip_unit u ON r.id_unit = u.id_unit
                                     LEFT JOIN it_ip_perangkat p2 ON d.parent_id = p2.id_perangkat
                                     ORDER BY
                                        (CASE WHEN d.jenis_perangkat IN ('Switch','Server','Access Point') THEN 0 ELSE 1 END),
                                        d.ip_numeric ASC, d.ip_address ASC");
    if ($rAllP) {
        while ($row = mysqli_fetch_assoc($rAllP)) {
            $allPerangkatList[] = $row;
        }
    }

    // Filter Perangkat untuk Tab Daftar IP
    foreach ($allPerangkatList as $row) {
        if ($f_blok > 0 && (int)$row['id_blok'] !== $f_blok) continue;
        if ($f_unit > 0 && (int)$row['id_unit'] !== $f_unit) continue;
        if ($f_ruangan > 0 && (int)$row['id_ruangan'] !== $f_ruangan) continue;
        if ($f_jenis !== '' && $row['jenis_perangkat'] !== $f_jenis) continue;
        if ($f_status !== '' && $row['status'] !== $f_status) continue;
        if ($f_keyword !== '') {
            $haystack = strtolower(implode(' ', [
                $row['ip_address'], $row['mac_address'], $row['nama_komputer'],
                $row['port_switch'], $row['pengguna_pic'], $row['nama_ruangan'],
                $row['nama_blok'], $row['nama_unit'], $row['parent_nama']
            ]));
            if (strpos($haystack, strtolower($f_keyword)) === false) continue;
        }
        $perangkatList[] = $row;
        $stats['total']++;
        if ($row['status'] === 'Aktif') $stats['aktif']++;
        elseif ($row['status'] === 'Cadangan') $stats['cadangan']++;
        else $stats['rusak_nonaktif']++;
    }
    // Urutkan tampilan tabel Daftar IP berdasarkan ip_numeric ASC
    usort($perangkatList, function($a, $b) {
        return ((float)$a['ip_numeric']) <=> ((float)$b['ip_numeric']);
    });
}

// Untuk Tab Peta IP Subnet
$peta_blok_id = isset($_GET['peta_blok']) ? (int)$_GET['peta_blok'] : 0;
if ($peta_blok_id === 0 && !empty($blokList)) {
    foreach ($blokList as $b) {
        if (!empty($b['subnet'])) {
            $peta_blok_id = (int)$b['id_blok'];
            break;
        }
    }
    if ($peta_blok_id === 0) $peta_blok_id = (int)$blokList[0]['id_blok'];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen IP &amp; Topologi Jaringan - <?= htmlspecialchars($nama_instansi) ?></title>
    <?php if ($activeTab === 'topologi'): ?>
    <script src="https://unpkg.com/vis-network@9.1.9/standalone/umd/vis-network.min.js"></script>
    <?php endif; ?>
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
            max-width: 1520px;
            margin: 0 auto;
            background: #fff;
            border-radius: 14px;
            box-shadow: 0 12px 35px rgba(0,0,0,0.28);
            overflow: hidden;
        }
        .header {
            background: linear-gradient(45deg, #0284c7, #0369a1);
            color: #fff;
            padding: 20px 26px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .header h1 { margin: 0; font-size: 22px; }
        .header p { margin: 4px 0 0; font-size: 13px; opacity: 0.92; }
        .btn-back {
            background: rgba(255,255,255,0.18);
            color: #fff;
            padding: 8px 15px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            font-size: 13px;
            border: 1px solid rgba(255,255,255,0.3);
        }
        .btn-back:hover { background: rgba(255,255,255,0.28); }
        .content { padding: 22px 26px; }

        .alert {
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 16px;
            font-size: 13.5px;
            font-weight: 600;
        }
        .alert-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .alert-error   { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .alert-warning { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }
        .stat-card {
            padding: 15px 18px;
            border-radius: 10px;
            color: #fff;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .stat-blue   { background: linear-gradient(45deg, #2563eb, #1d4ed8); }
        .stat-green  { background: linear-gradient(45deg, #059669, #047857); }
        .stat-amber  { background: linear-gradient(45deg, #d97706, #b45309); }
        .stat-red    { background: linear-gradient(45deg, #dc2626, #b91c1c); }
        .stat-slate  { background: linear-gradient(45deg, #475569, #334155); }
        .stat-label  { font-size: 12px; opacity: 0.92; }
        .stat-val    { font-size: 24px; font-weight: 800; margin-top: 2px; }
        .stat-icon   { font-size: 28px; opacity: 0.85; }

        .tabs {
            display: flex;
            gap: 6px;
            border-bottom: 2px solid #e2e8f0;
            margin-bottom: 18px;
            flex-wrap: wrap;
        }
        .tab-link {
            padding: 10px 16px;
            text-decoration: none;
            font-weight: 700;
            font-size: 13.5px;
            color: #64748b;
            border-bottom: 3px solid transparent;
            margin-bottom: -2px;
            display: inline-flex;
            align-items: center;
            gap: 7px;
        }
        .tab-link.active {
            color: #0284c7;
            border-bottom-color: #0284c7;
        }
        .tab-badge {
            background: #e2e8f0;
            color: #334155;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 11px;
        }
        .tab-link.active .tab-badge { background: #e0f2fe; color: #0369a1; }

        .filter-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 16px;
            margin-bottom: 16px;
        }
        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
            gap: 12px;
            align-items: end;
        }
        .form-group { display: flex; flex-direction: column; gap: 5px; }
        .form-group label { font-size: 12px; font-weight: 700; color: #334155; }
        .form-group input, .form-group select, .form-group textarea {
            padding: 8px 10px;
            border: 1.5px solid #cbd5e1;
            border-radius: 7px;
            font-size: 13px;
            font-family: inherit;
            background: #fff;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            outline: none;
            border-color: #0284c7;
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
            padding: 8px 14px;
            border: none;
            border-radius: 7px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .btn-primary   { background: #0284c7; color: #fff; }
        .btn-success   { background: #059669; color: #fff; }
        .btn-warning   { background: #d97706; color: #fff; }
        .btn-danger    { background: #dc2626; color: #fff; }
        .btn-secondary { background: #64748b; color: #fff; }
        .btn-sm        { padding: 5px 10px; font-size: 12px; }
        .btn:hover     { opacity: 0.92; }

        .table-wrap {
            overflow-x: auto;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        th {
            background: #1e293b;
            color: #fff;
            padding: 11px 10px;
            text-align: left;
            white-space: nowrap;
        }
        td {
            padding: 10px;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: top;
        }
        tbody tr:nth-child(even) { background: #f8fafc; }
        tbody tr:hover { background: #eff6ff; }
        .no-data {
            text-align: center;
            padding: 36px 20px;
            color: #64748b;
            font-style: italic;
        }

        .ip-chip {
            font-family: Consolas, monospace;
            font-weight: 800;
            font-size: 13.5px;
            color: #0369a1;
            background: #e0f2fe;
            padding: 3px 8px;
            border-radius: 6px;
            display: inline-block;
        }
        .mac-text {
            font-family: Consolas, monospace;
            font-size: 11.5px;
            color: #475569;
            margin-top: 3px;
        }
        .badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }
        .badge-aktif    { background: #dcfce7; color: #166534; }
        .badge-cadangan { background: #fef3c7; color: #92400e; }
        .badge-rusak    { background: #fee2e2; color: #991b1b; }
        .badge-nonaktif { background: #e2e8f0; color: #475569; }
        .badge-jenis    { background: #ede9fe; color: #5b21b6; }
        .uplink-chip {
            display: inline-block;
            background: #ecfeff;
            color: #155e75;
            border: 1px solid #a5f3fc;
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 11.5px;
            font-weight: 600;
        }

        /* Topology Layout */
        .topo-layout {
            display: grid;
            grid-template-columns: 1fr 330px;
            gap: 16px;
            align-items: start;
        }
        .topo-canvas-wrap {
            border: 1.5px solid #cbd5e1;
            border-radius: 10px;
            overflow: hidden;
            background: #f8fafc;
            position: relative;
        }
        #topologyCanvas {
            width: 100%;
            height: 620px;
            background: radial-gradient(circle at 1px 1px, #e2e8f0 1px, transparent 0);
            background-size: 22px 22px;
        }
        .topo-inspector {
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            background: #fff;
            overflow: hidden;
        }
        .topo-inspector-header {
            background: #1e293b;
            color: #fff;
            padding: 12px 15px;
            font-weight: 700;
            font-size: 14px;
        }
        .topo-inspector-body {
            padding: 14px 15px;
            font-size: 13px;
            max-height: 575px;
            overflow-y: auto;
        }
        .inspector-kv {
            margin-bottom: 8px;
            border-bottom: 1px dashed #e2e8f0;
            padding-bottom: 6px;
        }
        .inspector-kv span { display: block; font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; }
        .inspector-kv strong { color: #0f172a; }
        .downstream-list {
            list-style: none;
            padding: 0;
            margin: 6px 0 0;
        }
        .downstream-list li {
            padding: 6px 8px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            margin-bottom: 5px;
            font-size: 12px;
            display: flex;
            justify-content: space-between;
            gap: 6px;
        }
        .topo-legend {
            display: flex;
            gap: 14px;
            flex-wrap: wrap;
            font-size: 12px;
            padding: 10px 14px;
            background: #fff;
            border-top: 1px solid #e2e8f0;
        }

        /* IP Subnet Grid */
        .ip-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(112px, 1fr));
            gap: 8px;
            margin-top: 14px;
        }
        .ip-cell {
            border-radius: 8px;
            padding: 8px 6px;
            text-align: center;
            cursor: pointer;
            border: 1.5px solid #cbd5e1;
            transition: transform 0.12s ease, box-shadow 0.12s ease;
            font-size: 12px;
        }
        .ip-cell:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 10px rgba(0,0,0,0.12);
        }
        .ip-cell-free     { background: #f8fafc; color: #64748b; border-style: dashed; }
        .ip-cell-gateway  { background: #e0e7ff; color: #3730a3; border-color: #818cf8; }
        .ip-cell-aktif    { background: #dcfce7; color: #166534; border-color: #4ade80; }
        .ip-cell-cadangan { background: #fef3c7; color: #92400e; border-color: #fbbf24; }
        .ip-cell-rusak    { background: #fee2e2; color: #991b1b; border-color: #f87171; }
        .ip-cell .octet   { font-family: Consolas, monospace; font-weight: 800; font-size: 13.5px; }
        .ip-cell .sub     { font-size: 10.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 2px; }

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
            max-width: 720px;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 20px 50px rgba(0,0,0,0.35);
        }
        .modal-header {
            background: linear-gradient(45deg, #0284c7, #0369a1);
            color: #fff;
            padding: 14px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-header h3 { margin: 0; font-size: 16px; }
        .modal-close {
            background: transparent;
            border: none;
            color: #fff;
            font-size: 22px;
            cursor: pointer;
        }
        .modal-body { padding: 18px 20px; }
        .modal-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }
        .modal-grid .full { grid-column: 1 / -1; }
        .modal-footer {
            padding: 12px 20px;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }
        .sql-box {
            background: #0f172a;
            color: #e2e8f0;
            padding: 14px;
            border-radius: 8px;
            font-family: Consolas, monospace;
            font-size: 12px;
            overflow-x: auto;
            max-height: 360px;
        }
        @media (max-width: 1024px) {
            .topo-layout { grid-template-columns: 1fr; }
        }
        @media (max-width: 680px) {
            .modal-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h1>🌐 Manajemen IP &amp; Topologi Jaringan</h1>
            <p><?= htmlspecialchars($nama_instansi) ?> — Inventarisasi IP, Peta Subnet &amp; Topologi Jaringan (Blok / Unit / Ruangan / Uplink)</p>
        </div>
        <a href="index.php" class="btn-back">← Kembali ke Menu Utama</a>
    </div>

    <div class="content">
        <?php if (!empty($missingTables)): ?>
            <div class="alert alert-warning">
                ⚠️ Tabel database berikut belum tersedia di database <code>sik</code>:
                <strong><?= htmlspecialchars(implode(', ', $missingTables)) ?></strong>.<br>
                Silakan jalankan file <code>sql_manajemen_ip.sql</code> sekali menggunakan akun admin database (<code>root</code>), lalu muat ulang halaman ini.
            </div>
            <?php
            $sqlFilePath = __DIR__ . '/sql_manajemen_ip.sql';
            $sqlContent = file_exists($sqlFilePath) ? file_get_contents($sqlFilePath) : '';
            ?>
            <pre id="sqlSetupBox" class="sql-box"><?= htmlspecialchars($sqlContent) ?></pre>
        <?php else: ?>

            <?php if ($flashSuccess !== ''): ?>
                <div class="alert alert-success">✅ <?= htmlspecialchars($flashSuccess) ?></div>
            <?php endif; ?>
            <?php if ($flashError !== ''): ?>
                <div class="alert alert-error">❌ <?= htmlspecialchars($flashError) ?></div>
            <?php endif; ?>

            <!-- Ringkasan Statistik -->
            <div class="stats-grid">
                <div class="stat-card stat-blue">
                    <div>
                        <div class="stat-label">Total Perangkat</div>
                        <div class="stat-val"><?= number_format(count($allPerangkatList)) ?></div>
                    </div>
                    <div class="stat-icon">💻</div>
                </div>
                <div class="stat-card stat-green">
                    <div>
                        <div class="stat-label">Status Aktif</div>
                        <div class="stat-val"><?= number_format($stats['aktif']) ?></div>
                    </div>
                    <div class="stat-icon">🟢</div>
                </div>
                <div class="stat-card stat-amber">
                    <div>
                        <div class="stat-label">Cadangan</div>
                        <div class="stat-val"><?= number_format($stats['cadangan']) ?></div>
                    </div>
                    <div class="stat-icon">🟡</div>
                </div>
                <div class="stat-card stat-red">
                    <div>
                        <div class="stat-label">Rusak / Nonaktif</div>
                        <div class="stat-val"><?= number_format($stats['rusak_nonaktif']) ?></div>
                    </div>
                    <div class="stat-icon">🔴</div>
                </div>
                <div class="stat-card stat-slate">
                    <div>
                        <div class="stat-label">Blok / Unit / Ruangan</div>
                        <div class="stat-val"><?= count($blokList) ?> / <?= count($unitList) ?> / <?= count($ruanganList) ?></div>
                    </div>
                    <div class="stat-icon">🏢</div>
                </div>
            </div>

            <!-- Navigasi Tab -->
            <div class="tabs">
                <a href="manajemen_ip.php?tab=perangkat" class="tab-link <?= $activeTab === 'perangkat' ? 'active' : '' ?>">
                    💻 Daftar IP &amp; Perangkat <span class="tab-badge"><?= count($perangkatList) ?></span>
                </a>
                <a href="manajemen_ip.php?tab=topologi" class="tab-link <?= $activeTab === 'topologi' ? 'active' : '' ?>">
                    🗺️ Topologi Jaringan
                </a>
                <a href="manajemen_ip.php?tab=peta_ip" class="tab-link <?= $activeTab === 'peta_ip' ? 'active' : '' ?>">
                    🧩 Peta IP Subnet
                </a>
                <a href="manajemen_ip.php?tab=blok" class="tab-link <?= $activeTab === 'blok' ? 'active' : '' ?>">
                    🏢 Master Blok <span class="tab-badge"><?= count($blokList) ?></span>
                </a>
                <a href="manajemen_ip.php?tab=unit" class="tab-link <?= $activeTab === 'unit' ? 'active' : '' ?>">
                    🏥 Master Unit <span class="tab-badge"><?= count($unitList) ?></span>
                </a>
                <a href="manajemen_ip.php?tab=ruangan" class="tab-link <?= $activeTab === 'ruangan' ? 'active' : '' ?>">
                    🚪 Master Ruangan <span class="tab-badge"><?= count($ruanganList) ?></span>
                </a>
            </div>

            <!-- =========================================================== -->
            <!-- TAB 1: DAFTAR IP & PERANGKAT                                -->
            <!-- =========================================================== -->
            <?php if ($activeTab === 'perangkat'): ?>
                <form method="GET" class="filter-box">
                    <input type="hidden" name="tab" value="perangkat">
                    <div class="filter-grid">
                        <div class="form-group">
                            <label>🏢 Blok / Gedung</label>
                            <select name="f_blok">
                                <option value="0">-- Semua Blok --</option>
                                <?php foreach ($blokList as $b): ?>
                                    <option value="<?= (int)$b['id_blok'] ?>" <?= $f_blok === (int)$b['id_blok'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($b['kode_blok'] . ' - ' . $b['nama_blok']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>🏥 Unit / Instalasi</label>
                            <select name="f_unit">
                                <option value="0">-- Semua Unit --</option>
                                <?php foreach ($unitList as $u): ?>
                                    <option value="<?= (int)$u['id_unit'] ?>" <?= $f_unit === (int)$u['id_unit'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($u['nama_unit']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>🚪 Ruangan</label>
                            <select name="f_ruangan">
                                <option value="0">-- Semua Ruangan --</option>
                                <?php foreach ($ruanganList as $rg): ?>
                                    <option value="<?= (int)$rg['id_ruangan'] ?>" <?= $f_ruangan === (int)$rg['id_ruangan'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($rg['kode_blok'] . ' | ' . $rg['nama_unit'] . ' - ' . $rg['nama_ruangan']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>🖥️ Jenis Perangkat</label>
                            <select name="f_jenis">
                                <option value="">-- Semua Jenis --</option>
                                <?php foreach ($jenisOptions as $jo): ?>
                                    <option value="<?= htmlspecialchars($jo) ?>" <?= $f_jenis === $jo ? 'selected' : '' ?>><?= htmlspecialchars($jo) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>📌 Status</label>
                            <select name="f_status">
                                <option value="">-- Semua Status --</option>
                                <?php foreach ($statusOptions as $so): ?>
                                    <option value="<?= htmlspecialchars($so) ?>" <?= $f_status === $so ? 'selected' : '' ?>><?= htmlspecialchars($so) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>🔎 Cari IP / Komputer / MAC / PIC</label>
                            <input type="text" name="f_keyword" placeholder="Ketik kata kunci..." value="<?= htmlspecialchars($f_keyword) ?>">
                        </div>
                        <div class="form-group" style="flex-direction:row; gap:6px;">
                            <button type="submit" class="btn btn-primary" style="flex:1; justify-content:center;">🔍 Filter</button>
                            <a href="manajemen_ip.php?tab=perangkat" class="btn btn-secondary" title="Reset Filter">🔄</a>
                        </div>
                    </div>
                </form>

                <div class="toolbar">
                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                        <button type="button" class="btn btn-primary" onclick="openPerangkatModal()">➕ Tambah IP / Perangkat</button>
                    </div>
                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                        <button type="button" class="btn btn-success" onclick="copyTableToClipboard('table-perangkat')">📋 Copy Tabel</button>
                        <?php
                        $expQs = http_build_query([
                            'export' => 'csv', 'f_blok' => $f_blok, 'f_unit' => $f_unit,
                            'f_ruangan' => $f_ruangan, 'f_jenis' => $f_jenis,
                            'f_status' => $f_status, 'f_keyword' => $f_keyword
                        ]);
                        ?>
                        <a href="manajemen_ip.php?<?= $expQs ?>" class="btn btn-warning">⬇️ Export CSV</a>
                    </div>
                </div>

                <div class="table-wrap">
                    <table id="table-perangkat">
                        <thead>
                            <tr>
                                <th style="width:40px;">No</th>
                                <th>IP Address &amp; MAC</th>
                                <th>Nama Komputer &amp; Jenis</th>
                                <th>Blok / Unit / Ruangan</th>
                                <th>Terhubung Ke (Uplink / Port)</th>
                                <th>PIC</th>
                                <th>Status</th>
                                <th class="no-copy" style="text-align:center;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($perangkatList)): ?>
                                <tr><td colspan="8" class="no-data">Belum ada data IP / perangkat sesuai filter.</td></tr>
                            <?php else: ?>
                                <?php foreach ($perangkatList as $i => $d):
                                    $stClass = 'badge-nonaktif';
                                    if ($d['status'] === 'Aktif') $stClass = 'badge-aktif';
                                    elseif ($d['status'] === 'Cadangan') $stClass = 'badge-cadangan';
                                    elseif ($d['status'] === 'Rusak') $stClass = 'badge-rusak';
                                ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td>
                                        <span class="ip-chip"><?= htmlspecialchars($d['ip_address']) ?></span>
                                        <div style="font-size:11px; color:#64748b; margin-top:2px;"><?= htmlspecialchars($d['tipe_ip']) ?></div>
                                        <?php if (!empty($d['mac_address'])): ?>
                                            <div class="mac-text">MAC: <?= htmlspecialchars($d['mac_address']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?= htmlspecialchars($d['nama_komputer']) ?></strong><br>
                                        <span class="badge badge-jenis"><?= htmlspecialchars($d['jenis_perangkat']) ?></span>
                                        <?php if (!empty($d['keterangan'])): ?>
                                            <div style="font-size:11.5px; color:#64748b; margin-top:3px;"><?= htmlspecialchars($d['keterangan']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div><strong><?= htmlspecialchars($d['kode_blok']) ?></strong> — <?= htmlspecialchars($d['nama_blok']) ?></div>
                                        <div style="font-size:12px; color:#334155;">
                                            <?= htmlspecialchars($d['nama_unit']) ?> › <strong><?= htmlspecialchars($d['nama_ruangan']) ?></strong>
                                            <?= !empty($d['lantai']) ? ' (' . htmlspecialchars($d['lantai']) . ')' : '' ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (!empty($d['parent_nama'])): ?>
                                            <span class="uplink-chip">🔗 <?= htmlspecialchars($d['parent_nama']) ?> (<?= htmlspecialchars($d['parent_ip']) ?>)</span>
                                        <?php else: ?>
                                            <span style="font-size:11.5px; color:#94a3b8;">Gateway Blok (<?= htmlspecialchars($d['gateway'] ?: '-') ?>)</span>
                                        <?php endif; ?>
                                        <?php if (!empty($d['port_switch'])): ?>
                                            <div style="font-size:11.5px; color:#475569; margin-top:3px;">Port: <strong><?= htmlspecialchars($d['port_switch']) ?></strong></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><small><?= htmlspecialchars($d['pengguna_pic'] ?: '-') ?></small></td>
                                    <td><span class="badge <?= $stClass ?>"><?= htmlspecialchars($d['status']) ?></span></td>
                                    <td class="no-copy" style="text-align:center; white-space:nowrap;">
                                        <button type="button" class="btn btn-warning btn-sm"
                                                onclick='openPerangkatModal(<?= htmlspecialchars(json_encode($d), ENT_QUOTES, "UTF-8") ?>)'>✏️ Edit</button>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus perangkat <?= htmlspecialchars($d['ip_address'], ENT_QUOTES) ?>?');">
                                            <input type="hidden" name="action" value="delete_perangkat">
                                            <input type="hidden" name="id_perangkat" value="<?= (int)$d['id_perangkat'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">🗑️</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <!-- =========================================================== -->
            <!-- TAB 2: TOPOLOGI JARINGAN INTERAKTIF                         -->
            <!-- =========================================================== -->
            <?php elseif ($activeTab === 'topologi'): ?>
                <div class="filter-box">
                    <div class="filter-grid">
                        <div class="form-group">
                            <label>🔀 Mode Topologi</label>
                            <select id="topoMode" onchange="renderTopology()">
                                <option value="fisik" selected>Topologi Fisik (Berdasarkan Uplink / parent_id)</option>
                                <option value="logis">Topologi Logis (Blok → Ruangan → Perangkat)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>🏢 Filter Blok</label>
                            <select id="topoBlok" onchange="renderTopology()">
                                <option value="0">-- Semua Blok --</option>
                                <?php foreach ($blokList as $b): ?>
                                    <option value="<?= (int)$b['id_blok'] ?>"><?= htmlspecialchars($b['kode_blok'] . ' - ' . $b['nama_blok']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>📐 Arah Diagram</label>
                            <select id="topoLayout" onchange="renderTopology()">
                                <option value="UD" selected>Hierarki Atas ➔ Bawah</option>
                                <option value="LR">Hierarki Kiri ➔ Kanan</option>
                                <option value="FREE">Bebas (Force-Directed)</option>
                            </select>
                        </div>
                        <div class="form-group" style="flex-direction:row; gap:8px;">
                            <button type="button" class="btn btn-primary" onclick="if(topoNetwork) topoNetwork.fit({animation:true});">🎯 Fit Layar</button>
                            <button type="button" class="btn btn-success" onclick="exportTopologyPng()">🖼️ Simpan PNG</button>
                            <button type="button" class="btn btn-warning" onclick="openPerangkatModal()">➕ Perangkat</button>
                        </div>
                    </div>
                </div>

                <div class="topo-layout">
                    <div class="topo-canvas-wrap">
                        <div id="topologyCanvas"></div>
                        <div class="topo-legend">
                            <span><strong>🌐</strong> Core / Gateway</span>
                            <span><strong>🏢</strong> Blok / Subnet</span>
                            <span><strong>🔀</strong> Switch / Server / AP</span>
                            <span><strong>💻</strong> PC / Laptop / Client</span>
                            <span><strong style="color:#16a34a;">●</strong> Aktif</span>
                            <span><strong style="color:#d97706;">●</strong> Cadangan</span>
                            <span><strong style="color:#dc2626;">●</strong> Rusak / Nonaktif</span>
                        </div>
                    </div>

                    <div class="topo-inspector">
                        <div class="topo-inspector-header">🔎 Detail Node &amp; Dampak (Impact Analysis)</div>
                        <div class="topo-inspector-body" id="topoInspectorBody">
                            <p style="color:#64748b; font-size:13px; line-height:1.6;">
                                Klik salah satu node perangkat, switch, atau blok pada diagram di sebelah kiri untuk melihat detail IP, MAC, Port Switch, jalur Uplink, serta <strong>daftar perangkat yang terdampak di bawahnya</strong>.
                            </p>
                        </div>
                    </div>
                </div>

            <!-- =========================================================== -->
            <!-- TAB 3: PETA OKUPANSI IP SUBNET (/24)                        -->
            <!-- =========================================================== -->
            <?php elseif ($activeTab === 'peta_ip'): ?>
                <form method="GET" class="filter-box">
                    <input type="hidden" name="tab" value="peta_ip">
                    <div class="filter-grid">
                        <div class="form-group">
                            <label>🏢 Pilih Blok / Subnet untuk Dilihat Petanya</label>
                            <select name="peta_blok" onchange="this.form.submit()">
                                <?php foreach ($blokList as $b): ?>
                                    <option value="<?= (int)$b['id_blok'] ?>" <?= $peta_blok_id === (int)$b['id_blok'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($b['kode_blok'] . ' - ' . $b['nama_blok'] . ' (' . ($b['subnet'] ?: 'Subnet belum diisi') . ')') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <button type="submit" class="btn btn-primary" style="justify-content:center;">🔍 Tampilkan Peta IP</button>
                        </div>
                    </div>
                </form>

                <?php
                $selectedBlok = null;
                foreach ($blokList as $b) {
                    if ((int)$b['id_blok'] === $peta_blok_id) {
                        $selectedBlok = $b;
                        break;
                    }
                }
                if (!$selectedBlok || empty($selectedBlok['subnet'])): ?>
                    <div class="alert alert-warning">
                        ⚠️ Blok yang dipilih belum memiliki informasi <strong>Subnet</strong> (contoh format: <code>192.168.10.0/24</code>). Silakan lengkapi di tab <strong>Master Blok</strong>.
                    </div>
                <?php else:
                    $subnetParts = explode('/', trim($selectedBlok['subnet']));
                    $baseIp = $subnetParts[0] ?? '';
                    $octets = explode('.', $baseIp);
                    if (count($octets) !== 4): ?>
                        <div class="alert alert-error">❌ Format Subnet tidak valid: <?= htmlspecialchars($selectedBlok['subnet']) ?>. Gunakan format seperti <code>192.168.10.0/24</code>.</div>
                    <?php else:
                        $prefix3 = $octets[0] . '.' . $octets[1] . '.' . $octets[2] . '.';
                        $gatewayIp = trim((string)($selectedBlok['gateway'] ?? ''));

                        // Index perangkat berdasarkan IP address
                        $deviceByIp = [];
                        foreach ($allPerangkatList as $dev) {
                            $deviceByIp[$dev['ip_address']] = $dev;
                        }

                        // Cari ruangan default di blok ini untuk pre-fill modal saat klik IP kosong
                        $defaultRuangBlok = '';
                        foreach ($ruanganList as $rg) {
                            if ((int)$rg['id_blok'] === (int)$selectedBlok['id_blok']) {
                                $defaultRuangBlok = (int)$rg['id_ruangan'];
                                break;
                            }
                        }

                        $usedCount = 0;
                        for ($h = 1; $h <= 254; $h++) {
                            if (isset($deviceByIp[$prefix3 . $h])) $usedCount++;
                        }
                        $freeCount = 254 - $usedCount;
                    ?>
                    <div class="toolbar">
                        <div style="font-size:13.5px;">
                            <strong>Subnet:</strong> <code><?= htmlspecialchars($selectedBlok['subnet']) ?></code> |
                            <strong>Gateway:</strong> <code><?= htmlspecialchars($gatewayIp ?: '-') ?></code> |
                            <strong>Terpakai:</strong> <span style="color:#059669; font-weight:800;"><?= $usedCount ?></span> |
                            <strong>Kosong:</strong> <span style="color:#0284c7; font-weight:800;"><?= $freeCount ?></span>
                        </div>
                        <div style="font-size:12px; color:#475569;">
                            💡 Klik kotak <strong>Kosong</strong> untuk langsung tambah perangkat dengan IP tersebut, atau klik kotak <strong>Terpakai</strong> untuk Edit.
                        </div>
                    </div>

                    <div class="ip-grid">
                        <?php for ($h = 1; $h <= 254; $h++):
                            $fullIp = $prefix3 . $h;
                            if (isset($deviceByIp[$fullIp])):
                                $dev = $deviceByIp[$fullIp];
                                $cls = 'ip-cell-aktif';
                                if ($dev['status'] === 'Cadangan') $cls = 'ip-cell-cadangan';
                                elseif ($dev['status'] === 'Rusak' || $dev['status'] === 'Nonaktif') $cls = 'ip-cell-rusak';
                                $devJson = htmlspecialchars(json_encode($dev), ENT_QUOTES, 'UTF-8');
                                $title = $fullIp . ' - ' . $dev['nama_komputer'] . ' (' . $dev['jenis_perangkat'] . ' | ' . $dev['nama_ruangan'] . ')';
                        ?>
                            <div class="ip-cell <?= $cls ?>" title="<?= htmlspecialchars($title) ?>" onclick='openPerangkatModal(<?= $devJson ?>, "peta_ip")'>
                                <div class="octet">.<?= $h ?></div>
                                <div class="sub"><strong><?= htmlspecialchars($dev['nama_komputer']) ?></strong></div>
                                <div class="sub"><?= htmlspecialchars($dev['jenis_perangkat']) ?></div>
                            </div>
                        <?php elseif ($fullIp === $gatewayIp): ?>
                            <div class="ip-cell ip-cell-gateway" title="<?= htmlspecialchars($fullIp) ?> (Gateway Blok — klik jika ingin daftarkan sebagai perangkat Router/Gateway)" onclick='openPerangkatModalWithIp("<?= htmlspecialchars($fullIp) ?>", "<?= $defaultRuangBlok ?>", "peta_ip")'>
                                <div class="octet">.<?= $h ?></div>
                                <div class="sub"><strong>GATEWAY</strong></div>
                                <div class="sub">Router</div>
                            </div>
                        <?php else: ?>
                            <div class="ip-cell ip-cell-free" title="IP <?= htmlspecialchars($fullIp) ?> kosong — klik untuk alokasi baru" onclick='openPerangkatModalWithIp("<?= htmlspecialchars($fullIp) ?>", "<?= $defaultRuangBlok ?>", "peta_ip")'>
                                <div class="octet">.<?= $h ?></div>
                                <div class="sub">Kosong</div>
                            </div>
                        <?php endif; endfor; ?>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>

            <!-- =========================================================== -->
            <!-- TAB 4: MASTER BLOK                                          -->
            <!-- =========================================================== -->
            <?php elseif ($activeTab === 'blok'): ?>
                <div class="toolbar">
                    <button type="button" class="btn btn-primary" onclick="openBlokModal()">➕ Tambah Blok / Subnet</button>
                    <button type="button" class="btn btn-success" onclick="copyTableToClipboard('table-blok')">📋 Copy Tabel</button>
                </div>
                <div class="table-wrap">
                    <table id="table-blok">
                        <thead>
                            <tr>
                                <th style="width:45px;">No</th>
                                <th>Kode Blok</th>
                                <th>Nama Blok / Gedung</th>
                                <th>Subnet</th>
                                <th>Gateway</th>
                                <th>VLAN</th>
                                <th>Jml Ruangan / IP</th>
                                <th>Keterangan</th>
                                <th class="no-copy" style="text-align:center;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($blokList)): ?>
                                <tr><td colspan="9" class="no-data">Belum ada data Blok.</td></tr>
                            <?php else: ?>
                                <?php foreach ($blokList as $i => $b): ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td><strong><?= htmlspecialchars($b['kode_blok']) ?></strong></td>
                                    <td><?= htmlspecialchars($b['nama_blok']) ?></td>
                                    <td style="font-family:monospace;"><?= htmlspecialchars($b['subnet'] ?: '-') ?></td>
                                    <td style="font-family:monospace;"><?= htmlspecialchars($b['gateway'] ?: '-') ?></td>
                                    <td><?= htmlspecialchars($b['vlan_id'] ?: '-') ?></td>
                                    <td><?= (int)$b['jml_ruangan'] ?> ruang / <?= (int)$b['jml_perangkat'] ?> IP</td>
                                    <td><?= htmlspecialchars($b['keterangan'] ?: '-') ?></td>
                                    <td class="no-copy" style="text-align:center; white-space:nowrap;">
                                        <button type="button" class="btn btn-warning btn-sm"
                                                onclick='openBlokModal(<?= htmlspecialchars(json_encode($b), ENT_QUOTES, "UTF-8") ?>)'>✏️ Edit</button>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus Blok <?= htmlspecialchars($b['nama_blok'], ENT_QUOTES) ?>?');">
                                            <input type="hidden" name="action" value="delete_blok">
                                            <input type="hidden" name="id_blok" value="<?= (int)$b['id_blok'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">🗑️</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <!-- =========================================================== -->
            <!-- TAB 5: MASTER UNIT                                          -->
            <!-- =========================================================== -->
            <?php elseif ($activeTab === 'unit'): ?>
                <div class="toolbar">
                    <button type="button" class="btn btn-primary" onclick="openUnitModal()">➕ Tambah Unit / Instalasi</button>
                    <button type="button" class="btn btn-success" onclick="copyTableToClipboard('table-unit')">📋 Copy Tabel</button>
                </div>
                <div class="table-wrap">
                    <table id="table-unit">
                        <thead>
                            <tr>
                                <th style="width:45px;">No</th>
                                <th>Kode Unit</th>
                                <th>Nama Unit / Instalasi</th>
                                <th>Jml Ruangan / IP</th>
                                <th>Keterangan</th>
                                <th class="no-copy" style="text-align:center;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($unitList)): ?>
                                <tr><td colspan="6" class="no-data">Belum ada data Unit.</td></tr>
                            <?php else: ?>
                                <?php foreach ($unitList as $i => $u): ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td><strong><?= htmlspecialchars($u['kode_unit']) ?></strong></td>
                                    <td><?= htmlspecialchars($u['nama_unit']) ?></td>
                                    <td><?= (int)$u['jml_ruangan'] ?> ruang / <?= (int)$u['jml_perangkat'] ?> IP</td>
                                    <td><?= htmlspecialchars($u['keterangan'] ?: '-') ?></td>
                                    <td class="no-copy" style="text-align:center; white-space:nowrap;">
                                        <button type="button" class="btn btn-warning btn-sm"
                                                onclick='openUnitModal(<?= htmlspecialchars(json_encode($u), ENT_QUOTES, "UTF-8") ?>)'>✏️ Edit</button>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus Unit <?= htmlspecialchars($u['nama_unit'], ENT_QUOTES) ?>?');">
                                            <input type="hidden" name="action" value="delete_unit">
                                            <input type="hidden" name="id_unit" value="<?= (int)$u['id_unit'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">🗑️</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <!-- =========================================================== -->
            <!-- TAB 6: MASTER RUANGAN                                       -->
            <!-- =========================================================== -->
            <?php elseif ($activeTab === 'ruangan'): ?>
                <div class="toolbar">
                    <button type="button" class="btn btn-primary" onclick="openRuanganModal()">➕ Tambah Ruangan</button>
                    <button type="button" class="btn btn-success" onclick="copyTableToClipboard('table-ruangan')">📋 Copy Tabel</button>
                </div>
                <div class="table-wrap">
                    <table id="table-ruangan">
                        <thead>
                            <tr>
                                <th style="width:45px;">No</th>
                                <th>Blok</th>
                                <th>Unit / Instalasi</th>
                                <th>Nama Ruangan</th>
                                <th>Lantai</th>
                                <th>Jml IP / Perangkat</th>
                                <th>Keterangan</th>
                                <th class="no-copy" style="text-align:center;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($ruanganList)): ?>
                                <tr><td colspan="8" class="no-data">Belum ada data Ruangan.</td></tr>
                            <?php else: ?>
                                <?php foreach ($ruanganList as $i => $rg): ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td><strong><?= htmlspecialchars($rg['kode_blok']) ?></strong> - <?= htmlspecialchars($rg['nama_blok']) ?></td>
                                    <td><?= htmlspecialchars($rg['nama_unit']) ?></td>
                                    <td><strong><?= htmlspecialchars($rg['nama_ruangan']) ?></strong></td>
                                    <td><?= htmlspecialchars($rg['lantai'] ?: '-') ?></td>
                                    <td><?= (int)$rg['jml_perangkat'] ?> perangkat</td>
                                    <td><?= htmlspecialchars($rg['keterangan'] ?: '-') ?></td>
                                    <td class="no-copy" style="text-align:center; white-space:nowrap;">
                                        <button type="button" class="btn btn-warning btn-sm"
                                                onclick='openRuanganModal(<?= htmlspecialchars(json_encode($rg), ENT_QUOTES, "UTF-8") ?>)'>✏️ Edit</button>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus Ruangan <?= htmlspecialchars($rg['nama_ruangan'], ENT_QUOTES) ?>?');">
                                            <input type="hidden" name="action" value="delete_ruangan">
                                            <input type="hidden" name="id_ruangan" value="<?= (int)$rg['id_ruangan'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">🗑️</button>
                                        </form>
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

<!-- ======================================================================= -->
<!-- MODAL PERANGKAT / IP (DENGAN UPLINK / parent_id)                        -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalPerangkat">
    <div class="modal-card">
        <div class="modal-header">
            <h3 id="titlePerangkat">Tambah IP / Perangkat</h3>
            <button type="button" class="modal-close" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_perangkat">
            <input type="hidden" name="return_tab" id="p_return_tab" value="<?= htmlspecialchars($activeTab) ?>">
            <input type="hidden" name="id_perangkat" id="p_id" value="0">
            <div class="modal-body">
                <div class="modal-grid">
                    <div class="form-group full">
                        <label>🚪 Lokasi Ruangan (Blok | Unit - Ruangan) *</label>
                        <select name="id_ruangan" id="p_ruangan" required>
                            <option value="">-- Pilih Ruangan --</option>
                            <?php foreach ($ruanganList as $rg): ?>
                                <option value="<?= (int)$rg['id_ruangan'] ?>">
                                    <?= htmlspecialchars($rg['kode_blok'] . ' (' . ($rg['subnet'] ?: '-') . ') | ' . $rg['nama_unit'] . ' - ' . $rg['nama_ruangan']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group full">
                        <label>🔗 Terhubung ke Perangkat Induk / Uplink (Opsional — untuk Topologi Fisik)</label>
                        <select name="parent_id" id="p_parent">
                            <option value="0">-- Tidak ada / Langsung ke Gateway Blok --</option>
                            <?php foreach ($allPerangkatList as $ap): ?>
                                <option value="<?= (int)$ap['id_perangkat'] ?>">
                                    <?= htmlspecialchars('[' . $ap['jenis_perangkat'] . '] ' . $ap['nama_komputer'] . ' (' . $ap['ip_address'] . ') — ' . $ap['kode_blok'] . ' / ' . $ap['nama_ruangan']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>🌐 IP Address (IPv4) *</label>
                        <input type="text" name="ip_address" id="p_ip" placeholder="Contoh: 192.168.10.25" required>
                    </div>
                    <div class="form-group">
                        <label>💻 Nama Komputer / Hostname *</label>
                        <input type="text" name="nama_komputer" id="p_nama" placeholder="Contoh: PC-FARM-01 / SW-IGD-01" required>
                    </div>
                    <div class="form-group">
                        <label>🔖 MAC Address</label>
                        <input type="text" name="mac_address" id="p_mac" placeholder="AA:BB:CC:DD:EE:FF" maxlength="17">
                    </div>
                    <div class="form-group">
                        <label>🖥️ Jenis Perangkat</label>
                        <select name="jenis_perangkat" id="p_jenis">
                            <?php foreach ($jenisOptions as $jo): ?>
                                <option value="<?= htmlspecialchars($jo) ?>"><?= htmlspecialchars($jo) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>⚙️ Tipe IP</label>
                        <select name="tipe_ip" id="p_tipe">
                            <?php foreach ($tipeIpOptions as $to): ?>
                                <option value="<?= htmlspecialchars($to) ?>"><?= htmlspecialchars($to) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>📌 Status</label>
                        <select name="status" id="p_status">
                            <?php foreach ($statusOptions as $so): ?>
                                <option value="<?= htmlspecialchars($so) ?>"><?= htmlspecialchars($so) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>🔌 Port Switch / Jalur LAN</label>
                        <input type="text" name="port_switch" id="p_port" placeholder="Contoh: Port 12 / SFP-1">
                    </div>
                    <div class="form-group">
                        <label>👤 Pengguna / PIC Ruangan</label>
                        <input type="text" name="pengguna_pic" id="p_pic" placeholder="Nama petugas / penanggung jawab">
                    </div>
                    <div class="form-group full">
                        <label>📝 Keterangan</label>
                        <textarea name="keterangan" id="p_ket" rows="2" placeholder="Catatan spesifikasi, OS, atau informasi jaringan lainnya..."></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Batal</button>
                <button type="submit" class="btn btn-primary">💾 Simpan Perangkat</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL BLOK -->
<div class="modal-overlay" id="modalBlok">
    <div class="modal-card">
        <div class="modal-header">
            <h3 id="titleBlok">Tambah Blok / Subnet</h3>
            <button type="button" class="modal-close" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_blok">
            <input type="hidden" name="id_blok" id="b_id" value="0">
            <div class="modal-body">
                <div class="modal-grid">
                    <div class="form-group">
                        <label>Kode Blok *</label>
                        <input type="text" name="kode_blok" id="b_kode" placeholder="Contoh: BLK-A / IGD" required>
                    </div>
                    <div class="form-group">
                        <label>Nama Blok / Gedung *</label>
                        <input type="text" name="nama_blok" id="b_nama" placeholder="Contoh: Gedung Poliklinik Lt. 1" required>
                    </div>
                    <div class="form-group">
                        <label>Subnet</label>
                        <input type="text" name="subnet" id="b_subnet" placeholder="Contoh: 192.168.10.0/24">
                    </div>
                    <div class="form-group">
                        <label>Gateway</label>
                        <input type="text" name="gateway" id="b_gateway" placeholder="Contoh: 192.168.10.1">
                    </div>
                    <div class="form-group full">
                        <label>VLAN ID</label>
                        <input type="text" name="vlan_id" id="b_vlan" placeholder="Contoh: VLAN 10">
                    </div>
                    <div class="form-group full">
                        <label>Keterangan</label>
                        <textarea name="keterangan" id="b_ket" rows="2"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Batal</button>
                <button type="submit" class="btn btn-primary">💾 Simpan Blok</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL UNIT -->
<div class="modal-overlay" id="modalUnit">
    <div class="modal-card">
        <div class="modal-header">
            <h3 id="titleUnit">Tambah Unit / Instalasi</h3>
            <button type="button" class="modal-close" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_unit">
            <input type="hidden" name="id_unit" id="u_id" value="0">
            <div class="modal-body">
                <div class="modal-grid">
                    <div class="form-group">
                        <label>Kode Unit *</label>
                        <input type="text" name="kode_unit" id="u_kode" placeholder="Contoh: FARM / RM / RAD" required>
                    </div>
                    <div class="form-group">
                        <label>Nama Unit / Instalasi *</label>
                        <input type="text" name="nama_unit" id="u_nama" placeholder="Contoh: Instalasi Farmasi" required>
                    </div>
                    <div class="form-group full">
                        <label>Keterangan</label>
                        <textarea name="keterangan" id="u_ket" rows="2"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Batal</button>
                <button type="submit" class="btn btn-primary">💾 Simpan Unit</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL RUANGAN -->
<div class="modal-overlay" id="modalRuangan">
    <div class="modal-card">
        <div class="modal-header">
            <h3 id="titleRuangan">Tambah Ruangan</h3>
            <button type="button" class="modal-close" onclick="closeModals()">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_ruangan">
            <input type="hidden" name="id_ruangan" id="r_id" value="0">
            <div class="modal-body">
                <div class="modal-grid">
                    <div class="form-group">
                        <label>Blok / Gedung *</label>
                        <select name="id_blok" id="r_blok" required>
                            <option value="">-- Pilih Blok --</option>
                            <?php foreach ($blokList as $b): ?>
                                <option value="<?= (int)$b['id_blok'] ?>"><?= htmlspecialchars($b['kode_blok'] . ' - ' . $b['nama_blok']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Unit / Instalasi *</label>
                        <select name="id_unit" id="r_unit" required>
                            <option value="">-- Pilih Unit --</option>
                            <?php foreach ($unitList as $u): ?>
                                <option value="<?= (int)$u['id_unit'] ?>"><?= htmlspecialchars($u['nama_unit']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Nama Ruangan *</label>
                        <input type="text" name="nama_ruangan" id="r_nama" placeholder="Contoh: Depo Farmasi Ralan" required>
                    </div>
                    <div class="form-group">
                        <label>Lantai</label>
                        <input type="text" name="lantai" id="r_lantai" placeholder="Contoh: Lantai 1">
                    </div>
                    <div class="form-group full">
                        <label>Keterangan</label>
                        <textarea name="keterangan" id="r_ket" rows="2"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModals()">Batal</button>
                <button type="submit" class="btn btn-primary">💾 Simpan Ruangan</button>
            </div>
        </form>
    </div>
</div>

<script>
function closeModals() {
    document.querySelectorAll('.modal-overlay').forEach(el => el.classList.remove('show'));
}
document.querySelectorAll('.modal-overlay').forEach(el => {
    el.addEventListener('click', function(e) {
        if (e.target === this) closeModals();
    });
});

function openPerangkatModal(data, returnTab) {
    document.getElementById('titlePerangkat').textContent = data ? 'Edit IP / Perangkat' : 'Tambah IP / Perangkat';
    document.getElementById('p_return_tab').value = returnTab || '<?= htmlspecialchars($activeTab) ?>';
    document.getElementById('p_id').value      = data ? data.id_perangkat : 0;
    document.getElementById('p_ruangan').value = data ? data.id_ruangan : '';
    document.getElementById('p_parent').value  = (data && data.parent_id) ? data.parent_id : 0;
    document.getElementById('p_ip').value      = data ? data.ip_address : '';
    document.getElementById('p_nama').value    = data ? data.nama_komputer : '';
    document.getElementById('p_mac').value     = data ? (data.mac_address || '') : '';
    document.getElementById('p_jenis').value   = data ? data.jenis_perangkat : 'PC';
    document.getElementById('p_tipe').value    = data ? data.tipe_ip : 'Static';
    document.getElementById('p_status').value  = data ? data.status : 'Aktif';
    document.getElementById('p_port').value    = data ? (data.port_switch || '') : '';
    document.getElementById('p_pic').value     = data ? (data.pengguna_pic || '') : '';
    document.getElementById('p_ket').value     = data ? (data.keterangan || '') : '';
    document.getElementById('modalPerangkat').classList.add('show');
}

function openPerangkatModalWithIp(ipAddr, defaultRuanganId, returnTab) {
    openPerangkatModal(null, returnTab);
    document.getElementById('p_ip').value = ipAddr;
    if (defaultRuanganId) {
        document.getElementById('p_ruangan').value = defaultRuanganId;
    }
}

function openBlokModal(data) {
    document.getElementById('titleBlok').textContent = data ? 'Edit Blok / Subnet' : 'Tambah Blok / Subnet';
    document.getElementById('b_id').value      = data ? data.id_blok : 0;
    document.getElementById('b_kode').value    = data ? data.kode_blok : '';
    document.getElementById('b_nama').value    = data ? data.nama_blok : '';
    document.getElementById('b_subnet').value  = data ? (data.subnet || '') : '';
    document.getElementById('b_gateway').value = data ? (data.gateway || '') : '';
    document.getElementById('b_vlan').value    = data ? (data.vlan_id || '') : '';
    document.getElementById('b_ket').value     = data ? (data.keterangan || '') : '';
    document.getElementById('modalBlok').classList.add('show');
}

function openUnitModal(data) {
    document.getElementById('titleUnit').textContent = data ? 'Edit Unit / Instalasi' : 'Tambah Unit / Instalasi';
    document.getElementById('u_id').value   = data ? data.id_unit : 0;
    document.getElementById('u_kode').value = data ? data.kode_unit : '';
    document.getElementById('u_nama').value = data ? data.nama_unit : '';
    document.getElementById('u_ket').value  = data ? (data.keterangan || '') : '';
    document.getElementById('modalUnit').classList.add('show');
}

function openRuanganModal(data) {
    document.getElementById('titleRuangan').textContent = data ? 'Edit Ruangan' : 'Tambah Ruangan';
    document.getElementById('r_id').value     = data ? data.id_ruangan : 0;
    document.getElementById('r_blok').value   = data ? data.id_blok : '';
    document.getElementById('r_unit').value   = data ? data.id_unit : '';
    document.getElementById('r_nama').value   = data ? data.nama_ruangan : '';
    document.getElementById('r_lantai').value = data ? (data.lantai || '') : '';
    document.getElementById('r_ket').value    = data ? (data.keterangan || '') : '';
    document.getElementById('modalRuangan').classList.add('show');
}

function copyTableToClipboard(tableId) {
    const table = document.getElementById(tableId);
    if (!table) return;
    const lines = [];
    table.querySelectorAll('tr').forEach(tr => {
        const cells = tr.querySelectorAll('th:not(.no-copy), td:not(.no-copy)');
        const vals = Array.from(cells).map(c => c.innerText.replace(/\r?\n|\r/g, ' ').replace(/\t/g, ' ').trim());
        if (vals.length > 0) lines.push(vals.join('\t'));
    });
    const tsv = lines.join('\n');
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(tsv).then(() => alert('✅ Tabel berhasil disalin ke clipboard!'));
    } else {
        const ta = document.createElement('textarea');
        ta.value = tsv;
        ta.style.position = 'fixed';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        alert('✅ Tabel berhasil disalin ke clipboard!');
    }
}

<?php if ($activeTab === 'topologi'): ?>
// =========================================================================
// TOPOLOGI JARINGAN INTERAKTIF (VIS-NETWORK)
// =========================================================================
const ALL_BLOKS     = <?= json_encode($blokList, JSON_UNESCAPED_UNICODE) ?>;
const ALL_RUANGANS  = <?= json_encode($ruanganList, JSON_UNESCAPED_UNICODE) ?>;
const ALL_DEVICES   = <?= json_encode($allPerangkatList, JSON_UNESCAPED_UNICODE) ?>;
const INSTANSI_NAME = <?= json_encode($nama_instansi, JSON_UNESCAPED_UNICODE) ?>;

let topoNetwork = null;
const deviceMap = {};
ALL_DEVICES.forEach(d => { deviceMap[String(d.id_perangkat)] = d; });

function deviceIcon(jenis) {
    switch (jenis) {
        case 'Server': return '🖥️';
        case 'Switch': return '🔀';
        case 'Access Point': return '📶';
        case 'Printer Jaringan': return '🖨️';
        case 'Laptop': return '💻';
        case 'IP Phone': return '☎️';
        case 'CCTV': return '📹';
        case 'Anjungan/Kiosk': return '🏧';
        case 'Finger/Scanner': return '👆';
        default: return '💻';
    }
}

function statusColors(status) {
    if (status === 'Aktif')    return { bg: '#dcfce7', border: '#16a34a', font: '#14532d' };
    if (status === 'Cadangan') return { bg: '#fef3c7', border: '#d97706', font: '#78350f' };
    return { bg: '#fee2e2', border: '#dc2626', font: '#7f1d1d' };
}

function escapeHtml(s) {
    if (s === null || s === undefined) return '';
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// Cari seluruh perangkat turunan (downstream) secara rekursif
function getDownstreamDevices(parentId) {
    const result = [];
    const visited = new Set([String(parentId)]);
    function dfs(pid) {
        ALL_DEVICES.forEach(d => {
            if (d.parent_id && String(d.parent_id) === String(pid) && !visited.has(String(d.id_perangkat))) {
                visited.add(String(d.id_perangkat));
                result.push(d);
                dfs(d.id_perangkat);
            }
        });
    }
    dfs(parentId);
    return result;
}

function renderTopology() {
    const mode      = document.getElementById('topoMode').value;
    const filterBlk = parseInt(document.getElementById('topoBlok').value, 10) || 0;
    const layoutDir = document.getElementById('topoLayout').value;

    const nodes = [];
    const edges = [];
    const addedNodeIds = new Set();

    function addNode(obj) {
        if (!addedNodeIds.has(obj.id)) {
            addedNodeIds.add(obj.id);
            nodes.push(obj);
        }
    }

    // Core Root Node
    addNode({
        id: 'CORE',
        label: '🌐 CORE NETWORK\n' + INSTANSI_NAME,
        shape: 'box',
        color: { background: '#1e3a8a', border: '#0f172a' },
        font: { color: '#ffffff', size: 14, bold: true },
        margin: 12,
        nodeMeta: { type: 'core' }
    });

    const filteredBloks = filterBlk > 0
        ? ALL_BLOKS.filter(b => parseInt(b.id_blok, 10) === filterBlk)
        : ALL_BLOKS;

    const filteredDevices = filterBlk > 0
        ? ALL_DEVICES.filter(d => parseInt(d.id_blok, 10) === filterBlk)
        : ALL_DEVICES;

    const visibleDeviceIds = new Set(filteredDevices.map(d => String(d.id_perangkat)));

    // Tambahkan node Blok
    filteredBloks.forEach(b => {
        const blkId = 'BLOK_' + b.id_blok;
        const subInfo = [b.subnet, b.vlan_id].filter(Boolean).join(' • ');
        addNode({
            id: blkId,
            label: '🏢 ' + b.kode_blok + ' - ' + b.nama_blok + (subInfo ? '\n' + subInfo : ''),
            shape: 'box',
            color: { background: '#e0f2fe', border: '#0284c7' },
            font: { color: '#0c4a6e', size: 12, bold: true },
            margin: 10,
            nodeMeta: { type: 'blok', data: b }
        });
        edges.push({
            from: 'CORE',
            to: blkId,
            label: b.gateway ? ('GW ' + b.gateway) : '',
            color: { color: '#0284c7' },
            width: 2.5,
            font: { size: 10, align: 'middle', background: '#ffffff' }
        });
    });

    if (mode === 'logis') {
        // Mode Logis: Core -> Blok -> Ruangan -> Perangkat
        const filteredRuangs = filterBlk > 0
            ? ALL_RUANGANS.filter(r => parseInt(r.id_blok, 10) === filterBlk)
            : ALL_RUANGANS;

        filteredRuangs.forEach(rg => {
            const rgId = 'RUANG_' + rg.id_ruangan;
            addNode({
                id: rgId,
                label: '🚪 ' + rg.nama_ruangan + '\n(' + rg.nama_unit + ')',
                shape: 'box',
                color: { background: '#f1f5f9', border: '#64748b' },
                font: { color: '#1e293b', size: 11 },
                margin: 8,
                nodeMeta: { type: 'ruangan', data: rg }
            });
            edges.push({
                from: 'BLOK_' + rg.id_blok,
                to: rgId,
                color: { color: '#94a3b8' },
                dashes: true
            });
        });

        filteredDevices.forEach(d => {
            const col = statusColors(d.status);
            const isInfra = ['Switch', 'Server', 'Access Point'].includes(d.jenis_perangkat);
            addNode({
                id: 'DEV_' + d.id_perangkat,
                label: deviceIcon(d.jenis_perangkat) + ' ' + d.nama_komputer + '\n' + d.ip_address,
                shape: 'box',
                color: { background: col.bg, border: col.border },
                borderWidth: isInfra ? 3 : 1.5,
                font: { color: col.font, size: 11.5 },
                margin: 8,
                nodeMeta: { type: 'device', data: d }
            });
            edges.push({
                from: 'RUANG_' + d.id_ruangan,
                to: 'DEV_' + d.id_perangkat,
                label: d.port_switch || '',
                color: { color: col.border },
                font: { size: 10, background: '#ffffff' }
            });
        });
    } else {
        // Mode Fisik: Hubungkan langsung berdasarkan parent_id (jika null/lintas filter, hubungkan ke Blok-nya)
        filteredDevices.forEach(d => {
            const col = statusColors(d.status);
            const isInfra = ['Switch', 'Server', 'Access Point'].includes(d.jenis_perangkat);
            addNode({
                id: 'DEV_' + d.id_perangkat,
                label: deviceIcon(d.jenis_perangkat) + ' ' + d.nama_komputer + '\n' + d.ip_address + '\n[' + d.nama_ruangan + ']',
                shape: 'box',
                color: { background: isInfra ? '#ede9fe' : col.bg, border: isInfra ? '#6d28d9' : col.border },
                borderWidth: isInfra ? 3 : 1.5,
                font: { color: isInfra ? '#4c1d95' : col.font, size: 11.5 },
                margin: 8,
                nodeMeta: { type: 'device', data: d }
            });

            if (d.parent_id && visibleDeviceIds.has(String(d.parent_id))) {
                edges.push({
                    from: 'DEV_' + d.parent_id,
                    to: 'DEV_' + d.id_perangkat,
                    label: d.port_switch || '',
                    arrows: 'to',
                    color: { color: '#475569' },
                    width: isInfra ? 2.5 : 1.5,
                    font: { size: 10, align: 'middle', background: '#ffffff' }
                });
            } else {
                edges.push({
                    from: 'BLOK_' + d.id_blok,
                    to: 'DEV_' + d.id_perangkat,
                    label: d.port_switch || '',
                    arrows: 'to',
                    color: { color: '#94a3b8' },
                    dashes: !isInfra,
                    font: { size: 10, align: 'middle', background: '#ffffff' }
                });
            }
        });
    }

    const container = document.getElementById('topologyCanvas');
    const data = {
        nodes: new vis.DataSet(nodes),
        edges: new vis.DataSet(edges)
    };

    const options = {
        layout: layoutDir === 'FREE' ? { hierarchical: false } : {
            hierarchical: {
                enabled: true,
                direction: layoutDir,
                sortMethod: 'directed',
                levelSeparation: layoutDir === 'LR' ? 230 : 120,
                nodeSpacing: 165,
                treeSpacing: 190
            }
        },
        physics: {
            enabled: layoutDir === 'FREE',
            barnesHut: { gravitationalConstant: -4000, springLength: 140 }
        },
        interaction: {
            hover: true,
            navigationButtons: true,
            keyboard: true
        },
        edges: {
            smooth: { type: 'cubicBezier', forceDirection: layoutDir === 'LR' ? 'horizontal' : 'vertical', roundness: 0.35 }
        }
    };

    if (topoNetwork) topoNetwork.destroy();
    topoNetwork = new vis.Network(container, data, options);

    topoNetwork.on('click', function(params) {
        if (!params.nodes || params.nodes.length === 0) return;
        const nodeId = params.nodes[0];
        const nodeObj = data.nodes.get(nodeId);
        if (!nodeObj || !nodeObj.nodeMeta) return;
        showInspector(nodeObj.nodeMeta);
    });
}

function showInspector(meta) {
    const body = document.getElementById('topoInspectorBody');
    if (meta.type === 'core') {
        body.innerHTML = `<div class="inspector-kv"><span>Node</span><strong>🌐 Core Network ${escapeHtml(INSTANSI_NAME)}</strong></div>
            <div class="inspector-kv"><span>Total Blok / Perangkat</span><strong>${ALL_BLOKS.length} Blok • ${ALL_DEVICES.length} Perangkat</strong></div>`;
        return;
    }
    if (meta.type === 'blok') {
        const b = meta.data;
        body.innerHTML = `
            <div class="inspector-kv"><span>Blok / Gedung</span><strong>🏢 ${escapeHtml(b.kode_blok)} - ${escapeHtml(b.nama_blok)}</strong></div>
            <div class="inspector-kv"><span>Subnet / Gateway</span><strong>${escapeHtml(b.subnet || '-')} / ${escapeHtml(b.gateway || '-')}</strong></div>
            <div class="inspector-kv"><span>VLAN</span><strong>${escapeHtml(b.vlan_id || '-')}</strong></div>
            <div class="inspector-kv"><span>Jumlah Ruangan / Perangkat</span><strong>${b.jml_ruangan} ruang / ${b.jml_perangkat} perangkat</strong></div>
            <div style="margin-top:10px;">
                <a class="btn btn-primary btn-sm" href="manajemen_ip.php?tab=peta_ip&peta_blok=${b.id_blok}">🧩 Buka Peta IP Blok Ini</a>
            </div>`;
        return;
    }
    if (meta.type === 'ruangan') {
        const rg = meta.data;
        body.innerHTML = `
            <div class="inspector-kv"><span>Ruangan</span><strong>🚪 ${escapeHtml(rg.nama_ruangan)}</strong></div>
            <div class="inspector-kv"><span>Unit / Blok</span><strong>${escapeHtml(rg.nama_unit)} (${escapeHtml(rg.kode_blok)})</strong></div>
            <div class="inspector-kv"><span>Lantai</span><strong>${escapeHtml(rg.lantai || '-')}</strong></div>
            <div class="inspector-kv"><span>Jumlah Perangkat</span><strong>${rg.jml_perangkat} perangkat</strong></div>`;
        return;
    }
    if (meta.type === 'device') {
        const d = meta.data;
        const downstream = getDownstreamDevices(d.id_perangkat);
        let downHtml = '<div style="font-size:12px; color:#64748b; font-style:italic;">Tidak ada perangkat turunan di bawah node ini.</div>';
        if (downstream.length > 0) {
            downHtml = `<div style="font-size:12px; color:#b91c1c; font-weight:700; margin-bottom:6px;">⚠️ ${downstream.length} perangkat akan terdampak jika node ini mati:</div><ul class="downstream-list">`;
            downstream.forEach(ch => {
                downHtml += `<li><span>${deviceIcon(ch.jenis_perangkat)} <strong>${escapeHtml(ch.nama_komputer)}</strong></span><code>${escapeHtml(ch.ip_address)}</code></li>`;
            });
            downHtml += '</ul>';
        }
        body.innerHTML = `
            <div class="inspector-kv"><span>Perangkat</span><strong>${deviceIcon(d.jenis_perangkat)} ${escapeHtml(d.nama_komputer)} (${escapeHtml(d.jenis_perangkat)})</strong></div>
            <div class="inspector-kv"><span>IP Address / Status</span><strong style="color:#0369a1;">${escapeHtml(d.ip_address)}</strong> • ${escapeHtml(d.status)} (${escapeHtml(d.tipe_ip)})</div>
            <div class="inspector-kv"><span>MAC Address</span><strong>${escapeHtml(d.mac_address || '-')}</strong></div>
            <div class="inspector-kv"><span>Lokasi</span><strong>${escapeHtml(d.kode_blok)} › ${escapeHtml(d.nama_unit)} › ${escapeHtml(d.nama_ruangan)}</strong></div>
            <div class="inspector-kv"><span>Terhubung ke (Uplink)</span><strong>${d.parent_nama ? (escapeHtml(d.parent_nama) + ' (' + escapeHtml(d.parent_ip) + ')') : 'Gateway Blok (' + escapeHtml(d.gateway || '-') + ')'}</strong></div>
            <div class="inspector-kv"><span>Port Switch / PIC</span><strong>${escapeHtml(d.port_switch || '-')} / ${escapeHtml(d.pengguna_pic || '-')}</strong></div>
            <div style="margin:10px 0;">
                <button type="button" class="btn btn-warning btn-sm" onclick='openPerangkatModal(${JSON.stringify(d)}, "topologi")'>✏️ Edit Perangkat / Uplink</button>
            </div>
            <div style="margin-top:12px; padding-top:10px; border-top:1.5px solid #e2e8f0;">
                <div style="font-weight:700; font-size:12.5px; margin-bottom:6px;">📉 Impact Analysis (Downstream)</div>
                ${downHtml}
            </div>`;
    }
}

function exportTopologyPng() {
    const canvas = document.querySelector('#topologyCanvas canvas');
    if (!canvas) { alert('Canvas topologi belum siap.'); return; }
    // Buat canvas putih agar PNG tidak transparan
    const tmp = document.createElement('canvas');
    tmp.width = canvas.width;
    tmp.height = canvas.height;
    const ctx = tmp.getContext('2d');
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, tmp.width, tmp.height);
    ctx.drawImage(canvas, 0, 0);
    const link = document.createElement('a');
    link.download = 'topologi_jaringan_' + new Date().toISOString().slice(0, 10) + '.png';
    link.href = tmp.toDataURL('image/png');
    link.click();
}

document.addEventListener('DOMContentLoaded', renderTopology);
<?php endif; ?>
</script>
</body>
</html>
