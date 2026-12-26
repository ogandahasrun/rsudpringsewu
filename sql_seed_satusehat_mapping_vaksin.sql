-- =========================================================================
-- MAPPING VAKSIN SATUSEHAT (satu_sehat_mapping_vaksin <-> databarang)
-- RSUD Pringsewu (Database: sik)
-- Sumber Kode: Kemenkes KFA v2 API & satu_sehat_mapping_obat (terverifikasi)
-- Catatan: Panjang vaksin_display dibatasi <= 80 karakter sesuai varchar(80)
-- =========================================================================

START TRANSACTION;

-- =========================================================================
-- BAGIAN 1: VAKSIN AKTIF (IMUNISASI) — 11 ITEM DI databarang
-- =========================================================================
INSERT INTO satu_sehat_mapping_vaksin (
    kode_brng, vaksin_code, vaksin_system, vaksin_display,
    route_code, route_system, route_display,
    dose_quantity_code, dose_quantity_system, dose_quantity_unit
) VALUES
-- 1. Vaksin Hepatitis B / HB0 (Aktif & sering dipakai)
('B000001848', '93026075', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin Hepatitis B Surface Antigen Recombinant 10 mcg Injeksi',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL'),

('B000007990', '93026075', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin Hepatitis B Surface Antigen Recombinant 10 mcg Injeksi',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL'),

('B000002547', '93026075', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin Hepatitis B Surface Antigen Recombinant 10 mcg Injeksi',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL'),

-- 2. Vaksin Anti Rabies - Verorab (1 aktif + 2 historis)
('B000000386', '93023058', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin Lyssavirus rabies Wistar Strain Pm-1503-3M 3,25 IU Serbuk Injeksi',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL'),

('B000001712', '93023058', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin Lyssavirus rabies Wistar Strain Pm-1503-3M 3,25 IU Serbuk Injeksi',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL'),

('B000000795', '93023058', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin Lyssavirus rabies Wistar Strain Pm-1503-3M 3,25 IU Serbuk Injeksi',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL'),

-- 3. Vaksin Anak Historis (Infanrix, Rotarix Oral, Synflorix PCV10)
('B000001769', '93023157', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin DTaP-IPV-Hib 0,5 mL Suspensi Injeksi (INFANRIX-IPV+HIB)',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL'),

('B000001733', '93015238', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin Rotavirus Strain G1P[8] RIX4414 1,5 mL Suspensi Oral (ROTARIX)',
 'O', 'http://www.whocc.no/atc', 'Oral', 'mL', 'http://unitsofmeasure.org', 'mL'),

('B000001706', '93023156', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin Pneumokokus Konjugasi 10-Valen 0,5 mL Suspensi Injeksi (SYNFLORIX)',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL'),

-- 4. Vaksin COVID-19 Historis (CoronaVac & Moderna)
('B000001880', '93004956', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin SARS-COV-2 Inactivated 3 mcg/0,5 mL Injeksi (CORONAVAC)',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL'),

('B000007988', '93023040', 'http://sys-ids.kemkes.go.id/kfa', 'Vaksin SARS-COV-2 mRNA-1273 100 mcg/0,5 mL Injeksi (MODERNA)',
 'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL')

-- =========================================================================
-- BAGIAN 2 (OPSIONAL): IMUNOGLOBULIN / SERUM PASIF (HBIG, TETAGAM, ATS)
-- Hapus komentar (--) di bawah ini HANYA jika RSUD Pringsewu ingin mengirim
-- HBIG / Tetagam / ATS sebagai resource Immunization ke SATUSEHAT.
-- (Secara klinis biasanya dikirim sebagai MedicationDispense/Administration,
--  kecuali HBIG bayi baru lahir ibu HBsAg+ bila dibutuhkan modul Imunisasi.)
-- =========================================================================
-- ,('B000002847', '93025865', 'http://sys-ids.kemkes.go.id/kfa', 'Serum Anti Hepatitis B Human Immunoglobulin 220 IU/mL Injeksi (HYPERHEP B)',
--   'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL')
-- ,('B000001209', '93008362', 'http://sys-ids.kemkes.go.id/kfa', 'Serum Anti Clostridium tetani Human Immunoglobulin 250 IU/mL (TETAGAM P)',
--   'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL')
-- ,('B000001968', '93015691', 'http://sys-ids.kemkes.go.id/kfa', 'Serum Anti Clostridium tetani Equine 1500 IU/mL Injeksi (BIOFARMA)',
--   'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL')
-- ,('B000001965', '93015691', 'http://sys-ids.kemkes.go.id/kfa', 'Serum Anti Clostridium tetani Equine 1500 IU/mL Injeksi (BIOFARMA)',
--   'inj.intramuscular', 'http://www.whocc.no/atc', 'Injection, intramuscular', 'mL', 'http://unitsofmeasure.org', 'mL')

ON DUPLICATE KEY UPDATE
    vaksin_code          = VALUES(vaksin_code),
    vaksin_system        = VALUES(vaksin_system),
    vaksin_display       = VALUES(vaksin_display),
    route_code           = VALUES(route_code),
    route_system         = VALUES(route_system),
    route_display        = VALUES(route_display),
    dose_quantity_code   = VALUES(dose_quantity_code),
    dose_quantity_system = VALUES(dose_quantity_system),
    dose_quantity_unit   = VALUES(dose_quantity_unit);

COMMIT;
