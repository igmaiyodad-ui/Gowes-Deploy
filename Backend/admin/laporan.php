<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
  header("Location: ../auth/login.php");
  exit;
}
require_once '../config/koneksi.php';

if (!function_exists('labelKondisi')) {
  function labelKondisi($ban, $rem, $rantai, $rangka): array
  {
    $rata = ($ban + $rem + $rantai + $rangka) / 4;
    if ($rata >= 4) return ['Baik', 'chip-ok'];
    if ($rata >= 2.5) return ['Perlu perawatan', 'chip-warn'];
    return ['Rusak', 'chip-bad'];
  }
}

// ---------- Filter params ----------
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$filter_kondisi = isset($_GET['kondisi']) ? trim($_GET['kondisi']) : '';
if (!in_array($filter_kondisi, ['baik', 'perawatan', 'rusak'], true)) {
  $filter_kondisi = '';
}
$filter_unit = isset($_GET['unit']) ? trim($_GET['unit']) : '';

function parseRentang($v) {
  return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}
$dari = parseRentang(isset($_GET['dari']) ? trim($_GET['dari']) : '');
$sampai = parseRentang(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');
$label_rentang = '';
if ($dari !== '' || $sampai !== '') {
  $label_rentang = ($dari !== '' ? date('d/m/Y H:i', strtotime(str_replace('T', ' ', $dari))) : '...')
    . ' s/d ' . ($sampai !== '' ? date('d/m/Y H:i', strtotime(str_replace('T', ' ', $sampai))) : '...');
}

// ---------- Daftar unit untuk filter ----------
try {
  $daftar_unit = $pdo->query("SELECT kode_qr FROM sepeda")->fetchAll(PDO::FETCH_COLUMN);
  usort($daftar_unit, 'strnatcasecmp');
  if (!in_array($filter_unit, $daftar_unit, true)) {
    $filter_unit = '';
  }
} catch (PDOException $e) {
  $daftar_unit = [];
  $filter_unit = '';
}

// ---------- Build query ----------
$where_clauses = [];
$params = [];

if (!empty($search)) {
  $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search OR s.kode_qr ILIKE :search)";
  $params[':search'] = "%$search%";
}
if ($dari !== '') {
  $where_clauses[] = "lk.tgl_lapor >= :dari";
  $params[':dari'] = str_replace('T', ' ', $dari) . ':00';
}
if ($sampai !== '') {
  $dt = new DateTime(str_replace('T', ' ', $sampai));
  $dt->modify('+1 minute');
  $where_clauses[] = "lk.tgl_lapor < :sampai";
  $params[':sampai'] = $dt->format('Y-m-d H:i:s');
}

$avg_sql = "((lk.nilai_ban + lk.nilai_rem + lk.nilai_rantai + lk.nilai_rangka_bodi) / 4.0)";
if ($filter_kondisi === 'baik') {
  $where_clauses[] = "$avg_sql >= 4";
} elseif ($filter_kondisi === 'perawatan') {
  $where_clauses[] = "($avg_sql >= 2.5 AND $avg_sql < 4)";
} elseif ($filter_kondisi === 'rusak') {
  $where_clauses[] = "$avg_sql < 2.5";
}

if ($filter_unit !== '') {
  $where_clauses[] = "s.kode_qr = :unit";
  $params[':unit'] = $filter_unit;
}

$where_sql = count($where_clauses) > 0 ? "WHERE " . implode(" AND ", $where_clauses) : "";

try {
  $sql = "SELECT lk.*, s.kode_qr, pm.no_identitas, pm.nama
            FROM laporan_kondisi lk
            JOIN peminjaman p ON lk.id_peminjaman = p.id_peminjaman
            JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
            JOIN sepeda s ON p.id_sepeda = s.id_sepeda
            $where_sql
            ORDER BY lk.tgl_lapor DESC, lk.id_laporankondisi DESC";
  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  $laporan = $stmt->fetchAll();
} catch (PDOException $e) {
  die("Error mengambil data laporan: " . $e->getMessage());
}

// ---------- Helper format ----------
$label_kondisi = ['' => 'Semua kondisi', 'baik' => 'Baik', 'perawatan' => 'Perlu perawatan', 'rusak' => 'Rusak'];
$bulan_indo = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];

function formatTanggalIndo($dateString) {
  if (!$dateString) return '-';
  $bln = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
  $d = new DateTime($dateString);
  // Array bulan mulai dari indeks 1, jadi tidak perlu dikurangi 1
  return $d->format('d') . ' ' . $bln[(int) $d->format('n')] . ' ' . $d->format('Y');
}

// Ringkasan filter aktif (untuk judul hasil ekspor)
$info_filter = [];
if ($label_rentang !== '') $info_filter[] = 'Waktu: ' . $label_rentang;
if ($filter_kondisi !== '') $info_filter[] = 'Kondisi: ' . $label_kondisi[$filter_kondisi];
if ($filter_unit !== '') $info_filter[] = 'Unit: ' . $filter_unit;
if ($search !== '') $info_filter[] = 'Pencarian: ' . $search;

// ---------- Ekspor (xls / csv / pdf) ----------
if (isset($_GET['export'])) {
  if (ob_get_length()) ob_end_clean();
  $tipe = in_array($_GET['export'], ['csv', 'pdf'], true) ? $_GET['export'] : 'xls';
  $filename = "Laporan_Kondisi_GOWES_" . date('Ymd_His') . "." . $tipe;

  if ($tipe === 'csv') {
    header("Content-Type: text/csv; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['No', 'Tanggal', 'Unit', 'Nama', 'Kondisi', 'Keterangan'], ';', '"', '\\');
    $no = 1;
    foreach ($laporan as $row) {
      [$label, ] = labelKondisi($row['nilai_ban'], $row['nilai_rem'], $row['nilai_rantai'], $row['nilai_rangka_bodi']);
      fputcsv($out, [
        $no++,
        formatTanggalIndo($row['tgl_lapor']),
        $row['kode_qr'],
        $row['nama'],
        $label,
        $row['keterangan'] ?: '-',
      ], ';', '"', '\\');
    }
    fclose($out);
    exit;
  }

  if ($tipe === 'pdf') {
    header("Content-Type: text/html; charset=utf-8");
    echo "<!doctype html><html lang='id'><head><meta charset='utf-8'><title>Laporan Kondisi GOWES</title>";
    echo "<style>@page{size:A4 landscape;margin:14mm}body{font-family:Arial,sans-serif;color:#1e293b;font-size:12px}h2{text-align:center;margin:0 0 4px}p{text-align:center;margin:2px 0;color:#475569}table{border-collapse:collapse;width:100%;margin-top:14px}th{background:#3b2fa6;color:#fff;border:1px solid #334155;padding:8px;text-align:center}td{border:1px solid #cbd5e1;padding:6px 8px}.c{text-align:center}thead{display:table-header-group}tr{page-break-inside:avoid}</style></head><body onload='window.print()'>";
    echo "<h2>LAPORAN KONDISI GOWES</h2>";
    echo "<p>Dicetak pada: " . date('d/m/Y H:i') . " WIB</p>";
    if ($info_filter) echo "<p>" . htmlspecialchars(implode(' | ', $info_filter)) . "</p>";
    echo "<table><thead><tr><th>No</th><th>Tanggal</th><th>Unit</th><th>Nama</th><th>Kondisi</th><th>Keterangan</th></tr></thead><tbody>";
    $no = 1;
    foreach ($laporan as $row) {
      [$label, ] = labelKondisi($row['nilai_ban'], $row['nilai_rem'], $row['nilai_rantai'], $row['nilai_rangka_bodi']);
      echo "<tr><td class='c'>" . $no++ . "</td><td class='c'>" . formatTanggalIndo($row['tgl_lapor']) . "</td><td class='c'>" . htmlspecialchars($row['kode_qr']) . "</td><td class='c'>" . htmlspecialchars($row['nama']) . "</td><td class='c'>" . $label . "</td><td>" . htmlspecialchars($row['keterangan'] ?: '-') . "</td></tr>";
    }
    if (!$laporan) echo "<tr><td colspan='6' class='c'>Tidak ada data.</td></tr>";
    echo "</tbody></table></body></html>";
    exit;
  }

  header("Content-Type: application/vnd.ms-excel; charset=utf-8");
  header("Content-Disposition: attachment; filename=\"$filename\"");
  header("Pragma: no-cache");
  header("Expires: 0");
  echo "<html xmlns:o='urn:schemas-microsoft-com:office:office' xmlns:x='urn:schemas-microsoft-com:office:excel' xmlns='http://www.w3.org/TR/REC-html40'>";
  echo "<head><meta http-equiv='Content-type' content='text/html;charset=utf-8' /><style>table{border-collapse:collapse;font-family:sans-serif;width:100%;}th{background-color:#3b2fa6;color:#ffffff;border:1px solid #334155;padding:10px;text-align:center;}td{border:1px solid #cbd5e1;padding:8px;text-align:left;}.text-center{text-align:center;}.text-bold{font-weight:bold;}</style></head><body>";
  echo "<h3 style='text-align:center;'>LAPORAN KONDISI GOWES</h3>";
  echo "<p style='text-align:center;'>Dicetak pada: " . date('d/m/Y H:i') . " WIB</p>";
  foreach ($info_filter as $inf) echo "<p style='text-align:center;'>Filter " . htmlspecialchars($inf) . "</p>";
  echo "<table><thead><tr><th>No</th><th>Tanggal</th><th>Unit</th><th>Nama</th><th>Kondisi</th><th>Keterangan</th></tr></thead><tbody>";
  $no = 1;
  foreach ($laporan as $row) {
    [$label, ] = labelKondisi($row['nilai_ban'], $row['nilai_rem'], $row['nilai_rantai'], $row['nilai_rangka_bodi']);
    echo "<tr><td class='text-center'>" . $no++ . "</td><td class='text-center'>" . formatTanggalIndo($row['tgl_lapor']) . "</td><td class='text-center text-bold'>" . htmlspecialchars($row['kode_qr']) . "</td><td class='text-center text-bold'>" . htmlspecialchars($row['nama']) . "</td><td class='text-center'>" . $label . "</td><td>" . htmlspecialchars($row['keterangan'] ?: '-') . "</td></tr>";
  }
  if (!$laporan) echo "<tr><td colspan='6' class='text-center'>Tidak ada data.</td></tr>";
  echo "</tbody></table></body></html>";
  exit;
}
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Laporan Kondisi · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">
  <link rel="stylesheet" href="../assets/css/loader.css">
  <link rel="stylesheet" href="../assets/css/custom.css">

  <style>
    /* ---------- Tabel laporan: lebar kolom terkunci & sejajar (desktop) ---------- */
    @media (min-width: 769px) {
      #tblLaporan {
        width: 100%;
        table-layout: fixed;
        border-collapse: collapse;
      }
      #tblLaporan th,
      #tblLaporan td {
        padding: 14px 16px !important;
        text-align: left !important;
        vertical-align: middle;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
      }
      #tblLaporan .c { text-align: center !important; }
      /* Keterangan boleh turun baris supaya tidak terpotong */
      #tblLaporan td.ket {
        white-space: normal;
        overflow: visible;
        line-height: 1.45;
        word-break: break-word;
      }
    }

    /* ---------- Header yang bisa diurutkan: padding sama dengan sel isi ---------- */
    #tblLaporan th.sortable { padding: 0 !important; }
    #tblLaporan th.sortable .sort-btn {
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
    #tblLaporan th.c .sort-btn { justify-content: center; }
    #tblLaporan th.sortable .sort-btn:hover { color: var(--gw-accent, #3b2fa6); }
    #tblLaporan th.sortable .sort-btn:focus-visible {
      outline: 2px solid var(--gw-accent, #3b2fa6);
      outline-offset: -2px;
      border-radius: 6px;
    }
    #tblLaporan .sort-ico {
      width: 14px; height: 14px; flex: 0 0 auto;
      opacity: .55;
      transition: transform .2s ease, opacity .2s ease;
    }
    #tblLaporan th[aria-sort="ascending"] .sort-ico { transform: scaleY(-1); }
    #tblLaporan th[aria-sort="ascending"] .sort-btn,
    #tblLaporan th[aria-sort="descending"] .sort-btn { color: var(--gw-accent, #3b2fa6); font-weight: 700; }
    #tblLaporan th[aria-sort="ascending"] .sort-ico,
    #tblLaporan th[aria-sort="descending"] .sort-ico { opacity: 1; }

    /* Chip kondisi: teks pas di tengah pill */
    #tblLaporan td .chip {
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
    #tblLaporan td.unit { font-weight: 700; font-variant-numeric: tabular-nums; }
    #tblLaporan td.tgl { font-variant-numeric: tabular-nums; }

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
        <a href="sanksi.php">Sanksi</a>
        <a href="laporan.php" class="on">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
        <a href="manajemen-pengguna.php">Manajemen Pengguna</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div>
          <h1>Laporan Kondisi</h1>
          <p>Laporan yang dikirim mahasiswa setelah pengembalian</p>
        </div>
        <span class="pill">Admin - RT POLINEMA</span>
      </header>

      <section class="panel">
        <div class="panel-head">
          <h2>Laporan Kondisi Go-bike</h2>
          <div class="tools">
            <!-- display:contents: isi form ikut tata letak .tools -->
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="kondisi" id="kondisiInput" value="<?= htmlspecialchars($filter_kondisi) ?>">
              <input type="hidden" name="unit" id="unitInput" value="<?= htmlspecialchars($filter_unit) ?>">
              <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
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
                  aria-label="Cari NIM, Nama, atau Unit" value="<?= htmlspecialchars($search) ?>">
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

                <div class="fx-panel" id="fxPanel" role="dialog" aria-label="Filter laporan" hidden>
                  <div class="fx-head">
                    <strong>Filter</strong>
                    <button type="button" class="fx-x" id="fxClose" aria-label="Tutup">&times;</button>
                  </div>

                  <div class="fx-body">
                    <section class="fx-sec">
                      <h3>Tanggal lapor</h3>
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

                      <h3 class="fx-sub">Jam</h3>
                      <div class="fx-chips" id="fxJamPreset">
                        <button type="button" class="fx-chip" data-jam="00:00-23:59">Seharian</button>
                        <button type="button" class="fx-chip" data-jam="06:00-11:59">Pagi</button>
                        <button type="button" class="fx-chip" data-jam="12:00-14:59">Siang</button>
                        <button type="button" class="fx-chip" data-jam="15:00-17:59">Sore</button>
                        <button type="button" class="fx-chip" data-jam="18:00-23:59">Malam</button>
                      </div>
                      <div class="fx-dates">
                        <label>Dari jam <input type="time" id="fxJamDari" value="00:00" disabled></label>
                        <span class="fx-dash">–</span>
                        <label>Sampai jam <input type="time" id="fxJamSampai" value="23:59" disabled></label>
                      </div>
                    </section>

                    <section class="fx-sec">
                      <h3>Kondisi unit</h3>
                      <div class="fx-chips" id="fxKondisi">
                        <button type="button" class="fx-chip" data-kondisi="">Semua</button>
                        <button type="button" class="fx-chip" data-kondisi="baik">Baik</button>
                        <button type="button" class="fx-chip" data-kondisi="perawatan">Perlu perawatan</button>
                        <button type="button" class="fx-chip" data-kondisi="rusak">Rusak</button>
                      </div>
                    </section>

                    <section class="fx-sec fx-two">
                      <label>Unit
                        <select id="fxUnit">
                          <option value="">Semua unit</option>
                          <?php foreach ($daftar_unit as $u): ?>
                            <option value="<?= htmlspecialchars($u) ?>"><?= htmlspecialchars($u) ?></option>
                          <?php endforeach; ?>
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

            <!-- EKSPOR -->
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

        <!-- Chip filter aktif (diisi script di bawah) -->
        <div class="fx-aktif" id="fxAktif" hidden></div>

        <div class="table-wrap">
          <table class="tbl" id="tblLaporan">
            <colgroup>
              <col style="width:15%">
              <col style="width:13%">
              <col style="width:24%">
              <col style="width:17%">
              <col style="width:31%">
            </colgroup>
            <thead>
              <tr>
                <th class="sortable" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Tanggal<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable c" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Unit<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Nama<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="c">Kondisi</th>
                <th>Keterangan</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($laporan) > 0): ?>
                <?php foreach ($laporan as $row): ?>
                  <?php
                  $ts = strtotime($row['tgl_lapor']);
                  $tgl = date('d', $ts) . ' ' . $bulan_indo[(int) date('m', $ts)] . ' ' . date('Y', $ts);
                  [$status_text, $chip_class] = labelKondisi(
                    $row['nilai_ban'], $row['nilai_rem'], $row['nilai_rantai'], $row['nilai_rangka_bodi']
                  );
                  ?>
                  <tr>
                    <td class="tgl" data-label="Tanggal" data-v="<?= (int) $ts ?>"><?= $tgl ?></td>
                    <td class="unit c" data-label="Unit"><?= htmlspecialchars($row['kode_qr']) ?></td>
                    <td data-label="Nama" title="<?= htmlspecialchars($row['nama']) ?>"><?= htmlspecialchars($row['nama']) ?></td>
                    <td class="c" data-label="Kondisi"><span class="chip <?= $chip_class ?>"><?= $status_text ?></span></td>
                    <td class="ket" data-label="Keterangan"><?= !empty($row['keterangan']) ? htmlspecialchars($row['keterangan']) : '-' ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr class="row-kosong">
                  <td colspan="5" class="c" style="color: var(--muted); padding: 30px;">Belum ada laporan kondisi.</td>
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
      var tabel = document.getElementById('tblLaporan');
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

  <script>
    // ---------- Ekspor ----------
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

    // ---------- Filter panel (adaptasi filter.js untuk kondisi) ----------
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

        var badge = $('fxBadge');
        var inDari = $('fxDari'), inSampai = $('fxSampai');
        var inJamDari = $('fxJamDari'), inJamSampai = $('fxJamSampai');
        var selUnit = $('fxUnit');
        var boxPreset = $('fxPreset'), boxJam = $('fxJamPreset'), boxKondisi = $('fxKondisi'), boxAktif = $('fxAktif');
        var info = $('fxInfo');

        var H = {
          kondisi: $('kondisiInput'),
          unit: $('unitInput'),
          dari: $('dariInput'),
          sampai: $('sampaiInput')
        };
        function hv(k) { return H[k] ? H[k].value : ''; }
        function hs(k, v) { if (H[k]) H[k].value = v; }

        var NAMA_KONDISI = { baik: 'Baik', perawatan: 'Perlu perawatan', rusak: 'Rusak' };
        var JAM_AWAL = '00:00', JAM_AKHIR = '23:59';
        var draft = {};

        function pad(n) { return (n < 10 ? '0' : '') + n; }
        function iso(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
        function tgl(v) { return v ? v.split('T')[0] : ''; }
        function jam(v, def) { return (v && v.indexOf('T') > -1 && v.split('T')[1]) || def; }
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
        function titik(j) { return j.replace(':', '.'); }
        function teksTanggal(n) {
          var a = n.dari ? cantik(n.dari) + (n.dariJam !== JAM_AWAL ? ' ' + titik(n.dariJam) : '') : '';
          var b = n.sampai ? cantik(n.sampai) + (n.sampaiJam !== JAM_AKHIR ? ' ' + titik(n.sampaiJam) : '') : '';
          if (a && b) {
            if (n.dari === n.sampai) {
              return (n.dariJam !== JAM_AWAL || n.sampaiJam !== JAM_AKHIR)
                ? cantik(n.dari) + ', ' + titik(n.dariJam) + '–' + titik(n.sampaiJam)
                : cantik(n.dari);
            }
            return a + ' – ' + b;
          }
          if (a) return 'Mulai ' + a;
          if (b) return 'Sampai ' + b;
          return '';
        }

        function terapan() {
          return {
            kondisi: hv('kondisi'), unit: hv('unit'),
            dari: tgl(hv('dari')), sampai: tgl(hv('sampai')),
            dariJam: jam(hv('dari'), JAM_AWAL), sampaiJam: jam(hv('sampai'), JAM_AKHIR)
          };
        }
        function salin() { draft = terapan(); }
        function jumlah(d) {
          return (d.kondisi ? 1 : 0) + (d.unit ? 1 : 0) + ((d.dari || d.sampai) ? 1 : 0);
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
          if (boxKondisi) boxKondisi.querySelectorAll('.fx-chip').forEach(function (c) {
            c.classList.toggle('on', c.dataset.kondisi === draft.kondisi);
          });

          if (inDari) { inDari.value = draft.dari; inDari.max = draft.sampai || ''; }
          if (inSampai) { inSampai.value = draft.sampai; inSampai.min = draft.dari || ''; }

          if (inJamDari) { inJamDari.disabled = !draft.dari; inJamDari.value = draft.dariJam; }
          if (inJamSampai) { inJamSampai.disabled = !draft.sampai; inJamSampai.value = draft.sampaiJam; }
          if (boxJam) boxJam.querySelectorAll('.fx-chip').forEach(function (c) {
            var p = c.dataset.jam.split('-');
            c.classList.toggle('on', p[0] === draft.dariJam && p[1] === draft.sampaiJam);
          });

          if (selUnit) selUnit.value = draft.unit;

          var n = jumlah(draft);
          pesan(n ? n + ' filter dipilih' : 'Belum ada filter', false);
        }

        function buka(b) {
          panel.hidden = !b;
          if (back) back.hidden = !b;
          btn.setAttribute('aria-expanded', b ? 'true' : 'false');
          if (b) { salin(); gambar(); }
        }

        function kirim(n) {
          n = n || {};
          var dJam = n.dariJam || JAM_AWAL, sJam = n.sampaiJam || JAM_AKHIR;
          if (n.dari && n.sampai && n.dari === n.sampai && dJam > sJam) {
            pesan('Jam awal harus lebih kecil dari jam akhir', true);
            return;
          }
          hs('kondisi', n.kondisi || '');
          hs('unit', n.unit || '');
          hs('dari', n.dari ? n.dari + 'T' + dJam : '');
          hs('sampai', n.sampai ? n.sampai + 'T' + sJam : '');
          if (form) form.submit();
        }

        function renderAktif() {
          var now = terapan(), n = jumlah(now);
          btn.classList.toggle('active', n > 0);
          if (badge) { badge.textContent = n; badge.hidden = n === 0; }
          if (!boxAktif) return;

          var items = [];
          if (now.dari || now.sampai) items.push({ t: 'Tanggal: ' + teksTanggal(now), hapus: ['dari', 'sampai', 'dariJam', 'sampaiJam'] });
          if (now.kondisi) items.push({ t: 'Kondisi: ' + (NAMA_KONDISI[now.kondisi] || now.kondisi), hapus: ['kondisi'] });
          if (now.unit) items.push({ t: 'Unit: ' + now.unit, hapus: ['unit'] });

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
          if (!r.dari) { draft.dariJam = JAM_AWAL; draft.sampaiJam = JAM_AKHIR; }
          gambar();
        });
        on(boxJam, 'click', function (e) {
          var c = e.target.closest('.fx-chip'); if (!c) return;
          if (!draft.dari && !draft.sampai) {
            var t = rentang('hari-ini');
            draft.dari = t.dari; draft.sampai = t.sampai;
          }
          var p = c.dataset.jam.split('-');
          draft.dariJam = p[0]; draft.sampaiJam = p[1];
          gambar();
        });
        on(boxKondisi, 'click', function (e) {
          var c = e.target.closest('.fx-chip'); if (!c) return;
          draft.kondisi = c.dataset.kondisi;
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
        on(inJamDari, 'change', function () { draft.dariJam = inJamDari.value || JAM_AWAL; gambar(); });
        on(inJamSampai, 'change', function () { draft.sampaiJam = inJamSampai.value || JAM_AKHIR; gambar(); });
        on(selUnit, 'change', function () { draft.unit = selUnit.value; gambar(); });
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
