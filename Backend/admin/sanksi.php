<?php
session_start();
date_default_timezone_set('Asia/Jakarta');

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
  header("Location: ../auth/login.php");
  exit;
}

require_once '../config/koneksi.php';

// ---------- Filter params ----------
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';
if (!in_array($filter_status, ['aktif', 'selesai'], true)) $filter_status = '';

$filter_jenis = isset($_GET['jenis']) ? trim($_GET['jenis']) : '';

function parseTanggal($v) {
  return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
}
$dari   = parseTanggal(isset($_GET['dari'])   ? trim($_GET['dari'])   : '');
$sampai = parseTanggal(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');

$label_rentang = '';
if ($dari !== '' || $sampai !== '') {
  $label_rentang = ($dari   !== '' ? date('d/m/Y', strtotime($dari))   : '...')
    . ' s/d ' . ($sampai !== '' ? date('d/m/Y', strtotime($sampai)) : '...');
}

// ---------- Daftar jenis sanksi untuk filter ----------
$daftar_jenis = ['Terlambat', 'Tepat Waktu'];
if (!in_array($filter_jenis, $daftar_jenis, true)) $filter_jenis = '';

// ---------- Build query ----------
$where_clauses = [];
$params = [];

if ($search !== '') {
  $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search OR s.jenis_tanggungan ILIKE :search)";
  $params[':search'] = "%$search%";
}
if ($filter_status === 'aktif') {
  $where_clauses[] = "CURRENT_DATE BETWEEN s.tgl_mulai AND s.tgl_selesai";
} elseif ($filter_status === 'selesai') {
  $where_clauses[] = "CURRENT_DATE > s.tgl_selesai";
}
if ($filter_jenis !== '') {
  if ($filter_jenis === 'Terlambat') {
    // Menampilkan yang memiliki total keterlambatan > 0
    $where_clauses[] = "(SELECT COUNT(*) FROM peminjaman p WHERE p.id_peminjam = pm.id_peminjam AND p.status_keterlambatan = 'Terlambat') > 0";
  } elseif ($filter_jenis === 'Tepat Waktu') {
    // Menampilkan yang tidak pernah terlambat
    $where_clauses[] = "(SELECT COUNT(*) FROM peminjaman p WHERE p.id_peminjam = pm.id_peminjam AND p.status_keterlambatan = 'Terlambat') = 0";
  }
}
// Rentang tanggal periode suspen (overlap)
if ($dari !== '') {
  $where_clauses[] = "s.tgl_selesai >= :dari";
  $params[':dari'] = $dari;
}
if ($sampai !== '') {
  $where_clauses[] = "s.tgl_mulai <= :sampai";
  $params[':sampai'] = $sampai;
}

$where_sql = count($where_clauses) > 0 ? "WHERE " . implode(" AND ", $where_clauses) : "";

try {
  $sql = "SELECT s.*, pm.nama, pm.no_identitas,
          (SELECT COUNT(*) FROM peminjaman p WHERE p.id_peminjam = pm.id_peminjam AND p.status_keterlambatan = 'Terlambat') as total_terlambat
          FROM sanksi s
          JOIN peminjam pm ON s.id_peminjam = pm.id_peminjam
          $where_sql
          ORDER BY s.tgl_selesai DESC";
  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  $sanksi = $stmt->fetchAll();
} catch (PDOException $e) {
  die("Error mengambil data sanksi: " . $e->getMessage());
}

$bulan_indo = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];

// Format periode: "03–06 Okt 2026", "28 Sep–05 Okt 2026"
function formatPeriode($mulai, $selesai, $bulan)
{
  $d1 = date('d', $mulai);
  $d2 = date('d', $selesai);
  $m1 = $bulan[(int) date('n', $mulai)];
  $m2 = $bulan[(int) date('n', $selesai)];
  $y1 = date('Y', $mulai);
  $y2 = date('Y', $selesai);
  $en = '–';
  if ($y1 !== $y2) return $d1 . ' ' . $m1 . ' ' . $y1 . $en . $d2 . ' ' . $m2 . ' ' . $y2;
  if ($m1 !== $m2) return $d1 . ' ' . $m1 . $en . $d2 . ' ' . $m2 . ' ' . $y2;
  return $d1 . $en . $d2 . ' ' . $m2 . ' ' . $y2;
}

/**
 * Hitung info tampilan sanksi (Keterangan + Periode).
 * Return: [ket_class, ket_text, periode_text, is_aktif]
 */
function sanksiInfo($row, $bulan_indo)
{
  $tgl_mulai   = strtotime($row['tgl_mulai']);
  $tgl_selesai = strtotime($row['tgl_selesai']);

  $is_aktif    = ($tgl_selesai >= strtotime(date('Y-m-d')));
  $is_permanen = ($row['jenis_tanggungan'] === 'Suspen permanen');

  if ($is_aktif) {
    $ket_class = 'chip-bad';
    $ket_text  = $row['jenis_tanggungan'];
  } else {
    $ket_class = 'chip-ok';
    $ket_text  = 'Selesai';
  }

  if (!$is_aktif) {
    $periode_text = 'Selesai';
  } elseif ($is_permanen) {
    $periode_text = date('d', $tgl_mulai) . ' ' . $bulan_indo[(int) date('n', $tgl_mulai)] . ' ' . date('Y', $tgl_mulai) . ' – Permanen';
  } else {
    $periode_text = formatPeriode($tgl_mulai, $tgl_selesai, $bulan_indo);
  }

  return [$ket_class, $ket_text, $periode_text, $is_aktif];
}

$NAMA_STATUS = ['' => 'Semua status', 'aktif' => 'Suspen Aktif', 'selesai' => 'Selesai'];
$judul_panel = 'Rekap Sanksi';
if ($filter_status === 'aktif')       $judul_panel = 'Suspen Aktif';
elseif ($filter_status === 'selesai') $judul_panel = 'Suspen Selesai';

// Ringkasan filter aktif (untuk judul hasil ekspor)
$info_filter = [];
if ($label_rentang !== '') $info_filter[] = 'Periode: ' . $label_rentang;
if ($filter_status !== '') $info_filter[] = 'Status: ' . $NAMA_STATUS[$filter_status];
if ($filter_jenis !== '')  $info_filter[] = 'Jenis: ' . $filter_jenis;
if ($search !== '')        $info_filter[] = 'Pencarian: ' . $search;

// ---------- Ekspor (xls / csv / pdf) ----------
if (isset($_GET['export'])) {
  if (ob_get_length()) ob_end_clean();
  $tipe = in_array($_GET['export'], ['csv', 'pdf'], true) ? $_GET['export'] : 'xls';
  $filename = "Sanksi_GOWES_" . date('Ymd_His') . "." . $tipe;

  // Header kolom
  $kolom = ['No', 'Nomor Identitas', 'Nama', 'Status Terlambat', 'Keterangan', 'Periode Suspen'];

  // Siapkan baris data (pakai helper yang sama dgn tabel)
  $baris = [];
  $no = 1;
  foreach ($sanksi as $row) {
    [, $ket_text, $periode_text] = sanksiInfo($row, $bulan_indo);
    $baris[] = [
      $no++,
      $row['no_identitas'],
      $row['nama'],
      (int) $row['total_terlambat'] . ' kali',
      $ket_text,
      $periode_text,
    ];
  }

  if ($tipe === 'csv') {
    header("Content-Type: text/csv; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, $kolom, ';', '"', '\\');
    foreach ($baris as $r) {
      // Nomor identitas dipaksa text di Excel
      $r[1] = '="' . $r[1] . '"';
      fputcsv($out, $r, ';', '"', '\\');
    }
    fclose($out);
    exit;
  }

  if ($tipe === 'pdf') {
    header("Content-Type: text/html; charset=utf-8");
    echo "<!doctype html><html lang='id'><head><meta charset='utf-8'><title>Sanksi GOWES</title>";
    echo "<style>@page{size:A4 landscape;margin:14mm}body{font-family:Arial,sans-serif;color:#1e293b;font-size:12px}h2{text-align:center;margin:0 0 4px}p{text-align:center;margin:2px 0;color:#475569}table{border-collapse:collapse;width:100%;margin-top:14px}th{background:#3b2fa6;color:#fff;border:1px solid #334155;padding:8px;text-align:center}td{border:1px solid #cbd5e1;padding:6px 8px}.c{text-align:center}thead{display:table-header-group}tr{page-break-inside:avoid}</style></head><body onload='window.print()'>";
    echo "<h2>REKAP SANKSI GOWES</h2>";
    echo "<p>Dicetak pada: " . date('d/m/Y H:i') . " WIB</p>";
    if ($info_filter) echo "<p>" . htmlspecialchars(implode(' | ', $info_filter)) . "</p>";
    echo "<table><thead><tr>";
    foreach ($kolom as $k) echo "<th>" . htmlspecialchars($k) . "</th>";
    echo "</tr></thead><tbody>";
    if ($baris) {
      foreach ($baris as $r) {
        echo "<tr>";
        echo "<td class='c'>" . $r[0] . "</td>";
        echo "<td class='c'>" . htmlspecialchars($r[1]) . "</td>";
        echo "<td>" . htmlspecialchars($r[2]) . "</td>";
        echo "<td class='c'>" . htmlspecialchars($r[3]) . "</td>";
        echo "<td class='c'>" . htmlspecialchars($r[4]) . "</td>";
        echo "<td class='c'>" . htmlspecialchars($r[5]) . "</td>";
        echo "</tr>";
      }
    } else {
      echo "<tr><td colspan='" . count($kolom) . "' class='c'>Tidak ada data.</td></tr>";
    }
    echo "</tbody></table></body></html>";
    exit;
  }

  // XLS (HTML-based, kompatibel Excel)
  header("Content-Type: application/vnd.ms-excel; charset=utf-8");
  header("Content-Disposition: attachment; filename=\"$filename\"");
  header("Pragma: no-cache");
  header("Expires: 0");
  echo "<html xmlns:o='urn:schemas-microsoft-com:office:office' xmlns:x='urn:schemas-microsoft-com:office:excel' xmlns='http://www.w3.org/TR/REC-html40'>";
  echo "<head><meta http-equiv='Content-type' content='text/html;charset=utf-8' /><style>table{border-collapse:collapse;font-family:sans-serif;width:100%;}th{background-color:#3b2fa6;color:#ffffff;border:1px solid #334155;padding:10px;text-align:center;}td{border:1px solid #cbd5e1;padding:8px;text-align:left;}.text-center{text-align:center;}.text-bold{font-weight:bold;}</style></head><body>";
  echo "<h3 style='text-align:center;'>REKAP SANKSI GOWES</h3>";
  echo "<p style='text-align:center;'>Dicetak pada: " . date('d/m/Y H:i') . " WIB</p>";
  foreach ($info_filter as $inf) echo "<p style='text-align:center;'>Filter " . htmlspecialchars($inf) . "</p>";
  echo "<table><thead><tr>";
  foreach ($kolom as $k) echo "<th>" . htmlspecialchars($k) . "</th>";
  echo "</tr></thead><tbody>";
  foreach ($baris as $r) {
    echo "<tr>";
    echo "<td class='text-center'>" . $r[0] . "</td>";
    echo "<td class='text-center text-bold'>&nbsp;" . htmlspecialchars($r[1]) . "</td>";
    echo "<td class='text-bold'>" . htmlspecialchars($r[2]) . "</td>";
    echo "<td class='text-center'>" . htmlspecialchars($r[3]) . "</td>";
    echo "<td class='text-center'>" . htmlspecialchars($r[4]) . "</td>";
    echo "<td class='text-center'>" . htmlspecialchars($r[5]) . "</td>";
    echo "</tr>";
  }
  if (!$baris) echo "<tr><td colspan='" . count($kolom) . "' class='text-center'>Tidak ada data.</td></tr>";
  echo "</tbody></table></body></html>";
  exit;
}
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sanksi · GOWES</title>
  <link rel="icon" href="../img/logo.png">

  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">
  <link rel="stylesheet" href="../assets/css/loader.css">
  <link rel="stylesheet" href="../assets/css/custom.css">

  <style>
    /* ---------- Tabel sanksi: lebar kolom terkunci & sejajar (desktop) ---------- */
    @media (min-width: 769px) {
      #tblSanksi {
        width: 100%;
        table-layout: fixed;
        border-collapse: collapse;
      }
      #tblSanksi th,
      #tblSanksi td {
        padding: 14px 16px !important;
        text-align: left !important;
        vertical-align: middle;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
      }
      #tblSanksi .c { text-align: center !important; }
    }

    /* ---------- Header yang bisa diurutkan: padding sama dengan sel isi ---------- */
    #tblSanksi th.sortable { padding: 0 !important; }
    #tblSanksi th.sortable .sort-btn {
      display: flex;
      align-items: center;
      justify-content: flex-start;
      gap: 6px;
      width: 100%;
      padding: 14px 16px;
      border: none;
      background: transparent;
      font: inherit;
      color: inherit;
      cursor: pointer;
      white-space: nowrap;
    }
    #tblSanksi th.c .sort-btn { justify-content: center; }
    #tblSanksi th.sortable .sort-btn:hover { color: var(--gw-accent, #3b2fa6); }
    #tblSanksi th.sortable .sort-btn:focus-visible {
      outline: 2px solid var(--gw-accent, #3b2fa6);
      outline-offset: -2px;
      border-radius: 6px;
    }
    #tblSanksi .sort-ico {
      width: 14px; height: 14px; flex: 0 0 auto;
      opacity: .55;
      transition: transform .2s ease, opacity .2s ease;
    }
    #tblSanksi th[aria-sort="ascending"] .sort-ico { transform: scaleY(-1); }
    #tblSanksi th[aria-sort="ascending"] .sort-btn,
    #tblSanksi th[aria-sort="descending"] .sort-btn { color: var(--gw-accent, #3b2fa6); font-weight: 700; }
    #tblSanksi th[aria-sort="ascending"] .sort-ico,
    #tblSanksi th[aria-sort="descending"] .sort-ico { opacity: 1; }

    #tblSanksi td .chip {
      display: inline-flex !important;
      align-items: center;
      justify-content: center;
      height: 26px !important;
      padding: 0 14px !important;
      line-height: 1 !important;
      font-size: 11.5px;
      vertical-align: middle;
      box-sizing: border-box;
    }
    #tblSanksi td.id { font-weight: 700; font-variant-numeric: tabular-nums; }

    /* ---------- Toolbar ---------- */
    .tools { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .tools .tool-search {
      display: inline-flex; align-items: center; gap: 8px;
      height: 36px; padding: 0 12px;
      background: #fff !important;
      border: 1.5px solid var(--gw-accent, #3b2fa6) !important;
      border-radius: 10px;
      color: var(--gw-accent, #3b2fa6);
    }
    .tools .tool-search svg { width: 16px; height: 16px; flex: 0 0 auto; }
    .tools .tool-search input {
      width: 190px;
      border: none !important; outline: none;
      background: transparent !important;
      box-shadow: none !important;
      font-size: 13px;
      color: var(--gw-text, #1b1850);
    }
    .tools .filter-btn,
    .tools .ekspor {
      height: 36px;
      border-radius: 10px;
      font-size: 12.5px;
      font-weight: 700;
    }

    /* ---------- Empty state mobile ---------- */
    @media (max-width: 768px) {
      .row-kosong td {
        position: sticky !important;
        left: 0 !important;
        width: calc(100vw - 64px) !important;
        max-width: 100% !important;
        display: block !important;
        text-align: center !important;
        padding: 40px 20px !important;
        white-space: normal !important;
        border-bottom: none !important;
        box-sizing: border-box !important;
      }
    }

    /* ---------- Print ---------- */
    @media print {
      @page { size: A4 landscape; margin: 14mm; }
      .sidebar, .topbar-a .pill, .tools, .fx-aktif, .fx-backdrop, .fx-panel,
      .modal-overlay, .sort-ico { display: none !important; }
      .admin-shell { display: block !important; }
      .main { padding: 0 !important; margin: 0 !important; width: 100% !important; }
      body.admin, body.admin .main, body.admin .panel { background: #fff !important; box-shadow: none !important; }
      body.admin .panel { padding: 0 !important; }
      #tblSanksi th.sortable .sort-btn { padding: 8px 10px; }
    }
  </style>
</head>

<body class="admin" data-peran="admin">
  <div class="admin-shell">
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">
      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Admin / RT POLINEMA</div>
        </div>
        <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
          <span></span><span></span><span></span>
        </label>
      </div>
      <nav class="menu" aria-label="Menu Admin / RT POLINEMA">
        <a href="dashboard.php">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="sanksi.php" class="on">Sanksi</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
        <a href="manajemen-pengguna.php">Manajemen Pengguna</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div>
          <h1>Sanksi</h1>
          <p>Teguran 1: suspen 3 hari · Teguran 2: 1 minggu · Teguran 3: permanen</p>
        </div>
        <span class="pill">Admin - RT POLINEMA</span>
      </header>

      <section class="panel">
        <div class="panel-head">
          <h2><?= htmlspecialchars($judul_panel) ?></h2>
          <div class="tools">
            <!-- Filter form (display:contents supaya anak-anaknya ikut flex .tools) -->
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($filter_status) ?>">
              <input type="hidden" name="jenis"  id="jenisInput"  value="<?= htmlspecialchars($filter_jenis) ?>">
              <input type="hidden" name="dari"   id="dariInput"   value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

              <!-- CARI (tekan Enter untuk mencari) -->
              <label class="tool-search">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none"
                  stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <circle cx="9" cy="9" r="5.5" />
                  <path d="m13.2 13.2 3.6 3.6" />
                </svg>
                <input id="cari" name="search" type="search" placeholder="Cari NIM / Nama"
                  aria-label="Cari NIM, Nama, atau Jenis Sanksi" value="<?= htmlspecialchars($search) ?>">
              </label>
              <button type="submit" hidden tabindex="-1" aria-hidden="true"></button>

              <!-- FILTER -->
              <div class="fx-wrap" id="fxWrap">
                <button type="button" class="btn-sm solid filter-btn" id="fxBtn" aria-expanded="false"
                  aria-controls="fxPanel">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round">
                    <path d="M3 5h18l-7 8v6l-4-2v-4z" />
                  </svg>
                  Filter <span class="fp-badge" id="fxBadge" hidden>0</span>
                </button>

                <div class="fx-backdrop" id="fxBackdrop" hidden></div>

                <div class="fx-panel" id="fxPanel" role="dialog" aria-label="Filter sanksi" hidden>
                  <div class="fx-head">
                    <strong>Filter</strong>
                    <button type="button" class="fx-x" id="fxClose" aria-label="Tutup">&times;</button>
                  </div>

                  <div class="fx-body">
                    <!-- Periode suspen -->
                    <section class="fx-sec">
                      <h3>Periode suspen</h3>
                      <div class="fx-chips" id="fxPreset">
                        <button type="button" class="fx-chip" data-preset="">Semua</button>
                        <button type="button" class="fx-chip" data-preset="hari-ini">Hari ini</button>
                        <button type="button" class="fx-chip" data-preset="kemarin">Kemarin</button>
                        <button type="button" class="fx-chip" data-preset="7">7 hari</button>
                        <button type="button" class="fx-chip" data-preset="30">30 hari</button>
                        <button type="button" class="fx-chip" data-preset="bulan-ini">Bulan ini</button>
                      </div>
                      <div class="fx-dates">
                        <label>Dari <input type="date" id="fxDari"></label>
                        <span class="fx-dash">–</span>
                        <label>Sampai <input type="date" id="fxSampai"></label>
                      </div>
                    </section>

                    <section class="fx-sec">
                      <h3>Status sanksi</h3>
                      <div class="fx-chips" id="fxStatus">
                        <button type="button" class="fx-chip" data-status="">Semua</button>
                        <button type="button" class="fx-chip" data-status="aktif">Suspen Aktif</button>
                        <button type="button" class="fx-chip" data-status="selesai">Selesai</button>
                      </div>
                    </section>

                    <section class="fx-sec fx-two">
                      <label>Jenis sanksi
                        <select id="fxJenis">
                          <option value="">Semua jenis</option>
                          <option value="Terlambat">Terlambat</option>
                          <option value="Tepat Waktu">Tepat Waktu</option>
                        </select>
                      </label>
                    </section>
                  </div>

                  <div class="fx-foot">
                    <span class="fx-info" id="fxInfo">Belum ada filter</span>
                    <button type="button" class="fx-btn ghost" id="fxReset">Atur ulang</button>
                    <button type="button" class="fx-btn" id="fxApply">Terapkan</button>
                  </div>
                </div>
              </div>
            </form>

            <!-- EKSPOR (di luar form, pola sama seperti laporan) -->
            <div class="ekspor-wrap">
              <button type="button" class="btn-sm solid ekspor" data-ekspor-btn aria-haspopup="true"
                aria-expanded="false">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none"
                  stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <path d="M10 3.5v9M6.5 9.5 10 13l3.5-3.5M4 16h12" />
                </svg>
                Ekspor
                <svg class="chev" xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 10 10"
                  fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <path d="m2 3.5 3 3 3-3" />
                </svg>
              </button>
              <ul class="filter-menu ekspor-menu" hidden>
                <li data-fmt="xls">Excel (.xls)</li>
                <li data-fmt="csv">CSV (.csv)</li>
                <li data-fmt="pdf">PDF</li>
              </ul>
            </div>
          </div>
        </div>

        <!-- Chip filter aktif -->
        <div class="fx-aktif" id="fxAktif" hidden></div>

        <div class="table-wrap">
          <table class="tbl" id="tblSanksi">
            <colgroup>
              <col style="width:19%">
              <col style="width:29%">
              <col style="width:16%">
              <col style="width:18%">
              <col style="width:18%">
            </colgroup>
            <thead>
              <tr>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Nomor Identitas<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Nama<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable c" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Status Terlambat<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="c">Keterangan</th>
                <th class="sortable c" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Periode Suspen<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($sanksi) > 0): ?>
                <?php foreach ($sanksi as $row): ?>
                  <?php
                    [$ket_class, $ket_text, $periode_text] = sanksiInfo($row, $bulan_indo);
                    $tgl_mulai = strtotime($row['tgl_mulai']);
                  ?>
                  <tr>
                    <td class="id" data-label="Nomor Identitas"><?= htmlspecialchars($row['no_identitas']) ?></td>
                    <td data-label="Nama" title="<?= htmlspecialchars($row['nama']) ?>"><?= htmlspecialchars($row['nama']) ?></td>
                    <td class="c" data-label="Status Terlambat" data-v="<?= (int) $row['total_terlambat'] ?>"><?= (int) $row['total_terlambat'] ?> kali</td>
                    <td class="c" data-label="Keterangan"><span class="chip <?= $ket_class ?>"><?= htmlspecialchars($ket_text) ?></span></td>
                    <td class="c" data-label="Periode Suspen" data-v="<?= (int) $tgl_mulai ?>"><?= htmlspecialchars($periode_text) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr class="row-kosong">
                  <td colspan="5" class="c" style="color: var(--muted); padding: 30px;">Belum ada data sanksi.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <div class="modal-overlay" id="logoutModal">
    <div class="modal-content">
      <div class="modal-icon">
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
          <polyline points="16 17 21 12 16 7"></polyline>
          <line x1="21" y1="12" x2="9" y2="12"></line>
        </svg>
      </div>
      <h2>Konfirmasi Keluar</h2>
      <p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman admin.</p>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
        <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
      </div>
    </div>
  </div>

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>

  <!-- ========== URUTKAN TABEL ========== -->
  <script>
    (function () {
      'use strict';
      var tabel = document.getElementById('tblSanksi');
      if (!tabel) return;
      var tbody = tabel.querySelector('tbody');
      var semuaTh = Array.prototype.slice.call(tabel.querySelectorAll('thead th'));
      var ths = semuaTh.filter(function (th) { return th.classList.contains('sortable'); });

      function barisData() {
        return Array.prototype.slice.call(tbody.querySelectorAll('tr:not(.row-kosong)'));
      }
      function teks(el) { return (el ? el.textContent : '').replace(/\s+/g, ' ').trim(); }

      function urutkan(th, arah) {
        var idx = semuaTh.indexOf(th);
        var tipe = th.dataset.type;
        var rows = barisData();
        rows.sort(function (a, b) {
          var ca = a.children[idx], cb = b.children[idx], hasil;
          if (tipe === 'num') {
            var na = parseFloat(ca.dataset.v), nb = parseFloat(cb.dataset.v);
            if (isNaN(na)) na = 0;
            if (isNaN(nb)) nb = 0;
            hasil = na - nb;
            if (hasil === 0) hasil = teks(ca).localeCompare(teks(cb), 'id', { numeric: true, sensitivity: 'base' });
          } else {
            hasil = teks(ca).localeCompare(teks(cb), 'id', { numeric: true, sensitivity: 'base' });
          }
          return arah === 'ascending' ? hasil : -hasil;
        });
        rows.forEach(function (r) { tbody.appendChild(r); });
        ths.forEach(function (t) {
          t.setAttribute('aria-sort', t === th ? arah : 'none');
        });
      }

      ths.forEach(function (th) {
        th.querySelector('.sort-btn').addEventListener('click', function () {
          var arah = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
          urutkan(th, arah);
        });
      });
    })();
  </script>

  <!-- ========== EKSPOR (server-side, pola laporan) ========== -->
  <script>
    (function () {
      const formFilter = document.getElementById('filterForm');
      const wrap = document.querySelector('.ekspor-wrap');
      const btn = wrap.querySelector('[data-ekspor-btn]');
      const menu = wrap.querySelector('.ekspor-menu');

      function buka(b) {
        menu.hidden = !b;
        btn.setAttribute('aria-expanded', b ? 'true' : 'false');
      }
      btn.addEventListener('click', function (e) { e.preventDefault(); buka(menu.hidden); });
      menu.querySelectorAll('li').forEach(function (li) {
        li.addEventListener('click', function () {
          const p = new URLSearchParams(new FormData(formFilter));
          Array.from(p.keys()).forEach(function (k) { if (!p.get(k)) p.delete(k); });
          p.set('export', li.dataset.fmt);
          const url = '?' + p.toString();
          buka(false);
          if (li.dataset.fmt === 'pdf') window.open(url, '_blank');
          else window.location.href = url;
        });
      });
      document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) buka(false); });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape') buka(false); });
    })();
  </script>

  <!-- ========== FILTER PANEL ========== -->
  <script>
    (function () {
      'use strict';
      function $(id) { return document.getElementById(id); }
      function on(el, ev, fn) { if (el) el.addEventListener(ev, fn); }

      function init() {
        var form = $('filterForm');
        var wrap = $('fxWrap');
        var btn = $('fxBtn');
        var panel = $('fxPanel');
        var back = $('fxBackdrop');
        if (!wrap || !btn || !panel) return;

        if (back && back.parentNode !== document.body) document.body.appendChild(back);

        var badge = $('fxBadge');
        var inDari = $('fxDari'), inSampai = $('fxSampai');
        var selJenis = $('fxJenis');
        var boxPreset = $('fxPreset'), boxStatus = $('fxStatus'), boxAktif = $('fxAktif');
        var info = $('fxInfo');

        var H = {
          status: $('statusInput'),
          jenis: $('jenisInput'),
          dari: $('dariInput'),
          sampai: $('sampaiInput')
        };
        function hv(k) { return H[k] ? H[k].value : ''; }
        function hs(k, v) { if (H[k]) H[k].value = v; }

        var NAMA_STATUS = { aktif: 'Suspen Aktif', selesai: 'Selesai' };
        var draft = {};

        function pad(n) { return (n < 10 ? '0' : '') + n; }
        function iso(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
        function rentang(p) {
          var t = new Date(), a = new Date();
          if (p === 'hari-ini') return { dari: iso(t), sampai: iso(t) };
          if (p === 'kemarin') { a.setDate(t.getDate() - 1); return { dari: iso(a), sampai: iso(a) }; }
          if (p === '7') { a.setDate(t.getDate() - 6); return { dari: iso(a), sampai: iso(t) }; }
          if (p === '30') { a.setDate(t.getDate() - 29); return { dari: iso(a), sampai: iso(t) }; }
          if (p === 'bulan-ini') return { dari: iso(new Date(t.getFullYear(), t.getMonth(), 1)), sampai: iso(t) };
          return { dari: '', sampai: '' };
        }
        function cantik(s) {
          var p = s.split('-');
          return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
        }
        function teksTanggal(d) {
          var a = d.dari ? cantik(d.dari) : '';
          var b = d.sampai ? cantik(d.sampai) : '';
          if (a && b) {
            if (d.dari === d.sampai) return cantik(d.dari);
            return a + ' – ' + b;
          }
          if (a) return 'Mulai ' + a;
          if (b) return 'Sampai ' + b;
          return '';
        }

        function terapan() {
          return { status: hv('status'), jenis: hv('jenis'), dari: hv('dari'), sampai: hv('sampai') };
        }
        function salin() { draft = terapan(); }
        function jumlah(d) {
          return (d.status ? 1 : 0) + (d.jenis ? 1 : 0) + ((d.dari || d.sampai) ? 1 : 0);
        }
        function pesan(teks, err) {
          if (!info) return;
          info.textContent = teks;
          info.classList.toggle('err', !!err);
        }

        function gambar() {
          if (boxPreset) boxPreset.querySelectorAll('.fx-chip').forEach(function (c) {
            var p = c.dataset.preset, r = rentang(p), aktif;
            if (p === '') aktif = !draft.dari && !draft.sampai;
            else aktif = r.dari === draft.dari && r.sampai === draft.sampai;
            c.classList.toggle('on', aktif);
          });
          if (boxStatus) boxStatus.querySelectorAll('.fx-chip').forEach(function (c) {
            c.classList.toggle('on', c.dataset.status === draft.status);
          });
          if (inDari) { inDari.value = draft.dari; inDari.max = draft.sampai || ''; }
          if (inSampai) { inSampai.value = draft.sampai; inSampai.min = draft.dari || ''; }
          if (selJenis) selJenis.value = draft.jenis;

          var n = jumlah(draft);
          pesan(n ? n + ' filter dipilih' : 'Belum ada filter', false);
        }

        function buka(b) {
          panel.hidden = !b;
          if (back) back.hidden = !b;
          document.body.classList.toggle('fx-open', b);
          btn.setAttribute('aria-expanded', b ? 'true' : 'false');
          if (b) { salin(); gambar(); }
        }

        function kirim(n) {
          n = n || {};
          hs('status', n.status || '');
          hs('jenis', n.jenis || '');
          hs('dari', n.dari || '');
          hs('sampai', n.sampai || '');
          if (form) form.submit();
        }

        function renderAktif() {
          var now = terapan(), n = jumlah(now);
          btn.classList.toggle('active', n > 0);
          if (badge) { badge.textContent = n; badge.hidden = n === 0; }
          if (!boxAktif) return;

          var items = [];
          if (now.dari || now.sampai) items.push({ t: 'Periode: ' + teksTanggal(now), hapus: ['dari', 'sampai'] });
          if (now.status) items.push({ t: 'Status: ' + (NAMA_STATUS[now.status] || now.status), hapus: ['status'] });
          if (now.jenis)  items.push({ t: 'Jenis: ' + now.jenis, hapus: ['jenis'] });

          boxAktif.innerHTML = '';
          boxAktif.hidden = items.length === 0;

          items.forEach(function (it) {
            var el = document.createElement('span');
            el.className = 'fx-tag';
            el.appendChild(document.createTextNode(it.t));
            var x = document.createElement('button');
            x.type = 'button';
            x.setAttribute('aria-label', 'Hapus filter ' + it.t);
            x.innerHTML = '&times;';
            x.addEventListener('click', function () {
              var d = terapan();
              it.hapus.forEach(function (k) { d[k] = ''; });
              kirim(d);
            });
            el.appendChild(x);
            boxAktif.appendChild(el);
          });

          if (items.length > 1) {
            var all = document.createElement('button');
            all.type = 'button';
            all.className = 'fx-clear';
            all.textContent = 'Hapus semua';
            all.addEventListener('click', function () { kirim({}); });
            boxAktif.appendChild(all);
          }
        }

        document.addEventListener('click', function (e) {
          var t = e.target;
          if (!t || !t.closest) return;
          if (t.closest('#fxBtn')) { e.preventDefault(); buka(panel.hidden); return; }
          if (t.closest('#fxClose') || t.closest('#fxBackdrop')) { buka(false); return; }
          if (!panel.hidden && !wrap.contains(t)) buka(false);
        }, true);
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') buka(false); });

        on(boxPreset, 'click', function (e) {
          var c = e.target.closest('.fx-chip'); if (!c) return;
          var r = rentang(c.dataset.preset);
          draft.dari = r.dari; draft.sampai = r.sampai;
          gambar();
        });
        on(boxStatus, 'click', function (e) {
          var c = e.target.closest('.fx-chip'); if (!c) return;
          draft.status = c.dataset.status;
          gambar();
        });
        on(inDari, 'change', function () {
          draft.dari = inDari.value;
          if (draft.dari && draft.sampai && draft.dari > draft.sampai) draft.sampai = draft.dari;
          gambar();
        });
        on(inSampai, 'change', function () {
          draft.sampai = inSampai.value;
          if (draft.dari && draft.sampai && draft.sampai < draft.dari) draft.dari = draft.sampai;
          gambar();
        });
        on(selJenis, 'change', function () { draft.jenis = selJenis.value; gambar(); });

        on($('fxApply'), 'click', function () { kirim(draft); });
        on($('fxReset'), 'click', function () { kirim({}); });

        salin();
        gambar();
        renderAktif();
      }

      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
      else init();
    })();
  </script>
</body>

</html>
