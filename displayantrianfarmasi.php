<?php
include 'koneksi.php';
date_default_timezone_set('Asia/Jakarta');

// 1. Handle AJAX request untuk get antrian panggilan suara terbaru
if (isset($_GET['action']) && $_GET['action'] === 'get_panggilan') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, must-revalidate');

    $sql = "SELECT 
                nama_pasien, 
                no_resep, 
                no_rawat,
                waktu_panggil,
                kalimat_panggil
            FROM antrian_panggilan_farmasi 
            WHERE status_tampil = 'belum'
            ORDER BY waktu_panggil DESC 
            LIMIT 1";

    $result = mysqli_query($koneksi, $sql);

    if ($result && mysqli_num_rows($result) > 0) {
        $row = mysqli_fetch_assoc($result);

        // Update status menjadi sudah tampil
        $update_sql = "UPDATE antrian_panggilan_farmasi 
                       SET status_tampil = 'sudah' 
                       WHERE nama_pasien = ? AND no_resep = ? AND waktu_panggil = ?";
        $stmt = $koneksi->prepare($update_sql);
        if ($stmt) {
            $stmt->bind_param("sss", $row['nama_pasien'], $row['no_resep'], $row['waktu_panggil']);
            $stmt->execute();
            $stmt->close();
        }

        echo json_encode([
            'success' => true,
            'data' => $row
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Tidak ada panggilan baru'
        ]);
    }

    mysqli_close($koneksi);
    exit;
}

// 2. Handle AJAX request untuk mengambil daftar antrian kiri (belum dipanggil) & kanan (sudah dipanggil belum hadir)
if (isset($_GET['action']) && $_GET['action'] === 'get_daftar_antrian') {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, must-revalidate');

    $tgl_hari_ini = isset($_GET['tgl']) ? $_GET['tgl'] : date('Y-m-d');

    $sql = "SELECT
                resep_obat.no_resep,
                resep_obat.tgl_peresepan,
                resep_obat.jam_peresepan,
                reg_periksa.no_rawat,
                reg_periksa.kd_poli,
                COALESCE(poliklinik.nm_poli, reg_periksa.kd_poli) AS nm_poli,
                pasien.no_rkm_medis,
                pasien.nm_pasien,
                resep_obat.`status`,
                (SELECT COUNT(*) FROM antrian_panggilan_farmasi apf WHERE apf.no_resep = resep_obat.no_resep) AS jumlah_panggil,
                (SELECT MAX(apf.waktu_panggil) FROM antrian_panggilan_farmasi apf WHERE apf.no_resep = resep_obat.no_resep) AS terakhir_panggil
            FROM
                resep_obat
            INNER JOIN reg_periksa ON resep_obat.no_rawat = reg_periksa.no_rawat
            INNER JOIN pasien ON reg_periksa.no_rkm_medis = pasien.no_rkm_medis
            LEFT JOIN poliklinik ON reg_periksa.kd_poli = poliklinik.kd_poli
            WHERE
                resep_obat.tgl_penyerahan = '0000-00-00'
                AND resep_obat.tgl_peresepan = ?
                AND resep_obat.`status` = 'ralan'
                AND reg_periksa.kd_poli NOT IN ('HDL', 'TLM', 'IGDK')
            ORDER BY resep_obat.tgl_peresepan ASC, resep_obat.jam_peresepan ASC";

    $belum_dipanggil = [];
    $sudah_dipanggil = [];

    $stmt = $koneksi->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("s", $tgl_hari_ini);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $item = [
                'no_resep'         => $row['no_resep'],
                'jam_peresepan'    => date('H:i', strtotime($row['jam_peresepan'])),
                'no_rawat'         => $row['no_rawat'],
                'kd_poli'          => $row['kd_poli'],
                'nm_poli'          => $row['nm_poli'],
                'no_rkm_medis'     => $row['no_rkm_medis'],
                'nm_pasien'        => $row['nm_pasien'],
                'jumlah_panggil'   => (int)$row['jumlah_panggil'],
                'terakhir_panggil' => $row['terakhir_panggil'] ? date('H:i', strtotime($row['terakhir_panggil'])) : '-',
                'raw_terakhir'     => $row['terakhir_panggil'] ?? ''
            ];
            if ($item['jumlah_panggil'] > 0) {
                $sudah_dipanggil[] = $item;
            } else {
                $belum_dipanggil[] = $item;
            }
        }
        $stmt->close();
    }

    // Urutkan yang sudah dipanggil dari panggilan terbaru
    usort($sudah_dipanggil, function($a, $b) {
        return strcmp($b['raw_terakhir'], $a['raw_terakhir']);
    });

    echo json_encode([
        'success'         => true,
        'belum_dipanggil' => $belum_dipanggil,
        'sudah_dipanggil' => $sudah_dipanggil
    ]);
    mysqli_close($koneksi);
    exit;
}

// Ambil nama organisasi dari database
$nama_organisasi = 'RSUD PRINGSEWU';
$org_query = "SELECT nama_instansi FROM setting LIMIT 1";
$org_result = mysqli_query($koneksi, $org_query);
if ($org_result && mysqli_num_rows($org_result) > 0) {
    $org_row = mysqli_fetch_assoc($org_result);
    $nama_organisasi = $org_row['nama_instansi'];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Display Antrian Farmasi - <?= htmlspecialchars($nama_organisasi) ?></title>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <style>
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            margin: 0;
            padding: 0;
            background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%);
            height: 100vh;
            overflow: hidden;
            color: white;
            display: flex;
            flex-direction: column;
        }

        .header {
            background: rgba(0, 0, 0, 0.32);
            padding: 14px 28px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 2px solid rgba(255, 255, 255, 0.18);
        }

        .header-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .title {
            font-size: 30px;
            font-weight: 800;
            letter-spacing: 0.5px;
            text-shadow: 2px 2px 4px rgba(0,0,0,0.4);
        }

        .subtitle {
            font-size: 16px;
            color: #93c5fd;
            font-weight: 600;
        }

        .header-right {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .btn-test-suara {
            padding: 8px 14px;
            background: rgba(255, 255, 255, 0.15);
            color: white;
            border: 1px solid rgba(255, 255, 255, 0.3);
            border-radius: 8px;
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
        }
        .btn-test-suara:hover {
            background: rgba(255, 255, 255, 0.25);
        }
        .btn-auto-scroll-off {
            background: rgba(239, 68, 68, 0.35);
            border-color: rgba(252, 165, 165, 0.6);
        }

        .time-display {
            font-size: 16px;
            font-weight: bold;
            background: rgba(0, 0, 0, 0.35);
            padding: 8px 16px;
            border-radius: 10px;
            text-align: right;
            line-height: 1.35;
            border: 1px solid rgba(255, 255, 255, 0.15);
        }

        .content {
            flex: 1;
            display: flex;
            flex-direction: column;
            padding: 18px 24px;
            overflow: hidden;
            position: relative;
        }

        /* =========================================================
           TAMPILAN UTAMA: 2 KOLOM (KIRI AKAN DIPANGGIL, KANAN SUDAH DIPANGGIL BELUM HADIR)
           ========================================================= */
        .list-state {
            flex: 1;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            height: 100%;
            overflow: hidden;
        }

        .queue-panel {
            background: rgba(255, 255, 255, 0.96);
            color: #1e293b;
            border-radius: 14px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.3);
        }

        .panel-header {
            padding: 14px 20px;
            color: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .panel-left .panel-header {
            background: linear-gradient(45deg, #0284c7, #0369a1);
        }

        .panel-right .panel-header {
            background: linear-gradient(45deg, #d97706, #b45309);
        }

        .panel-title {
            font-size: 20px;
            font-weight: 800;
            letter-spacing: 0.3px;
        }

        .panel-subtitle {
            font-size: 12.5px;
            opacity: 0.92;
            margin-top: 2px;
        }

        .panel-count {
            background: rgba(0, 0, 0, 0.25);
            padding: 6px 14px;
            border-radius: 999px;
            font-size: 18px;
            font-weight: 800;
            white-space: nowrap;
        }

        .panel-table-container {
            flex: 1;
            overflow-y: auto;
            scrollbar-width: thin;
            scrollbar-color: rgba(100, 116, 139, 0.45) transparent;
        }
        .panel-table-container::-webkit-scrollbar {
            width: 8px;
        }
        .panel-table-container::-webkit-scrollbar-track {
            background: transparent;
        }
        .panel-table-container::-webkit-scrollbar-thumb {
            background: rgba(100, 116, 139, 0.45);
            border-radius: 4px;
        }

        table.queue-table {
            width: 100%;
            border-collapse: collapse;
        }

        table.queue-table thead th {
            position: sticky;
            top: 0;
            z-index: 2;
            padding: 11px 14px;
            text-align: left;
            font-size: 14px;
            font-weight: 700;
            color: #fff;
            text-transform: uppercase;
        }

        .panel-left table.queue-table thead th {
            background: #075985;
        }

        .panel-right table.queue-table thead th {
            background: #92400e;
        }

        table.queue-table tbody td {
            padding: 12px 14px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 16px;
            vertical-align: middle;
        }

        table.queue-table tbody tr:nth-child(even) {
            background: #f8fafc;
        }

        .td-no {
            width: 48px;
            text-align: center;
            font-weight: 800;
            color: #64748b;
        }

        .td-nama {
            font-weight: 800;
            font-size: 19px;
            color: #0f172a;
        }

        .td-rm {
            font-family: monospace;
            font-size: 15px;
            font-weight: 700;
            color: #0369a1;
        }

        .panel-right .td-rm {
            color: #b45309;
        }

        .td-poli {
            font-size: 14px;
            font-weight: 600;
            color: #475569;
        }

        .badge-jam {
            display: inline-block;
            background: #e2e8f0;
            color: #1e293b;
            padding: 4px 9px;
            border-radius: 6px;
            font-size: 13.5px;
            font-weight: 700;
        }

        .badge-panggil {
            display: inline-block;
            background: #fef3c7;
            color: #b45309;
            border: 1px solid #f59e0b;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 13.5px;
            font-weight: 800;
        }

        .empty-queue {
            text-align: center;
            padding: 60px 20px;
            color: #64748b;
            font-size: 18px;
            font-style: italic;
        }

        /* =========================================================
           TAMPILAN SAAT PASIEN SEDANG DIPANGGIL (MUNCUL SEMENTARA)
           ========================================================= */
        .calling-state {
            display: none;
            position: absolute;
            inset: 18px 24px;
            z-index: 50;
            background: linear-gradient(135deg, #1e3a8a 0%, #3b0764 100%);
            border-radius: 20px;
            border: 3px solid rgba(255, 255, 255, 0.35);
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.6);
            flex-direction: column;
            justify-content: center;
            align-items: center;
            text-align: center;
            padding: 30px;
            animation: slideInUp 0.35s ease-out;
        }

        .calling-badge-top {
            background: #f59e0b;
            color: #fff;
            font-size: 22px;
            font-weight: 800;
            padding: 8px 24px;
            border-radius: 999px;
            margin-bottom: 20px;
            text-transform: uppercase;
            letter-spacing: 1px;
            box-shadow: 0 4px 15px rgba(245, 158, 11, 0.5);
        }

        .patient-info {
            background: rgba(255, 255, 255, 0.12);
            padding: 32px 48px;
            border-radius: 20px;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.25);
            margin-bottom: 24px;
            width: 90%;
            max-width: 1150px;
        }

        .patient-name {
            font-size: 90px;
            font-weight: 900;
            margin-bottom: 18px;
            text-shadow: 3px 3px 8px rgba(0, 0, 0, 0.4);
            line-height: 1.15;
            word-wrap: break-word;
        }

        .patient-details {
            font-size: 24px;
            opacity: 0.95;
            display: flex;
            justify-content: center;
            gap: 36px;
            flex-wrap: wrap;
        }

        .calling-message {
            font-size: 32px;
            font-weight: 700;
            color: #fde047;
            text-shadow: 1px 1px 3px rgba(0, 0, 0, 0.4);
            animation: blink 1.5s ease-in-out infinite;
        }

        .footer {
            background: linear-gradient(135deg, #ff6b35 0%, #f7931e 100%);
            padding: 14px 20px;
            text-align: center;
            font-size: 20px;
            font-weight: bold;
            color: white;
            text-shadow: 1px 1px 3px rgba(0,0,0,0.4);
            border-top: 2px solid rgba(255,255,255,0.8);
        }

        @keyframes slideInUp {
            from { opacity: 0; transform: scale(0.95); }
            to { opacity: 1; transform: scale(1); }
        }

        @keyframes blink {
            0%, 50% { opacity: 1; }
            51%, 100% { opacity: 0.45; }
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="header-left">
            <div>
                <div class="title">DISPLAY ANTRIAN FARMASI</div>
                <div class="subtitle"><?= htmlspecialchars($nama_organisasi) ?></div>
            </div>
        </div>
        <div class="header-right">
            <button class="btn-test-suara" id="btn-auto-scroll" onclick="toggleAutoScroll()">📜 Auto Scroll: ON</button>
            <button class="btn-test-suara" onclick="testSuara()">🔊 Test Suara</button>
            <div class="time-display" id="current-time"></div>
        </div>
    </div>

    <div class="content">
        <!-- Tampilan Daftar Antrian 2 Kolom (Standby) -->
        <div class="list-state" id="list-state">
            <!-- SISI KIRI: AKAN DIPANGGIL / BELUM DIPANGGIL -->
            <div class="queue-panel panel-left">
                <div class="panel-header">
                    <div>
                        <div class="panel-title">⏳ ANTRIAN AKAN DIPANGGIL</div>
                        <div class="panel-subtitle">Pasien yang resepnya sedang disiapkan / menunggu panggilan</div>
                    </div>
                    <div class="panel-count" id="count-belum">0 Pasien</div>
                </div>
                <div class="panel-table-container" id="scroll-left">
                    <table class="queue-table">
                        <thead>
                            <tr>
                                <th>Nama Pasien</th>
                                <th>No. RM / Resep</th>
                                <th>Poliklinik</th>
                                <th style="text-align: center;">Jam Resep</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-belum">
                            <tr><td colspan="4" class="empty-queue">Memuat data antrian...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- SISI KANAN: SUDAH DIPANGGIL NAMUN BELUM HADIR -->
            <div class="queue-panel panel-right">
                <div class="panel-header">
                    <div>
                        <div class="panel-title">🔔 SUDAH DIPANGGIL (BELUM HADIR)</div>
                        <div class="panel-subtitle">Bagi pasien yang namanya tercantum di bawah ini, silakan menuju loket farmasi</div>
                    </div>
                    <div class="panel-count" id="count-sudah">0 Pasien</div>
                </div>
                <div class="panel-table-container" id="scroll-right">
                    <table class="queue-table">
                        <thead>
                            <tr>
                                <th>Nama Pasien</th>
                                <th>No. RM / Resep</th>
                                <th>Poliklinik</th>
                                <th style="text-align: center;">Status Panggil</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-sudah">
                            <tr><td colspan="4" class="empty-queue">Memuat data antrian...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Tampilan Popup Besar Saat Pasien Sedang Dipanggil (Muncul Sementara) -->
        <div class="calling-state" id="calling-state">
            <div class="calling-badge-top">🔊 PANGGILAN LOKET FARMASI</div>
            <div class="patient-info">
                <div class="patient-name" id="patient-name"></div>
                <div class="patient-details">
                    <div><strong>No. Resep:</strong> <span id="patient-resep"></span></div>
                    <div><strong>No. Rawat:</strong> <span id="patient-rawat"></span></div>
                    <div><strong>Waktu Panggil:</strong> <span id="call-time"></span></div>
                </div>
            </div>
            <div class="calling-message">Silakan Menuju Loket Farmasi</div>
        </div>
    </div>

    <div class="footer">
        <marquee behavior="scroll" direction="left" scrollamount="5">
            ⚠️ PERHATIAN : Mohon bersabar menunggu - Kami dahulukan pasien DARURAT dan OPERASI
            🩺 Pasien dengan resep KRONIS dan ITER memerlukan waktu lebih lama untuk verifikasi BPJS
            🙏 Bagi pasien di kolom kanan (Sudah Dipanggil), silakan segera menghubungi petugas Loket Farmasi ⚠️
        </marquee>
    </div>

    <script>
        let hideCallingTimeout = null;
        let lastHtmlLeft = '';
        let lastHtmlRight = '';

        // =========================================================
        // AUTO SCROLL HALUS UNTUK KOLOM KIRI & KANAN
        // =========================================================
        let autoScrollEnabled = true;
        const SCROLL_SPEED_PX_PER_SEC = 32; // Kecepatan gulir turun (nyaman dibaca pasien)
        const SCROLL_RESET_SPEED_PX_PER_SEC = 450; // Kecepatan kembali ke atas
        const PAUSE_TOP_MS = 3000;    // Jeda di paling atas (3 detik)
        const PAUSE_BOTTOM_MS = 3000; // Jeda di paling bawah (3 detik)

        function createAutoScroller(elementId) {
            const el = document.getElementById(elementId);
            const state = {
                el: el,
                pos: 0,
                phase: 'pause-top', // 'pause-top' | 'down' | 'pause-bottom' | 'up'
                pauseElapsed: 0,
                isHovered: false,
                manualPauseUntil: 0
            };

            if (el) {
                el.addEventListener('mouseenter', function() {
                    state.isHovered = true;
                });
                el.addEventListener('mouseleave', function() {
                    state.isHovered = false;
                    state.pos = el.scrollTop;
                });
                el.addEventListener('wheel', function() {
                    state.pos = el.scrollTop;
                    state.manualPauseUntil = performance.now() + 4000;
                }, { passive: true });
                el.addEventListener('touchstart', function() {
                    state.pos = el.scrollTop;
                    state.manualPauseUntil = performance.now() + 4000;
                }, { passive: true });
            }

            return state;
        }

        const scrollers = [
            createAutoScroller('scroll-left'),
            createAutoScroller('scroll-right')
        ];

        function clampScroller(scroller) {
            if (!scroller || !scroller.el) return;
            const maxScroll = Math.max(0, scroller.el.scrollHeight - scroller.el.clientHeight);
            if (maxScroll <= 2) {
                scroller.pos = 0;
                scroller.el.scrollTop = 0;
                scroller.phase = 'pause-top';
                scroller.pauseElapsed = 0;
            } else {
                scroller.pos = Math.min(scroller.pos, maxScroll);
                scroller.el.scrollTop = scroller.pos;
            }
        }

        let lastFrameTime = null;
        function animateAutoScroll(timestamp) {
            if (lastFrameTime === null) {
                lastFrameTime = timestamp;
            }
            const dtMs = Math.min(timestamp - lastFrameTime, 100);
            const dtSec = dtMs / 1000;
            lastFrameTime = timestamp;

            const callingVisible = document.getElementById('calling-state').style.display === 'flex';

            if (autoScrollEnabled && !callingVisible) {
                scrollers.forEach(function(s) {
                    if (!s.el || s.isHovered || timestamp < s.manualPauseUntil) return;

                    const maxScroll = s.el.scrollHeight - s.el.clientHeight;
                    if (maxScroll <= 2) {
                        if (s.pos !== 0) {
                            s.pos = 0;
                            s.el.scrollTop = 0;
                        }
                        s.phase = 'pause-top';
                        s.pauseElapsed = 0;
                        return;
                    }

                    if (s.phase === 'pause-top') {
                        s.pauseElapsed += dtMs;
                        if (s.pauseElapsed >= PAUSE_TOP_MS) {
                            s.pauseElapsed = 0;
                            s.phase = 'down';
                        }
                    } else if (s.phase === 'down') {
                        s.pos += SCROLL_SPEED_PX_PER_SEC * dtSec;
                        if (s.pos >= maxScroll) {
                            s.pos = maxScroll;
                            s.el.scrollTop = maxScroll;
                            s.phase = 'pause-bottom';
                            s.pauseElapsed = 0;
                        } else {
                            s.el.scrollTop = s.pos;
                        }
                    } else if (s.phase === 'pause-bottom') {
                        s.pauseElapsed += dtMs;
                        if (s.pauseElapsed >= PAUSE_BOTTOM_MS) {
                            s.pauseElapsed = 0;
                            s.phase = 'up';
                        }
                    } else if (s.phase === 'up') {
                        s.pos -= SCROLL_RESET_SPEED_PX_PER_SEC * dtSec;
                        if (s.pos <= 0) {
                            s.pos = 0;
                            s.el.scrollTop = 0;
                            s.phase = 'pause-top';
                            s.pauseElapsed = 0;
                        } else {
                            s.el.scrollTop = s.pos;
                        }
                    }
                });
            }

            requestAnimationFrame(animateAutoScroll);
        }

        function toggleAutoScroll() {
            autoScrollEnabled = !autoScrollEnabled;
            const btn = document.getElementById('btn-auto-scroll');
            if (autoScrollEnabled) {
                btn.textContent = '📜 Auto Scroll: ON';
                btn.classList.remove('btn-auto-scroll-off');
                scrollers.forEach(function(s) {
                    if (s.el) s.pos = s.el.scrollTop;
                });
            } else {
                btn.textContent = '⏸️ Auto Scroll: OFF';
                btn.classList.add('btn-auto-scroll-off');
            }
        }

        // Update jam real-time
        function updateTime() {
            const now = new Date();
            const timeString = now.toLocaleTimeString('id-ID', {
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit'
            });
            const dateString = now.toLocaleDateString('id-ID', {
                weekday: 'long',
                year: 'numeric',
                month: 'long',
                day: 'numeric'
            });
            document.getElementById('current-time').innerHTML = dateString + '<br>' + timeString;
        }

        function escapeHtml(str) {
            if (str === null || str === undefined) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        // Ambil dan render daftar antrian kiri & kanan
        function loadDaftarAntrian() {
            $.ajax({
                url: 'displayantrianfarmasi.php?action=get_daftar_antrian',
                type: 'GET',
                dataType: 'json',
                success: function(res) {
                    if (!res || !res.success) return;

                    const belum = res.belum_dipanggil || [];
                    const sudah = res.sudah_dipanggil || [];

                    document.getElementById('count-belum').textContent = belum.length + ' Pasien';
                    document.getElementById('count-sudah').textContent = sudah.length + ' Pasien';

                    // Render tabel kiri (Belum Dipanggil)
                    let htmlLeft = '';
                    if (belum.length === 0) {
                        htmlLeft = '<tr><td colspan="4" class="empty-queue">Tidak ada antrian yang menunggu panggilan.</td></tr>';
                    } else {
                        belum.forEach(function(item) {
                            htmlLeft += '<tr>' +
                                '<td class="td-nama">' + escapeHtml(item.nm_pasien) + '</td>' +
                                '<td><div class="td-rm">RM: ' + escapeHtml(item.no_rkm_medis) + '</div>' +
                                '<div style="font-size:12.5px;color:#64748b;">' + escapeHtml(item.no_resep) + '</div></td>' +
                                '<td class="td-poli">' + escapeHtml(item.nm_poli) + '</td>' +
                                '<td style="text-align:center;"><span class="badge-jam">' + escapeHtml(item.jam_peresepan) + '</span></td>' +
                                '</tr>';
                        });
                    }
                    if (htmlLeft !== lastHtmlLeft) {
                        lastHtmlLeft = htmlLeft;
                        document.getElementById('tbody-belum').innerHTML = htmlLeft;
                        clampScroller(scrollers[0]);
                    }

                    // Render tabel kanan (Sudah Dipanggil Belum Hadir)
                    let htmlRight = '';
                    if (sudah.length === 0) {
                        htmlRight = '<tr><td colspan="4" class="empty-queue">Belum ada pasien tertunda panggilan.</td></tr>';
                    } else {
                        sudah.forEach(function(item) {
                            htmlRight += '<tr>' +
                                '<td class="td-nama">' + escapeHtml(item.nm_pasien) + '</td>' +
                                '<td><div class="td-rm">RM: ' + escapeHtml(item.no_rkm_medis) + '</div>' +
                                '<div style="font-size:12.5px;color:#64748b;">' + escapeHtml(item.no_resep) + '</div></td>' +
                                '<td class="td-poli">' + escapeHtml(item.nm_poli) + '</td>' +
                                '<td style="text-align:center;"><span class="badge-panggil">Dipanggil ' + item.jumlah_panggil + 'x (' + escapeHtml(item.terakhir_panggil) + ')</span></td>' +
                                '</tr>';
                        });
                    }
                    if (htmlRight !== lastHtmlRight) {
                        lastHtmlRight = htmlRight;
                        document.getElementById('tbody-sudah').innerHTML = htmlRight;
                        clampScroller(scrollers[1]);
                    }
                }
            });
        }

        // Jadwalkan kembali ke tampilan 2 kolom setelah panggilan selesai ditampilkan
        function scheduleReturnToList(delayMs) {
            if (hideCallingTimeout) {
                clearTimeout(hideCallingTimeout);
            }
            hideCallingTimeout = setTimeout(function() {
                document.getElementById('calling-state').style.display = 'none';
                loadDaftarAntrian();
            }, delayMs);
        }

        // Panggil pasien dengan suara TTS
        function panggilPasien(kalimat, onCompleteCallback) {
            let kata = kalimat.trim().split(/\s+/);
            let isNamaSaja = kata.length <= 3 && !/pasien|menuju|loket|silakan|nomor|no\.?|resep|rawat|ruang|ruangan|dipanggil|ke|antrian|farmasi|bpjs|atas|nama|dengan|mr|rekam|medis/i.test(kalimat);

            function toTitleCase(str) {
                return str.toLowerCase().replace(/\b\w/g, c => c.toUpperCase());
            }
            function hapusTnNy(nama) {
                return nama
                    .replace(/[.\s]*(TN|NY)[.\s]*$/i, '')
                    .replace(/[.\s]+$/g, '')
                    .trim();
            }

            let kalimatFinal = kalimat;
            if (isNamaSaja) {
                let namaBersih = hapusTnNy(kalimat);
                let namaTitle = toTitleCase(namaBersih);
                kalimatFinal = `Pasien atas nama ${namaTitle}, silakan menuju loket farmasi.`;
            }

            kalimatFinal = kalimatFinal.replace(/\b[A-Z]{2,}\b/g, function(word) {
                const acronyms = ['BPJS', 'IGD', 'UGD', 'RSUD', 'THT', 'ICU', 'NICU', 'PICU', 'KIA', 'KB', 'EKG', 'EEG', 'USG', 'MRI', 'CT', 'SCAN', 'OK', 'VK', 'KTP', 'JKN'];
                if (acronyms.includes(word)) return word;
                return word.charAt(0) + word.slice(1).toLowerCase();
            });

            kalimatFinal = kalimatFinal.replace(/\bTn\.?\b/g, 'Tuan ');
            kalimatFinal = kalimatFinal.replace(/\bNy\.?\b/g, 'Nyonya ');
            kalimatFinal = kalimatFinal.replace(/\bNn\.?\b/g, 'Nona ');
            kalimatFinal = kalimatFinal.replace(/\bSdr\.?\b/g, 'Saudara ');
            kalimatFinal = kalimatFinal.replace(/\bSdri\.?\b/g, 'Saudari ');
            kalimatFinal = kalimatFinal.replace(/\bBy\.?\b/g, 'Bayi ');

            kalimatFinal = kalimatFinal.replace(/(atas nama\s+)(.+?)\s+(Tuan|Nyonya|Nona|Saudara|Saudari|Bayi)\b/ig, function(match, p1, p2, p3) {
                let title = p3.charAt(0).toUpperCase() + p3.slice(1).toLowerCase();
                return p1 + title + ' ' + p2;
            });

            kalimatFinal = kalimatFinal.replace(/\s+/g, ' ').trim();
            kalimatFinal = kalimatFinal.replace(/\s+,/g, ',');

            if ('speechSynthesis' in window) {
                window.speechSynthesis.cancel();
                let voices = window.speechSynthesis.getVoices();
                if (voices.length === 0) {
                    window.speechSynthesis.onvoiceschanged = function() {
                        panggilPasien(kalimatFinal, onCompleteCallback);
                    };
                    return;
                }
                setTimeout(function() {
                    try {
                        var msg = new SpeechSynthesisUtterance();
                        msg.text = kalimatFinal;
                        msg.lang = 'id-ID';
                        msg.rate = 0.8;
                        msg.pitch = 1;
                        msg.volume = 1;
                        let indonesianVoice = voices.find(voice =>
                            voice.lang.includes('id') ||
                            voice.lang.includes('ID') ||
                            voice.name.toLowerCase().includes('indonesia')
                        );
                        if (indonesianVoice) {
                            msg.voice = indonesianVoice;
                        }
                        msg.onend = function() {
                            setTimeout(function() {
                                var msg2 = new SpeechSynthesisUtterance();
                                msg2.text = kalimatFinal;
                                msg2.lang = 'id-ID';
                                msg2.rate = 0.8;
                                msg2.pitch = 1;
                                msg2.volume = 1;
                                if (indonesianVoice) msg2.voice = indonesianVoice;
                                msg2.onend = function() {
                                    if (typeof onCompleteCallback === 'function') {
                                        onCompleteCallback();
                                    }
                                };
                                msg2.onerror = function() {
                                    if (typeof onCompleteCallback === 'function') {
                                        onCompleteCallback();
                                    }
                                };
                                window.speechSynthesis.speak(msg2);
                            }, 1000);
                        };
                        msg.onerror = function() {
                            if (typeof onCompleteCallback === 'function') {
                                onCompleteCallback();
                            }
                        };
                        window.speechSynthesis.speak(msg);
                    } catch (error) {
                        console.error('Speech function error:', error);
                        if (typeof onCompleteCallback === 'function') {
                            onCompleteCallback();
                        }
                    }
                }, 100);
            } else {
                if (typeof onCompleteCallback === 'function') {
                    onCompleteCallback();
                }
            }
        }

        // Tampilkan popup pasien yang sedang dipanggil selama 20 detik, lalu kembali ke daftar 2 kolom
        function showCalling(data) {
            document.getElementById('patient-name').textContent = data.nama_pasien;
            document.getElementById('patient-resep').textContent = data.no_resep;
            document.getElementById('patient-rawat').textContent = data.no_rawat;
            document.getElementById('call-time').textContent = new Date(data.waktu_panggil).toLocaleTimeString('id-ID');

            document.getElementById('calling-state').style.display = 'flex';

            // Segera perbarui daftar antrian di belakang layar
            loadDaftarAntrian();

            // Tampilkan selama 20 detik (20.000 ms) lalu kembali ke tabel 2 kolom
            scheduleReturnToList(20000);

            // Panggil dengan suara 2x
            panggilPasien(data.kalimat_panggil);
        }

        // Cek panggilan baru setiap 500ms
        function checkPanggilan() {
            $.ajax({
                url: 'displayantrianfarmasi.php?action=get_panggilan',
                type: 'GET',
                dataType: 'json',
                success: function(response) {
                    if (response && response.success && response.data) {
                        showCalling(response.data);
                    }
                }
            });
        }

        function testSuara() {
            panggilPasien('Test suara berhasil. Sistem panggilan farmasi siap digunakan.');
        }

        // Inisialisasi
        updateTime();
        setInterval(updateTime, 1000);

        loadDaftarAntrian();
        setInterval(loadDaftarAntrian, 5000);

        setInterval(checkPanggilan, 500);
        checkPanggilan();

        requestAnimationFrame(animateAutoScroll);
    </script>
</body>
</html>
