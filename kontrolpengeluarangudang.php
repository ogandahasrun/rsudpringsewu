<?php
include 'koneksi.php';

// Helper untuk mengambil data query ke array
function fetchRows($koneksi, $sql) {
    $rows = [];
    $res = mysqli_query($koneksi, $sql);
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }
    return $rows;
}

// 1. Pemberian Obat
$q1 = "SELECT detail_pemberian_obat.tgl_perawatan, reg_periksa.no_rawat, pasien.no_rkm_medis, pasien.nm_pasien, databarang.kode_brng, databarang.nama_brng, detail_pemberian_obat.jml, databarang.kode_sat FROM detail_pemberian_obat INNER JOIN reg_periksa ON detail_pemberian_obat.no_rawat = reg_periksa.no_rawat INNER JOIN pasien ON reg_periksa.no_rkm_medis = pasien.no_rkm_medis INNER JOIN databarang ON detail_pemberian_obat.kode_brng = databarang.kode_brng WHERE detail_pemberian_obat.kd_bangsal = 'GO' AND detail_pemberian_obat.tgl_perawatan > '2024-12-31' ORDER BY detail_pemberian_obat.tgl_perawatan DESC LIMIT 500";
$data1 = fetchRows($koneksi, $q1);

// 2. Resep Pulang
$q2 = "SELECT resep_pulang.tanggal, reg_periksa.no_rawat, pasien.no_rkm_medis, pasien.nm_pasien, databarang.kode_brng, databarang.nama_brng, resep_pulang.jml_barang, databarang.kode_sat FROM resep_pulang INNER JOIN reg_periksa ON resep_pulang.no_rawat = reg_periksa.no_rawat INNER JOIN pasien ON reg_periksa.no_rkm_medis = pasien.no_rkm_medis INNER JOIN databarang ON resep_pulang.kode_brng = databarang.kode_brng WHERE resep_pulang.kd_bangsal = 'GO' ORDER BY resep_pulang.tanggal DESC LIMIT 500";
$data2 = fetchRows($koneksi, $q2);

// 3. Penjualan Bebas
$q3 = "SELECT penjualan.tgl_jual, pasien.no_rkm_medis, pasien.nm_pasien, databarang.kode_brng, databarang.nama_brng, detailjual.jumlah, databarang.kode_sat FROM penjualan INNER JOIN detailjual ON detailjual.nota_jual = penjualan.nota_jual INNER JOIN pasien ON penjualan.no_rkm_medis = pasien.no_rkm_medis INNER JOIN databarang ON detailjual.kode_brng = databarang.kode_brng WHERE penjualan.kd_bangsal = 'GO' AND penjualan.tgl_jual > '2024-12-31' ORDER BY penjualan.tgl_jual DESC LIMIT 500";
$data3 = fetchRows($koneksi, $q3);

// 4. Pengeluaran Piutang
$q4 = "SELECT piutang.tgl_piutang, piutang.nota_piutang, piutang.no_rkm_medis, COALESCE(NULLIF(pasien.nm_pasien, ''), piutang.nm_pasien) AS nm_pasien, databarang.kode_brng, databarang.nama_brng, detailpiutang.jumlah, databarang.kode_sat FROM piutang INNER JOIN detailpiutang ON detailpiutang.nota_piutang = piutang.nota_piutang LEFT JOIN pasien ON piutang.no_rkm_medis = pasien.no_rkm_medis INNER JOIN databarang ON detailpiutang.kode_brng = databarang.kode_brng WHERE piutang.kd_bangsal = 'GO' AND piutang.tgl_piutang > '2024-12-31' ORDER BY piutang.tgl_piutang DESC LIMIT 500";
$data4 = fetchRows($koneksi, $q4);

$count1 = count($data1);
$count2 = count($data2);
$count3 = count($data3);
$count4 = count($data4);
$total_temuan = $count1 + $count2 + $count3 + $count4;

$page_title = $total_temuan > 0
    ? "⚠️ ({$total_temuan}) TEMUAN - Kontrol Pengeluaran Gudang (GO)"
    : "✅ AMAN - Kontrol Pengeluaran Gudang (GO)";
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($page_title); ?></title>
    <style>
        body { font-family: Tahoma, Geneva, Verdana, sans-serif; background: #f8f9fa; margin: 0; padding: 0; }
        .container { max-width: 1200px; margin: 30px auto; background: white; border-radius: 12px; box-shadow: 0 10px 30px rgba(0,0,0,0.12); padding: 30px; }
        h1 { text-align: center; color: #007bff; margin-bottom: 20px; }
        h2 { color: #343a40; margin-top: 40px; margin-bottom: 15px; display: flex; align-items: center; gap: 10px; }
        .badge-count { font-size: 13px; padding: 3px 10px; border-radius: 20px; font-weight: bold; }
        .badge-danger { background: #dc3545; color: #fff; }
        .badge-safe { background: #28a745; color: #fff; }

        /* Banner Peringatan */
        .alert-banner {
            border-radius: 10px;
            padding: 18px 22px;
            margin-bottom: 25px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }
        .alert-danger {
            background: #fff5f5;
            border: 2px solid #dc3545;
            color: #721c24;
            animation: pulse-alert 1.5s infinite;
        }
        .alert-danger.muted {
            animation: none;
            background: #fff8f8;
        }
        @keyframes pulse-alert {
            0% { box-shadow: 0 0 0 0 rgba(220, 53, 69, 0.45); }
            70% { box-shadow: 0 0 0 12px rgba(220, 53, 69, 0); }
            100% { box-shadow: 0 0 0 0 rgba(220, 53, 69, 0); }
        }
        .alert-safe {
            background: #edf9f0;
            border: 2px solid #28a745;
            color: #155724;
        }
        .alert-info-text h3 { margin: 0 0 6px 0; font-size: 17px; }
        .alert-info-text p { margin: 0; font-size: 13px; line-height: 1.5; }
        .summary-links { margin-top: 8px; display: flex; flex-wrap: wrap; gap: 8px; }
        .summary-chip {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 15px;
            font-size: 12px;
            font-weight: bold;
            text-decoration: none;
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        .summary-chip:hover { background: #dc3545; color: #fff; }
        .summary-chip.zero { background: #e9ecef; color: #6c757d; border-color: #dee2e6; }

        .alarm-controls { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        .btn-alarm {
            border: none;
            border-radius: 8px;
            padding: 10px 18px;
            font-size: 13px;
            font-weight: bold;
            cursor: pointer;
            transition: transform 0.15s ease, opacity 0.15s ease;
        }
        .btn-alarm:hover { transform: translateY(-1px); opacity: 0.92; }
        .btn-stop { background: #dc3545; color: #fff; }
        .btn-play { background: #ffc107; color: #212529; }
        .alarm-status-note { font-size: 12px; color: #856404; background: #fff3cd; padding: 6px 10px; border-radius: 6px; border: 1px solid #ffeeba; display: none; }

        table { width: 100%; border-collapse: collapse; margin-bottom: 30px; }
        th, td { padding: 10px; border-bottom: 1px solid #e9ecef; font-size: 13px; }
        th { background: linear-gradient(45deg, #007bff, #0056b3); color: white; font-weight: bold; text-align: left; }
        tr:nth-child(even) td { background: #f8f9fa; }
        tr:hover td { background: #e3f2fd; }
        .no-data { text-align: center; color: #888; font-style: italic; padding: 30px; }
        @media (max-width: 900px) {
            .container { padding: 10px; }
            th, td { font-size: 12px; }
        }
    </style>
</head>
<body>
<div class="container">
    <h1>Kontrol Pengeluaran Barang Gudang (GO)</h1>

    <?php if ($total_temuan > 0): ?>
        <div class="alert-banner alert-danger" id="alertBanner">
            <div class="alert-info-text">
                <h3>🚨 PERINGATAN! Ditemukan <?php echo number_format($total_temuan, 0, ',', '.'); ?> item pengeluaran langsung dari Gudang Obat (GO)</h3>
                <p>Gudang Obat (GO) seharusnya hanya mendistribusikan barang ke depo. Segera periksa transaksi berikut:</p>
                <div class="summary-links">
                    <a href="#tabel-1" class="summary-chip <?php echo $count1 === 0 ? 'zero' : ''; ?>">1. Pemberian Obat: <?php echo $count1; ?></a>
                    <a href="#tabel-2" class="summary-chip <?php echo $count2 === 0 ? 'zero' : ''; ?>">2. Resep Pulang: <?php echo $count2; ?></a>
                    <a href="#tabel-3" class="summary-chip <?php echo $count3 === 0 ? 'zero' : ''; ?>">3. Penjualan Bebas: <?php echo $count3; ?></a>
                    <a href="#tabel-4" class="summary-chip <?php echo $count4 === 0 ? 'zero' : ''; ?>">4. Pengeluaran Piutang: <?php echo $count4; ?></a>
                </div>
            </div>
            <div class="alarm-controls">
                <button type="button" id="btnToggleAlarm" class="btn-alarm btn-stop">🔇 Matikan Alarm</button>
                <span id="autoplayNote" class="alarm-status-note">Browser menahan suara otomatis. Klik di mana saja atau tekan tombol kuning untuk bunyikan.</span>
            </div>
        </div>
    <?php else: ?>
        <div class="alert-banner alert-safe">
            <div class="alert-info-text">
                <h3>✅ AMAN — Tidak ada pengeluaran langsung dari Gudang Obat (GO)</h3>
                <p>Seluruh pengecekan (Pemberian Obat, Resep Pulang, Penjualan Bebas, dan Pengeluaran Piutang) bersih.</p>
            </div>
        </div>
    <?php endif; ?>

    <!-- Tabel 1: Pemberian Obat -->
    <h2 id="tabel-1">
        1. Pemberian Obat
        <span class="badge-count <?php echo $count1 > 0 ? 'badge-danger' : 'badge-safe'; ?>"><?php echo $count1; ?> data</span>
    </h2>
    <table>
        <thead>
            <tr>
                <th>Tgl Perawatan</th>
                <th>No Rawat</th>
                <th>No RM</th>
                <th>Nama Pasien</th>
                <th>Kode Barang</th>
                <th>Nama Barang</th>
                <th style="text-align:right;">Jumlah</th>
                <th>Satuan</th>
            </tr>
        </thead>
        <tbody>
        <?php
        if ($count1 > 0) {
            foreach ($data1 as $row) {
                echo '<tr>';
                echo '<td>' . htmlspecialchars($row['tgl_perawatan']) . '</td>';
                echo '<td>' . htmlspecialchars($row['no_rawat']) . '</td>';
                echo '<td>' . htmlspecialchars($row['no_rkm_medis']) . '</td>';
                echo '<td>' . htmlspecialchars($row['nm_pasien']) . '</td>';
                echo '<td>' . htmlspecialchars($row['kode_brng']) . '</td>';
                echo '<td>' . htmlspecialchars($row['nama_brng']) . '</td>';
                echo '<td style="text-align:right;">' . number_format($row['jml'], 0, ',', '.') . '</td>';
                echo '<td>' . htmlspecialchars($row['kode_sat']) . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="8" class="no-data">Tidak ada data pemberian obat.</td></tr>';
        }
        ?>
        </tbody>
    </table>

    <!-- Tabel 2: Resep Pulang -->
    <h2 id="tabel-2">
        2. Resep Pulang
        <span class="badge-count <?php echo $count2 > 0 ? 'badge-danger' : 'badge-safe'; ?>"><?php echo $count2; ?> data</span>
    </h2>
    <table>
        <thead>
            <tr>
                <th>Tanggal</th>
                <th>No Rawat</th>
                <th>No RM</th>
                <th>Nama Pasien</th>
                <th>Kode Barang</th>
                <th>Nama Barang</th>
                <th style="text-align:right;">Jumlah</th>
                <th>Satuan</th>
            </tr>
        </thead>
        <tbody>
        <?php
        if ($count2 > 0) {
            foreach ($data2 as $row) {
                echo '<tr>';
                echo '<td>' . htmlspecialchars($row['tanggal']) . '</td>';
                echo '<td>' . htmlspecialchars($row['no_rawat']) . '</td>';
                echo '<td>' . htmlspecialchars($row['no_rkm_medis']) . '</td>';
                echo '<td>' . htmlspecialchars($row['nm_pasien']) . '</td>';
                echo '<td>' . htmlspecialchars($row['kode_brng']) . '</td>';
                echo '<td>' . htmlspecialchars($row['nama_brng']) . '</td>';
                echo '<td style="text-align:right;">' . number_format($row['jml_barang'], 0, ',', '.') . '</td>';
                echo '<td>' . htmlspecialchars($row['kode_sat']) . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="8" class="no-data">Tidak ada data resep pulang.</td></tr>';
        }
        ?>
        </tbody>
    </table>

    <!-- Tabel 3: Penjualan Bebas -->
    <h2 id="tabel-3">
        3. Penjualan Bebas
        <span class="badge-count <?php echo $count3 > 0 ? 'badge-danger' : 'badge-safe'; ?>"><?php echo $count3; ?> data</span>
    </h2>
    <table>
        <thead>
            <tr>
                <th>Tgl Jual</th>
                <th>No RM</th>
                <th>Nama Pasien</th>
                <th>Kode Barang</th>
                <th>Nama Barang</th>
                <th style="text-align:right;">Jumlah</th>
                <th>Satuan</th>
            </tr>
        </thead>
        <tbody>
        <?php
        if ($count3 > 0) {
            foreach ($data3 as $row) {
                echo '<tr>';
                echo '<td>' . htmlspecialchars($row['tgl_jual']) . '</td>';
                echo '<td>' . htmlspecialchars($row['no_rkm_medis']) . '</td>';
                echo '<td>' . htmlspecialchars($row['nm_pasien']) . '</td>';
                echo '<td>' . htmlspecialchars($row['kode_brng']) . '</td>';
                echo '<td>' . htmlspecialchars($row['nama_brng']) . '</td>';
                echo '<td style="text-align:right;">' . number_format($row['jumlah'], 0, ',', '.') . '</td>';
                echo '<td>' . htmlspecialchars($row['kode_sat']) . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="7" class="no-data">Tidak ada data penjualan bebas.</td></tr>';
        }
        ?>
        </tbody>
    </table>

    <!-- Tabel 4: Pengeluaran Piutang -->
    <h2 id="tabel-4">
        4. Pengeluaran Piutang
        <span class="badge-count <?php echo $count4 > 0 ? 'badge-danger' : 'badge-safe'; ?>"><?php echo $count4; ?> data</span>
    </h2>
    <table>
        <thead>
            <tr>
                <th>Tgl Piutang</th>
                <th>No Nota</th>
                <th>No RM</th>
                <th>Nama Pasien</th>
                <th>Kode Barang</th>
                <th>Nama Barang</th>
                <th style="text-align:right;">Jumlah</th>
                <th>Satuan</th>
            </tr>
        </thead>
        <tbody>
        <?php
        if ($count4 > 0) {
            foreach ($data4 as $row) {
                echo '<tr>';
                echo '<td>' . htmlspecialchars($row['tgl_piutang']) . '</td>';
                echo '<td>' . htmlspecialchars($row['nota_piutang']) . '</td>';
                echo '<td>' . htmlspecialchars($row['no_rkm_medis']) . '</td>';
                echo '<td>' . htmlspecialchars($row['nm_pasien']) . '</td>';
                echo '<td>' . htmlspecialchars($row['kode_brng']) . '</td>';
                echo '<td>' . htmlspecialchars($row['nama_brng']) . '</td>';
                echo '<td style="text-align:right;">' . number_format($row['jumlah'], 0, ',', '.') . '</td>';
                echo '<td>' . htmlspecialchars($row['kode_sat']) . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="8" class="no-data">Tidak ada data pengeluaran piutang.</td></tr>';
        }
        ?>
        </tbody>
    </table>
</div>

<?php if ($total_temuan > 0): ?>
<script>
(function() {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;

    let audioCtx = null;
    let alarmInterval = null;
    let isMuted = false;
    let isPlaying = false;

    const btnToggle = document.getElementById('btnToggleAlarm');
    const autoplayNote = document.getElementById('autoplayNote');
    const alertBanner = document.getElementById('alertBanner');

    function playAlarmBeep() {
        if (!audioCtx || audioCtx.state !== 'running' || isMuted) return;

        const now = audioCtx.currentTime;
        // Gunakan compressor agar volume maksimal tetap jernih tanpa pecah
        const compressor = audioCtx.createDynamicsCompressor();
        compressor.connect(audioCtx.destination);

        // Pola alarm sirine tegas & nyaring (gelombang sawtooth + square di frekuensi tinggi)
        const pulses = [
            { start: 0.0,  f1: 1100, f2: 1500, dur: 0.28 },
            { start: 0.34, f1: 1100, f2: 1500, dur: 0.28 },
            { start: 0.68, f1: 1400, f2: 950,  dur: 0.35 }
        ];

        pulses.forEach(p => {
            const osc1 = audioCtx.createOscillator();
            const osc2 = audioCtx.createOscillator();
            const gain = audioCtx.createGain();

            osc1.type = 'sawtooth';
            osc2.type = 'square';

            osc1.frequency.setValueAtTime(p.f1, now + p.start);
            osc1.frequency.linearRampToValueAtTime(p.f2, now + p.start + p.dur);

            osc2.frequency.setValueAtTime(p.f1 * 1.5, now + p.start);
            osc2.frequency.linearRampToValueAtTime(p.f2 * 1.5, now + p.start + p.dur);

            gain.gain.setValueAtTime(0.01, now + p.start);
            gain.gain.linearRampToValueAtTime(0.85, now + p.start + 0.02);
            gain.gain.setValueAtTime(0.85, now + p.start + p.dur - 0.03);
            gain.gain.exponentialRampToValueAtTime(0.001, now + p.start + p.dur);

            osc1.connect(gain);
            osc2.connect(gain);
            gain.connect(compressor);

            osc1.start(now + p.start);
            osc2.start(now + p.start);
            osc1.stop(now + p.start + p.dur + 0.02);
            osc2.stop(now + p.start + p.dur + 0.02);
        });
    }

    function updateUI() {
        if (isMuted) {
            btnToggle.textContent = '🔊 Bunyikan Alarm';
            btnToggle.className = 'btn-alarm btn-play';
            alertBanner.classList.add('muted');
            autoplayNote.style.display = 'none';
        } else if (isPlaying) {
            btnToggle.textContent = '🔇 Matikan Alarm';
            btnToggle.className = 'btn-alarm btn-stop';
            alertBanner.classList.remove('muted');
            autoplayNote.style.display = 'none';
        } else {
            btnToggle.textContent = '🔊 Aktifkan Suara Alarm';
            btnToggle.className = 'btn-alarm btn-play';
            autoplayNote.style.display = 'inline-block';
        }
    }

    function startAlarm() {
        if (isMuted) return;
        if (!audioCtx) {
            audioCtx = new AudioCtx();
        }

        const attemptPlay = () => {
            if (audioCtx.state === 'running') {
                isPlaying = true;
                updateUI();
                playAlarmBeep();
                if (!alarmInterval) {
                    alarmInterval = setInterval(playAlarmBeep, 1800);
                }
            } else {
                isPlaying = false;
                updateUI();
            }
        };

        if (audioCtx.state === 'suspended') {
            audioCtx.resume().then(attemptPlay).catch(() => {
                isPlaying = false;
                updateUI();
            });
        } else {
            attemptPlay();
        }
    }

    function stopAlarm() {
        isPlaying = false;
        if (alarmInterval) {
            clearInterval(alarmInterval);
            alarmInterval = null;
        }
        updateUI();
    }

    btnToggle.addEventListener('click', function(e) {
        e.stopPropagation();
        if (isPlaying) {
            isMuted = true;
            stopAlarm();
        } else {
            isMuted = false;
            startAlarm();
        }
    });

    // Jika browser menahan autoplay di awal, otomatis bunyi saat klik pertama di halaman
    function unlockOnFirstInteraction() {
        if (!isMuted && !isPlaying) {
            startAlarm();
        }
        document.removeEventListener('click', unlockOnFirstInteraction);
        document.removeEventListener('keydown', unlockOnFirstInteraction);
    }
    document.addEventListener('click', unlockOnFirstInteraction);
    document.addEventListener('keydown', unlockOnFirstInteraction);

    // Coba bunyikan otomatis segera saat halaman terbuka
    window.addEventListener('load', startAlarm);
})();
</script>
<?php endif; ?>
</body>
</html>
