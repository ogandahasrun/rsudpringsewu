<?php
/**
 * Konfigurasi Auto-Sync Permintaan Radiologi -> PACS (order_table)
 * Diperbarui: 2026-12-31 15:21:36 WIB
 */
return array (
  'enabled' => false,
  'trigger_mode' => 'permintaan',
  'interval_seconds' => 15,
  'lookback_days' => 1,
  'cutoff_date' => '2026-12-31',
  'attending_doctor_id' => '',
  'max_batch_per_cycle' => 50,
);
