<?php
session_start();
include 'koneksi.php';
if (!isset($_SESSION['username'])) {
    header('Location: login.php');
    exit();
}

$nama_instansi = 'RSUD PRINGSEWU';
$logo_src = 'images/logo.png';
if ($resInst = mysqli_query($koneksi, "SELECT nama_instansi, logo FROM setting LIMIT 1")) {
    if ($rInst = mysqli_fetch_assoc($resInst)) {
        if (!empty($rInst['nama_instansi'])) $nama_instansi = $rInst['nama_instansi'];
        if (!empty($rInst['logo'])) $logo_src = 'data:image/png;base64,' . base64_encode($rInst['logo']);
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Menu SATUSEHAT - <?php echo htmlspecialchars($nama_instansi); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #0d9488;
            --primary-dark: #0f766e;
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
            min-height: 100vh;
            padding: 24px 16px 48px;
        }
        .container { max-width: 1040px; margin: 0 auto; }
        .top-bar {
            display: flex; justify-content: space-between; align-items: center;
            flex-wrap: wrap; gap: 12px; margin-bottom: 22px;
        }
        .btn-nav {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 8px 16px; border-radius: 999px; font-size: 0.85rem; font-weight: 500;
            text-decoration: none; background: var(--surface); color: var(--text-main);
            border: 1px solid var(--border); box-shadow: 0 1px 3px rgba(0,0,0,0.06);
            transition: all 0.2s ease;
        }
        .btn-nav:hover { background: #f8fafc; transform: translateY(-1px); }
        .btn-logout { color: #dc2626; border-color: #fecaca; background: #fff5f5; }
        .btn-logout:hover { background: #fee2e2; }

        .header-card {
            background: linear-gradient(135deg, #0f766e 0%, #0284c7 100%);
            border-radius: 16px; padding: 26px 30px; color: #fff;
            box-shadow: 0 8px 24px rgba(15,118,110,0.22);
            margin-bottom: 26px; display: flex; align-items: center;
            justify-content: space-between; flex-wrap: wrap; gap: 16px;
        }
        .header-left { display: flex; align-items: center; gap: 16px; }
        .header-logo {
            width: 58px; height: 58px; border-radius: 12px; background: #fff;
            padding: 5px; object-fit: contain;
        }
        .header-card h1 { font-size: 22px; font-weight: 700; }
        .header-card p { font-size: 13px; opacity: 0.92; margin-top: 3px; }
        .org-badge {
            background: rgba(255,255,255,0.16); padding: 8px 15px; border-radius: 999px;
            font-size: 12.5px; font-weight: 600;
        }

        .menu-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
            gap: 18px;
        }
        .menu-item {
            display: flex; flex-direction: column; align-items: center; text-align: center;
            background: var(--surface); border: 1px solid var(--border);
            border-radius: 16px; padding: 26px 18px 22px; text-decoration: none;
            color: var(--text-main); box-shadow: 0 2px 8px rgba(0,0,0,0.05);
            transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
        }
        .menu-item:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 24px rgba(15,118,110,0.14);
            border-color: #99f6e4;
        }
        .menu-icon {
            width: 64px; height: 64px; border-radius: 16px;
            display: flex; align-items: center; justify-content: center;
            font-size: 28px; margin-bottom: 14px;
        }
        .menu-title { font-size: 15px; font-weight: 700; color: #0f172a; margin-bottom: 6px; }
        .menu-desc { font-size: 12px; color: var(--text-muted); line-height: 1.45; }

        footer {
            margin-top: 40px; text-align: center; font-size: 13px; color: var(--text-muted);
        }
    </style>
</head>
<body>
<div class="container">
    <div class="top-bar">
        <a href="index.php" class="btn-nav"><i class="fas fa-arrow-left"></i> Kembali ke Beranda</a>
        <a href="logout.php" class="btn-nav btn-logout"><i class="fas fa-sign-out-alt"></i> Logout</a>
    </div>

    <div class="header-card">
        <div class="header-left">
            <img src="<?php echo htmlspecialchars($logo_src); ?>" alt="Logo" class="header-logo">
            <div>
                <h1><i class="fas fa-heartbeat"></i> Menu Integrasi SATUSEHAT</h1>
                <p><?php echo htmlspecialchars($nama_instansi); ?> — Platform Integrasi FHIR R4 Kementerian Kesehatan RI</p>
            </div>
        </div>
        <div class="org-badge">
            <i class="fas fa-building"></i> Org ID: <?php echo htmlspecialchars($ORGANIZATIONID ?? '-'); ?>
        </div>
    </div>

    <div class="menu-grid">
        <!-- 1. Pasien SATUSEHAT -->
        <a href="satu_sehat_pasien.php" class="menu-item">
            <div class="menu-icon" style="background: rgba(13, 148, 136, 0.14); color: #0d9488;">
                <i class="fas fa-hospital-user"></i>
            </div>
            <div class="menu-title">Pasien SATUSEHAT</div>
            <div class="menu-desc">Cek IHS Number (NIK, NIK Ibu, Demografi) &amp; kirim/daftarkan pasien baru (<code>POST /Patient</code>).</div>
        </a>

        <!-- 2. Kirim Encounter -->
        <a href="satu_sehat_kirim_encounter.php" class="menu-item">
            <div class="menu-icon" style="background: rgba(2, 132, 199, 0.14); color: #0284c7;">
                <i class="fas fa-notes-medical"></i>
            </div>
            <div class="menu-title">Kirim Encounter</div>
            <div class="menu-desc">Pengiriman data kunjungan pasien (<code>Encounter</code>) beserta penyimpanan ID Encounter ke SIMRS.</div>
        </a>

        <!-- 3. Kirim Episode of Care -->
        <a href="satu_sehat_kirim_episode_of_care.php" class="menu-item">
            <div class="menu-icon" style="background: rgba(124, 58, 237, 0.14); color: #7c3aed;">
                <i class="fas fa-procedures"></i>
            </div>
            <div class="menu-title">Kirim Episode of Care</div>
            <div class="menu-desc">Pengiriman resource <code>EpisodeOfCare</code> untuk pemantauan episode perawatan pasien.</div>
        </a>

        <!-- 4. Kirim Vaksin (Immunization) -->
        <a href="satu_sehat_kirim_vaksin.php" class="menu-item">
            <div class="menu-icon" style="background: rgba(22, 163, 74, 0.14); color: #16a34a;">
                <i class="fas fa-syringe"></i>
            </div>
            <div class="menu-title">Kirim Vaksin</div>
            <div class="menu-desc">Pengiriman data imunisasi/vaksinasi pasien (<code>Immunization</code>) ke SATUSEHAT.</div>
        </a>
    </div>

    <footer>by IT RSUD Pringsewu</footer>
</div>
</body>
</html>
