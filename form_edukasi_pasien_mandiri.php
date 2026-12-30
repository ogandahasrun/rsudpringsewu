<?php
session_start();
date_default_timezone_set('Asia/Jakarta');
include 'koneksi.php';

// ============================================================
// KONSTANTA 8 JENIS OBAT KHUSUS EDUKASI MANDIRI (tabel `jenis`)
// ============================================================
$SPECIAL_JENIS = [
    'J041' => 'Insulin',
    'J019' => 'Tetes Mata',
    'J037' => 'Salep Mata',
    'J043' => 'Salep Kulit',
    'J024' => 'Suppo/Rektal',
    'J044' => 'Tetes Telinga',
    'J042' => 'Semprot Hidung',
    'J021' => 'Inhaler',
];
$SPECIAL_KDJNS_SQL = "'" . implode("','", array_keys($SPECIAL_JENIS)) . "'";

// Panduan Cara Penggunaan resmi (terisi otomatis saat cetak)
$PANDUAN_RESMI = [
    'J041' => implode("\n", [
        '- Cuci tangan terlebih dahulu',
        '- Siapkan Insulin pen',
        '- Bersihkan area yang akan disuntik menggunakan alcohol swab, tunggu hingga mengering',
        '- Cubit kulit (lapisan lemak) menggunakan 2 jari',
        '- Dorong jarum dengan sudut 90° / tegak lurus ke dalam kulit',
        '- Tekan secara perlahan hingga dosis kembali ke angka 0',
        '- Tahan pen insulin selama 5-10 detik sampai dosis terserap sempurna',
        '- Setelah itu lepas cubitan, cabut jarum dan usap perlahan dengan kapas/tisu bersih (jangan dipijat)',
    ]),
    'J019' => implode("\n", [
        '1. Cuci tangan pakai sabun dan air mengalir.',
        '2. Bersihkan kelopak mata dengan air hangat atau kain lembab, lalu keringkan.',
        '3. Condongkan kepala ke belakang, tarik kelopak bawah mata menggunakan jari telunjuk sehingga kelopak mata membentuk kantung.',
        '4. Pegang botol tetes dengan menggunakan tangan lainnya sedekat mungkin dengan kelopak mata tanpa menyentuh bola mata. Tekan botol tetes secara perlahan sampai jumlah tetes cairan yang dibutuhkan masuk ke dalam kantung kelopak bawah mata, jangan mengedip.',
        '5. Tutup mata selama 2 - 3 menit. Bersihkan cairan berlebih pada wajah dengan menggunakan tisu.',
        '6. Jangan menyeka atau membilas ujung botol.',
        '7. Pasang kembali tutup botol tetes mata dengan rapat.',
        '8. Cuci tangan kembali hingga bersih.',
    ]),
    'J037' => implode("\n", [
        '1. Cuci tangan pakai sabun dan air mengalir.',
        '2. Bersihkan kelopak mata dengan air hangat atau kain lembab, lalu keringkan.',
        '3. Hindari kontak langsung ujung tube dengan mata, tangan, atau permukaan lainnya.',
        '4. Dongakkan kepala ke belakang kemudian tarik kelopak mata bagian bawah secara perlahan.',
        '5. Oleskan salep mata ke dalam kelopak mata bagian bawah, lebih kurang 1 cm, kedipkan mata secara perlahan.',
        '6. Pejamkan mata sekitar 1-2 menit untuk memastikan salep mata menyebar ke seluruh bagian mata.',
        '7. Bersihkan salep mata berlebih dengan tisu. Tutup kembali salep mata dengan benar.',
        '8. Cuci tangan kembali hingga bersih.',
    ]),
    'J043' => implode("\n", [
        '1. Cuci tangan pakai sabun dan air mengalir.',
        '2. Bersihkan luka atau bagian yang bermasalah, lalu tepuk-tepuk hingga kering perlahan.',
        '3. Ambil secukupnya di ujung jari dan oleskan tipis-tipis hanya di area yang sakit, jangan dijadikan pelembap ke seluruh tubuh.',
        '4. Jangan menutup area bersalep dengan perban/kasa kecuali diminta dokter.',
        '5. Cuci tangan kembali hingga bersih.',
    ]),
    'J042' => implode("\n", [
        '1. Cuci tangan pakai sabun dan air mengalir.',
        '2. Hembuskan udara melalui hidung.',
        '3. Masukkan perlahan botol ke dalam satu lubang hidung. Tekan sisi lain hidung dengan satu jari untuk menutup lubang hidung lainnya.',
        '4. Kepala tetap tegak.',
        '5. Obat disemprotkan ke lubang hidung sambil menarik napas dengan cepat.',
        '6. Ulangi di lubang hidung lainnya.',
        '7. Cuci tangan kembali dengan bersih.',
    ]),
    'J021' => implode("\n", [
        '1. Cuci tangan pakai sabun dan air mengalir.',
        '2. Kocok inhaler 5-10 kali.',
        '3. Membuka tutup inhaler.',
        '4. Tarik napas sekuat mungkin dalam posisi tegak.',
        '5. Lalu hembuskan napas secara perlahan.',
        '6. Inhaler dipasang pada mulut (digigit dan ditutup rapat menggunakan bibir, agar obat yang dihisap tidak keluar dari rongga mulut).',
        '7. Tarik napas perlahan, tekan bagian atas inhaler sambil tetap bernapas sampai tidak kuat menarik napas lagi.',
        '8. Keluarkan inhaler dari rongga mulut, tahan napas selama 10 detik, kemudian hembuskan napas secara perlahan.',
        '9. Kumur-kumur untuk membersihkan obat yang menempel di dalam mulut dan bersihkan kembali inhaler menggunakan tisu.',
        '10. Cuci tangan kembali hingga bersih.',
    ]),
    'J024' => implode("\n", [
        '1. Cuci tangan pakai sabun dan air mengalir.',
        '2. Suppositoria dikeluarkan dari kemasan.',
        '3. Lumasi suppositoria menggunakan air.',
        '4. Miringkan tubuh Anda dan tarik kaki kanan Anda setinggi perut, bagian kaki kiri dengan posisi lurus.',
        '5. Masukkan suppositoria dengan bagian yang runcing terlebih dahulu sedalam ½ - 1 inchi untuk anak-anak dan 1 inchi untuk dewasa.',
        '6. Luruskan kaki Anda dengan posisi berbaring miring selama 5 menit agar suppositoria tidak keluar kembali.',
        '7. Cuci tangan kembali hingga bersih.',
    ]),
    'J044' => implode("\n", [
        '1. Cuci tangan pakai sabun dan air mengalir.',
        '2. Bersihkan luar telinga dengan air hangat atau kain lembab, lalu keringkan.',
        '3. Pastikan kondisi ujung botol tidak rusak.',
        '4. Genggam botol obat dengan tangan selama 1-2 menit untuk menghangatkan dan kocok perlahan.',
        '5. Miringkan kepala sehingga telinga yang sakit menghadap ke atas dan teteskan sesuai dosis pada lubang telinga.',
        '6. Untuk anak < 3 tahun, tarik daun telinga ke bawah dan ke belakang.',
        '7. Untuk anak > 3 tahun dan dewasa, tarik daun telinga ke atas dan ke belakang.',
        '8. Tekan lembut anak telinga.',
        '9. Pertahankan posisi kepala 1-2 menit.',
        '10. Pasang kembali tutup botol tetes telinga dengan rapat. Jangan menyeka atau membilas ujung botol tetes.',
    ]),
];

// ============================================================
// DATA INSTANSI (KOP SURAT)
// ============================================================
$nama_instansi = 'RUMAH SAKIT UMUM DAERAH PRINGSEWU';
$alamat_instansi = '';
$kabupaten = 'PRINGSEWU';
$propinsi = 'LAMPUNG';
$kontak = '';
$email_instansi = '';
$logo_src = '';

if ($resInst = mysqli_query($koneksi, "SELECT nama_instansi, alamat_instansi, kabupaten, propinsi, kontak, email, logo FROM setting LIMIT 1")) {
    if ($rInst = mysqli_fetch_assoc($resInst)) {
        if (!empty($rInst['nama_instansi'])) $nama_instansi = $rInst['nama_instansi'];
        $alamat_instansi = (string)($rInst['alamat_instansi'] ?? '');
        $kabupaten = (string)($rInst['kabupaten'] ?? '');
        $propinsi = (string)($rInst['propinsi'] ?? '');
        $kontak = (string)($rInst['kontak'] ?? '');
        $email_instansi = trim((string)($rInst['email'] ?? ''));
        if (!empty($rInst['logo'])) {
            $logo_src = 'data:image/png;base64,' . base64_encode($rInst['logo']);
        }
    }
}

// ============================================================
// DAFTAR APOTEKER (PEGAWAI AKTIF)
// ============================================================
$apotekerList = [];
$defaultApoteker = '';
$sessionUser = isset($_SESSION['username']) ? trim((string)$_SESSION['username']) : '';

$qApt = "SELECT nik, nama, jbtn
         FROM pegawai
         WHERE stts_aktif = 'AKTIF'
           AND (nama LIKE '%Apt%' OR jbtn LIKE '%Apoteker%' OR jbtn LIKE '%Farmasi%')
         ORDER BY nama ASC";
if ($resApt = mysqli_query($koneksi, $qApt)) {
    while ($row = mysqli_fetch_assoc($resApt)) {
        $apotekerList[] = $row;
        if ($sessionUser !== '' && strcasecmp($row['nik'], $sessionUser) === 0) {
            $defaultApoteker = trim($row['nama']);
        }
    }
}

// ============================================================
// MODE 2: TAMPILAN CETAK FORM EDUKASI PASIEN MANDIRI (?no_rawat=...)
// ============================================================
$noRawatParam = isset($_GET['no_rawat']) ? trim($_GET['no_rawat']) : '';
$kodeBrngParam = isset($_GET['kode_brng']) ? trim($_GET['kode_brng']) : '';
$selectedApoteker = isset($_GET['apoteker']) ? trim($_GET['apoteker']) : $defaultApoteker;

if ($noRawatParam !== '') {
    $nrEsc = mysqli_real_escape_string($koneksi, $noRawatParam);

    $qPasien = "SELECT
                    rp.no_rawat,
                    rp.tgl_registrasi,
                    rp.status_lanjut,
                    p.no_rkm_medis,
                    p.nm_pasien,
                    p.tgl_lahir,
                    p.jk,
                    pl.nm_poli,
                    COALESCE(
                        (SELECT GROUP_CONCAT(DISTINCT d2.nm_dokter ORDER BY d2.nm_dokter SEPARATOR ' / ')
                         FROM dpjp_ranap dr
                         INNER JOIN dokter d2 ON dr.kd_dokter = d2.kd_dokter
                         WHERE dr.no_rawat = rp.no_rawat),
                        d1.nm_dokter,
                        '-'
                    ) AS dpjp
                FROM reg_periksa rp
                INNER JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
                LEFT JOIN poliklinik pl ON rp.kd_poli = pl.kd_poli
                LEFT JOIN dokter d1 ON rp.kd_dokter = d1.kd_dokter
                WHERE rp.no_rawat = '{$nrEsc}'
                LIMIT 1";

    $resP = mysqli_query($koneksi, $qPasien);
    $pasien = ($resP && mysqli_num_rows($resP) > 0) ? mysqli_fetch_assoc($resP) : null;

    if (!$pasien) {
        header('Location: form_edukasi_pasien_mandiri.php?err=not_found');
        exit;
    }

    // Ambil obat khusus (6 jenis) milik pasien ini beserta aturan pakai
    $qObatKhusus = "SELECT
                        b.kode_brng,
                        b.nama_brng,
                        b.kdjns,
                        COALESCE(j.nama, b.kdjns) AS nm_jenis,
                        b.kode_sat,
                        SUM(dpo.jml) AS total_jml,
                        MAX(dpo.tgl_perawatan) AS tgl_pemberian,
                        COALESCE(
                            (SELECT ap.aturan
                             FROM aturan_pakai ap
                             WHERE ap.no_rawat = dpo.no_rawat AND ap.kode_brng = b.kode_brng AND ap.aturan <> ''
                             ORDER BY ap.tgl_perawatan DESC, ap.jam DESC
                             LIMIT 1),
                            (SELECT rd.aturan_pakai
                             FROM resep_obat ro
                             INNER JOIN resep_dokter rd ON ro.no_resep = rd.no_resep
                             WHERE ro.no_rawat = dpo.no_rawat AND rd.kode_brng = b.kode_brng AND rd.aturan_pakai <> ''
                             ORDER BY ro.tgl_peresepan DESC, ro.jam_peresepan DESC
                             LIMIT 1),
                            ''
                        ) AS aturan_pakai
                    FROM detail_pemberian_obat dpo
                    INNER JOIN databarang b ON dpo.kode_brng = b.kode_brng
                    LEFT JOIN jenis j ON b.kdjns = j.kdjns
                    WHERE dpo.no_rawat = '{$nrEsc}'
                      AND dpo.jml > 0
                      AND b.kdjns IN ({$SPECIAL_KDJNS_SQL})
                    GROUP BY b.kode_brng, b.nama_brng, b.kdjns, j.nama, b.kode_sat
                    ORDER BY b.kdjns ASC, b.nama_brng ASC";

    $obatList = [];
    if ($resO = mysqli_query($koneksi, $qObatKhusus)) {
        while ($row = mysqli_fetch_assoc($resO)) {
            $obatList[] = $row;
        }
    }

    // Jika ?kode_brng=... dipilih spesifik, filter daftar aktifnya (tapi tetap simpan semua untuk switcher di toolbar)
    $activeObatList = $obatList;
    if ($kodeBrngParam !== '') {
        $filtered = array_values(array_filter($obatList, function ($o) use ($kodeBrngParam) {
            return $o['kode_brng'] === $kodeBrngParam;
        }));
        if (!empty($filtered)) {
            $activeObatList = $filtered;
        }
    }

    // Susun teks default Nama Obat, Aturan Pakai & Cara Penggunaan (otomatis terisi untuk jenis yang memiliki panduan resmi)
    $namaObatLines = [];
    $aturanPakaiLines = [];
    $autoJenisSeen = [];
    $tglEdukasiRaw = '';
    $useNumbering = count($activeObatList) > 1;
    foreach ($activeObatList as $i => $o) {
        $prefix = $useNumbering ? (($i + 1) . '. ') : '';
        $namaObatLines[] = $prefix . trim($o['nama_brng']);
        $aturanTxt = trim((string)$o['aturan_pakai']);
        $aturanPakaiLines[] = $prefix . ($aturanTxt !== '' ? $aturanTxt : '-');
        if (isset($PANDUAN_RESMI[$o['kdjns']]) && !isset($autoJenisSeen[$o['kdjns']])) {
            $autoJenisSeen[$o['kdjns']] = $SPECIAL_JENIS[$o['kdjns']] ?? $o['nm_jenis'];
        }
        if (!empty($o['tgl_pemberian']) && $o['tgl_pemberian'] > $tglEdukasiRaw) {
            $tglEdukasiRaw = $o['tgl_pemberian'];
        }
    }
    if ($tglEdukasiRaw === '') {
        $tglEdukasiRaw = !empty($pasien['tgl_registrasi']) ? $pasien['tgl_registrasi'] : date('Y-m-d');
    }
    $tglEdukasiFmt = date('d-m-Y', strtotime($tglEdukasiRaw));
    $defaultNamaObatText = implode("\n", $namaObatLines);
    $defaultAturanPakaiText = implode("\n", $aturanPakaiLines);

    $caraPakaiBlocks = [];
    foreach ($autoJenisSeen as $kdJ => $nmJ) {
        $body = $PANDUAN_RESMI[$kdJ];
        $caraPakaiBlocks[] = (count($autoJenisSeen) > 1) ? "[{$nmJ}]\n{$body}" : $body;
    }
    $defaultCaraPakaiText = implode("\n\n", $caraPakaiBlocks);

    $tglLahirFmt = (!empty($pasien['tgl_lahir']) && $pasien['tgl_lahir'] !== '0000-00-00')
        ? date('d-m-Y', strtotime($pasien['tgl_lahir']))
        : '-';
    $backUrl = 'form_edukasi_pasien_mandiri.php';
    if (!empty($_GET['back'])) {
        $parsedBack = trim((string)$_GET['back']);
        if (strpos($parsedBack, '?') === 0) {
            $backUrl .= $parsedBack;
        }
    }
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Form Edukasi Pasien Mandiri - <?php echo htmlspecialchars($pasien['nm_pasien']); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm 14mm 12mm 14mm;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 0;
            background: #e2e8f0;
            font-family: Calibri, 'Segoe UI', Arial, sans-serif;
            color: #000;
        }

        /* Toolbar layar (hilang saat cetak) */
        .toolbar {
            position: sticky;
            top: 0;
            z-index: 100;
            background: #0f172a;
            color: #fff;
            padding: 10px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.2);
        }
        .toolbar-group {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .tb-btn {
            border: none;
            border-radius: 6px;
            padding: 7px 13px;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-family: 'Segoe UI', Arial, sans-serif;
        }
        .tb-btn-back { background: #334155; color: #fff; }
        .tb-btn-back:hover { background: #475569; }
        .tb-btn-print { background: #10b981; color: #fff; }
        .tb-btn-print:hover { background: #059669; }
        .tb-btn-opt { background: #0284c7; color: #fff; }
        .tb-btn-opt:hover { background: #0369a1; }
        .tb-btn-clear { background: #64748b; color: #fff; }
        .tb-btn-clear:hover { background: #475569; }
        .tb-input, .tb-select {
            padding: 6px 9px;
            border-radius: 6px;
            border: 1px solid #475569;
            background: #1e293b;
            color: #fff;
            font-size: 12.5px;
            min-width: 190px;
        }
        .tb-hint {
            background: #fef9c3;
            color: #713f12;
            font-size: 12px;
            padding: 6px 18px;
            text-align: center;
            border-bottom: 1px solid #fde047;
        }

        /* Kertas A4 Preview */
        .sheet {
            width: 210mm;
            min-height: 297mm;
            margin: 18px auto 30px;
            background: #fff;
            padding: 12mm 14mm 12mm 14mm;
            box-shadow: 0 8px 28px rgba(0,0,0,0.18);
        }

        /* KOP SURAT */
        .kop-surat {
            display: flex;
            align-items: center;
            gap: 14px;
            padding-bottom: 8px;
            border-bottom: 2.5px solid #000;
            margin-bottom: 2px;
        }
        .kop-double-line {
            border-bottom: 1px solid #000;
            margin-bottom: 14px;
        }
        .kop-logo {
            width: 68px;
            height: 68px;
            object-fit: contain;
            flex-shrink: 0;
        }
        .kop-text {
            flex: 1;
            text-align: center;
            line-height: 1.28;
        }
        .kop-text .kop-pemda {
            font-size: 13pt;
            font-weight: 700;
            letter-spacing: 0.4px;
        }
        .kop-text .kop-rs {
            font-size: 14.5pt;
            font-weight: 700;
            letter-spacing: 0.5px;
        }
        .kop-text .kop-addr {
            font-size: 9.5pt;
            margin-top: 2px;
        }

        /* Judul Form */
        .form-title {
            text-align: center;
            font-size: 12.5pt;
            font-weight: 700;
            letter-spacing: 0.4px;
            margin: 14px 0 14px;
        }

        /* Identitas Pasien */
        .identity-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
            font-size: 11pt;
        }
        .identity-table td {
            padding: 2.5px 4px;
            vertical-align: top;
        }
        .identity-table td.lbl { width: 135px; }
        .identity-table td.sep { width: 14px; text-align: center; }

        /* Tabel Utama Edukasi (persis seperti contoh gambar terbaru) */
        .edu-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            font-size: 10.5pt;
        }
        .edu-table th,
        .edu-table td {
            border: 1px solid #000;
            padding: 5px 6px;
            vertical-align: top;
        }
        .edu-table th {
            text-align: center;
            vertical-align: middle;
            font-weight: 700;
            background: #fff;
        }
        .edu-table th.sub-head {
            font-weight: 400;
            font-size: 10.5pt;
            padding: 6px 5px;
        }
        .edu-area-cell {
            height: 118mm;
            padding: 7px 8px;
        }
        .section-lbl {
            font-size: 10.5pt;
            font-weight: 600;
            margin-bottom: 4px;
        }
        .editable-field {
            width: 100%;
            outline: none;
            white-space: pre-wrap;
            font-size: 10pt;
            line-height: 1.45;
            word-wrap: break-word;
        }
        .editable-field:focus {
            background: #f8fafc;
        }
        .field-nama-obat {
            min-height: 44mm;
            margin-bottom: 6px;
        }
        .field-aturan-pakai {
            min-height: 54mm;
        }
        .field-cara-pakai {
            min-height: 104mm;
        }
        .field-evaluasi {
            min-height: 132mm;
        }

        .respon-label {
            font-size: 10.5pt;
            padding: 5px 6px;
        }
        .respon-opts {
            font-size: 10pt;
            line-height: 1.55;
            padding: 4px 6px;
        }
        .chk-row {
            display: flex;
            align-items: center;
            gap: 5px;
            cursor: pointer;
            user-select: none;
        }
        .chk-box {
            display: inline-block;
            font-family: 'Courier New', Consolas, monospace;
            font-weight: 700;
            font-size: 10pt;
            white-space: pre;
        }

        .paraf-head td {
            font-size: 10pt;
            padding: 4px 5px;
            line-height: 1.25;
        }
        .paraf-box td {
            height: 22mm;
        }

        @media print {
            body { background: #fff; }
            .no-print { display: none !important; }
            .sheet {
                width: auto;
                min-height: auto;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
            .editable-field:focus { background: transparent; }
        }
    </style>
</head>
<body>

<div class="toolbar no-print">
    <div class="toolbar-group">
        <a href="<?php echo htmlspecialchars($backUrl); ?>" class="tb-btn tb-btn-back">
            <i class="fa-solid fa-arrow-left"></i> Daftar Pasien
        </a>
        <span style="font-size:13px;opacity:0.92;">
            <b><?php echo htmlspecialchars($pasien['nm_pasien']); ?></b> (RM: <?php echo htmlspecialchars($pasien['no_rkm_medis']); ?>)
        </span>
    </div>

    <div class="toolbar-group">
        <?php if (count($obatList) > 1): ?>
            <label for="selObatFilter" style="font-size:12px;">Obat:</label>
            <select id="selObatFilter" class="tb-select" onchange="switchObatChoice(this.value)">
                <option value="" <?php echo $kodeBrngParam === '' ? 'selected' : ''; ?>>Semua Obat Khusus (<?php echo count($obatList); ?>)</option>
                <?php foreach ($obatList as $o): ?>
                    <option value="<?php echo htmlspecialchars($o['kode_brng']); ?>" <?php echo $kodeBrngParam === $o['kode_brng'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($o['nama_brng'] . ' [' . $o['nm_jenis'] . ']'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>

        <label for="inpApotekerPrint" style="font-size:12px;">Apoteker:</label>
        <input type="text" id="inpApotekerPrint" class="tb-input" list="aptListPrint"
               placeholder="Pilih / ketik nama Apoteker..."
               value="<?php echo htmlspecialchars($selectedApoteker); ?>"
               oninput="syncApoteker(this.value)">
        <datalist id="aptListPrint">
            <?php foreach ($apotekerList as $a): ?>
                <option value="<?php echo htmlspecialchars(trim($a['nama'])); ?>"></option>
            <?php endforeach; ?>
        </datalist>

        <label for="inpTglEdukasi" style="font-size:12px;">Tgl Edukasi:</label>
        <input type="date" id="inpTglEdukasi" class="tb-input" style="min-width:135px;"
               value="<?php echo htmlspecialchars($tglEdukasiRaw); ?>"
               onchange="syncTglEdukasi(this.value)">

        <button type="button" class="tb-btn tb-btn-opt" onclick="fillPanduanCaraPakai()" title="Isi otomatis panduan cara penggunaan standar sesuai jenis obat">
            <i class="fa-solid fa-wand-magic-sparkles"></i> Isi Panduan Cara Pakai
        </button>
        <button type="button" class="tb-btn tb-btn-clear" onclick="clearCaraPakai()" title="Kosongkan kolom Cara Penggunaan & Evaluasi">
            <i class="fa-solid fa-eraser"></i> Kosongkan Cara Pakai
        </button>
        <button type="button" class="tb-btn tb-btn-print" onclick="window.print()">
            <i class="fa-solid fa-print"></i> Cetak (A4)
        </button>
    </div>
</div>

<div class="tb-hint no-print">
    <i class="fa-solid fa-circle-info"></i>
    <b>Nama Obat</b> &amp; <b>Aturan Pakai</b> sudah terisi otomatis. Anda dapat mengedit teks langsung di kotak, klik <b>Isi Panduan Cara Pakai</b> bila ingin mencetak panduan otomatis, atau klik <code>[   ]</code> untuk mencentang sebelum cetak.
</div>

<div class="sheet">
    <!-- KOP SURAT -->
    <div class="kop-surat">
        <?php if ($logo_src !== ''): ?>
            <img src="<?php echo $logo_src; ?>" alt="Logo" class="kop-logo">
        <?php endif; ?>
        <div class="kop-text">
            <div class="kop-pemda">PEMERINTAH KABUPATEN <?php echo htmlspecialchars(strtoupper($kabupaten)); ?></div>
            <div class="kop-rs"><?php echo htmlspecialchars(strtoupper($nama_instansi)); ?></div>
            <div class="kop-addr">
                <?php echo htmlspecialchars($alamat_instansi); ?>, <?php echo htmlspecialchars($kabupaten); ?>, <?php echo htmlspecialchars($propinsi); ?><br>
                Telp. <?php echo htmlspecialchars($kontak); ?> | Email: <?php echo htmlspecialchars($email_instansi); ?>
            </div>
        </div>
    </div>
    <div class="kop-double-line"></div>

    <!-- JUDUL -->
    <div class="form-title">FORM EDUKASI PASIEN MANDIRI</div>

    <!-- IDENTITAS PASIEN -->
    <table class="identity-table">
        <tr>
            <td class="lbl">Nama Pasien</td>
            <td class="sep">:</td>
            <td><?php echo htmlspecialchars($pasien['nm_pasien']); ?></td>
        </tr>
        <tr>
            <td class="lbl">Nomor RM</td>
            <td class="sep">:</td>
            <td><?php echo htmlspecialchars($pasien['no_rkm_medis']); ?></td>
        </tr>
        <tr>
            <td class="lbl">Tanggal Lahir</td>
            <td class="sep">:</td>
            <td><?php echo htmlspecialchars($tglLahirFmt); ?></td>
        </tr>
        <tr>
            <td class="lbl">DPJP</td>
            <td class="sep">:</td>
            <td><?php echo htmlspecialchars($pasien['dpjp']); ?></td>
        </tr>
        <tr>
            <td class="lbl">Apoteker</td>
            <td class="sep">:</td>
            <td id="cellApoteker"><?php echo htmlspecialchars($selectedApoteker); ?></td>
        </tr>
        <tr>
            <td class="lbl">Tanggal Edukasi</td>
            <td class="sep">:</td>
            <td id="cellTglEdukasi"><?php echo htmlspecialchars($tglEdukasiFmt); ?></td>
        </tr>
    </table>

    <!-- TABEL EDUKASI (persis contoh gambar terbaru) -->
    <table class="edu-table">
        <colgroup>
            <col style="width:13%;">
            <col style="width:20.33%;">
            <col style="width:13%;">
            <col style="width:20.33%;">
            <col style="width:16.67%;">
            <col style="width:16.67%;">
        </colgroup>
        <thead>
            <tr>
                <th colspan="6">EDUKASI</th>
            </tr>
            <tr>
                <th colspan="2" class="sub-head">PEMBERIAN OBAT</th>
                <th colspan="2" class="sub-head">PENGGUNAAN OBAT MANDIRI</th>
                <th colspan="2" class="sub-head">EVALUASI PENGGUNAAN OBAT MANDIRI</th>
            </tr>
        </thead>
        <tbody>
            <!-- Area Isi Edukasi -->
            <tr>
                <td colspan="2" class="edu-area-cell">
                    <div class="section-lbl">Nama Obat :</div>
                    <div id="fieldNamaObat" class="editable-field field-nama-obat" contenteditable="true"><?php echo htmlspecialchars($defaultNamaObatText); ?></div>
                    <div class="section-lbl">Aturan Pakai :</div>
                    <div id="fieldAturanPakai" class="editable-field field-aturan-pakai" contenteditable="true"><?php echo htmlspecialchars($defaultAturanPakaiText); ?></div>
                </td>
                <td colspan="2" class="edu-area-cell">
                    <div class="section-lbl">Cara Penggunaan :</div>
                    <div id="fieldCaraPakai" class="editable-field field-cara-pakai" contenteditable="true"><?php echo htmlspecialchars($defaultCaraPakaiText); ?></div>
                </td>
                <td colspan="2" rowspan="2" class="edu-area-cell">
                    <div id="fieldEvaluasi" class="editable-field field-evaluasi" contenteditable="true"></div>
                </td>
            </tr>

            <!-- Baris Respon -->
            <tr>
                <td class="respon-label">Respon</td>
                <td class="respon-opts">
                    <div class="chk-row" onclick="toggleCheck(this)"><span class="chk-box">[   ]</span><span>Paham</span></div>
                    <div class="chk-row" onclick="toggleCheck(this)"><span class="chk-box">[   ]</span><span>Kurang Paham</span></div>
                    <div class="chk-row" onclick="toggleCheck(this)"><span class="chk-box">[   ]</span><span>Hal Baru</span></div>
                </td>
                <td class="respon-label">Respon</td>
                <td class="respon-opts">
                    <div class="chk-row" onclick="toggleCheck(this)"><span class="chk-box">[   ]</span><span>Paham</span></div>
                    <div class="chk-row" onclick="toggleCheck(this)"><span class="chk-box">[   ]</span><span>Kurang Paham</span></div>
                    <div class="chk-row" onclick="toggleCheck(this)"><span class="chk-box">[   ]</span><span>Hal Baru</span></div>
                </td>
            </tr>

            <!-- Label Paraf -->
            <tr class="paraf-head">
                <td>Paraf<br>Apoteker</td>
                <td>Paraf Pasien</td>
                <td>Paraf<br>Apoteker</td>
                <td>Paraf Pasien</td>
                <td>Paraf Apoteker</td>
                <td>Paraf Pasien</td>
            </tr>

            <!-- Kotak Paraf Kosong -->
            <tr class="paraf-box">
                <td></td>
                <td></td>
                <td></td>
                <td></td>
                <td></td>
                <td></td>
            </tr>
        </tbody>
    </table>
</div>

<script>
const ALL_OBAT = <?php echo json_encode($obatList, JSON_UNESCAPED_UNICODE); ?>;
let currentObatList = <?php echo json_encode($activeObatList, JSON_UNESCAPED_UNICODE); ?>;

const PANDUAN_RESMI = <?php echo json_encode($PANDUAN_RESMI, JSON_UNESCAPED_UNICODE); ?>;
const SPECIAL_JENIS_LABELS = <?php echo json_encode($SPECIAL_JENIS, JSON_UNESCAPED_UNICODE); ?>;

const PANDUAN_JENIS = Object.assign({}, PANDUAN_RESMI);

function syncApoteker(val) {
    document.getElementById('cellApoteker').textContent = val;
}

function fmtIsoDate(iso) {
    if (!iso || !/^\d{4}-\d{2}-\d{2}$/.test(iso)) return '-';
    const p = iso.split('-');
    return p[2] + '-' + p[1] + '-' + p[0];
}

function syncTglEdukasi(val) {
    document.getElementById('cellTglEdukasi').textContent = fmtIsoDate(val);
}

function toggleCheck(rowEl) {
    const box = rowEl.querySelector('.chk-box');
    if (!box) return;
    box.textContent = box.textContent.includes('✓') ? '[   ]' : '[ ✓ ]';
}

function switchObatChoice(kodeBrng) {
    if (!kodeBrng) {
        currentObatList = ALL_OBAT.slice();
    } else {
        const match = ALL_OBAT.filter(o => o.kode_brng === kodeBrng);
        currentObatList = match.length ? match : ALL_OBAT.slice();
    }
    const useNum = currentObatList.length > 1;
    const namaLines = currentObatList.map((o, idx) => (useNum ? (idx + 1) + '. ' : '') + o.nama_brng.trim());
    const aturanLines = currentObatList.map((o, idx) => (useNum ? (idx + 1) + '. ' : '') + ((o.aturan_pakai || '').trim() || '-'));
    document.getElementById('fieldNamaObat').textContent = namaLines.join('\n');
    document.getElementById('fieldAturanPakai').textContent = aturanLines.join('\n');

    // Auto-isi panduan resmi untuk semua jenis yang punya panduan resmi (Insulin, Salep Mata, Semprot Hidung, Inhaler, Suppositoria)
    const autoJenis = [];
    currentObatList.forEach(o => {
        if (o.kdjns && PANDUAN_RESMI[o.kdjns] && !autoJenis.some(x => x.kdjns === o.kdjns)) {
            autoJenis.push({ kdjns: o.kdjns, nama: SPECIAL_JENIS_LABELS[o.kdjns] || o.nm_jenis || o.kdjns });
        }
    });
    const autoBlocks = autoJenis.map(j => autoJenis.length > 1 ? `[${j.nama}]\n${PANDUAN_RESMI[j.kdjns]}` : PANDUAN_RESMI[j.kdjns]);
    document.getElementById('fieldCaraPakai').textContent = autoBlocks.join('\n\n');

    let maxTgl = '';
    currentObatList.forEach(o => {
        if (o.tgl_pemberian && o.tgl_pemberian > maxTgl) maxTgl = o.tgl_pemberian;
    });
    if (maxTgl) {
        document.getElementById('inpTglEdukasi').value = maxTgl;
        syncTglEdukasi(maxTgl);
    }
}

function fillPanduanCaraPakai() {
    const uniqueJenis = [];
    currentObatList.forEach(o => {
        if (o.kdjns && !uniqueJenis.some(x => x.kdjns === o.kdjns)) {
            uniqueJenis.push({ kdjns: o.kdjns, nama: o.nm_jenis || o.kdjns });
        }
    });
    if (uniqueJenis.length === 0) return;

    const blocks = uniqueJenis.map(j => {
        const body = PANDUAN_JENIS[j.kdjns] || '';
        return uniqueJenis.length > 1 ? `[${j.nama}]\n${body}` : body;
    }).filter(Boolean);

    document.getElementById('fieldCaraPakai').textContent = blocks.join('\n\n');
}

function clearCaraPakai() {
    document.getElementById('fieldCaraPakai').textContent = '';
    document.getElementById('fieldEvaluasi').textContent = '';
    document.querySelectorAll('.chk-box').forEach(b => b.textContent = '[   ]');
}
</script>
</body>
</html>
<?php
    exit;
}

// ============================================================
// MODE 1: TAMPILAN AWAL — DAFTAR PASIEN KHUSUS 6 JENIS OBAT MANDIRI
// ============================================================
$mode = isset($_GET['mode']) ? $_GET['mode'] : 'semua_tgl';
if (!in_array($mode, ['semua_tgl', 'ralan_tgl', 'ranap_tgl', 'ranap_aktif'], true)) {
    $mode = 'semua_tgl';
}
$tglDari = (isset($_GET['tgl_dari']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['tgl_dari']))
    ? $_GET['tgl_dari'] : date('Y-m-d');
$tglSampai = (isset($_GET['tgl_sampai']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['tgl_sampai']))
    ? $_GET['tgl_sampai'] : date('Y-m-d');
$filterJenis = (isset($_GET['kdjns']) && isset($SPECIAL_JENIS[$_GET['kdjns']]))
    ? $_GET['kdjns'] : '';
$qSearch = isset($_GET['q']) ? trim($_GET['q']) : '';
$apotekerFilter = isset($_GET['apoteker']) ? trim($_GET['apoteker']) : $defaultApoteker;

$qEsc = mysqli_real_escape_string($koneksi, $qSearch);
$dEsc = mysqli_real_escape_string($koneksi, $tglDari);
$sEsc = mysqli_real_escape_string($koneksi, $tglSampai);
$jenisCond = $filterJenis !== ''
    ? "b.kdjns = '" . mysqli_real_escape_string($koneksi, $filterJenis) . "'"
    : "b.kdjns IN ({$SPECIAL_KDJNS_SQL})";

$where = [
    "dpo.jml > 0",
    "rp.stts <> 'Batal'",
    $jenisCond,
];

$joinExtra = '';
if ($mode === 'ranap_aktif') {
    $joinExtra = "INNER JOIN kamar_inap ki ON ki.no_rawat = rp.no_rawat AND ki.stts_pulang = '-'
                  LEFT JOIN kamar km ON ki.kd_kamar = km.kd_kamar
                  LEFT JOIN bangsal bs ON km.kd_bangsal = bs.kd_bangsal";
    $lokasiExpr = "COALESCE(CONCAT(bs.nm_bangsal, ' (', ki.kd_kamar, ')'), pl.nm_poli, '-')";
} else {
    $where[] = "dpo.tgl_perawatan BETWEEN '{$dEsc}' AND '{$sEsc}'";
    if ($mode === 'ralan_tgl') {
        $where[] = "rp.status_lanjut = 'Ralan'";
    } elseif ($mode === 'ranap_tgl') {
        $where[] = "rp.status_lanjut = 'Ranap'";
    }
    $lokasiExpr = "CASE
        WHEN rp.status_lanjut = 'Ranap' THEN COALESCE(
            (SELECT CONCAT(bs2.nm_bangsal, ' (', ki2.kd_kamar, ')')
             FROM kamar_inap ki2
             INNER JOIN kamar km2 ON ki2.kd_kamar = km2.kd_kamar
             INNER JOIN bangsal bs2 ON km2.kd_bangsal = bs2.kd_bangsal
             WHERE ki2.no_rawat = rp.no_rawat
             ORDER BY (ki2.stts_pulang = '-') DESC, ki2.tgl_masuk DESC, ki2.jam_masuk DESC
             LIMIT 1),
            pl.nm_poli,
            '-'
        )
        ELSE COALESCE(pl.nm_poli, '-')
    END";
}

if ($qSearch !== '') {
    $where[] = "(p.nm_pasien LIKE '%{$qEsc}%' OR p.no_rkm_medis LIKE '%{$qEsc}%' OR rp.no_rawat LIKE '%{$qEsc}%' OR b.nama_brng LIKE '%{$qEsc}%')";
}

$sql = "SELECT
            rp.no_rawat,
            MAX(dpo.tgl_perawatan) AS tgl_obat,
            rp.status_lanjut,
            p.no_rkm_medis,
            p.nm_pasien,
            p.tgl_lahir,
            {$lokasiExpr} AS lokasi,
            COALESCE(
                (SELECT GROUP_CONCAT(DISTINCT d2.nm_dokter ORDER BY d2.nm_dokter SEPARATOR ' / ')
                 FROM dpjp_ranap dr
                 INNER JOIN dokter d2 ON dr.kd_dokter = d2.kd_dokter
                 WHERE dr.no_rawat = rp.no_rawat),
                d1.nm_dokter,
                '-'
            ) AS dpjp,
            b.kode_brng,
            b.nama_brng,
            b.kdjns,
            COALESCE(j.nama, b.kdjns) AS nm_jenis,
            COALESCE(
                (SELECT ap.aturan
                 FROM aturan_pakai ap
                 WHERE ap.no_rawat = rp.no_rawat AND ap.kode_brng = b.kode_brng AND ap.aturan <> ''
                 ORDER BY ap.tgl_perawatan DESC, ap.jam DESC
                 LIMIT 1),
                (SELECT rd.aturan_pakai
                 FROM resep_obat ro
                 INNER JOIN resep_dokter rd ON ro.no_resep = rd.no_resep
                 WHERE ro.no_rawat = rp.no_rawat AND rd.kode_brng = b.kode_brng AND rd.aturan_pakai <> ''
                 ORDER BY ro.tgl_peresepan DESC, ro.jam_peresepan DESC
                 LIMIT 1),
                '-'
            ) AS aturan_pakai
        FROM detail_pemberian_obat dpo
        INNER JOIN databarang b ON dpo.kode_brng = b.kode_brng
        LEFT JOIN jenis j ON b.kdjns = j.kdjns
        INNER JOIN reg_periksa rp ON dpo.no_rawat = rp.no_rawat
        INNER JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
        LEFT JOIN poliklinik pl ON rp.kd_poli = pl.kd_poli
        LEFT JOIN dokter d1 ON rp.kd_dokter = d1.kd_dokter
        {$joinExtra}
        WHERE " . implode(' AND ', $where) . "
        GROUP BY rp.no_rawat, b.kode_brng
        ORDER BY tgl_obat DESC, rp.no_rawat DESC, b.nama_brng ASC
        LIMIT 5000";

// Kelompokkan per pasien (no_rawat) agar 1 pasien dengan 2 obat khusus mudah dilihat & dicetak
$groupedPatients = [];
$isTruncated = false;
if ($resList = mysqli_query($koneksi, $sql)) {
    if (mysqli_num_rows($resList) >= 5000) {
        $isTruncated = true;
    }
    while ($row = mysqli_fetch_assoc($resList)) {
        $nr = $row['no_rawat'];
        if (!isset($groupedPatients[$nr])) {
            $groupedPatients[$nr] = [
                'no_rawat' => $nr,
                'tgl_obat' => $row['tgl_obat'],
                'status_lanjut' => $row['status_lanjut'],
                'no_rkm_medis' => $row['no_rkm_medis'],
                'nm_pasien' => $row['nm_pasien'],
                'tgl_lahir' => $row['tgl_lahir'],
                'lokasi' => $row['lokasi'],
                'dpjp' => $row['dpjp'],
                'obats' => [],
            ];
        }
        $groupedPatients[$nr]['obats'][] = [
            'kode_brng' => $row['kode_brng'],
            'nama_brng' => $row['nama_brng'],
            'kdjns' => $row['kdjns'],
            'nm_jenis' => $row['nm_jenis'],
            'aturan_pakai' => $row['aturan_pakai'],
        ];
    }
}
$patients = array_values($groupedPatients);

$currentQueryStr = '?' . http_build_query([
    'mode' => $mode,
    'tgl_dari' => $tglDari,
    'tgl_sampai' => $tglSampai,
    'kdjns' => $filterJenis,
    'q' => $qSearch,
    'apoteker' => $apotekerFilter,
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cetak Form Edukasi Pasien Mandiri - <?php echo htmlspecialchars($nama_instansi); ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #059669;
            --primary-dark: #065f46;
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
        }
        .btn-nav:hover { background: #f8fafc; }

        .header-card {
            background: linear-gradient(135deg, #065f46 0%, #0d9488 100%);
            color: #fff; border-radius: 14px; padding: 20px 24px;
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 14px; margin-bottom: 16px;
            box-shadow: 0 6px 18px rgba(6,95,70,0.18);
        }
        .header-left { display: flex; align-items: center; gap: 14px; }
        .header-logo { width: 46px; height: 46px; border-radius: 10px; background: #fff; padding: 4px; object-fit: contain; }
        .header-card h1 { font-size: 20px; font-weight: 700; }
        .header-card p { font-size: 12.5px; opacity: 0.92; margin-top: 2px; }

        .info-strip {
            background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46;
            border-radius: 10px; padding: 10px 14px; margin-bottom: 16px;
            font-size: 12.5px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;
        }
        .chip-jenis {
            display: inline-block; padding: 2px 8px; border-radius: 999px;
            background: #fff; border: 1px solid #6ee7b7; color: #065f46;
            font-size: 11px; font-weight: 600;
        }

        .card {
            background: var(--surface); border-radius: 12px; border: 1px solid var(--border);
            padding: 18px 20px; margin-bottom: 16px; box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        }
        .mode-tabs {
            display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 14px;
        }
        .mode-tab {
            padding: 8px 14px; border-radius: 8px; font-size: 12.5px; font-weight: 600;
            text-decoration: none; border: 1px solid var(--border); background: #f8fafc; color: #334155;
        }
        .mode-tab.active {
            background: var(--primary); color: #fff; border-color: var(--primary);
        }

        .filter-grid {
            display: grid; grid-template-columns: repeat(6, 1fr); gap: 10px; align-items: end;
        }
        .form-group { display: flex; flex-direction: column; gap: 4px; }
        .form-group label { font-size: 11.5px; font-weight: 600; color: #334155; }
        .form-control {
            padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px;
            font-size: 12.5px; font-family: inherit; width: 100%; background: #fff;
        }
        .btn {
            border: none; border-radius: 8px; padding: 9px 14px; font-size: 12.5px;
            font-weight: 600; font-family: inherit; cursor: pointer;
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            text-decoration: none;
        }
        .btn-primary { background: var(--primary); color: #fff; }
        .btn-primary:hover { background: var(--primary-dark); }
        .btn-print { background: #0284c7; color: #fff; padding: 6px 11px; font-size: 12px; }
        .btn-print:hover { background: #0369a1; }
        .btn-print-sm { background: #f1f5f9; color: #0369a1; border: 1px solid #bae6fd; padding: 2px 7px; font-size: 11px; border-radius: 6px; }
        .btn-print-sm:hover { background: #e0f2fe; }

        .table-wrap { overflow-x: auto; border: 1px solid var(--border); border-radius: 8px; }
        table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        th, td { padding: 9px 10px; border-bottom: 1px solid #f1f5f9; text-align: left; vertical-align: top; }
        thead th {
            background: #f8fafc; color: #334155; font-weight: 700;
            border-bottom: 2px solid var(--border); font-size: 11.5px; text-transform: uppercase;
        }
        tbody tr:hover td { background: #f8fafc; }

        .badge {
            display: inline-block; padding: 2px 7px; border-radius: 999px;
            font-size: 10.5px; font-weight: 600; white-space: nowrap;
        }
        .b-ralan { background: #e0f2fe; color: #075985; }
        .b-ranap { background: #dcfce7; color: #166534; }
        .b-J041 { background: #fee2e2; color: #991b1b; }
        .b-J019 { background: #dbeafe; color: #1e40af; }
        .b-J037 { background: #e0e7ff; color: #3730a3; }
        .b-J043 { background: #fef3c7; color: #92400e; }
        .b-J024 { background: #f3e8ff; color: #6b21a8; }
        .b-J044 { background: #ccfbf1; color: #115e59; }
        .b-J042 { background: #fce7f3; color: #9d174d; }
        .b-J021 { background: #ffedd5; color: #9a3412; }

        .obat-item {
            padding: 4px 0;
            border-bottom: 1px dashed #e2e8f0;
        }
        .obat-item:last-child { border-bottom: none; padding-bottom: 0; }
        .obat-item:first-child { padding-top: 0; }
        .aturan-txt { font-size: 11.5px; color: #475569; margin-top: 2px; }

        .empty-state { text-align: center; padding: 30px; color: #94a3b8; }
        .alert-err {
            background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b;
            padding: 10px 14px; border-radius: 8px; margin-bottom: 14px; font-size: 13px;
        }

        @media (max-width: 1100px) { .filter-grid { grid-template-columns: repeat(3, 1fr); } }
        @media (max-width: 640px) { .filter-grid { grid-template-columns: 1fr; } }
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
                <h1><i class="fa-solid fa-file-signature"></i> Form Edukasi Pasien Mandiri</h1>
                <p><?php echo htmlspecialchars($nama_instansi); ?> — Khusus pasien dengan pemberian obat sediaan khusus (otomatis menampilkan Nama Obat &amp; Aturan Pakai)</p>
            </div>
        </div>
        <div style="font-size:13px;font-weight:600;background:rgba(255,255,255,0.16);padding:7px 14px;border-radius:999px;">
            <i class="fa-solid fa-users"></i> <?php echo count($patients); ?> Pasien
        </div>
    </div>

    <div class="info-strip">
        <i class="fa-solid fa-filter"></i>
        <b>Cakupan Obat Khusus:</b>
        <?php foreach ($SPECIAL_JENIS as $kd => $nm): ?>
            <span class="chip-jenis"><?php echo htmlspecialchars($nm); ?></span>
        <?php endforeach; ?>
    </div>

    <?php if (isset($_GET['err']) && $_GET['err'] === 'not_found'): ?>
        <div class="alert-err">Data pasien dengan nomor rawat tersebut tidak ditemukan.</div>
    <?php endif; ?>
    <?php if ($isTruncated): ?>
        <div class="alert-err" style="background:#fef3c7;border-color:#fcd34d;color:#92400e;">
            <i class="fa-solid fa-triangle-exclamation"></i> Data melebihi batas tampilan 5.000 baris obat. Persempit rentang tanggal agar seluruh data pada periode tersebut tampil lengkap.
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="mode-tabs">
            <a href="?mode=semua_tgl&tgl_dari=<?php echo urlencode($tglDari); ?>&tgl_sampai=<?php echo urlencode($tglSampai); ?>&kdjns=<?php echo urlencode($filterJenis); ?>&apoteker=<?php echo urlencode($apotekerFilter); ?>" class="mode-tab <?php echo $mode === 'semua_tgl' ? 'active' : ''; ?>">
                <i class="fa-solid fa-layer-group"></i> Semua (Ralan &amp; Ranap)
            </a>
            <a href="?mode=ralan_tgl&tgl_dari=<?php echo urlencode($tglDari); ?>&tgl_sampai=<?php echo urlencode($tglSampai); ?>&kdjns=<?php echo urlencode($filterJenis); ?>&apoteker=<?php echo urlencode($apotekerFilter); ?>" class="mode-tab <?php echo $mode === 'ralan_tgl' ? 'active' : ''; ?>">
                <i class="fa-solid fa-stethoscope"></i> Rawat Jalan
            </a>
            <a href="?mode=ranap_tgl&tgl_dari=<?php echo urlencode($tglDari); ?>&tgl_sampai=<?php echo urlencode($tglSampai); ?>&kdjns=<?php echo urlencode($filterJenis); ?>&apoteker=<?php echo urlencode($apotekerFilter); ?>" class="mode-tab <?php echo $mode === 'ranap_tgl' ? 'active' : ''; ?>">
                <i class="fa-solid fa-hospital"></i> Rawat Inap (Per Tanggal)
            </a>
            <a href="?mode=ranap_aktif&kdjns=<?php echo urlencode($filterJenis); ?>&apoteker=<?php echo urlencode($apotekerFilter); ?>" class="mode-tab <?php echo $mode === 'ranap_aktif' ? 'active' : ''; ?>">
                <i class="fa-solid fa-bed-pulse"></i> Rawat Inap Aktif (Dirawat)
            </a>
        </div>

        <form method="get" class="filter-grid">
            <input type="hidden" name="mode" value="<?php echo htmlspecialchars($mode); ?>">

            <?php if ($mode !== 'ranap_aktif'): ?>
                <div class="form-group">
                    <label for="tgl_dari">Dari Tanggal Obat</label>
                    <input type="date" id="tgl_dari" name="tgl_dari" class="form-control" value="<?php echo htmlspecialchars($tglDari); ?>">
                </div>
                <div class="form-group">
                    <label for="tgl_sampai">Sampai Tanggal</label>
                    <input type="date" id="tgl_sampai" name="tgl_sampai" class="form-control" value="<?php echo htmlspecialchars($tglSampai); ?>">
                </div>
            <?php endif; ?>

            <div class="form-group">
                <label for="kdjns">Jenis Obat Khusus</label>
                <select id="kdjns" name="kdjns" class="form-control">
                    <option value="">-- Semua (<?php echo count($SPECIAL_JENIS); ?> Jenis Khusus) --</option>
                    <?php foreach ($SPECIAL_JENIS as $kd => $nm): ?>
                        <option value="<?php echo htmlspecialchars($kd); ?>" <?php echo $filterJenis === $kd ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($nm . ' (' . $kd . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="q">Cari Pasien / Obat</label>
                <input type="text" id="q" name="q" class="form-control" placeholder="Nama, No. RM, No. Rawat, Obat..." value="<?php echo htmlspecialchars($qSearch); ?>">
            </div>

            <div class="form-group">
                <label for="apoteker">Apoteker (untuk cetak)</label>
                <input type="text" id="apoteker" name="apoteker" class="form-control" list="aptListMain"
                       placeholder="Pilih / ketik nama Apoteker..."
                       value="<?php echo htmlspecialchars($apotekerFilter); ?>"
                       oninput="updatePrintLinks()">
                <datalist id="aptListMain">
                    <?php foreach ($apotekerList as $a): ?>
                        <option value="<?php echo htmlspecialchars(trim($a['nama'])); ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="form-group">
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Tampilkan</button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:38px;">No</th>
                        <th>Pasien &amp; No. Rawat</th>
                        <th>Ruangan / Poli &amp; DPJP</th>
                        <th>Obat Khusus &amp; Aturan Pakai</th>
                        <th style="width:125px;text-align:center;">Cetak Form</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($patients)): ?>
                        <tr><td colspan="5" class="empty-state">Tidak ada pasien yang menerima obat khusus (<?php echo htmlspecialchars(implode(', ', $SPECIAL_JENIS)); ?>) pada filter ini.</td></tr>
                    <?php else: ?>
                        <?php foreach ($patients as $idx => $p): ?>
                            <?php
                                $tglLhr = (!empty($p['tgl_lahir']) && $p['tgl_lahir'] !== '0000-00-00')
                                    ? date('d-m-Y', strtotime($p['tgl_lahir'])) : '-';
                                $printAllUrl = 'form_edukasi_pasien_mandiri.php?' . http_build_query([
                                    'no_rawat' => $p['no_rawat'],
                                    'apoteker' => $apotekerFilter,
                                    'back' => $currentQueryStr,
                                ]);
                                $statusCls = $p['status_lanjut'] === 'Ranap' ? 'b-ranap' : 'b-ralan';
                            ?>
                            <tr>
                                <td><?php echo $idx + 1; ?></td>
                                <td>
                                    <div style="font-weight:700;color:#0f172a;"><?php echo htmlspecialchars($p['nm_pasien']); ?></div>
                                    <div style="font-size:11.5px;color:#475569;">
                                        RM: <b><?php echo htmlspecialchars($p['no_rkm_medis']); ?></b> &bull; Lahir: <?php echo htmlspecialchars($tglLhr); ?>
                                    </div>
                                    <div style="font-size:11px;color:#64748b;margin-top:2px;">
                                        <code><?php echo htmlspecialchars($p['no_rawat']); ?></code>
                                        <span class="badge <?php echo $statusCls; ?>"><?php echo htmlspecialchars($p['status_lanjut']); ?></span>
                                    </div>
                                </td>
                                <td>
                                    <div style="font-weight:600;color:#334155;"><?php echo htmlspecialchars($p['lokasi']); ?></div>
                                    <div style="font-size:11.5px;color:#64748b;margin-top:2px;">DPJP: <?php echo htmlspecialchars($p['dpjp']); ?></div>
                                    <div style="font-size:11px;color:#94a3b8;">Tgl Obat: <?php echo htmlspecialchars($p['tgl_obat']); ?></div>
                                </td>
                                <td>
                                    <?php foreach ($p['obats'] as $o): ?>
                                        <?php
                                            $printOneUrl = 'form_edukasi_pasien_mandiri.php?' . http_build_query([
                                                'no_rawat' => $p['no_rawat'],
                                                'kode_brng' => $o['kode_brng'],
                                                'apoteker' => $apotekerFilter,
                                                'back' => $currentQueryStr,
                                            ]);
                                        ?>
                                        <div class="obat-item">
                                            <span class="badge b-<?php echo htmlspecialchars($o['kdjns']); ?>"><?php echo htmlspecialchars($o['nm_jenis']); ?></span>
                                            <b><?php echo htmlspecialchars($o['nama_brng']); ?></b>
                                            <?php if (count($p['obats']) > 1): ?>
                                                <a href="<?php echo htmlspecialchars($printOneUrl); ?>"
                                                   class="btn btn-print-sm js-print-link"
                                                   data-norawat="<?php echo htmlspecialchars($p['no_rawat']); ?>"
                                                   data-kodebrng="<?php echo htmlspecialchars($o['kode_brng']); ?>"
                                                   title="Cetak khusus obat ini saja">
                                                    <i class="fa-solid fa-print"></i> 1 obat
                                                </a>
                                            <?php endif; ?>
                                            <div class="aturan-txt">
                                                Aturan Pakai: <b><?php echo htmlspecialchars($o['aturan_pakai']); ?></b>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </td>
                                <td style="text-align:center;vertical-align:middle;">
                                    <a href="<?php echo htmlspecialchars($printAllUrl); ?>"
                                       class="btn btn-print js-print-link"
                                       data-norawat="<?php echo htmlspecialchars($p['no_rawat']); ?>"
                                       data-kodebrng="">
                                        <i class="fa-solid fa-print"></i> Cetak<?php echo count($p['obats']) > 1 ? ' Semua' : ''; ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
const BACK_QUERY = <?php echo json_encode($currentQueryStr, JSON_UNESCAPED_UNICODE); ?>;
function updatePrintLinks() {
    const apt = document.getElementById('apoteker').value.trim();
    document.querySelectorAll('.js-print-link').forEach(a => {
        const nr = a.getAttribute('data-norawat');
        const kb = a.getAttribute('data-kodebrng') || '';
        const qObj = { no_rawat: nr, apoteker: apt, back: BACK_QUERY };
        if (kb) qObj.kode_brng = kb;
        a.href = 'form_edukasi_pasien_mandiri.php?' + new URLSearchParams(qObj).toString();
    });
}
</script>
</body>
</html>
