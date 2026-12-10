-- Tabel pendamping untuk Validasi CPPT/SOAPIE Rawat Inap oleh DPJP
-- Jalankan sekali menggunakan akun MySQL yang memiliki privilege CREATE pada database `sik` (192.168.1.88).
-- Aman untuk SIMRS Khanza Desktop karena tidak mengubah struktur tabel inti `pemeriksaan_ranap`.

CREATE TABLE IF NOT EXISTS `validasi_pemeriksaan_ranap` (
  `no_rawat` varchar(17) NOT NULL,
  `tgl_perawatan` date NOT NULL,
  `jam_rawat` time NOT NULL,
  `kd_dokter` varchar(20) NOT NULL,
  `tgl_validasi` date NOT NULL,
  `jam_validasi` time NOT NULL,
  `status_validasi` enum('Validasi','Perlu Revisi') NOT NULL DEFAULT 'Validasi',
  `catatan_validasi` varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY (`no_rawat`,`tgl_perawatan`,`jam_rawat`),
  KEY `idx_val_kd_dokter` (`kd_dokter`),
  KEY `idx_val_tgl` (`tgl_validasi`),
  CONSTRAINT `fk_validasi_pr_cppt` FOREIGN KEY (`no_rawat`,`tgl_perawatan`,`jam_rawat`)
    REFERENCES `pemeriksaan_ranap` (`no_rawat`,`tgl_perawatan`,`jam_rawat`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_validasi_pr_dokter` FOREIGN KEY (`kd_dokter`)
    REFERENCES `dokter` (`kd_dokter`)
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;
