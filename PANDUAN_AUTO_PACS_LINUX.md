# Panduan Pemasangan Auto-Kirim PACS (`pacs_auto_sync.php`) di Server Linux (Ubuntu)

Dokumen ini merupakan catatan operasional untuk memindahkan dan menjalankan mekanisme pengiriman otomatis permintaan radiologi SIMRS Khanza ke `order_table` PACS pada server **Ubuntu Linux (Live)**.

---

## 1. Gambaran Arsitektur (Cross-Platform Windows Dev ↔ Ubuntu Live)

Agar kode PHP dapat langsung berjalan di Windows (Dev) maupun Ubuntu (Live) tanpa perlu diubah:
- **Logika bersama**: `pacs_helper.php` (dipakai bersama oleh halaman web manual `kirim_ke_pacs.php` dan worker otomatis `pacs_auto_sync.php`).
- **Worker CLI**: `pacs_auto_sync.php` — mendukung 2 mode:
  - `--once` : jalan 1 siklus lalu selesai (cocok untuk `cron` tiap 1 menit).
  - `--daemon` : loop terus-menerus dengan jeda 10–15 detik (cocok untuk `systemd` / Windows Task Scheduler).
- **Konfigurasi**: file config terpisah (mis. `pacs_sync_config.php`) berisi flag `'enabled' => true/false`, interval detik, dan batas hari (`lookback_days`).
- **Pengunci proses**: menggunakan `flock()` bawaan PHP pada `logs/pacs_auto_sync.lock` sehingga tidak mungkin berjalan ganda di Windows maupun Linux.
- **Path relatif**: seluruh `include` dan path log memakai `__DIR__ . DIRECTORY_SEPARATOR` (tidak ada hardcode path Windows).

---

## 2. Prasyarat di Server Ubuntu (XAMPP / LAMPP `/opt/lampp`)

Karena server Ubuntu menggunakan **XAMPP for Linux (`/opt/lampp`)**, gunakan binary PHP bawaan XAMPP (`/opt/lampp/bin/php`) dan cek user Apache XAMPP (umumnya `daemon`):

```bash
/opt/lampp/bin/php -v
/opt/lampp/bin/php -m | grep -iE 'mysqli|mbstring|json'
ps aux | grep httpd | head -n 5
```

Pastikan zona waktu server Ubuntu sudah **WIB (`Asia/Jakarta`)**:

```bash
timedatectl
# Jika belum Asia/Jakarta:
sudo timedatectl set-timezone Asia/Jakarta
```

---

## 3. Penempatan File & Izin Folder (`Permissions`)

Folder aplikasi berada di `/opt/lampp/htdocs/rsudpringsewu`:

1. Pastikan file-file berikut berada di folder yang sama:
   - `koneksi.php` (sesuaikan kredensial DB produksi jika berbeda dari Dev)
   - `kirim_ke_pacs.php`
   - `pacs_helper.php`
   - `pacs_auto_sync.php`
   - `pacs_sync_config.php`
2. Periksa **case-sensitivity** nama file & nama tabel MySQL (Linux membedakan huruf besar dan kecil: `Koneksi.php` ≠ `koneksi.php`).
3. Buat folder log & atur izin tulis agar dapat ditulis oleh user Apache XAMPP (`daemon`, atau `chmod 777` bila user berbeda):

```bash
sudo mkdir -p /opt/lampp/htdocs/rsudpringsewu/logs
sudo chown -R daemon:daemon /opt/lampp/htdocs/rsudpringsewu/logs
sudo chmod -R 775 /opt/lampp/htdocs/rsudpringsewu/logs
sudo chown daemon:daemon /opt/lampp/htdocs/rsudpringsewu/pacs_sync_config.php
sudo chmod 664 /opt/lampp/htdocs/rsudpringsewu/pacs_sync_config.php
```

4. Uji coba manual 1 kali terlebih dahulu sebelum diaktifkan sebagai service:

```bash
sudo -u daemon /opt/lampp/bin/php /opt/lampp/htdocs/rsudpringsewu/pacs_auto_sync.php --once
cat /opt/lampp/htdocs/rsudpringsewu/logs/pacs_auto_sync.log | tail -n 20
```

---

## 4. Menjalankan Otomatis di Ubuntu (Pilih Salah Satu)

### Opsi A (Direkomendasikan): `systemd` Service — Mode Daemon (Real-time ~10–15 detik)

Kelebihan: otomatis menyala saat server *reboot*, otomatis *restart* jika proses sempat mati, dan statusnya mudah dipantau.

1. Buat file service:

```bash
sudo nano /etc/systemd/system/pacs-auto-sync.service
```

2. Isi dengan konfigurasi berikut:

```ini
[Unit]
Description=RSUD Pringsewu Auto Sync Permintaan Radiologi ke PACS (order_table)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=daemon
Group=daemon
WorkingDirectory=/opt/lampp/htdocs/rsudpringsewu
ExecStart=/opt/lampp/bin/php /opt/lampp/htdocs/rsudpringsewu/pacs_auto_sync.php --daemon
Restart=always
RestartSec=10
StandardOutput=append:/opt/lampp/htdocs/rsudpringsewu/logs/pacs_systemd.log
StandardError=append:/opt/lampp/htdocs/rsudpringsewu/logs/pacs_systemd_err.log

[Install]
WantedBy=multi-user.target
```

3. Aktifkan dan jalankan service:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now pacs-auto-sync.service
sudo systemctl status pacs-auto-sync.service
```

4. Perintah manajemen harian `systemd`:

```bash
# Cek status berjalan
sudo systemctl status pacs-auto-sync

# Restart setelah ada update kode PHP
sudo systemctl restart pacs-auto-sync

# Hentikan sementara (maintenance)
sudo systemctl stop pacs-auto-sync

# Lihat log realtime
tail -f /opt/lampp/htdocs/rsudpringsewu/logs/pacs_auto_sync.log
```

---

### Opsi B (Alternatif Sederhana): `crontab` — Mode Per 1 Menit

Cocok jika tidak perlu jeda di bawah 1 menit dan tidak ingin mengelola daemon `systemd`.

1. Edit crontab milik user `daemon` (atau `root`):

```bash
sudo crontab -u daemon -e
```

2. Tambahkan baris berikut di bagian paling bawah:

```cron
* * * * * /opt/lampp/bin/php /opt/lampp/htdocs/rsudpringsewu/pacs_auto_sync.php --once >> /opt/lampp/htdocs/rsudpringsewu/logs/pacs_cron.log 2>&1
```

3. Verifikasi crontab sudah tersimpan:

```bash
sudo crontab -u daemon -l
```

---

## 5. Checklist Keamanan & Cut-Over (Dev → Live)

Sebelum mengaktifkan worker di Server Live Ubuntu, pastikan 5 hal berikut:

1. **Matikan Worker di PC Dev (Windows)**:
   - Pastikan **Windows Task Scheduler** di PC Dev sudah di-*disable*/dihentikan (atau set `'enabled' => false` pada `pacs_sync_config.php` di Dev) agar Dev dan Live **tidak berjalan bersamaan** ke database produksi yang sama.
2. **Atur Tanggal Mulai (*Cut-off Date*)**:
   - Pastikan worker hanya menarik permintaan mulai tanggal hari ini / tanggal aktifasi (`tgl_permintaan >= CURDATE()`), agar data lama ratusan/ribuan permintaan dari bulan sebelumnya tidak terkirim massal ke *worklist* PACS.
3. **Pastikan `mapping_modality_radiologi` & `set_pjlab` Terisi**:
   - Periksa kembali tabel `mapping_modality_radiologi` untuk seluruh kode pemeriksaan radiologi aktif dan dokter penanggung jawab default di `set_pjlab.kd_dokterrad`.
4. **Rotasi Log (Agar Disk Server Tidak Penuh)**:
   - Buat file `/etc/logrotate.d/pacs-auto-sync` agar file log otomatis dipotong setiap minggu:

```text
/opt/lampp/htdocs/rsudpringsewu/logs/pacs_*.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    copytruncate
}
```

5. **Halaman Manual `kirim_ke_pacs.php` Tetap Dipertahankan**:
   - Tetap digunakan petugas Radiologi/IT untuk memantau status kirim, mengirim ulang/manual kasus khusus, atau mengubah *override* dokter/modality jika diperlukan.
