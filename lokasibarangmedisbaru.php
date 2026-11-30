<?php
include 'koneksi.php';

// ==========================================
// 1. BACKEND HANDLER: SMART LOCAL NLP AGENT
// ==========================================
function prosesQueryAsistenLokal($query_raw, $koneksi) {
    $query = strtolower(trim($query_raw));
    
    // 1. Ambil daftar bangsal untuk dicocokkan
    $q_bangsal = mysqli_query($koneksi, "SELECT kd_bangsal, nm_bangsal FROM bangsal WHERE nm_bangsal IS NOT NULL AND nm_bangsal != '' AND nm_bangsal != '-'");
    $list_bangsal = [];
    if ($q_bangsal) {
        while ($b = mysqli_fetch_assoc($q_bangsal)) {
            $list_bangsal[$b['kd_bangsal']] = $b['nm_bangsal'];
        }
    }
    
    $bangsal_aliases = [
        'gudang obat' => 'GO',
        'gudang farmasi' => 'GO',
        'gudang' => 'GO',
        'depo rawat inap' => 'DRI',
        'depo ranap' => 'DRI',
        'rawat inap' => 'DRI',
        'ranap' => 'DRI',
        'depo igd' => 'DI',
        'depo ok' => 'DO',
        'kamar operasi' => 'DO',
        'depo emergency' => 'DE',
        'depo vct' => 'DV',
        'depo transit' => 'DTR',
        'igd' => 'DI'
    ];
    
    $is_specific_bangsal = false;
    $bangsal_target = '';
    $bangsal_nama = '';
    $matched_bangsal_str = '';
    
    // Cek apakah pengguna menyebutkan bangsal/depo spesifik
    foreach ($bangsal_aliases as $alias => $kd) {
        if (strpos($query, $alias) !== false) {
            $is_specific_bangsal = true;
            $bangsal_target = $kd;
            $bangsal_nama = isset($list_bangsal[$kd]) ? $list_bangsal[$kd] : ucwords($alias);
            $matched_bangsal_str = $alias;
            break;
        }
    }
    
    // 2. Deteksi Maksud (Intent)
    $intent_stok = false;
    $intent_lokasi = false;
    
    $kata_stok = ['stok', 'stock', 'jumlah', 'sisa', 'ada berapa', 'berapa', 'banyaknya', 'total', 'sedia', 'tersedia'];
    $kata_lokasi = ['letak', 'dimana', 'di mana', 'mana', 'posisi', 'rak', 'lemari', 'kotak', 'tempat', 'lokasi', 'taruh', 'ditaruh', 'disimpan'];
    
    foreach ($kata_stok as $ks) {
        if (strpos($query, $ks) !== false) {
            $intent_stok = true;
            break;
        }
    }
    
    foreach ($kata_lokasi as $kl) {
        if (strpos($query, $kl) !== false) {
            $intent_lokasi = true;
            break;
        }
    }
    
    if (!$intent_stok && !$intent_lokasi) {
        $intent_stok = true;
        $intent_lokasi = true;
    }
    
    // 3. Ekstraksi Kata Kunci
    $stop_words = [
        'berapa', 'stok', 'stock', 'jumlah', 'sisa', 'ada', 'banyaknya', 'total', 'sedia', 'tersedia',
        'dimana', 'di mana', 'mana', 'letak', 'posisi', 'rak', 'lemari', 'kotak', 'tempat', 'lokasi',
        'tolong', 'cek', 'cekkan', 'carikan', 'cari', 'lihat', 'tampilkan', 'tanya', 'mau',
        'di', 'pada', 'ke', 'dari', 'yang', 'obat', 'barang', 'medis', 'dong', 'sih', 'kah',
        'apakah', 'bisa', 'gudang', 'depo', 'farmasi', 'rawat', 'inap', 'jalan', 'ranap', 'ralan', 'ya',
        'apa', 'tentang', 'info', 'informasi', 'nggak', 'gak', 'saja', 'semua',
        'kode', 'kd', 'nomor', 'no'
    ];
    
    $query_clean = $query;
    if (!empty($matched_bangsal_str)) {
        $query_clean = str_replace($matched_bangsal_str, ' ', $query_clean);
    }
    // Pertahankan angka dan huruf
    $query_clean = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query_clean);
    
    $tokens = explode(' ', $query_clean);
    $candidate_words = [];
    foreach ($tokens as $t) {
        $t = trim($t);
        if ($t === '' || in_array($t, $stop_words)) continue;
        $candidate_words[] = $t;
    }
    
    $detected_intent = ($intent_stok && $intent_lokasi) ? 'semua' : ($intent_stok ? 'stok' : 'lokasi');
    
    if (empty($candidate_words)) {
        return [
            'status' => 'need_keyword',
            'query' => $query_raw,
            'intent' => $detected_intent,
            'speech' => "Nama obat belum terdeteksi. Silakan sebutkan nama obatnya, misalnya: Berapa stok Amlodipin 5?",
            'text' => "Nama obat belum terdeteksi. Silakan sebutkan nama obat yang ingin dicari.",
            'items' => [],
            'scope' => $is_specific_bangsal ? 'single' : 'multi',
            'bangsal' => $is_specific_bangsal ? $bangsal_nama : 'Semua Depo',
            'kd_bangsal' => $is_specific_bangsal ? $bangsal_target : ''
        ];
    }
    
    // Normalisasi sinonim & bentuk sediaan farmasi
    $form_synonyms = [
        'sirup' => ['syr', 'syrup', 'sirup'],
        'syrup' => ['syr', 'syrup', 'sirup'],
        'syr' => ['syr', 'syrup', 'sirup'],
        'injeksi' => ['inj', 'injeksi'],
        'injek' => ['inj', 'injeksi'],
        'inj' => ['inj', 'injeksi'],
        'infus' => ['infus', 'inf'],
        'inf' => ['infus', 'inf'],
        'tablet' => ['tab', 'tablet'],
        'tab' => ['tab', 'tablet'],
        'tetes' => ['drop', 'drops', 'tetes'],
        'drop' => ['drop', 'drops', 'tetes'],
        'drops' => ['drop', 'drops', 'tetes'],
        'kapsul' => ['caps', 'kapsul', 'cap'],
        'salep' => ['salp', 'salep'],
        'parasetamol' => ['parasetamol', 'paracetamol'],
        'paracetamol' => ['parasetamol', 'paracetamol'],
        'sefiksim' => ['cefixime', 'cefiksim'],
        'cefiksim' => ['cefixime', 'cefiksim'],
        'seftriakson' => ['ceftriaxone', 'seftriakson'],
        'deksametason' => ['dexamethasone', 'deksametason', 'cortidex', 'deksa'],
        'deksa' => ['dexamethasone', 'deksametason', 'cortidex', 'deksa'],
        'ambroksol' => ['ambroxol', 'ambroksol']
    ];
    
    // Bangun kondisi WHERE multi-token
    $where_token_clauses = [];
    $clean_keywords_for_filter = [];
    
    foreach ($candidate_words as $word) {
        if ($word === 'mg' || $word === 'ml' || $word === 'gr' || $word === 'gram') {
            continue;
        }
        $clean_keywords_for_filter[] = $word;
        
        if (isset($form_synonyms[$word])) {
            $syn_parts = [];
            foreach ($form_synonyms[$word] as $syn) {
                $syn_esc = mysqli_real_escape_string($koneksi, $syn);
                $syn_parts[] = "d.nama_brng LIKE '%$syn_esc%'";
            }
            $where_token_clauses[] = "(" . implode(' OR ', $syn_parts) . ")";
        } elseif (preg_match('/^b?\d+$/i', $word)) {
            // Kode barang atau angka dosis (misal: 064, B000000064, 5, 10, 500)
            $num_esc = mysqli_real_escape_string($koneksi, $word);
            $num_padded = strlen($word) === 1 ? '0' . $word : $word;
            $where_token_clauses[] = "(d.kode_brng LIKE '%$num_esc%' OR d.nama_brng LIKE '% $num_esc %' OR d.nama_brng LIKE '% $num_esc%' OR d.nama_brng LIKE '%$num_esc %' OR d.nama_brng LIKE '%$num_esc mg%' OR d.nama_brng LIKE '%$num_padded%')";
        } else {
            $word_esc = mysqli_real_escape_string($koneksi, $word);
            $where_token_clauses[] = "(d.nama_brng LIKE '%$word_esc%' OR d.kode_brng LIKE '%$word_esc%')";
        }
    }
    
    $search_term_combined = implode(' ', $clean_keywords_for_filter);
    $search_term_esc = mysqli_real_escape_string($koneksi, $search_term_combined);
    $where_sql = !empty($where_token_clauses) ? implode(' AND ', $where_token_clauses) : "(d.nama_brng LIKE '%$search_term_esc%' OR d.kode_brng LIKE '%$search_term_esc%')";
    
    // 4. Cari Barang yang Cocok (baik obat aktif maupun nonaktif)
    $sql_barang = "SELECT d.kode_brng, d.nama_brng, d.kode_sat 
                   FROM databarang d 
                   WHERE ($where_sql)
                   ORDER BY 
                       CASE 
                           WHEN d.kode_brng = '$search_term_esc' THEN 1 
                           WHEN d.kode_brng LIKE '%$search_term_esc' THEN 2 
                           WHEN d.kode_brng LIKE '%$search_term_esc%' THEN 3 
                           WHEN d.nama_brng LIKE '$search_term_combined %' THEN 4 
                           WHEN d.nama_brng LIKE '$search_term_combined%' THEN 5 
                           ELSE 6 
                       END,
                       d.kode_brng ASC
                   LIMIT 5";
    $res_barang = mysqli_query($koneksi, $sql_barang);
    $matched_meds = [];
    if ($res_barang) {
        while ($mb = mysqli_fetch_assoc($res_barang)) {
            $matched_meds[] = $mb;
        }
    }
    
    // Fallback kata pertama jika multi-word terlalu ketat
    if (empty($matched_meds) && count($candidate_words) > 1) {
        $first_word = $candidate_words[0];
        if (strlen($first_word) >= 3) {
            $first_esc = mysqli_real_escape_string($koneksi, $first_word);
            $sql_fb = "SELECT d.kode_brng, d.nama_brng, d.kode_sat 
                       FROM databarang d 
                       WHERE (d.nama_brng LIKE '%$first_esc%' OR d.kode_brng LIKE '%$first_esc%')
                       ORDER BY d.kode_brng ASC
                       LIMIT 5";
            $res_fb = mysqli_query($koneksi, $sql_fb);
            if ($res_fb) {
                while ($mb = mysqli_fetch_assoc($res_fb)) {
                    $matched_meds[] = $mb;
                }
            }
        }
    }
    
    if (empty($matched_meds)) {
        $lokasi_txt = $is_specific_bangsal ? "di " . $bangsal_nama : "di semua depo";
        return [
            'status' => 'not_found',
            'query' => $query_raw,
            'keyword' => $search_term_combined,
            'intent' => $detected_intent,
            'scope' => $is_specific_bangsal ? 'single' : 'multi',
            'speech' => "Maaf, obat " . $search_term_combined . " tidak ditemukan " . $lokasi_txt . ".",
            'text' => "Obat <strong>\"" . htmlspecialchars($search_term_combined) . "\"</strong> tidak ditemukan " . htmlspecialchars($lokasi_txt) . ".",
            'items' => [],
            'bangsal' => $is_specific_bangsal ? $bangsal_nama : 'Semua Depo',
            'kd_bangsal' => $is_specific_bangsal ? $bangsal_target : ''
        ];
    }
    
    // 5. Query Stok dan Lokasi untuk varian-varian yang ditemukan
    $items = [];
    
    if ($is_specific_bangsal) {
        $escaped_bangsal = mysqli_real_escape_string($koneksi, $bangsal_target);
        foreach ($matched_meds as $med) {
            $k_brng = mysqli_real_escape_string($koneksi, $med['kode_brng']);
            $sql_stok = "SELECT 
                            '$escaped_bangsal' AS kd_bangsal,
                            '" . mysqli_real_escape_string($koneksi, $bangsal_nama) . "' AS nm_bangsal,
                            COALESCE(l.lokasi, '') AS lokasi,
                            COALESCE(l.stok_minimal_bangsal, 0) AS stok_minimal_bangsal,
                            COALESCE(g.stok, 0) AS stok
                         FROM databarang d
                         LEFT JOIN lokasi_barang_medis l ON d.kode_brng = l.kode_brng AND l.kd_bangsal = '$escaped_bangsal'
                         LEFT JOIN gudangbarang g ON d.kode_brng = g.kode_brng AND g.kd_bangsal = '$escaped_bangsal'
                         WHERE d.kode_brng = '$k_brng'";
            $res_stok = mysqli_query($koneksi, $sql_stok);
            if ($res_stok && $row_stok = mysqli_fetch_assoc($res_stok)) {
                $items[] = array_merge($med, $row_stok);
            }
        }
        
        $count = count($items);
        if ($count == 1) {
            $top = $items[0];
            $stok_val = number_format($top['stok'], 0, ',', '.');
            $lokasi_val = !empty($top['lokasi']) ? "terletak di " . $top['lokasi'] : "lokasi rak belum diatur";
            $speech = "Stok " . $top['nama_brng'] . " di " . $bangsal_nama . " ada " . $stok_val . " " . $top['kode_sat'] . ", " . $lokasi_val . ".";
        } else {
            $variants_summary = [];
            foreach ($items as $it) {
                $lok = !empty($it['lokasi']) ? " (" . $it['lokasi'] . ")" : "";
                $variants_summary[] = $it['nama_brng'] . " stok " . number_format($it['stok'], 0, ',', '.') . " " . $it['kode_sat'] . $lok;
            }
            $speech = "Ditemukan " . $count . " varian di " . $bangsal_nama . ": " . implode(', ', array_slice($variants_summary, 0, 3)) . ".";
        }
        
    } else {
        // PENCARIAN MULTI-DEPO (SEMUA DEPO)
        foreach ($matched_meds as $med) {
            $k_brng = mysqli_real_escape_string($koneksi, $med['kode_brng']);
            $sql_multi = "SELECT 
                            b.kd_bangsal,
                            b.nm_bangsal,
                            COALESCE(g.stok, 0) AS stok,
                            COALESCE(l.lokasi, '') AS lokasi,
                            COALESCE(l.stok_minimal_bangsal, 0) AS stok_minimal_bangsal
                          FROM bangsal b
                          LEFT JOIN gudangbarang g ON b.kd_bangsal = g.kd_bangsal AND g.kode_brng = '$k_brng'
                          LEFT JOIN lokasi_barang_medis l ON b.kd_bangsal = l.kd_bangsal AND l.kode_brng = '$k_brng'
                          WHERE (COALESCE(g.stok, 0) > 0 OR (l.lokasi IS NOT NULL AND l.lokasi != ''))
                          ORDER BY g.stok DESC, b.nm_bangsal ASC";
            $res_multi = mysqli_query($koneksi, $sql_multi);
            $has_depo_row = false;
            if ($res_multi) {
                while ($rm = mysqli_fetch_assoc($res_multi)) {
                    $items[] = array_merge($med, $rm);
                    $has_depo_row = true;
                }
            }
            if (!$has_depo_row) {
                $items[] = array_merge($med, [
                    'kd_bangsal' => 'GO',
                    'nm_bangsal' => 'GUDANG OBAT',
                    'stok' => 0,
                    'lokasi' => '',
                    'stok_minimal_bangsal' => 0
                ]);
            }
        }
        
        $distinct_med_count = count($matched_meds);
        if ($distinct_med_count == 1) {
            $top_med = $matched_meds[0];
            $depo_parts = [];
            foreach ($items as $dp) {
                if ($dp['stok'] > 0 || !empty($dp['lokasi'])) {
                    $p = "di " . $dp['nm_bangsal'] . " ada " . number_format($dp['stok'], 0, ',', '.') . " " . $top_med['kode_sat'];
                    if (!empty($dp['lokasi'])) $p .= " (" . $dp['lokasi'] . ")";
                    $depo_parts[] = $p;
                }
            }
            if (empty($depo_parts)) {
                $speech = "Obat " . $top_med['nama_brng'] . " stoknya kosong di semua depo dan lokasi belum diatur.";
            } else {
                $speech = $top_med['nama_brng'] . " tersedia: " . implode(', ', array_slice($depo_parts, 0, 3)) . ".";
            }
        } else {
            $variant_names = [];
            foreach (array_slice($matched_meds, 0, 3) as $m) {
                $variant_names[] = $m['nama_brng'];
            }
            $speech = "Ditemukan " . $distinct_med_count . " varian untuk " . $search_term_combined . ": " . implode(', ', $variant_names) . ". Silakan sebutkan dosis atau merk spesifik.";
        }
    }
    
    return [
        'status' => 'success',
        'query' => $query_raw,
        'keyword' => $search_term_combined,
        'intent' => $detected_intent,
        'scope' => $is_specific_bangsal ? 'single' : 'multi',
        'speech' => $speech,
        'items' => $items,
        'bangsal' => $is_specific_bangsal ? $bangsal_nama : 'Semua Depo',
        'kd_bangsal' => $is_specific_bangsal ? $bangsal_target : ''
    ];
}

// Endpoint AJAX
if (isset($_REQUEST['ajax_action']) && $_REQUEST['ajax_action'] === 'tanya_asisten') {
    header('Content-Type: application/json; charset=utf-8');
    $query = isset($_POST['query']) ? trim($_POST['query']) : (isset($_GET['query']) ? trim($_GET['query']) : '');
    $response = prosesQueryAsistenLokal($query, $koneksi);
    echo json_encode($response);
    exit;
}

// ==========================================
// 2. LOGIKA STANDAR HALAMAN LOKASI BARANG
// ==========================================

// Fetch list of bangsal for dropdowns
$bangsal_list = [];
$bangsal_query = mysqli_query($koneksi, "SELECT kd_bangsal, nm_bangsal FROM bangsal WHERE nm_bangsal IS NOT NULL AND nm_bangsal != '' AND nm_bangsal != '-' ORDER BY nm_bangsal ASC");
if ($bangsal_query) {
    while ($row_b = mysqli_fetch_assoc($bangsal_query)) {
        $bangsal_list[] = $row_b;
    }
}

// Handle form submission untuk simpan/edit lokasi
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    $kode_brng = mysqli_real_escape_string($koneksi, $_POST['kode_brng']);
    $kd_bangsal = mysqli_real_escape_string($koneksi, $_POST['kd_bangsal']);
    $lokasi = mysqli_real_escape_string($koneksi, $_POST['lokasi']);
    $stok_minimal_bangsal = isset($_POST['stok_minimal_bangsal']) ? mysqli_real_escape_string($koneksi, $_POST['stok_minimal_bangsal']) : 0;
    $original_kd_bangsal = isset($_POST['original_kd_bangsal']) ? mysqli_real_escape_string($koneksi, $_POST['original_kd_bangsal']) : '';
    
    if (!empty($original_kd_bangsal) && $original_kd_bangsal !== $kd_bangsal) {
        $check_existing = mysqli_query($koneksi, "SELECT 1 FROM lokasi_barang_medis WHERE kode_brng = '$kode_brng' AND kd_bangsal = '$original_kd_bangsal'");
        if ($check_existing && mysqli_num_rows($check_existing) > 0) {
            $update_query = "UPDATE lokasi_barang_medis 
                            SET kd_bangsal = '$kd_bangsal', lokasi = '$lokasi', stok_minimal_bangsal = '$stok_minimal_bangsal' 
                            WHERE kode_brng = '$kode_brng' AND kd_bangsal = '$original_kd_bangsal'";
            if (mysqli_query($koneksi, $update_query)) {
                $message = "✅ Data berhasil diperbarui!";
            } else {
                $message = "❌ Gagal memperbarui data: " . mysqli_error($koneksi);
            }
        } else {
            $insert_query = "INSERT INTO lokasi_barang_medis (kode_brng, kd_bangsal, lokasi, stok_minimal_bangsal) 
                            VALUES ('$kode_brng', '$kd_bangsal', '$lokasi', '$stok_minimal_bangsal') 
                            ON DUPLICATE KEY UPDATE 
                            lokasi = VALUES(lokasi),
                            stok_minimal_bangsal = VALUES(stok_minimal_bangsal)";
            if (mysqli_query($koneksi, $insert_query)) {
                $message = "✅ Data berhasil disimpan!";
            } else {
                $message = "❌ Gagal menyimpan data: " . mysqli_error($koneksi);
            }
        }
    } else {
        $insert_query = "INSERT INTO lokasi_barang_medis (kode_brng, kd_bangsal, lokasi, stok_minimal_bangsal) 
                        VALUES ('$kode_brng', '$kd_bangsal', '$lokasi', '$stok_minimal_bangsal') 
                        ON DUPLICATE KEY UPDATE 
                        lokasi = VALUES(lokasi),
                        stok_minimal_bangsal = VALUES(stok_minimal_bangsal)";
        if (mysqli_query($koneksi, $insert_query)) {
            $message = "✅ Data berhasil disimpan!";
        } else {
            $message = "❌ Gagal menyimpan data: " . mysqli_error($koneksi);
        }
    }
}

// Get filter parameters
$search = isset($_GET['search']) ? $_GET['search'] : '';
$show_all = isset($_GET['show_all']) ? $_GET['show_all'] : '';
$filter_bangsal = isset($_GET['filter_bangsal']) ? $_GET['filter_bangsal'] : '';
$filter_lokasi = isset($_GET['filter_lokasi']) ? $_GET['filter_lokasi'] : '';
$tampilkan = isset($_GET['tampilkan']) ? $_GET['tampilkan'] : '';

// Edit form parameters
$edit_mode = false;
$edit_kode_brng = '';
$edit_nama_brng = '';
$edit_kd_bangsal = '';
$edit_lokasi = '';
$edit_stok_minimal = 0;

if (isset($_GET['edit_kode_brng']) && isset($_GET['edit_kd_bangsal'])) {
    $edit_mode = true;
    $edit_kode_brng = mysqli_real_escape_string($koneksi, $_GET['edit_kode_brng']);
    $edit_kd_bangsal = mysqli_real_escape_string($koneksi, $_GET['edit_kd_bangsal']);
    
    $edit_query = "SELECT databarang.nama_brng, lokasi_barang_medis.lokasi, lokasi_barang_medis.stok_minimal_bangsal 
                   FROM databarang 
                   LEFT JOIN lokasi_barang_medis ON databarang.kode_brng = lokasi_barang_medis.kode_brng 
                        AND lokasi_barang_medis.kd_bangsal = '$edit_kd_bangsal'
                   WHERE databarang.kode_brng = '$edit_kode_brng'";
    $edit_result = mysqli_query($koneksi, $edit_query);
    if ($edit_result && $edit_row = mysqli_fetch_assoc($edit_result)) {
        $edit_nama_brng = $edit_row['nama_brng'];
        $edit_lokasi = $edit_row['lokasi'];
        $edit_stok_minimal = $edit_row['stok_minimal_bangsal'];
    }
}

// Preserve search parameters for redirect links
$url_params = http_build_query([
    'search' => $search,
    'show_all' => $show_all,
    'filter_bangsal' => $filter_bangsal,
    'filter_lokasi' => $filter_lokasi,
    'tampilkan' => $tampilkan
]);
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lokasi Barang Medis + AI Voice Assistant (Prototype)</title>
    <style>
        * { box-sizing: border-box; }
        body, table, th, td, input, select, button { font-family: Tahoma, Geneva, Verdana, sans-serif; }
        body { margin: 0; padding: 15px; background: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%); min-height: 100vh; }
        .container { max-width: 100%; background: white; border-radius: 12px; box-shadow: 0 10px 30px rgba(0,0,0,0.25); overflow: hidden; }
        .header { background: linear-gradient(45deg, #0f2027, #203a43, #2c5364); color: white; padding: 25px; text-align: center; }
        .header h1 { margin: 0; font-size: 1.8em; font-weight: bold; }
        .content { padding: 25px; }
        .back-button { margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; }
        .back-button a { display: inline-block; padding: 10px 20px; background: #6c757d; color: white; text-decoration: none; border-radius: 8px; font-weight: bold; transition: all 0.3s ease; }
        .back-button a:hover { background: #5a6268; transform: translateY(-2px); }
        .badge-proto { background: #ffc107; color: #212529; padding: 5px 12px; border-radius: 20px; font-size: 12px; font-weight: bold; }

        /* ========================================= */
        /* AI ASSISTANT CARD STYLING                */
        /* ========================================= */
        .ai-assistant-card {
            background: linear-gradient(135deg, #f0f7ff 0%, #e6f0fa 100%);
            border: 2px solid #b8daff;
            border-radius: 14px;
            padding: 20px;
            margin-bottom: 25px;
            box-shadow: 0 4px 15px rgba(0, 123, 255, 0.08);
            position: relative;
        }
        .ai-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 15px;
            padding-bottom: 12px;
            border-bottom: 1px solid #d0e4f7;
        }
        .ai-title {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .ai-badge-robot {
            font-size: 28px;
            background: white;
            padding: 6px;
            border-radius: 50%;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        .ai-badge-local {
            background: #28a745;
            color: white;
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: bold;
            margin-left: 6px;
            vertical-align: middle;
        }
        .btn-voice-toggle {
            background: white;
            border: 1px solid #007bff;
            color: #007bff;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .btn-voice-toggle.active {
            background: #007bff;
            color: white;
        }
        .ai-input-row {
            display: flex;
            gap: 12px;
            align-items: center;
            flex-wrap: wrap;
        }
        .btn-mic {
            background: linear-gradient(45deg, #e53935, #e35d5b);
            color: white;
            border: none;
            padding: 12px 22px;
            border-radius: 30px;
            font-size: 14px;
            font-weight: bold;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 4px 12px rgba(229, 57, 53, 0.3);
            transition: all 0.3s ease;
        }
        .btn-mic:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 16px rgba(229, 57, 53, 0.4);
        }
        .btn-mic.listening {
            background: linear-gradient(45deg, #ff1744, #d50000);
            animation: pulse-mic 1.2s infinite;
        }
        @keyframes pulse-mic {
            0% { transform: scale(1); box-shadow: 0 0 0 0 rgba(255, 23, 68, 0.7); }
            70% { transform: scale(1.04); box-shadow: 0 0 0 15px rgba(255, 23, 68, 0); }
            100% { transform: scale(1); box-shadow: 0 0 0 0 rgba(255, 23, 68, 0); }
        }
        .ai-text-box {
            flex: 1;
            min-width: 280px;
            display: flex;
            gap: 8px;
        }
        .ai-text-box input {
            flex: 1;
            padding: 12px 16px;
            border: 2px solid #b8daff;
            border-radius: 25px;
            font-size: 14px;
            outline: none;
            transition: all 0.2s ease;
            background: white;
        }
        .ai-text-box input:focus {
            border-color: #007bff;
            box-shadow: 0 0 8px rgba(0, 123, 255, 0.2);
        }
        .btn-send-ai {
            background: #007bff;
            color: white;
            border: none;
            padding: 0 20px;
            border-radius: 25px;
            font-size: 14px;
            font-weight: bold;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .btn-send-ai:hover {
            background: #0056b3;
        }
        .listening-indicator {
            margin-top: 12px;
            padding: 10px 15px;
            background: #fff0f0;
            border-left: 4px solid #e53935;
            border-radius: 6px;
            font-size: 13px;
            color: #c62828;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .interim-transcript {
            color: #333;
            font-style: italic;
            font-weight: bold;
        }
        .ai-quick-chips {
            margin-top: 15px;
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }
        .chip-btn {
            background: white;
            border: 1px solid #cce5ff;
            color: #004085;
            padding: 6px 12px;
            border-radius: 16px;
            font-size: 12px;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .chip-btn:hover {
            background: #007bff;
            color: white;
            border-color: #007bff;
        }

        /* AI Response Balloon */
        .ai-response-area {
            margin-top: 18px;
            animation: fadeIn 0.3s ease;
        }
        .ai-response-card {
            display: flex;
            gap: 12px;
            align-items: flex-start;
        }
        .ai-avatar {
            font-size: 32px;
            background: white;
            padding: 8px;
            border-radius: 50%;
            box-shadow: 0 3px 10px rgba(0,0,0,0.1);
        }
        .ai-bubble {
            background: white;
            border: 1px solid #b8daff;
            border-radius: 12px;
            padding: 16px;
            flex: 1;
            box-shadow: 0 4px 15px rgba(0,0,0,0.05);
        }
        .ai-text-message {
            font-size: 14px;
            color: #1e3c72;
            line-height: 1.6;
            margin-bottom: 12px;
        }
        .ai-item-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 10px;
            margin-bottom: 14px;
        }
        .item-mini-card {
            background: #f8f9fa;
            border: 1px solid #e9ecef;
            border-radius: 8px;
            padding: 10px 12px;
            font-size: 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .item-mini-card .item-name {
            font-weight: bold;
            color: #333;
            margin-bottom: 4px;
        }
        .badge-stok {
            background: #e8f5e9;
            color: #2e7d32;
            padding: 3px 8px;
            border-radius: 6px;
            font-weight: bold;
        }
        .badge-lokasi {
            background: #fff3e0;
            color: #e65100;
            padding: 3px 8px;
            border-radius: 6px;
            font-weight: bold;
        }
        .badge-bangsal {
            background: #e3f2fd;
            color: #0d47a1;
            padding: 3px 8px;
            border-radius: 6px;
            font-weight: bold;
            display: inline-block;
        }
        .ai-action-buttons {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        .btn-action-apply {
            background: #28a745;
            color: white;
            border: none;
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .btn-action-apply:hover {
            background: #218838;
        }
        .btn-action-replay {
            background: #17a2b8;
            color: white;
            border: none;
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .btn-action-replay:hover {
            background: #138496;
        }

        /* ========================================= */
        /* STANDARD STYLES (TABLE & FILTERS)         */
        /* ========================================= */
        .filter-form { background: #f8f9fa; padding: 25px; border-radius: 12px; margin-bottom: 25px; border: 1px solid #e9ecef; }
        .filter-title { font-size: 18px; font-weight: bold; color: #333; margin-bottom: 20px; }
        .filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; margin-bottom: 20px; }
        .filter-group { display: flex; flex-direction: column; gap: 8px; }
        .filter-group label { font-weight: bold; color: #495057; font-size: 14px; }
        .filter-group input, .filter-group select { padding: 12px; border: 2px solid #e9ecef; border-radius: 8px; font-size: 14px; transition: all 0.3s ease; }
        .filter-group input:focus, .filter-group select:focus { outline: none; border-color: #28a745; }
        .filter-actions { display: flex; gap: 15px; justify-content: center; flex-wrap: wrap; }
        .btn { padding: 12px 25px; border: none; border-radius: 8px; font-size: 14px; font-weight: bold; cursor: pointer; transition: all 0.3s ease; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; }
        .btn-primary { background: linear-gradient(45deg, #28a745, #20c997); color: white; }
        .btn-secondary { background: #6c757d; color: white; }
        .btn-success { background: linear-gradient(45deg, #007bff, #0056b3); color: white; }
        .btn:hover { transform: translateY(-2px); }
        .message { padding: 15px; border-radius: 8px; margin-bottom: 20px; font-weight: bold; text-align: center; }
        .message.success { background: #d1edff; color: #0c5460; border: 1px solid #bee5eb; }
        .message.error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .table-container { 
            overflow-x: auto; 
            max-height: 65vh; 
            overflow-y: auto; 
            border-radius: 8px; 
            box-shadow: 0 2px 10px rgba(0,0,0,0.1); 
            margin-top: 20px; 
        }
        table { width: 100%; border-collapse: collapse; background: white; }
        th { 
            position: sticky; 
            top: 0; 
            background: linear-gradient(45deg, #343a40, #495057); 
            color: white; 
            padding: 15px 12px; 
            text-align: left; 
            font-weight: bold; 
            font-size: 13px; 
            white-space: nowrap; 
            z-index: 10;
        }
        td {
            padding: 12px;
            border-bottom: 1px solid #e9ecef;
            color: #495057;
            font-size: 13px;
            vertical-align: middle;
        }
        tr:hover {
            background-color: #f8f9fa;
        }
        .no-data { text-align: center; color: #666; font-style: italic; padding: 40px; background: #f8f9fa; }
        .bangsal-go { background: #20c997; color: white; padding: 4px 8px; border-radius: 4px; font-weight: bold; font-size: 11px; }
        
        .main-grid { margin-top: 20px; }
        
        /* Modal Overlay */
        .modal-overlay { position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.6); display: flex; align-items: center; justify-content: center; z-index: 1000; animation: fadeIn 0.3s ease; padding: 15px; }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        
        /* Form Card inside Modal */
        .form-card { background: #f8f9fa; border: 1px solid #e9ecef; border-radius: 12px; overflow: hidden; box-shadow: 0 10px 30px rgba(0,0,0,0.3); width: 100%; max-width: 450px; animation: slideUp 0.3s ease; }
        @keyframes slideUp { from { transform: translateY(20px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        
        .form-card-header { background: linear-gradient(45deg, #28a745, #20c997); color: white; padding: 15px; font-weight: bold; font-size: 15px; text-align: center; }
        .form-card-body { padding: 20px; }
        .form-group-field { display: flex; flex-direction: column; gap: 6px; margin-bottom: 15px; text-align: left; }
        .form-group-field label { font-weight: bold; font-size: 12px; color: #495057; }
        .form-input-field, .form-select-field, .input-disabled { padding: 10px; border: 2px solid #e9ecef; border-radius: 8px; font-size: 13px; outline: none; transition: all 0.3s ease; width: 100%; box-sizing: border-box; }
        .form-input-field:focus, .form-select-field:focus { border-color: #28a745; }
        .input-disabled { background-color: #e9ecef; color: #6c757d; cursor: not-allowed; }
        .form-card-actions { display: flex; gap: 10px; margin-top: 20px; justify-content: center; }
        
        /* Action buttons in table */
        .btn-action { display: inline-block; padding: 6px 12px; border-radius: 6px; font-size: 11px; font-weight: bold; text-decoration: none; text-align: center; transition: all 0.3s ease; }
        .btn-edit-row { background: #ffc107; color: #212529; }
        .btn-edit-row:hover { background: #e0a800; transform: translateY(-1px); }
        .btn-setup-row { background: #28a745; color: white; }
        .btn-setup-row:hover { background: #218838; transform: translateY(-1px); }
        
        @media (max-width: 768px) {
            body { padding: 10px; }
            .header { padding: 20px 15px; }
            .header h1 { font-size: 1.5em; }
            .content { padding: 15px; }
            .filter-form { padding: 20px 15px; }
            .filter-grid { grid-template-columns: 1fr; }
            th, td { padding: 8px 6px; font-size: 12px; }
            .ai-input-row { flex-direction: column; align-items: stretch; }
            .btn-mic { justify-content: center; }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🏭 Lokasi Barang Medis</h1>
            <p style="margin: 5px 0 0; opacity: 0.85; font-size: 14px;">Dilengkapi Asisten Suara AI Farmasi (Prototype Smart Local NLP)</p>
        </div>
        
        <div class="content">
            <div class="back-button">
                <a href="farmasi.php">← Kembali ke Menu Farmasi</a>
                <span class="badge-proto">🚀 Prototype Version (lokasibarangmedisbaru.php)</span>
            </div>

            <?php if (isset($message)): ?>
                <div class="message <?php echo strpos($message, '✅') !== false ? 'success' : 'error'; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>

            <!-- ============================================== -->
            <!-- AI VOICE & CHAT ASSISTANT (SMART LOCAL NLP)   -->
            <!-- ============================================== -->
            <div class="ai-assistant-card">
                <div class="ai-header">
                    <div class="ai-title">
                        <span class="ai-badge-robot">🤖</span>
                        <div>
                            <h3 style="margin: 0; font-size: 16px; color: #1e3c72;">
                                Asisten Suara AI Farmasi 
                                <span class="ai-badge-local">⚡ Smart Local NLP (Offline & Cepat)</span>
                            </h3>
                            <small style="color: #6c757d;">Tekan tombol mikrofon untuk berbicara atau ketik pertanyaan langsung</small>
                        </div>
                    </div>
                    <div>
                        <button type="button" id="toggleSpeechBtn" class="btn-voice-toggle active" title="Aktifkan/Nonaktifkan Suara Balasan">
                            <span id="speakerIcon">🔊</span> Suara: <strong id="speechStatus">Aktif</strong>
                        </button>
                    </div>
                </div>
                
                <div class="ai-body">
                    <div class="ai-input-row">
                        <button type="button" id="startMicBtn" class="btn-mic" title="Klik lalu mulai berbicara">
                            <span class="mic-icon">🎙️</span>
                            <span id="micLabel">Mulai Bicara</span>
                        </button>
                        
                        <div class="ai-text-box">
                            <input type="text" id="aiQueryInput" placeholder="Bicara lewat mic atau ketik: 'berapa stok amlodipin di gudang?' / 'letak paracetamol'..." />
                            <button type="button" id="sendQueryBtn" class="btn-send-ai">Tanya ➔</button>
                        </div>
                    </div>
                    
                    <!-- Live Voice Listening Indicator -->
                    <div id="listeningIndicator" class="listening-indicator" style="display: none;">
                        <span>🔴</span>
                        <span><strong>Mendengarkan...</strong> Silakan bicara sekarang:</span>
                        <span id="interimTranscript" class="interim-transcript">"..."</span>
                    </div>
                    
                    <!-- Sample Quick Chips -->
                    <div class="ai-quick-chips">
                        <span style="font-size: 12px; font-weight: bold; color: #555;">💡 Contoh Pertanyaan:</span>
                        <button type="button" class="chip-btn" data-query="berapa stok kode 064?">"Berapa stok kode 064?" (Cari Kode)</button>
                        <button type="button" class="chip-btn" data-query="berapa stok amlodipin 5?">"Berapa stok amlodipin 5?"</button>
                        <button type="button" class="chip-btn" data-query="di mana letak abbocath?">"Di mana letak abbocath?"</button>
                        <button type="button" class="chip-btn" data-query="stok paracetamol infus">"Stok paracetamol infus"</button>
                        <button type="button" class="chip-btn" data-query="berapa stok abbocath di depo rawat inap?">"Stok abbocath di depo rawat inap"</button>
                    </div>
                    
                    <!-- AI Response Area -->
                    <div id="aiResponseArea" class="ai-response-area" style="display: none;">
                        <div class="ai-response-card">
                            <div class="ai-avatar">🤖</div>
                            <div class="ai-bubble">
                                <div id="aiResponseText" class="ai-text-message"></div>
                                <div id="aiItemCards" class="ai-item-cards"></div>
                                <div class="ai-action-buttons">
                                    <button type="button" id="btnFilterTable" class="btn-action-apply">🔍 Tampilkan Hasil di Tabel Bawah</button>
                                    <button type="button" id="btnReplayVoice" class="btn-action-replay">🔊 Ulangi Suara Balasan</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Main Grid & Modal -->
            <div class="main-grid">
                <?php if ($edit_mode): ?>
                    <div class="modal-overlay">
                        <div class="form-card">
                            <div class="form-card-header"><?php echo !empty($edit_lokasi) ? '✏️ Edit Lokasi & Stok Min' : '➕ Atur Lokasi & Stok Min'; ?></div>
                            <div class="form-card-body">
                                <form method="POST" action="lokasibarangmedisbaru.php?<?php echo $url_params; ?>">
                                    <input type="hidden" name="action" value="simpan">
                                    <input type="hidden" name="kode_brng" value="<?php echo htmlspecialchars($edit_kode_brng); ?>">
                                    <input type="hidden" name="original_kd_bangsal" value="<?php echo htmlspecialchars($edit_kd_bangsal); ?>">
                                    
                                    <div class="form-group-field">
                                        <label>📦 Kode Barang</label>
                                        <input type="text" class="input-disabled" value="<?php echo htmlspecialchars($edit_kode_brng); ?>" readonly>
                                    </div>
                                    
                                    <div class="form-group-field">
                                        <label>🏷️ Nama Barang</label>
                                        <textarea class="input-disabled" style="resize: none; height: 60px;" disabled><?php echo htmlspecialchars($edit_nama_brng); ?></textarea>
                                    </div>
                                    
                                    <div class="form-group-field">
                                        <label>🏥 Nama Bangsal</label>
                                        <select name="kd_bangsal" class="form-select-field">
                                            <?php foreach ($bangsal_list as $b): ?>
                                                <option value="<?php echo htmlspecialchars($b['kd_bangsal']); ?>" <?php echo ($edit_kd_bangsal == $b['kd_bangsal']) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($b['nm_bangsal'] . ' (' . $b['kd_bangsal'] . ')'); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    
                                    <div class="form-group-field">
                                        <label>📍 Nama Lokasi</label>
                                        <input type="text" name="lokasi" class="form-input-field" value="<?php echo htmlspecialchars($edit_lokasi); ?>" placeholder="Contoh: Rak A-1..." required>
                                    </div>
                                    
                                    <div class="form-group-field">
                                        <label>📊 Stok Minimal</label>
                                        <input type="number" name="stok_minimal_bangsal" class="form-input-field" value="<?php echo (int)$edit_stok_minimal; ?>" min="0" required>
                                    </div>
                                    
                                    <div class="form-card-actions">
                                        <button type="submit" class="btn btn-primary" style="padding: 10px 20px;">💾 Simpan</button>
                                        <a href="lokasibarangmedisbaru.php?<?php echo $url_params; ?>" class="btn btn-secondary" style="padding: 10px 20px;">❌ Batal</a>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
                
                <!-- Main Content Area: Filter & Table -->
                <div class="right-content">
                    <form method="GET" class="filter-form" id="mainFilterForm">
                        <div class="filter-title">🔍 Filter Data Barang</div>
                
                        <div class="filter-grid">
                            <div class="filter-group">
                                <label for="search">🔍 Cari Barang</label>
                                <input type="text" id="search" name="search" placeholder="Kode atau nama barang..." value="<?php echo htmlspecialchars($search); ?>">
                            </div>
                            
                            <div class="filter-group">
                                <label for="show_all">📋 Tampilkan</label>
                                <select id="show_all" name="show_all">
                                    <option value="">Hanya dengan filter</option>
                                    <option value="1" <?php echo ($show_all == '1') ? 'selected' : ''; ?>>Semua barang</option>
                                    <option value="has_location" <?php echo ($show_all == 'has_location') ? 'selected' : ''; ?>>Yang sudah ada lokasi</option>
                                    <option value="no_location" <?php echo ($show_all == 'no_location') ? 'selected' : ''; ?>>Yang belum ada lokasi</option>
                                </select>
                            </div>
                            
                            <div class="filter-group">
                                <label for="filter_bangsal">🏥 Filter Bangsal</label>
                                <select id="filter_bangsal" name="filter_bangsal">
                                    <option value="">-- Semua Bangsal --</option>
                                    <?php foreach ($bangsal_list as $b): ?>
                                        <option value="<?php echo htmlspecialchars($b['kd_bangsal']); ?>" <?php echo ($filter_bangsal == $b['kd_bangsal']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($b['nm_bangsal'] . ' (' . $b['kd_bangsal'] . ')'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="filter-group">
                                <label for="filter_lokasi">📍 Filter Lokasi</label>
                                <input type="text" id="filter_lokasi" name="filter_lokasi" placeholder="Cari lokasi spesifik..." value="<?php echo htmlspecialchars($filter_lokasi); ?>">
                            </div>
                        </div>
                        
                        <div class="filter-actions">
                            <button type="submit" name="tampilkan" value="1" class="btn btn-primary">🔍 Tampilkan Data</button>
                            <a href="lokasibarangmedisbaru.php" class="btn btn-secondary">🔄 Reset Filter</a>
                        </div>
                    </form>

                    <?php
                    if (!empty($tampilkan) || !empty($search) || !empty($show_all) || !empty($filter_bangsal) || !empty($filter_lokasi)) {
                        if (!empty($filter_bangsal)) {
                            $bangsal_escaped = mysqli_real_escape_string($koneksi, $filter_bangsal);
                            $query = "SELECT 
                                        databarang.kode_brng,
                                        databarang.nama_brng,
                                        databarang.kode_sat,
                                        '$bangsal_escaped' as kd_bangsal,
                                        COALESCE(lokasi_barang_medis.lokasi, '') as lokasi,
                                        COALESCE(lokasi_barang_medis.stok_minimal_bangsal, 0) as stok_minimal_bangsal,
                                        COALESCE(gudangbarang.stok, 0) as stok
                                    FROM databarang
                                    LEFT JOIN lokasi_barang_medis ON databarang.kode_brng = lokasi_barang_medis.kode_brng 
                                        AND lokasi_barang_medis.kd_bangsal = '$bangsal_escaped'
                                    LEFT JOIN gudangbarang ON databarang.kode_brng = gudangbarang.kode_brng 
                                        AND gudangbarang.kd_bangsal = '$bangsal_escaped'";
                        } else {
                            $query = "SELECT 
                                        databarang.kode_brng,
                                        databarang.nama_brng,
                                        databarang.kode_sat,
                                        COALESCE(lokasi_barang_medis.kd_bangsal, 'GO') as kd_bangsal,
                                        COALESCE(lokasi_barang_medis.lokasi, '') as lokasi,
                                        COALESCE(lokasi_barang_medis.stok_minimal_bangsal, 0) as stok_minimal_bangsal,
                                        COALESCE(gudangbarang.stok, 0) as stok
                                    FROM databarang
                                    LEFT JOIN lokasi_barang_medis ON databarang.kode_brng = lokasi_barang_medis.kode_brng
                                    LEFT JOIN gudangbarang ON databarang.kode_brng = gudangbarang.kode_brng 
                                        AND COALESCE(lokasi_barang_medis.kd_bangsal, 'GO') = gudangbarang.kd_bangsal";
                        }
                        
                        $where_conditions = [];
                        if (!empty($search)) {
                            $search_escaped = mysqli_real_escape_string($koneksi, $search);
                            $where_conditions[] = "(databarang.kode_brng LIKE '%$search_escaped%' OR databarang.nama_brng LIKE '%$search_escaped%')";
                        }
                        
                        if ($show_all == 'has_location') {
                            $where_conditions[] = "lokasi_barang_medis.lokasi IS NOT NULL AND lokasi_barang_medis.lokasi != ''";
                        } elseif ($show_all == 'no_location') {
                            $where_conditions[] = "(lokasi_barang_medis.lokasi IS NULL OR lokasi_barang_medis.lokasi = '')";
                        }
                        
                        if (!empty($filter_lokasi)) {
                            $lokasi_escaped = mysqli_real_escape_string($koneksi, $filter_lokasi);
                            $where_conditions[] = "lokasi_barang_medis.lokasi LIKE '%$lokasi_escaped%'";
                        }
                        
                        if (!empty($where_conditions)) {
                            $query .= " WHERE " . implode(" AND ", $where_conditions);
                        }
                        
                        $query .= " ORDER BY databarang.nama_brng ASC";
                        
                        $result = mysqli_query($koneksi, $query);
                        
                        if ($result && mysqli_num_rows($result) > 0) {
                            echo '<div style="margin-bottom: 15px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">';
                            echo '<div style="font-weight: bold; color: #495057;">📊 Menampilkan: <span style="color: #28a745;">' . number_format(mysqli_num_rows($result)) . '</span> data barang medis</div>';
                            echo '<button id="copyTableBtn" class="btn btn-success" style="padding: 8px 15px; font-size: 12px;">📋 Copy Tabel</button>';
                            echo '</div>';
                            
                            echo '<div class="table-container" id="tableWrapper">
                                    <table id="tableData">
                                        <thead>
                                            <tr>
                                                <th style="text-align: center;">No</th>
                                                <th>kode_brng</th>
                                                <th>nama_brng</th>
                                                <th style="text-align: center;">kode_sat</th>
                                                <th style="text-align: center;">kd_bangsal</th>
                                                <th style="text-align: right;">Stok</th>
                                                <th style="text-align: right;">Stok Min</th>
                                                <th>Lokasi</th>
                                                <th style="text-align: center;">Aksi</th>
                                            </tr>
                                        </thead>
                                        <tbody>';
                            
                            $no = 1;
                            while ($row = mysqli_fetch_assoc($result)) {
                                $stok = $row['stok'];
                                $stok_min = $row['stok_minimal_bangsal'];
                                $stok_class = $stok < $stok_min ? 'color: #dc3545; font-weight: bold;' : 'color: #28a745; font-weight: bold;';
                                
                                $lokasi_display = !empty($row['lokasi']) ? htmlspecialchars($row['lokasi']) : '<span style="color: #999; font-style: italic;">- Belum diatur -</span>';
                                $aksi_text = !empty($row['lokasi']) ? '✏️ Edit' : '✏️ Atur Lokasi';
                                $aksi_class = !empty($row['lokasi']) ? 'btn-edit-row' : 'btn-setup-row';
                                
                                $edit_url = "lokasibarangmedisbaru.php?edit_kode_brng=" . urlencode($row['kode_brng']) . "&edit_kd_bangsal=" . urlencode($row['kd_bangsal']) . "&" . $url_params;
                                
                                echo "<tr>
                                        <td style='text-align: center; font-weight: bold;'>{$no}</td>
                                        <td>" . htmlspecialchars($row['kode_brng']) . "</td>
                                        <td>" . htmlspecialchars($row['nama_brng']) . "</td>
                                        <td style='text-align: center;'>" . htmlspecialchars($row['kode_sat'] ?: '-') . "</td>
                                        <td style='text-align: center;'><span class='bangsal-go'>" . htmlspecialchars($row['kd_bangsal']) . "</span></td>
                                        <td style='text-align: right; {$stok_class}'>" . number_format($stok) . "</td>
                                        <td style='text-align: right; font-weight: bold; color: #495057;'>" . number_format($stok_min) . "</td>
                                        <td>{$lokasi_display}</td>
                                        <td style='text-align: center;'>
                                            <a href='{$edit_url}' class='btn-action {$aksi_class}'>{$aksi_text}</a>
                                        </td>
                                      </tr>";
                                $no++;
                            }
                            
                            echo '</tbody></table></div>';
                            echo '<div style="margin-top: 20px; text-align: center; padding: 15px; background: #e8f5e8; border-radius: 8px; color: #155724;">
                                    <strong>📊 Total: ' . number_format(mysqli_num_rows($result)) . ' barang medis ditemukan</strong>
                                  </div>';
                        } else {
                            echo '<div class="no-data">
                                    <h3>📭 Tidak ada data ditemukan</h3>
                                    <p>Tidak ada barang yang sesuai dengan filter yang dipilih.</p>
                                  </div>';
                        }
                    } else {
                        echo '<div class="no-data">
                                <h3>🔍 Data Belum Ditampilkan</h3>
                                <p>Silakan gunakan filter pencarian, klik tombol <strong>"🔍 Tampilkan Data"</strong>, atau coba tanyakan pada <strong>Asisten Suara AI</strong> di atas.</p>
                                <br>
                                <div style="text-align: left; max-width: 600px; margin: 0 auto;">
                                    <h4>📋 Fitur Asisten Suara AI Farmasi:</h4>
                                    <ul style="text-align: left; line-height: 1.8;">
                                        <li><strong>Pertanyaan Stok:</strong> <em>"Berapa stok amlodipin di gudang obat?"</em></li>
                                        <li><strong>Pertanyaan Lokasi:</strong> <em>"Di mana letak amlodipin di gudang obat?"</em></li>
                                        <li><strong>Tanya Lintas Bangsal:</strong> <em>"Stok paracetamol di depo rawat inap"</em></li>
                                        <li><strong>Cepat & Mandiri:</strong> Berjalan 100% lokal di server tanpa internet luar.</li>
                                    </ul>
                                </div>
                              </div>';
                    }
                    ?>
                </div> <!-- closing right-content -->
            </div> <!-- closing main-grid -->
            <?php mysqli_close($koneksi); ?>
        </div>
    </div>

    <!-- ============================================== -->
    <!-- JAVASCRIPT: VOICE RECOGNITION & TTS INTEGRATION -->
    <!-- ============================================== -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // State
            let speechEnabled = true;
            let currentSpeechText = '';
            let lastFoundData = null;

            // Elements
            const startMicBtn = document.getElementById('startMicBtn');
            const micLabel = document.getElementById('micLabel');
            const aiQueryInput = document.getElementById('aiQueryInput');
            const sendQueryBtn = document.getElementById('sendQueryBtn');
            const listeningIndicator = document.getElementById('listeningIndicator');
            const interimTranscript = document.getElementById('interimTranscript');
            const aiResponseArea = document.getElementById('aiResponseArea');
            const aiResponseText = document.getElementById('aiResponseText');
            const aiItemCards = document.getElementById('aiItemCards');
            const btnFilterTable = document.getElementById('btnFilterTable');
            const btnReplayVoice = document.getElementById('btnReplayVoice');
            const toggleSpeechBtn = document.getElementById('toggleSpeechBtn');
            const speechStatus = document.getElementById('speechStatus');
            const speakerIcon = document.getElementById('speakerIcon');

            // Speech Synthesis (Text-to-Speech)
            function speakIndonesian(text) {
                if (!speechEnabled || !('speechSynthesis' in window)) return;
                window.speechSynthesis.cancel(); // Hentikan audio sebelumnya jika ada
                
                const utterance = new SpeechSynthesisUtterance(text);
                utterance.lang = 'id-ID';
                utterance.rate = 1.0;
                utterance.pitch = 1.0;

                // Cari voice bahasa indonesia jika ada di sistem
                const voices = window.speechSynthesis.getVoices();
                const idVoice = voices.find(v => v.lang.toLowerCase().includes('id'));
                if (idVoice) utterance.voice = idVoice;

                window.speechSynthesis.speak(utterance);
            }

            // Preload voices
            if ('speechSynthesis' in window) {
                window.speechSynthesis.onvoiceschanged = () => {
                    window.speechSynthesis.getVoices();
                };
            }

            // Toggle Speech Button
            toggleSpeechBtn.addEventListener('click', function() {
                speechEnabled = !speechEnabled;
                if (speechEnabled) {
                    toggleSpeechBtn.classList.add('active');
                    speechStatus.textContent = 'Aktif';
                    speakerIcon.textContent = '🔊';
                } else {
                    window.speechSynthesis.cancel();
                    toggleSpeechBtn.classList.remove('active');
                    speechStatus.textContent = 'Mati';
                    speakerIcon.textContent = '🔇';
                }
            });

            // Replay Voice Button
            btnReplayVoice.addEventListener('click', function() {
                if (currentSpeechText) {
                    speakIndonesian(currentSpeechText);
                }
            });

            // Web Speech API (Speech Recognition)
            const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
            let recognition = null;
            let isListening = false;

            if (SpeechRecognition) {
                recognition = new SpeechRecognition();
                recognition.lang = 'id-ID';
                recognition.interimResults = true;
                recognition.continuous = false;

                recognition.onstart = function() {
                    isListening = true;
                    startMicBtn.classList.add('listening');
                    micLabel.textContent = 'Mendengarkan...';
                    listeningIndicator.style.display = 'flex';
                    interimTranscript.textContent = '"..."';
                };

                recognition.onresult = function(event) {
                    let interim = '';
                    let finalTranscript = '';

                    for (let i = event.resultIndex; i < event.results.length; ++i) {
                        if (event.results[i].isFinal) {
                            finalTranscript += event.results[i][0].transcript;
                        } else {
                            interim += event.results[i][0].transcript;
                        }
                    }

                    if (interim) {
                        interimTranscript.textContent = '"' + interim + '"';
                    }

                    if (finalTranscript) {
                        aiQueryInput.value = finalTranscript;
                        interimTranscript.textContent = '"' + finalTranscript + '"';
                        sendQueryToAI(finalTranscript);
                    }
                };

                recognition.onerror = function(event) {
                    console.warn('Speech recognition error:', event.error);
                    stopListening();
                    if (event.error === 'not-allowed') {
                        showNotification('⚠️ Akses mikrofon belum diizinkan di browser.', 'error');
                    }
                };

                recognition.onend = function() {
                    stopListening();
                };
            } else {
                startMicBtn.title = 'Browser ini belum mendukung Speech Recognition. Gunakan Google Chrome/Edge atau ketik pertanyaan.';
                startMicBtn.addEventListener('click', function() {
                    showNotification('ℹ️ Fitur input suara memerlukan Google Chrome atau Microsoft Edge. Anda dapat mengetik pertanyaan di samping.', 'error');
                });
            }

            function startListening() {
                if (!recognition) return;
                try {
                    recognition.start();
                } catch (e) {
                    recognition.stop();
                }
            }

            function stopListening() {
                isListening = false;
                startMicBtn.classList.remove('listening');
                micLabel.textContent = 'Mulai Bicara';
                listeningIndicator.style.display = 'none';
            }

            startMicBtn.addEventListener('click', function() {
                if (!recognition) return;
                if (isListening) {
                    recognition.stop();
                    stopListening();
                } else {
                    startListening();
                }
            });

            // Send Query to AI
            function sendQueryToAI(queryText) {
                queryText = queryText.trim();
                if (!queryText) return;

                aiResponseArea.style.display = 'block';
                aiResponseText.innerHTML = '⏳ <em>Sedang memproses pertanyaan...</em>';
                aiItemCards.innerHTML = '';

                fetch('lokasibarangmedisbaru.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({
                        ajax_action: 'tanya_asisten',
                        query: queryText
                    })
                })
                .then(response => response.json())
                .then(data => {
                    lastFoundData = data;
                    renderAIResponse(data);
                })
                .catch(error => {
                    console.error('Error querying AI:', error);
                    aiResponseText.innerHTML = '❌ <em>Gagal memproses data asisten lokal.</em>';
                });
            }

            // Render AI Response
            function renderAIResponse(data) {
                currentSpeechText = data.speech || '';
                
                if (data.status === 'success') {
                    const scopeBadge = data.scope === 'multi' 
                        ? '<span style="background: #e8f5e9; color: #2e7d32; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: bold; margin-left: 6px;">🌐 Pencarian Lintas Depo</span>'
                        : '<span style="background: #e3f2fd; color: #0d47a1; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: bold; margin-left: 6px;">📍 Depo: ' + escapeHtml(data.bangsal) + '</span>';
                        
                    aiResponseText.innerHTML = `<strong>Jawaban AI:</strong> ${scopeBadge}<br><div style="margin-top: 6px;">${data.speech}</div>`;
                    
                    // Render mini item cards
                    let cardsHtml = '';
                    if (data.items && data.items.length > 0) {
                        data.items.forEach(item => {
                            const stokNum = parseInt(item.stok, 10).toLocaleString('id-ID');
                            const lokasiTxt = item.lokasi ? item.lokasi : 'Belum diatur';
                            const bangsalTxt = item.nm_bangsal ? item.nm_bangsal : (item.kd_bangsal || 'Gudang Obat');
                            cardsHtml += `
                                <div class="item-mini-card">
                                    <div>
                                        <div class="item-name">${escapeHtml(item.nama_brng)}</div>
                                        <small style="color: #666;">Kode: ${escapeHtml(item.kode_brng)} | Satuan: ${escapeHtml(item.kode_sat || '-')}</small>
                                        <div style="margin-top: 5px;">
                                            <span class="badge-bangsal">🏥 ${escapeHtml(bangsalTxt)}</span>
                                        </div>
                                    </div>
                                    <div style="text-align: right; display: flex; flex-direction: column; gap: 4px;">
                                        <span class="badge-stok">📦 Stok: ${stokNum}</span>
                                        <span class="badge-lokasi">📍 ${escapeHtml(lokasiTxt)}</span>
                                    </div>
                                </div>
                            `;
                        });
                    }
                    aiItemCards.innerHTML = cardsHtml;
                    btnFilterTable.style.display = 'inline-block';
                    btnReplayVoice.style.display = 'inline-block';

                    // Berbicara via TTS
                    speakIndonesian(currentSpeechText);

                } else if (data.status === 'not_found') {
                    aiResponseText.innerHTML = data.text || data.speech;
                    aiItemCards.innerHTML = '';
                    btnFilterTable.style.display = 'none';
                    speakIndonesian(currentSpeechText);
                } else {
                    aiResponseText.innerHTML = data.text || data.speech;
                    aiItemCards.innerHTML = '';
                    btnFilterTable.style.display = 'none';
                    speakIndonesian(currentSpeechText);
                }
            }

            // Button Filter Table: Terapkan hasil ke tabel
            btnFilterTable.addEventListener('click', function() {
                if (!lastFoundData || !lastFoundData.keyword) return;

                const searchInput = document.getElementById('search');
                const bangsalSelect = document.getElementById('filter_bangsal');
                const form = document.getElementById('mainFilterForm');

                searchInput.value = lastFoundData.keyword;
                if (lastFoundData.scope === 'single' && lastFoundData.kd_bangsal) {
                    bangsalSelect.value = lastFoundData.kd_bangsal;
                } else {
                    // Multi-depo: tampilkan semua bangsal
                    bangsalSelect.value = '';
                }

                // Tambahkan hidden input tampilkan = 1 lalu submit
                let hiddenTampilkan = form.querySelector('input[name="tampilkan"]');
                if (!hiddenTampilkan) {
                    hiddenTampilkan = document.createElement('input');
                    hiddenTampilkan.type = 'hidden';
                    hiddenTampilkan.name = 'tampilkan';
                    hiddenTampilkan.value = '1';
                    form.appendChild(hiddenTampilkan);
                }
                form.submit();
            });

            // Input Text Event
            sendQueryBtn.addEventListener('click', function() {
                sendQueryToAI(aiQueryInput.value);
            });
            aiQueryInput.addEventListener('keypress', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    sendQueryToAI(aiQueryInput.value);
                }
            });

            // Quick Chips Event
            document.querySelectorAll('.chip-btn').forEach(btn => {
                btn.addEventListener('click', function() {
                    const query = this.getAttribute('data-query');
                    aiQueryInput.value = query;
                    sendQueryToAI(query);
                });
            });

            // Helper Escape HTML
            function escapeHtml(text) {
                if (!text) return '';
                const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
                return text.replace(/[&<>"']/g, function(m) { return map[m]; });
            }

            // Copy table to clipboard
            const copyBtn = document.getElementById('copyTableBtn');
            if (copyBtn) {
                copyBtn.addEventListener('click', function() {
                    const tableData = document.getElementById('tableData');
                    const range = document.createRange();
                    range.selectNode(tableData);
                    window.getSelection().removeAllRanges();
                    window.getSelection().addRange(range);
                    
                    try {
                        const successful = document.execCommand('copy');
                        if (successful) {
                            showNotification('✅ Tabel berhasil disalin ke clipboard!', 'success');
                        } else {
                            showNotification('❌ Gagal menyalin tabel.', 'error');
                        }
                    } catch (err) {
                        showNotification('❌ Browser tidak mendukung copy tabel otomatis.', 'error');
                    }
                    window.getSelection().removeAllRanges();
                });
            }
            
            // Auto-focus pada input lokasi saat mengedit
            const lokasiInput = document.querySelector('input[name="lokasi"]');
            if (lokasiInput) {
                lokasiInput.focus();
                lokasiInput.select();
            }
            
            // Restore and save scroll position of the table container
            const tableContainer = document.querySelector('.table-container');
            if (tableContainer) {
                const savedScrollTop = sessionStorage.getItem('lokasibarangmedis_scroll');
                if (savedScrollTop !== null) {
                    tableContainer.scrollTop = parseInt(savedScrollTop, 10);
                }
                tableContainer.addEventListener('scroll', function() {
                    sessionStorage.setItem('lokasibarangmedis_scroll', tableContainer.scrollTop);
                });
            }
        });
        
        // Show notification function
        function showNotification(message, type) {
            const notification = document.createElement('div');
            notification.style.cssText = `
                position: fixed;
                top: 20px;
                right: 20px;
                background: ${type === 'success' ? '#28a745' : '#dc3545'};
                color: white;
                padding: 15px 20px;
                border-radius: 8px;
                box-shadow: 0 4px 15px rgba(0,0,0,0.2);
                z-index: 9999;
                font-weight: bold;
                transform: translateX(400px);
                transition: all 0.3s ease;
            `;
            notification.textContent = message;
            document.body.appendChild(notification);
            
            setTimeout(() => notification.style.transform = 'translateX(0)', 100);
            setTimeout(() => {
                notification.style.transform = 'translateX(400px)';
                setTimeout(() => document.body.removeChild(notification), 300);
            }, 3500);
        }
    </script>
</body>
</html>
