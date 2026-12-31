<?php
/**
 * Konfigurasi Auto-Sync Permintaan Radiologi -> PACS (order_table)
 * Cross-platform: bekerja identik di Windows (Dev) dan Ubuntu Linux (Live).
 *
 * PENTING saat pindah ke Server Live (Ubuntu):
 * - Set 'enabled' => false pada PC Dev (Windows) agar Dev & Live tidak menulis bersamaan ke DB yang sama.
 */
return [
    // Aktifkan / nonaktifkan auto-sync secara global tanpa perlu hapus Task Scheduler / systemd
    'enabled' => true,

    // Titik pemicu pengiriman otomatis:
    // - 'permintaan' : langsung kirim begitu dokter input permintaan radiologi baru
    // - 'sampel'     : hanya kirim setelah petugas radiologi mengisi tgl_sampel (verifikasi sampel diterima)
    'trigger_mode' => 'permintaan',

    // Jeda pengecekan (detik) saat berjalan dalam mode --daemon (Windows Task Scheduler / systemd Ubuntu)
    'interval_seconds' => 15,

    // Rentang hari ke belakang yang dicek (1 = hari ini saja, 2 = hari ini & kemarin)
    'lookback_days' => 1,

    // Batas tanggal mulai aktif (YYYY-MM-DD): permintaan sebelum tanggal ini TIDAK akan dikirim otomatis
    'cutoff_date' => '2026-12-31',

    // Dokter radiologi default (kosong = otomatis pakai dokter periksa / set_pjlab.kd_dokterrad)
    'attending_doctor_id' => '',

    // Maksimal item yang dikirim per 1 siklus polling (pengaman beban)
    'max_batch_per_cycle' => 50,
];
