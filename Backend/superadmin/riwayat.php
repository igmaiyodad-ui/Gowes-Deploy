<?php
session_start();
require_once '../config/koneksi.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'superadmin') {
  header("Location: ../auth/login.php");
  exit;
}

$nama_admin = isset($_SESSION['nama']) ? $_SESSION['nama'] : 'Super Admin';

// ---------- Filter params ----------
$search = isset($_GET['search']) ? trim($_GET['search']) : (isset($_GET['cari']) ? trim($_GET['cari']) : '');
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';
if (!in_array($filter_status, ['tepat', 'terlambat'], true)) $filter_status = '';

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

$label_status = [
  '' => 'Semua status',
  'tepat' => 'Tepat Waktu',
  'terlambat' => 'Terlambat',
];

// ---------- Query ----------
try {
  $where_clauses = ["pm.waktu_kembali IS NOT NULL"];
  $params = [];

  if (!empty($search)) {
    $where_clauses[] = "(p.no_identitas ILIKE :search OR p.nama ILIKE :search OR sp.kode_qr ILIKE :search)";
    $params[':search'] = "%$search%";
  }
  if ($dari !== '') {
    $where_clauses[] = "pm.waktu_kembali >= :dari";
    $params[':dari'] = str_replace('T', ' ', $dari) . ':00';
  }
  if ($sampai !== '') {
    $dt = new DateTime(str_replace('T', ' ', $sampai));
    $dt->modify('+1 minute');
    $where_clauses[] = "pm.waktu_kembali < :sampai";
    $params[':sampai'] = $dt->format('Y-m-d H:i:s');
  }

  $sql = "SELECT
            pm.id_peminjaman,
            p.no_identitas,
            p.nama,
            p.no_telp,
            p.jurusan,
            sp.kode_qr,
            sh.nama_shelter,
            pm.waktu_mulai,
            pm.batas_kembali,
            pm.waktu_kembali,
            pm.durasi_pinjam,
            pm.status_keterlambatan
          FROM peminjaman pm
          JOIN peminjam p ON pm.id_peminjam = p.id_peminjam
          JOIN sepeda sp ON pm.id_sepeda = sp.id_sepeda
          JOIN shelter sh ON sp.id_shelter = sh.id_shelter
          WHERE " . implode(" AND ", $where_clauses) . "
          ORDER BY pm.waktu_kembali DESC";

  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  $riwayat = $stmt->fetchAll();
} catch (PDOException $e) {
  die("Error Database: " . $e->getMessage());
}

// ---------- Helper ----------
function cekStatusRiwayat($row) {
  if (!empty($row['status_keterlambatan'])) {
    return ($row['status_keterlambatan'] === 'Terlambat') ? 'terlambat' : 'tepat';
  }
  if (!empty($row['batas_kembali']) && strtotime($row['waktu_kembali']) > strtotime($row['batas_kembali'])) {
    return 'terlambat';
  }
  return 'tepat';
}

if ($filter_status !== '') {
  $riwayat = array_values(array_filter($riwayat, function ($row) use ($filter_status) {
    return cekStatusRiwayat($row) === $filter_status;
  }));
}

function hitungDurasiTeks($row) {
  if (!empty($row['durasi_pinjam'])) return (int) $row['durasi_pinjam'] . ' jam';
  if (empty($row['waktu_mulai']) || empty($row['waktu_kembali'])) return '0 jam';
  $d = (new DateTime($row['waktu_mulai']))->diff(new DateTime($row['waktu_kembali']));
  $jam = ($d->days * 24) + $d->h;
  return $jam . ' jam';
}

function formatWaktuTabel($dateString, $durasiTeks) {
  if (!$dateString) return '-';
  $bulan = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  $date = new DateTime($dateString);
  return (int) $date->format('j') . ' ' . $bulan[(int) $date->format('n')] . ' ' . $date->format('Y')
    . ' - ' . $durasiTeks . ' ' . $date->format('H.i') . ' WIB';
}

function formatTanggalWaktuDetail($dateString) {
  if (!$dateString) return '-';
  return (new DateTime($dateString))->format('d/m/Y H.i');
}

// ---------- Ringkasan filter aktif untuk ekspor ----------
$info_filter = [];
if ($label_rentang !== '') $info_filter[] = 'Waktu: ' . $label_rentang;
if ($filter_status !== '') $info_filter[] = 'Status: ' . ($filter_status === 'terlambat' ? 'Terlambat' : 'Tepat Waktu');
if ($search !== '') $info_filter[] = 'Pencarian: ' . $search;

// ---------- Ekspor (xls / csv / pdf) ----------
if (isset($_GET['export'])) {
  if (ob_get_length()) ob_end_clean();
  $tipe = in_array($_GET['export'], ['csv', 'pdf'], true) ? $_GET['export'] : 'xls';
  $filename = "Riwayat_Peminjaman_GOWES_" . date('Ymd_His') . "." . $tipe;

  if ($tipe === 'csv') {
    header("Content-Type: text/csv; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['No', 'Nomor Identitas', 'Nama', 'Unit', 'Waktu Mulai', 'Waktu Kembali', 'Status'], ';', '"', '\\');
    $no = 1;
    foreach ($riwayat as $row) {
      $durasiTeks = hitungDurasiTeks($row);
      $statusTeks = (cekStatusRiwayat($row) === 'terlambat') ? 'Terlambat' : 'Tepat Waktu';
      fputcsv($out, [
        $no++,
        '="' . $row['no_identitas'] . '"',
        $row['nama'],
        $row['kode_qr'],
        formatWaktuTabel($row['waktu_mulai'], $durasiTeks),
        formatWaktuTabel($row['waktu_kembali'], $durasiTeks),
        $statusTeks,
      ], ';', '"', '\\');
    }
    fclose($out);
    exit;
  }

  if ($tipe === 'pdf') {
    header("Content-Type: text/html; charset=utf-8");
    echo "<!doctype html><html lang='id'><head><meta charset='utf-8'><title>Riwayat Peminjaman GOWES</title>";
    echo "<style>@page{size:A4 landscape;margin:14mm}body{font-family:Arial,sans-serif;color:#1e293b;font-size:12px}h2{text-align:center;margin:0 0 4px}p{text-align:center;margin:2px 0;color:#475569}table{border-collapse:collapse;width:100%;margin-top:14px}th{background:#3b2fa6;color:#fff;border:1px solid #334155;padding:8px;text-align:center}td{border:1px solid #cbd5e1;padding:6px 8px}.c{text-align:center}thead{display:table-header-group}tr{page-break-inside:avoid}</style></head><body onload='window.print()'>";
    echo "<h2>LAPORAN RIWAYAT PEMINJAMAN GOWES</h2>";
    echo "<p>Dicetak pada: " . date('d/m/Y H:i') . " WIB</p>";
    if ($info_filter) echo "<p>" . htmlspecialchars(implode(' | ', $info_filter)) . "</p>";
    echo "<table><thead><tr><th>No</th><th>Nomor Identitas</th><th>Nama</th><th>Unit</th><th>Waktu Mulai</th><th>Waktu Kembali</th><th>Status</th></tr></thead><tbody>";
    $no = 1;
    foreach ($riwayat as $row) {
      $durasiTeks = hitungDurasiTeks($row);
      $statusTeks = (cekStatusRiwayat($row) === 'terlambat') ? 'Terlambat' : 'Tepat Waktu';
      echo "<tr><td class='c'>" . $no++ . "</td><td class='c'>" . htmlspecialchars($row['no_identitas']) . "</td><td>" . htmlspecialchars($row['nama']) . "</td><td class='c'>" . htmlspecialchars($row['kode_qr']) . "</td><td>" . formatWaktuTabel($row['waktu_mulai'], $durasiTeks) . "</td><td>" . formatWaktuTabel($row['waktu_kembali'], $durasiTeks) . "</td><td class='c'>" . $statusTeks . "</td></tr>";
    }
    if (!$riwayat) echo "<tr><td colspan='7' class='c'>Tidak ada data.</td></tr>";
    echo "</tbody></table></body></html>";
    exit;
  }

  header("Content-Type: application/vnd.ms-excel; charset=utf-8");
  header("Content-Disposition: attachment; filename=\"$filename\"");
  header("Pragma: no-cache");
  header("Expires: 0");
  echo "<html xmlns:o='urn:schemas-microsoft-com:office:office' xmlns:x='urn:schemas-microsoft-com:office:excel' xmlns='http://www.w3.org/TR/REC-html40'>";
  echo "<head><meta http-equiv='Content-type' content='text/html;charset=utf-8' /><style>table{border-collapse:collapse;font-family:sans-serif;width:100%;}th{background-color:#3b2fa6;color:#ffffff;border:1px solid #334155;padding:10px;text-align:center;}td{border:1px solid #cbd5e1;padding:8px;text-align:left;}.text-center{text-align:center;}.text-bold{font-weight:bold;}</style></head><body>";
  echo "<h3 style='text-align:center;'>LAPORAN RIWAYAT PEMINJAMAN GOWES</h3>";
  echo "<p style='text-align:center;'>Dicetak pada: " . date('d/m/Y H:i') . " WIB</p>";
  foreach ($info_filter as $inf) echo "<p style='text-align:center;'>Filter " . htmlspecialchars($inf) . "</p>";
  echo "<table><thead><tr><th>No</th><th>Nomor Identitas</th><th>Nama</th><th>Unit</th><th>Waktu Mulai</th><th>Waktu Kembali</th><th>Status</th></tr></thead><tbody>";
  $no = 1;
  foreach ($riwayat as $row) {
    $durasiTeks = hitungDurasiTeks($row);
    $statusTeks = (cekStatusRiwayat($row) === 'terlambat') ? 'Terlambat' : 'Tepat Waktu';
    echo "<tr><td class='text-center'>" . $no++ . "</td><td class='text-center text-bold'>&nbsp;" . htmlspecialchars($row['no_identitas']) . "</td><td>" . htmlspecialchars($row['nama']) . "</td><td class='text-center'>" . htmlspecialchars($row['kode_qr']) . "</td><td>" . formatWaktuTabel($row['waktu_mulai'], $durasiTeks) . "</td><td>" . formatWaktuTabel($row['waktu_kembali'], $durasiTeks) . "</td><td class='text-center'>" . $statusTeks . "</td></tr>";
  }
  echo "</tbody></table></body></html>";
  exit;
}
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Riwayat Peminjaman · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">
  <link rel="stylesheet" href="../assets/css/loader.css">
  <link rel="stylesheet" href="../assets/css/custom.css">

  <style>
    /* ==========================================
       TABEL RIWAYAT: gaya datar seperti desain
       (khusus halaman ini, tidak memengaruhi halaman lain)
       ========================================== */
    .table-wrap.flat {
      border: 0;
      border-radius: 0;
    }

    .flat .tbl th {
      background: transparent;
      padding: 12px 20px 12px 0;
      font-size: 12.5px;
      font-weight: 600;
      color: var(--muted);
      border-bottom: 1px solid var(--line);
    }

    .flat .tbl td {
      background: transparent;
      padding: 14px 20px 14px 0;
      font-size: 13px;
      height: 56px;
      font-weight: 400;
      border-bottom: 1px solid var(--line);
    }

    .flat .tbl tbody tr:hover td {
      background: #faf9ff;
    }

    .flat .tbl tr:last-child td {
      border-bottom: 1px solid var(--line);
    }

    /* Semua kolom rata kiri dan lebar mengikuti isi (kolom terakhir = Info) */
    .flat .tbl th:last-child,
    .flat .tbl td:last-child,
    .flat .tbl th:nth-last-child(2),
    .flat .tbl td:nth-last-child(2) {
      width: auto;
      text-align: left !important;
    }

    /* Waktu mulai/kembali sedikit lebih kecil seperti di desain */
    .flat .tbl td.col-waktu {
      font-size: 12px;
    }

    /* Tombol Detail abu-abu berbentuk pil */
    .flat .btn-detail {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-width: 64px;
      height: 28px;
      padding: 0 14px;
      border: 1px solid #d4d4dc;
      border-radius: 99px;
      background: #ececf1;
      color: #6b6b80;
      font: 600 12px inherit;
      cursor: pointer;
      transition: background .15s, color .15s;
    }

    .flat .btn-detail:hover {
      background: var(--tint);
      color: var(--primary);
      border-color: var(--tint);
    }

    /* Header yang bisa diurutkan */
    .sort-btn {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 0;
      border: 0;
      background: none;
      font: inherit;
      color: inherit;
      cursor: pointer;
      white-space: nowrap;
    }

    .sort-btn svg {
      width: 13px;
      height: 13px;
      opacity: .55;
      transition: opacity .15s, color .15s, transform .15s;
    }

    .sort-btn:hover svg,
    th[aria-sort] .sort-btn svg {
      opacity: 1;
      color: var(--primary);
    }

    th[aria-sort="ascending"] .sort-btn svg {
      transform: scaleY(-1);
    }

    .sort-btn:focus-visible {
      outline: 2px solid var(--primary);
      outline-offset: 3px;
      border-radius: 4px;
    }
  </style>
</head>

<body class="admin" data-peran="superadmin">
  <div class="admin-shell">
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">
      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Super Admin</div>
        </div>
        <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
          <span></span><span></span><span></span>
        </label>
      </div>
      <nav class="menu" aria-label="Menu Super Admin">
        <a href="dashboard.php">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="sanksi.php">Sanksi</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php" class="on">Riwayat Peminjaman</a>
        <a href="tambah-petugas-admin.php">Manajemen Pengguna</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div>
          <h1 class="page-title">Riwayat Peminjaman</h1>
          <p class="page-sub">Rekap seluruh peminjaman Go-bike</p>
        </div>
        <span class="pill">Super Admin</span>
      </header>

      <section class="panel">
        <div class="panel-head">
          <h2>Data Riwayat</h2>
          <div class="tools">
            <!-- display:contents: isi form ikut tata letak .tools -->
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($filter_status) ?>">
              <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

              <!-- CARI (Enter untuk mencari) -->
              <label class="tool-search">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none"
                  stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <circle cx="9" cy="9" r="5.5" />
                  <path d="m13.2 13.2 3.6 3.6" />
                </svg>
                <input id="cari" name="search" type="search" placeholder="Cari NIM / Nama"
                  aria-label="Cari NIM atau Nama" value="<?= htmlspecialchars($search) ?>">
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

                <div class="fx-panel" id="fxPanel" role="dialog" aria-label="Filter riwayat" hidden>
                  <div class="fx-head">
                    <strong>Filter</strong>
                    <button type="button" class="fx-x" id="fxClose" aria-label="Tutup">&times;</button>
                  </div>

                  <div class="fx-body">
                    <section class="fx-sec">
                      <h3>Tanggal kembali</h3>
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
                      <h3>Status pengembalian</h3>
                      <div class="fx-chips" id="fxStatus">
                        <button type="button" class="fx-chip" data-status="">Semua</button>
                        <button type="button" class="fx-chip" data-status="tepat">Tepat Waktu</button>
                        <button type="button" class="fx-chip" data-status="terlambat">Terlambat</button>
                      </div>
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

        <!-- Chip filter aktif -->
        <div class="fx-aktif" id="fxAktif" hidden></div>

        <div class="table-wrap flat">
          <table class="tbl" id="tblRiwayat">
            <thead>
              <tr>
                <th>
                  <button type="button" class="sort-btn">Nomor Identitas
                    <svg viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="1.6"
                      stroke-linecap="round" aria-hidden="true">
                      <path d="M1.5 3h11M1.5 7h8M1.5 11h5" />
                    </svg>
                  </button>
                </th>
                <th>
                  <button type="button" class="sort-btn">Nama
                    <svg viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="1.6"
                      stroke-linecap="round" aria-hidden="true">
                      <path d="M1.5 3h11M1.5 7h8M1.5 11h5" />
                    </svg>
                  </button>
                </th>
                <th>
                  <button type="button" class="sort-btn">Unit
                    <svg viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="1.6"
                      stroke-linecap="round" aria-hidden="true">
                      <path d="M1.5 3h11M1.5 7h8M1.5 11h5" />
                    </svg>
                  </button>
                </th>
                <th>
                  <button type="button" class="sort-btn">Waktu Mulai
                    <svg viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="1.6"
                      stroke-linecap="round" aria-hidden="true">
                      <path d="M1.5 3h11M1.5 7h8M1.5 11h5" />
                    </svg>
                  </button>
                </th>
                <th>
                  <button type="button" class="sort-btn">Waktu Kembali
                    <svg viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="1.6"
                      stroke-linecap="round" aria-hidden="true">
                      <path d="M1.5 3h11M1.5 7h8M1.5 11h5" />
                    </svg>
                  </button>
                </th>
                <th>Info</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($riwayat) > 0): ?>
                <?php foreach ($riwayat as $row): ?>
                  <?php
                  $durasiTeks = hitungDurasiTeks($row);
                  $statusTeks = (cekStatusRiwayat($row) === 'terlambat') ? 'Terlambat' : 'Tepat Waktu';
                  $detail = [
                    'nim' => $row['no_identitas'],
                    'nama' => $row['nama'],
                    'telp' => $row['no_telp'] ?: '-',
                    'jurusan' => $row['jurusan'] ?: '-',
                    'unit' => $row['kode_qr'],
                    'shelter' => $row['nama_shelter'] ?: '-',
                    'mulai' => formatTanggalWaktuDetail($row['waktu_mulai']),
                    'batas' => formatTanggalWaktuDetail($row['batas_kembali']),
                    'kembali' => formatTanggalWaktuDetail($row['waktu_kembali']),
                    'durasi' => $durasiTeks,
                    'status' => $statusTeks,
                  ];
                  ?>
                  <tr>
                    <td data-label="Nomor Identitas" data-val="<?= htmlspecialchars($row['no_identitas']) ?>"><strong><?= htmlspecialchars($row['no_identitas']) ?></strong></td>
                    <td data-label="Nama" data-val="<?= htmlspecialchars($row['nama']) ?>"><?= htmlspecialchars($row['nama']) ?></td>
                    <td data-label="Unit" data-val="<?= htmlspecialchars($row['kode_qr']) ?>"><span class="chip chip-info"><?= htmlspecialchars($row['kode_qr']) ?></span></td>
                    <td data-label="Waktu Mulai" class="col-waktu" data-val="<?= htmlspecialchars($row['waktu_mulai']) ?>"><?= formatWaktuTabel($row['waktu_mulai'], $durasiTeks) ?></td>
                    <td data-label="Waktu Kembali" class="col-waktu" data-val="<?= htmlspecialchars($row['waktu_kembali']) ?>"><?= formatWaktuTabel($row['waktu_kembali'], $durasiTeks) ?></td>
                    <td data-label="" class="col-info">
                      <button type="button" class="btn-detail" data-detail="<?= htmlspecialchars(json_encode($detail, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="bukaDetail(this)">Detail</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="6" class="empty-state" style="text-align: center !important;">Tidak ada data riwayat peminjaman ditemukan.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <!-- Modal Detail Riwayat -->
  <div class="dm-overlay" id="detailModal" aria-hidden="true">
    <div class="dm-card" role="dialog" aria-modal="true" aria-labelledby="dmTitle">
      <div class="dm-head">
        <h3 id="dmTitle">Detail Riwayat Peminjaman</h3>
      </div>
      <div class="dm-list">
        <div class="dm-row"><span>No. Identitas</span><span id="dmNim"></span></div>
        <div class="dm-row"><span>Nama</span><span id="dmNama"></span></div>
        <div class="dm-row"><span>No. Telp</span><span id="dmTelp"></span></div>
        <div class="dm-row"><span>Jurusan</span><span id="dmJurusan"></span></div>
        <div class="dm-row"><span>Unit</span><span id="dmUnit"></span></div>
        <div class="dm-row"><span>Shelter</span><span id="dmShelter"></span></div>
        <div class="dm-row"><span>Waktu Mulai</span><span id="dmMulai"></span></div>
        <div class="dm-row"><span>Batas Kembali</span><span id="dmBatas"></span></div>
        <div class="dm-row"><span>Waktu Kembali</span><span id="dmKembali"></span></div>
        <div class="dm-row"><span>Durasi</span><span id="dmDurasi"></span></div>
        <div class="dm-row"><span>Status</span><span id="dmStatus"></span></div>
      </div>
      <div class="dm-foot">
        <button type="button" onclick="tutupDetail()">Tutup</button>
      </div>
    </div>
  </div>

  <!-- MODAL LOGOUT -->
  <div class="modal-overlay" id="logoutModal">
    <div class="modal-content">
      <div class="modal-icon">
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"
          stroke-linecap="round" stroke-linejoin="round">
          <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
          <polyline points="16 17 21 12 16 7"></polyline>
          <line x1="21" y1="12" x2="9" y2="12"></line>
        </svg>
      </div>
      <h2>Konfirmasi Keluar</h2>
      <p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman superadmin.</p>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
        <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
      </div>
    </div>
  </div>

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
  <script src="../assets/js/loader.js"></script>
  <script>
    const formFilter = document.getElementById('filterForm');

    // ---------- Urutkan kolom ----------
    (function () {
      const table = document.getElementById('tblRiwayat');
      if (!table) return;
      const tbody = table.tBodies[0];

      table.querySelectorAll('th .sort-btn').forEach(function (btn) {
        const th = btn.closest('th');
        btn.addEventListener('click', function () {
          const idx = th.cellIndex;
          const dir = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';

          table.querySelectorAll('th[aria-sort]').forEach(function (o) { o.removeAttribute('aria-sort'); });
          th.setAttribute('aria-sort', dir);

          const rows = Array.from(tbody.querySelectorAll('tr')).filter(function (r) {
            return !r.querySelector('td[colspan]');
          });
          rows.sort(function (a, b) {
            const x = a.cells[idx].dataset.val || a.cells[idx].textContent.trim();
            const y = b.cells[idx].dataset.val || b.cells[idx].textContent.trim();
            const c = x.localeCompare(y, 'id', { numeric: true, sensitivity: 'base' });
            return dir === 'ascending' ? c : -c;
          });
          rows.forEach(function (r) { tbody.appendChild(r); });
        });
      });
    })();

    // ---------- Ekspor ----------
    (function () {
      const wrap = document.querySelector('.ekspor-wrap');
      const btn = wrap.querySelector('[data-ekspor-btn]');
      const menu = wrap.querySelector('.ekspor-menu');

      function buka(b) {
        menu.hidden = !b;
        btn.setAttribute('aria-expanded', b ? 'true' : 'false');
      }

      btn.addEventListener('click', function (e) {
        e.preventDefault();
        buka(menu.hidden);
      });

      menu.querySelectorAll('li').forEach(function (li) {
        li.addEventListener('click', function () {
          // Ekspor memakai filter yang sedang berlaku (input hidden di form)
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

    // ---------- Modal detail ----------
    const detailModal = document.getElementById('detailModal');
    function bukaDetail(btn) {
      const d = JSON.parse(btn.dataset.detail);
      document.getElementById('dmNim').textContent = d.nim;
      document.getElementById('dmNama').textContent = d.nama;
      document.getElementById('dmTelp').textContent = d.telp;
      document.getElementById('dmJurusan').textContent = d.jurusan;
      document.getElementById('dmUnit').textContent = d.unit;
      document.getElementById('dmShelter').textContent = d.shelter;
      document.getElementById('dmMulai').textContent = d.mulai;
      document.getElementById('dmBatas').textContent = d.batas;
      document.getElementById('dmKembali').textContent = d.kembali;
      document.getElementById('dmDurasi').textContent = d.durasi;
      document.getElementById('dmStatus').textContent = d.status;

      detailModal.classList.add('show');
      detailModal.setAttribute('aria-hidden', 'false');
    }
    function tutupDetail() {
      detailModal.classList.remove('show');
      detailModal.setAttribute('aria-hidden', 'true');
    }
    detailModal.addEventListener('click', function (e) {
      if (e.target === detailModal) tutupDetail();
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') tutupDetail();
    });

    // ---------- Filter panel riwayat (adaptasi filter.js) ----------
    (function () {
      'use strict';
      function $(id) { return document.getElementById(id); }
      function on(el, ev, fn) { if (el) el.addEventListener(ev, fn); }

      function init() {
        var wrap = $('fxWrap');
        var btn = $('fxBtn');
        var panel = $('fxPanel');
        var back = $('fxBackdrop');
        if (!wrap || !btn || !panel) return;

        var badge = $('fxBadge');
        var inDari = $('fxDari'), inSampai = $('fxSampai');
        var inJamDari = $('fxJamDari'), inJamSampai = $('fxJamSampai');
        var boxPreset = $('fxPreset'), boxJam = $('fxJamPreset'), boxStatus = $('fxStatus'), boxAktif = $('fxAktif');
        var info = $('fxInfo');

        var H = {
          status: $('statusInput'),
          dari: $('dariInput'),
          sampai: $('sampaiInput')
        };
        function hv(k) { return H[k] ? H[k].value : ''; }
        function hs(k, v) { if (H[k]) H[k].value = v; }

        var NAMA_STATUS = { tepat: 'Tepat Waktu', terlambat: 'Terlambat' };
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
            status: hv('status'),
            dari: tgl(hv('dari')), sampai: tgl(hv('sampai')),
            dariJam: jam(hv('dari'), JAM_AWAL), sampaiJam: jam(hv('sampai'), JAM_AKHIR)
          };
        }
        function salin() { draft = terapan(); }
        function jumlah(d) {
          return (d.status ? 1 : 0) + ((d.dari || d.sampai) ? 1 : 0);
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

          if (inJamDari) { inJamDari.disabled = !draft.dari; inJamDari.value = draft.dariJam; }
          if (inJamSampai) { inJamSampai.disabled = !draft.sampai; inJamSampai.value = draft.sampaiJam; }
          if (boxJam) boxJam.querySelectorAll('.fx-chip').forEach(function (c) {
            var p = c.dataset.jam.split('-');
            c.classList.toggle('on', p[0] === draft.dariJam && p[1] === draft.sampaiJam);
          });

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
          hs('status', n.status || '');
          hs('dari', n.dari ? n.dari + 'T' + dJam : '');
          hs('sampai', n.sampai ? n.sampai + 'T' + sJam : '');
          if (formFilter) formFilter.submit();
        }

        function renderAktif() {
          var now = terapan(), n = jumlah(now);
          btn.classList.toggle('active', n > 0);
          if (badge) { badge.textContent = n; badge.hidden = n === 0; }
          if (!boxAktif) return;

          var items = [];
          if (now.dari || now.sampai) items.push({ t: 'Tanggal: ' + teksTanggal(now), hapus: ['dari', 'sampai', 'dariJam', 'sampaiJam'] });
          if (now.status) items.push({ t: 'Status: ' + (NAMA_STATUS[now.status] || now.status), hapus: ['status'] });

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
        on(inJamDari, 'change', function () { draft.dariJam = inJamDari.value || JAM_AWAL; gambar(); });
        on(inJamSampai, 'change', function () { draft.sampaiJam = inJamSampai.value || JAM_AKHIR; gambar(); });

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