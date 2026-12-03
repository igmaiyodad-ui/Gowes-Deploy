<?php
session_start();
require_once '../config/koneksi.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
  header("Location: ../auth/login.php");
  exit;
}

$nama_admin = isset($_SESSION['nama']) ? $_SESSION['nama'] : 'Admin';
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';

if (!in_array($filter_status, ['tepat', 'terlambat'], true)) {
  $filter_status = '';
}

// Filter rentang waktu: dari & sampai (format Y-m-dTH:i, contoh 2026-12-03T08:00)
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

try {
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

  if (!empty($search)) {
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

  $sql .= " WHERE " . implode(" AND ", $where_clauses);
  $sql .= " ORDER BY pm.waktu_kembali DESC";

  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);
  $riwayat = $stmt->fetchAll();

} catch (PDOException $e) {
  die("Error Database: " . $e->getMessage());
}

// Format tanggal (dd/mm/yyyy H.i)
function formatTanggalWaktuIndo($dateString) {
  if (!$dateString) return '-';
  $date = new DateTime($dateString);
  return $date->format('d/m/Y H.i');
}

// Format durasi (Kapital pada kata Jam)
function formatDurasi($dari, $sampai) {
  if (!$dari || !$sampai) return '-';
  $d = (new DateTime($dari))->diff(new DateTime($sampai));
  $jam = ($d->days * 24) + $d->h;
  return ($jam > 0 ? $jam . ' Jam ' : '') . $d->i . ' menit';
}

function cekTerlambat($row) {
  if (empty($row['batas_kembali']) || empty($row['waktu_kembali'])) return false;
  return strtotime($row['waktu_kembali']) > strtotime($row['batas_kembali']);
}

if (isset($_GET['export'])) {
  if (ob_get_length()) ob_end_clean();
  $tipe = $_GET['export'] === 'csv' ? 'csv' : 'xls';
  $filename = "Riwayat_Peminjaman_GOWES_" . date('Ymd_His') . "." . $tipe;

  if ($tipe === 'csv') {
    header("Content-Type: text/csv; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['No', 'Nomor Identitas', 'Nama Peminjam', 'Unit', 'Waktu Mulai', 'Waktu Kembali', 'Status'], ';', '"', '\\');
    $no = 1;
    foreach ($riwayat as $row) {
      fputcsv($out, [$no++, '="' . $row['no_identitas'] . '"', $row['nama'], $row['kode_qr'], formatTanggalWaktuIndo($row['waktu_mulai']), formatTanggalWaktuIndo($row['waktu_kembali']), cekTerlambat($row) ? 'Terlambat' : 'Tepat Waktu'], ';', '"', '\\');
    }
    fclose($out);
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
  if ($label_rentang !== '') echo "<p style='text-align:center;'>Filter Waktu: " . htmlspecialchars($label_rentang) . "</p>";
  if ($filter_status !== '') echo "<p style='text-align:center;'>Filter Status: " . ($filter_status === 'tepat' ? 'Tepat Waktu' : 'Terlambat') . "</p>";
  echo "<table><thead><tr><th>No</th><th>Nomor Identitas</th><th>Nama Peminjam</th><th>Unit</th><th>Waktu Mulai</th><th>Waktu Kembali</th><th>Status</th></tr></thead><tbody>";
  $no = 1;
  foreach ($riwayat as $row) {
    $status_teks = cekTerlambat($row) ? 'Terlambat' : 'Tepat Waktu';
    echo "<tr><td class='text-center'>" . $no++ . "</td><td class='text-center text-bold'>&nbsp;" . htmlspecialchars($row['no_identitas']) . "</td><td>" . htmlspecialchars($row['nama']) . "</td><td class='text-center'>" . htmlspecialchars($row['kode_qr']) . "</td><td>" . formatTanggalWaktuIndo($row['waktu_mulai']) . "</td><td>" . formatTanggalWaktuIndo($row['waktu_kembali']) . "</td><td class='text-center'>" . $status_teks . "</td></tr>";
  }
  echo "</tbody></table></body></html>";
  exit;
}

$url_xls = '?' . http_build_query(array_merge($_GET, ['export' => 'xls']));
$url_csv = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
$label_status = ['' => 'Semua status', 'tepat' => 'Tepat Waktu', 'terlambat' => 'Terlambat'];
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
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css">
  <link rel="stylesheet" href="../assets/css/custom.css">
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
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a" style="margin-bottom: 24px;">
        <div>
          <h1 class="page-title">Riwayat Peminjaman</h1>
          <p class="page-sub">Rekap seluruh peminjaman Go-bike</p>
        </div>
        <span class="pill">Admin - RT POLINEMA</span>
      </header>

      <section class="panel riwayat">
        <div class="panel-head-tools">
          <h2>Data Riwayat</h2>
          <div class="toolbar-group">
            <form method="GET" action="" class="toolbar-form" id="filterForm">
              <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($filter_status) ?>">
              <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">
              <div class="dd" id="ddFilter">
                <button type="button" class="tool-btn <?= $filter_status !== '' ? 'active' : '' ?>" title="Filter status: <?= htmlspecialchars($label_status[$filter_status]) ?>" aria-label="Filter status" aria-haspopup="true">
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="4" y1="21" x2="4" y2="14"></line><line x1="4" y1="10" x2="4" y2="3"></line><line x1="12" y1="21" x2="12" y2="12"></line><line x1="12" y1="8" x2="12" y2="3"></line><line x1="20" y1="21" x2="20" y2="16"></line><line x1="20" y1="12" x2="20" y2="3"></line><line x1="1" y1="14" x2="7" y2="14"></line><line x1="9" y1="8" x2="15" y2="8"></line><line x1="17" y1="16" x2="23" y2="16"></line>
                  </svg>
                </button>
                <div class="dd-menu" style="left: 0; right: auto;">
                  <div class="dd-title">Status pengembalian</div>
                  <?php foreach ($label_status as $val => $teks): ?>
                    <button type="button" data-status="<?= $val ?>" class="<?= $filter_status === $val ? 'sel' : '' ?>"><?= $teks ?></button>
                  <?php endforeach; ?>
                </div>
              </div>

              <div class="calendar-btn-wrap <?= ($dari !== '' || $sampai !== '') ? 'has-date' : '' ?>" id="calendarBtn" title="<?= ($dari !== '' || $sampai !== '') ? 'Rentang: ' . htmlspecialchars($label_rentang) : 'Filter rentang tanggal & jam' ?>">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>
                </svg>
                <input type="text" id="waktuPicker" readonly aria-label="Filter rentang tanggal & jam">
              </div>

              <div class="search-box">
                <input type="search" name="search" placeholder="Cari NIM/Nama..." value="<?= htmlspecialchars($search) ?>">
                <button type="submit">Cari</button>
              </div>
            </form>

            <div class="dd" id="ddExport">
              <button type="button" class="btn-export" aria-haspopup="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="12" y1="11" x2="12" y2="18"></line><polyline points="9 15 12 18 15 15"></polyline>
                </svg>
                Ekspor
                <svg class="chev" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                  <polyline points="6 9 12 15 18 9"></polyline>
                </svg>
              </button>
              <div class="dd-menu">
                <div class="dd-title">Format file</div>
                <a href="<?= htmlspecialchars($url_xls) ?>">
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"></rect><line x1="3" y1="9" x2="21" y2="9"></line><line x1="3" y1="15" x2="21" y2="15"></line><line x1="9" y1="3" x2="9" y2="21"></line></svg>
                  Excel (.xls)
                </a>
                <a href="<?= htmlspecialchars($url_csv) ?>">
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="8" y1="13" x2="16" y2="13"></line><line x1="8" y1="17" x2="16" y2="17"></line></svg>
                  CSV (.csv)
                </a>
              </div>
            </div>
          </div>
        </div>

        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Nomor Identitas</th>
                <th>Nama</th>
                <th>Unit</th>
                <th>Waktu Mulai</th>
                <th>Waktu Kembali</th>
                <th>Info</th>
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
                      if ($rata >= 4) $kondisi_text = 'Baik';
                      elseif ($rata >= 2.5) $kondisi_text = 'Perlu perawatan';
                      else $kondisi_text = 'Rusak';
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
                    <td class="nim"><?= htmlspecialchars($row['no_identitas']) ?></td>
                    <td><?= htmlspecialchars($row['nama']) ?></td>
                    <td><span class="unit-chip"><?= htmlspecialchars($row['kode_qr']) ?></span></td>
                    <td class="col-waktu"><?= formatTanggalWaktuIndo($row['waktu_mulai']) ?></td>
                    <td class="col-waktu"><?= formatTanggalWaktuIndo($row['waktu_kembali']) ?></td>
                    <td class="col-info">
                      <button type="button" class="btn-detail" data-detail="<?= htmlspecialchars(json_encode($detail, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="bukaDetail(this)">Detail</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="6" class="empty-state">Tidak ada data riwayat peminjaman ditemukan.</td>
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
  <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/l10n/id.js"></script>
  <script>
    // ---------- Rentang tanggal & jam (Flatpickr range) ----------
    const inputRange = document.getElementById('waktuPicker');
    const dariInput = document.getElementById('dariInput');
    const sampaiInput = document.getElementById('sampaiInput');
    const formFilter = document.getElementById('filterForm');

    function pecah(v) {
      if (!v || v.indexOf('T') < 0) return null;
      const p = v.split('T');
      return { tgl: p[0], jam: p[1] };
    }

    const awalDari = pecah(dariInput.value);
    const awalSampai = pecah(sampaiInput.value);
    const tglAwal = [];
    if (awalDari) tglAwal.push(awalDari.tgl);
    if (awalSampai) tglAwal.push(awalSampai.tgl);

    let fpInst, elJamDari, elJamSampai, elRingkasan;

    function ringkasan(pesanError) {
      if (pesanError) {
        elRingkasan.textContent = pesanError;
        elRingkasan.classList.add('err');
        return;
      }
      elRingkasan.classList.remove('err');
      const d = fpInst.selectedDates;
      if (!d.length) {
        elRingkasan.textContent = 'Pilih tanggal mulai dan tanggal selesai';
        return;
      }
      const a = fpInst.formatDate(d[0], 'd M Y');
      const b = fpInst.formatDate(d[d.length - 1], 'd M Y');
      elRingkasan.textContent = a + ' ' + elJamDari.value + '  →  ' + b + ' ' + elJamSampai.value;
    }

    function pilihPreset(p) {
      const s = new Date();
      const e = new Date();
      if (p === 'yesterday') { s.setDate(s.getDate() - 1); e.setDate(e.getDate() - 1); }
      else if (p === '7') { s.setDate(s.getDate() - 6); }
      else if (p === 'month') { s.setDate(1); }
      fpInst.setDate([s, e], true);
      fpInst.jumpToDate(s);
      elJamDari.value = '00:00';
      elJamSampai.value = '23:59';
      ringkasan();
    }

    function terapkanRentang() {
      if (!fpInst.selectedDates.length) fpInst.setDate(new Date(), true);
      const d = fpInst.selectedDates;
      const tglA = fpInst.formatDate(d[0], 'Y-m-d');
      const tglB = fpInst.formatDate(d[d.length - 1], 'Y-m-d');
      const jamA = elJamDari.value || '00:00';
      const jamB = elJamSampai.value || '23:59';

      if (tglA === tglB && jamA > jamB) {
        ringkasan('Jam awal harus lebih kecil dari jam akhir');
        return;
      }
      dariInput.value = tglA + 'T' + jamA;
      sampaiInput.value = tglB + 'T' + jamB;
      fpInst.close();
      formFilter.submit();
    }

    function hapusRentang() {
      dariInput.value = '';
      sampaiInput.value = '';
      fpInst.clear();
      fpInst.close();
      formFilter.submit();
    }

    flatpickr(inputRange, {
      mode: 'range',
      locale: 'id',
      dateFormat: 'Y-m-d',
      defaultDate: tglAwal.length ? tglAwal : null,
      disableMobile: true,
      animate: true,
      position: 'auto right',
      onOpen: function () { document.body.classList.add('fp-open'); },
      onClose: function () { document.body.classList.remove('fp-open'); },
      onChange: function () { ringkasan(); },
      onReady: function (selectedDates, dateStr, instance) {
        fpInst = instance;

        const panel = document.createElement('div');
        panel.className = 'fp-extra';
        panel.innerHTML =
          '<div class="fp-presets">' +
          '<button type="button" data-p="today">Hari ini</button>' +
          '<button type="button" data-p="yesterday">Kemarin</button>' +
          '<button type="button" data-p="7">7 hari</button>' +
          '<button type="button" data-p="month">Bulan ini</button>' +
          '</div>' +
          '<div class="fp-time">' +
          '<label>Dari jam<input type="time" id="fpJamDari"></label>' +
          '<label>Sampai jam<input type="time" id="fpJamSampai"></label>' +
          '</div>' +
          '<div class="fp-summary" id="fpSummary"></div>' +
          '<div class="fp-footer">' +
          '<button type="button" class="fp-btn-clear">Hapus</button>' +
          '<button type="button" class="fp-btn-ok">Terapkan</button>' +
          '</div>';
        instance.calendarContainer.appendChild(panel);

        elJamDari = panel.querySelector('#fpJamDari');
        elJamSampai = panel.querySelector('#fpJamSampai');
        elRingkasan = panel.querySelector('#fpSummary');
        elJamDari.value = awalDari ? awalDari.jam : '00:00';
        elJamSampai.value = awalSampai ? awalSampai.jam : '23:59';

        elJamDari.addEventListener('input', function () { ringkasan(); });
        elJamSampai.addEventListener('input', function () { ringkasan(); });
        panel.querySelectorAll('.fp-presets button').forEach(function (b) {
          b.addEventListener('click', function () { pilihPreset(b.dataset.p); });
        });
        panel.querySelector('.fp-btn-clear').addEventListener('click', hapusRentang);
        panel.querySelector('.fp-btn-ok').addEventListener('click', terapkanRentang);

        ringkasan();
      }
    });

    document.querySelectorAll('.dd').forEach(function (dd) {
      const trigger = dd.querySelector('.tool-btn, .btn-export');
      trigger.addEventListener('click', function (e) {
        e.stopPropagation();
        document.querySelectorAll('.dd.open').forEach(function (o) { if (o !== dd) o.classList.remove('open'); });
        dd.classList.toggle('open');
      });
    });

    document.addEventListener('click', function (e) {
      if (!e.target.closest('.dd')) {
        document.querySelectorAll('.dd.open').forEach(function (o) { o.classList.remove('open'); });
      }
    });

    document.querySelectorAll('#ddFilter .dd-menu button').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.getElementById('statusInput').value = btn.dataset.status;
        document.getElementById('filterForm').submit();
      });
    });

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
  </script>
</body>
</html>