<?php
session_start();
require_once '../config/koneksi.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
  header("Location: ../auth/login.php");
  exit;
}

$nama_admin = isset($_SESSION['nama']) ? $_SESSION['nama'] : 'Admin';

// ---------- Ambil parameter filter ----------
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';
$filter_unit = isset($_GET['unit']) ? trim($_GET['unit']) : '';
$filter_shelter = isset($_GET['shelter']) ? trim($_GET['shelter']) : '';

if (!in_array($filter_status, ['tepat', 'terlambat'], true)) {
  $filter_status = '';
}

// Filter rentang waktu: dari & sampai (format Y-m-dTH:i, contoh 2026-12-03T08:00)
function parseRentang($v)
{
  return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}
$dari = parseRentang(isset($_GET['dari']) ? trim($_GET['dari']) : '');
$sampai = parseRentang(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');
$label_rentang = '';
if ($dari !== '' || $sampai !== '') {
  $label_rentang = ($dari !== '' ? date('d/m/Y H:i', strtotime(str_replace('T', ' ', $dari))) : '...')
    . ' s/d ' . ($sampai !== '' ? date('d/m/Y H:i', strtotime(str_replace('T', ' ', $sampai))) : '...');
}

try {
  // Daftar unit & shelter untuk panel filter
  $daftar_unit = $pdo->query("SELECT kode_qr FROM sepeda")->fetchAll(PDO::FETCH_COLUMN);
  usort($daftar_unit, 'strnatcasecmp');
  $daftar_shelter = $pdo->query("SELECT nama_shelter FROM shelter ORDER BY nama_shelter")->fetchAll(PDO::FETCH_COLUMN);

  if (!in_array($filter_unit, $daftar_unit, true))
    $filter_unit = '';
  if (!in_array($filter_shelter, $daftar_shelter, true))
    $filter_shelter = '';

  // Query mengambil detail lengkap
  $sql = "SELECT pm.id_peminjaman, p.no_identitas, p.nama, p.no_telp, p.jurusan,
                 sp.kode_qr, sh.nama_shelter,
                 pm.waktu_mulai, pm.waktu_kembali, pm.batas_kembali, pm.status_keterlambatan,
                 (SELECT jenis_tanggungan FROM sanksi WHERE id_peminjam = p.id_peminjam ORDER BY tgl_mulai DESC LIMIT 1) AS sanksi,
                 lt.nilai_ban, lt.nilai_rem, lt.nilai_rantai, lt.nilai_rangka_bodi
          FROM peminjaman pm
          JOIN peminjam p ON pm.id_peminjam = p.id_peminjam
          JOIN sepeda sp ON pm.id_sepeda = sp.id_sepeda
          JOIN shelter sh ON sp.id_shelter = sh.id_shelter
          LEFT JOIN LATERAL (
              SELECT lk.nilai_ban, lk.nilai_rem, lk.nilai_rantai, lk.nilai_rangka_bodi
              FROM laporan_kondisi lk
              WHERE lk.id_peminjaman = pm.id_peminjaman
              ORDER BY lk.tgl_lapor DESC, lk.id_laporankondisi DESC
              LIMIT 1
          ) lt ON true";

  $where_clauses = ["pm.waktu_kembali IS NOT NULL"];
  $params = [];

  if ($search !== '') {
    $where_clauses[] = "(p.no_identitas ILIKE :search OR p.nama ILIKE :search OR sp.kode_qr ILIKE :search)";
    $params[':search'] = "%$search%";
  }

  // Filter rentang waktu (berdasarkan waktu kembali)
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

  if ($filter_status === 'tepat') {
    $where_clauses[] = "(pm.batas_kembali IS NULL OR pm.waktu_kembali <= pm.batas_kembali)";
  } elseif ($filter_status === 'terlambat') {
    $where_clauses[] = "pm.waktu_kembali > pm.batas_kembali";
  }

  if ($filter_unit !== '') {
    $where_clauses[] = "sp.kode_qr = :unit";
    $params[':unit'] = $filter_unit;
  }
  if ($filter_shelter !== '') {
    $where_clauses[] = "sh.nama_shelter = :shelter";
    $params[':shelter'] = $filter_shelter;
  }

  $sql .= " WHERE " . implode(" AND ", $where_clauses);
  $sql .= " ORDER BY pm.waktu_kembali DESC";

  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  $riwayat = $stmt->fetchAll();

} catch (PDOException $e) {
  die("Error Database: " . $e->getMessage());
}

// ---------- Helper format ----------
// Format tanggal (dd/mm/yyyy H.i) untuk detail & ekspor
function formatTanggalWaktuIndo($dateString)
{
  if (!$dateString)
    return '-';
  $date = new DateTime($dateString);
  return $date->format('d/m/Y H.i');
}

// Format tanggal untuk tabel (30 Nov 2026 12.48 WIB)
function formatWaktuTabel($dateString)
{
  if (!$dateString)
    return '-';
  $bln = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  $d = new DateTime($dateString);
  return $d->format('d') . ' ' . $bln[(int) $d->format('n') - 1] . ' ' . $d->format('Y') . ' ' . $d->format('H.i') . ' WIB';
}

// Format durasi (Kapital pada kata Jam)
function formatDurasi($dari, $sampai)
{
  if (!$dari || !$sampai)
    return '-';
  $d = (new DateTime($dari))->diff(new DateTime($sampai));
  $jam = ($d->days * 24) + $d->h;
  return ($jam > 0 ? $jam . ' Jam ' : '') . $d->i . ' menit';
}

function cekTerlambat($row)
{
  if (empty($row['batas_kembali']) || empty($row['waktu_kembali']))
    return false;
  return strtotime($row['waktu_kembali']) > strtotime($row['batas_kembali']);
}

// Ringkasan filter aktif (untuk judul hasil ekspor)
$info_filter = [];
if ($label_rentang !== '')
  $info_filter[] = 'Waktu: ' . $label_rentang;
if ($filter_status !== '')
  $info_filter[] = 'Status: ' . ($filter_status === 'tepat' ? 'Tepat Waktu' : 'Terlambat');
if ($filter_unit !== '')
  $info_filter[] = 'Unit: ' . $filter_unit;
if ($filter_shelter !== '')
  $info_filter[] = 'Shelter: ' . $filter_shelter;
if ($search !== '')
  $info_filter[] = 'Pencarian: ' . $search;

// ---------- Ekspor (xls / csv / pdf) ----------
if (isset($_GET['export'])) {
  if (ob_get_length())
    ob_end_clean();
  $tipe = in_array($_GET['export'], ['csv', 'pdf'], true) ? $_GET['export'] : 'xls';
  $filename = "Riwayat_Peminjaman_GOWES_" . date('Ymd_His') . "." . $tipe;

  if ($tipe === 'csv') {
    header("Content-Type: text/csv; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['No', 'Nomor Identitas', 'Nama Peminjam', 'Unit', 'Shelter', 'Waktu Mulai', 'Waktu Kembali', 'Status'], ';', '"', '\\');
    $no = 1;
    foreach ($riwayat as $row) {
      fputcsv($out, [$no++, '="' . $row['no_identitas'] . '"', $row['nama'], $row['kode_qr'], $row['nama_shelter'], formatTanggalWaktuIndo($row['waktu_mulai']), formatTanggalWaktuIndo($row['waktu_kembali']), cekTerlambat($row) ? 'Terlambat' : 'Tepat Waktu'], ';', '"', '\\');
    }
    fclose($out);
    exit;
  }

  if ($tipe === 'pdf') {
    // Halaman siap cetak: dialog cetak terbuka otomatis, pilih "Simpan sebagai PDF"
    header("Content-Type: text/html; charset=utf-8");
    echo "<!doctype html><html lang='id'><head><meta charset='utf-8'><title>Riwayat Peminjaman GOWES</title>";
    echo "<style>@page{size:A4 landscape;margin:14mm}body{font-family:Arial,sans-serif;color:#1e293b;font-size:12px}h2{text-align:center;margin:0 0 4px}p{text-align:center;margin:2px 0;color:#475569}table{border-collapse:collapse;width:100%;margin-top:14px}th{background:#3b2fa6;color:#fff;border:1px solid #334155;padding:8px;text-align:center}td{border:1px solid #cbd5e1;padding:6px 8px}.c{text-align:center}thead{display:table-header-group}tr{page-break-inside:avoid}</style></head><body onload='window.print()'>";
    echo "<h2>LAPORAN RIWAYAT PEMINJAMAN GOWES</h2>";
    echo "<p>Dicetak pada: " . date('d/m/Y H:i') . " WIB</p>";
    if ($info_filter)
      echo "<p>" . htmlspecialchars(implode(' | ', $info_filter)) . "</p>";
    echo "<table><thead><tr><th>No</th><th>Nomor Identitas</th><th>Nama Peminjam</th><th>Unit</th><th>Shelter</th><th>Waktu Mulai</th><th>Waktu Kembali</th><th>Status</th></tr></thead><tbody>";
    $no = 1;
    foreach ($riwayat as $row) {
      echo "<tr><td class='c'>" . $no++ . "</td><td class='c'>" . htmlspecialchars($row['no_identitas']) . "</td><td>" . htmlspecialchars($row['nama']) . "</td><td class='c'>" . htmlspecialchars($row['kode_qr']) . "</td><td>" . htmlspecialchars($row['nama_shelter']) . "</td><td>" . formatTanggalWaktuIndo($row['waktu_mulai']) . "</td><td>" . formatTanggalWaktuIndo($row['waktu_kembali']) . "</td><td class='c'>" . (cekTerlambat($row) ? 'Terlambat' : 'Tepat Waktu') . "</td></tr>";
    }
    if (!$riwayat)
      echo "<tr><td colspan='8' class='c'>Tidak ada data.</td></tr>";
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
  foreach ($info_filter as $inf)
    echo "<p style='text-align:center;'>Filter " . htmlspecialchars($inf) . "</p>";
  echo "<table><thead><tr><th>No</th><th>Nomor Identitas</th><th>Nama Peminjam</th><th>Unit</th><th>Shelter</th><th>Waktu Mulai</th><th>Waktu Kembali</th><th>Status</th></tr></thead><tbody>";
  $no = 1;
  foreach ($riwayat as $row) {
    $status_teks = cekTerlambat($row) ? 'Terlambat' : 'Tepat Waktu';
    echo "<tr><td class='text-center'>" . $no++ . "</td><td class='text-center text-bold'>&nbsp;" . htmlspecialchars($row['no_identitas']) . "</td><td>" . htmlspecialchars($row['nama']) . "</td><td class='text-center'>" . htmlspecialchars($row['kode_qr']) . "</td><td>" . htmlspecialchars($row['nama_shelter']) . "</td><td>" . formatTanggalWaktuIndo($row['waktu_mulai']) . "</td><td>" . formatTanggalWaktuIndo($row['waktu_kembali']) . "</td><td class='text-center'>" . $status_teks . "</td></tr>";
  }
  if (!$riwayat)
    echo "<tr><td colspan='8' class='text-center'>Tidak ada data.</td></tr>";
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
    /* ---------- Tabel riwayat: lebar kolom terkunci & sejajar (desktop) ---------- */
    @media (min-width: 769px) {
      #tblRiwayat {
        width: 100%;
        table-layout: fixed;
        border-collapse: collapse;
      }
      #tblRiwayat th,
      #tblRiwayat td {
        padding: 14px 16px !important;
        text-align: left !important;
        vertical-align: middle;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
      }
      #tblRiwayat .c { text-align: center !important; }
    }

    /* ---------- Header yang bisa diurutkan: padding sama dengan sel isi ---------- */
    #tblRiwayat th.sortable { padding: 0 !important; }
    #tblRiwayat th.sortable .sort-btn {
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
    #tblRiwayat th.c .sort-btn { justify-content: center; }
    #tblRiwayat th.sortable .sort-btn:hover { color: var(--gw-accent, #3b2fa6); }
    #tblRiwayat th.sortable .sort-btn:focus-visible {
      outline: 2px solid var(--gw-accent, #3b2fa6);
      outline-offset: -2px;
      border-radius: 6px;
    }
    #tblRiwayat .sort-ico {
      width: 14px; height: 14px; flex: 0 0 auto;
      opacity: .55;
      transition: transform .2s ease, opacity .2s ease;
    }
    #tblRiwayat th[aria-sort="ascending"] .sort-ico { transform: scaleY(-1); }
    #tblRiwayat th[aria-sort="ascending"] .sort-btn,
    #tblRiwayat th[aria-sort="descending"] .sort-btn { color: var(--gw-accent, #3b2fa6); font-weight: 700; }
    #tblRiwayat th[aria-sort="ascending"] .sort-ico,
    #tblRiwayat th[aria-sort="descending"] .sort-ico { opacity: 1; }

    #tblRiwayat td.id { font-weight: 700; font-variant-numeric: tabular-nums; }
    #tblRiwayat td.unit { font-weight: 600; }
    #tblRiwayat td.waktu { font-variant-numeric: tabular-nums; }

    /* Tombol Detail: ukuran tetap & teks pas di tengah */
    #tblRiwayat td .btn-sm {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      height: 30px;
      padding: 0 16px;
      line-height: 1;
      vertical-align: middle;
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
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php" class="on">Riwayat Peminjaman</a>
        <a href="manajemen-pengguna.php">Manajemen Pengguna</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div>
          <h1>Riwayat Peminjaman</h1>
          <p>Rekap seluruh peminjaman Go-bike</p>
        </div>
        <span class="pill">Admin - RT POLINEMA</span>
      </header>

      <section class="panel">
        <div class="panel-head">
          <h2>Data Riwayat</h2>
          <div class="tools">
            <!-- display:contents: isi form ikut tata letak .tools -->
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($filter_status) ?>">
              <input type="hidden" name="unit" id="unitInput" value="<?= htmlspecialchars($filter_unit) ?>">
              <input type="hidden" name="shelter" id="shelterInput" value="<?= htmlspecialchars($filter_shelter) ?>">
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
                  aria-label="Cari NIM atau Nama" value="<?= htmlspecialchars($search) ?>">
              </label>
              <button type="submit" hidden tabindex="-1" aria-hidden="true"></button>

              <!-- FILTER (dikelola assets/js/filter.js) -->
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

                    <section class="fx-sec fx-two">
                      <label>Unit
                        <select id="fxUnit">
                          <option value="">Semua unit</option>
                          <?php foreach ($daftar_unit as $u): ?>
                            <option value="<?= htmlspecialchars($u) ?>"><?= htmlspecialchars($u) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </label>
                      <label>Shelter
                        <select id="fxShelter">
                          <option value="">Semua shelter</option>
                          <?php foreach ($daftar_shelter as $s): ?>
                            <option value="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars($s) ?></option>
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

        <!-- Chip filter aktif (diisi filter.js) -->
        <div class="fx-aktif" id="fxAktif" hidden></div>

        <div class="table-wrap">
          <table class="tbl" id="tblRiwayat">
            <colgroup>
              <col style="width:16%">
              <col style="width:23%">
              <col style="width:10%">
              <col style="width:20%">
              <col style="width:20%">
              <col style="width:11%">
            </colgroup>
            <thead>
              <tr>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Nomor Identitas<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Nama<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable c" data-type="text" aria-sort="none">
                  <button type="button" class="sort-btn">Unit<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable c" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Waktu Mulai<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="sortable c" data-type="num" aria-sort="none">
                  <button type="button" class="sort-btn">Waktu Kembali<svg class="sort-ico" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2 4h12M2 8h9M2 12h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
                </th>
                <th class="c">Info</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($riwayat) > 0): ?>
                <?php foreach ($riwayat as $row): ?>
                  <?php
                  $is_late = cekTerlambat($row);

                  // Hitung Kondisi Go-bike
                  $kondisi_text = '-';
                  if ($row['nilai_ban'] !== null) {
                    $rata = ($row['nilai_ban'] + $row['nilai_rem'] + $row['nilai_rantai'] + $row['nilai_rangka_bodi']) / 4;
                    if ($rata >= 4)
                      $kondisi_text = 'Baik';
                    elseif ($rata >= 2.5)
                      $kondisi_text = 'Perlu perawatan';
                    else
                      $kondisi_text = 'Rusak';
                  }

                  $detail = [
                    'nim' => $row['no_identitas'],
                    'nama' => $row['nama'],
                    'telp' => $row['no_telp'] ?: '-',
                    'jurusan' => $row['jurusan'] ?: '-',
                    'unit' => $row['kode_qr'],
                    'shelter' => $row['nama_shelter'],
                    'mulai' => formatTanggalWaktuIndo($row['waktu_mulai']),
                    'batas' => formatTanggalWaktuIndo($row['batas_kembali']),
                    'kembali' => formatTanggalWaktuIndo($row['waktu_kembali']),
                    'durasi' => formatDurasi($row['waktu_mulai'], $row['waktu_kembali']),
                    'terlambat' => $is_late,
                    'sanksi' => $row['sanksi'] ?: '-',
                    'kondisi' => $kondisi_text
                  ];
                  ?>
                  <tr>
                    <td class="id" data-label="Nomor Identitas"><?= htmlspecialchars($row['no_identitas']) ?></td>
                    <td data-label="Nama" title="<?= htmlspecialchars($row['nama']) ?>"><?= htmlspecialchars($row['nama']) ?></td>
                    <td class="unit c" data-label="Unit"><?= htmlspecialchars($row['kode_qr']) ?></td>
                    <td class="waktu c" data-label="Waktu Mulai" data-v="<?= strtotime($row['waktu_mulai']) ?>"><?= formatWaktuTabel($row['waktu_mulai']) ?></td>
                    <td class="waktu c" data-label="Waktu Kembali" data-v="<?= strtotime($row['waktu_kembali']) ?>"><?= formatWaktuTabel($row['waktu_kembali']) ?></td>
                    <td class="c" data-label="">
                      <button type="button" class="btn-sm"
                        data-detail="<?= htmlspecialchars(json_encode($detail, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                        onclick="bukaDetail(this)">Detail</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr class="row-kosong">
                  <td colspan="6" class="c" data-label="" style="color: var(--muted); padding: 32px;">Tidak ada data
                    riwayat peminjaman ditemukan.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <!-- MODAL DETAIL RIWAYAT -->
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
        <div class="dm-row"><span>Waktu Peminjaman</span><span id="dmMulai"></span></div>
        <div class="dm-row"><span>Batas Kembali</span><span id="dmBatas"></span></div>
        <div class="dm-row"><span>Waktu Pengembalian</span><span id="dmKembali"></span></div>
        <div class="dm-row"><span>Durasi</span><span id="dmDurasi"></span></div>
        <div class="dm-row"><span>Status</span><span id="dmStatus"></span></div>
        <div class="dm-row"><span>Sanksi</span><span id="dmSanksi"></span></div>
        <div class="dm-row"><span>Kondisi Go-bike</span><span id="dmKondisi"></span></div>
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
      <p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman admin.</p>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
        <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
      </div>
    </div>
  </div>

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
  <script src="../assets/js/filter.js"></script>

  <script>
    const formFilter = document.getElementById('filterForm');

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
      document.getElementById('dmStatus').textContent = d.terlambat ? 'Terlambat' : 'Tepat Waktu';
      document.getElementById('dmSanksi').textContent = d.sanksi;
      document.getElementById('dmKondisi').textContent = d.kondisi;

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

    // ---------- Urutkan Tabel (Sorting) ----------
    (function () {
      'use strict';
      var tabel = document.getElementById('tblRiwayat');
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
</body>

</html>
