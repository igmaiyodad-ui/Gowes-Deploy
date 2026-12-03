<?php
session_start();

// ==========================================
// 1. KONEKSI DATABASE & PROTEKSI HALAMAN
// ==========================================
require_once '../config/koneksi.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'superadmin') {
  header("Location: ../auth/login.php");
  exit;
}

$nama_admin = isset($_SESSION['nama']) ? $_SESSION['nama'] : 'Super Admin';

// ==========================================
// 2. PARAMETER FILTER, PENCARIAN & EKSPOR
// ==========================================
$search = isset($_GET['cari']) ? trim($_GET['cari']) : '';
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';
if (!in_array($filter_status, ['tepat', 'terlambat'], true)) {
  $filter_status = '';
}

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

// ==========================================
// 3. QUERY DATA RIWAYAT PEMINJAMAN
// ==========================================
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
  if (!empty($row['durasi_pinjam'])) {
    return (int) $row['durasi_pinjam'] . ' jam';
  }
  if (empty($row['waktu_mulai']) || empty($row['waktu_kembali'])) return '0 jam';
  $d = (new DateTime($row['waktu_mulai']))->diff(new DateTime($row['waktu_kembali']));
  $jam = ($d->days * 24) + $d->h;
  return $jam . ' jam';
}

function formatWaktuTabel($dateString, $durasiTeks) {
  if (!$dateString) return '-';
  $bulan = [
    1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun',
    'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'
  ];
  $date = new DateTime($dateString);
  return (int) $date->format('j') . ' ' . $bulan[(int) $date->format('n')] . ' ' . $date->format('Y')
    . ' - ' . $durasiTeks . ' ' . $date->format('H.i') . ' WIB';
}

function formatTanggalWaktuDetail($dateString) {
  if (!$dateString) return '-';
  $date = new DateTime($dateString);
  return $date->format('d/m/Y H.i');
}

// ==========================================
// 4. EKSPOR DATA (CSV / EXCEL)
// ==========================================
if (isset($_GET['export']) && in_array($_GET['export'], ['csv', 'excel'], true)) {
  $ext = $_GET['export'] === 'excel' ? 'xls' : 'csv';
  $filename = 'riwayat_peminjaman_' . date('Ymd_His') . '.' . $ext;

  if ($_GET['export'] === 'excel') {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "<table border='1'><tr>
            <th>Nomor Identitas</th>
            <th>Nama</th>
            <th>Unit</th>
            <th>Waktu Mulai</th>
            <th>Waktu Kembali</th>
            <th>Status</th>
          </tr>";
    foreach ($riwayat as $row) {
      $durasiTeks = hitungDurasiTeks($row);
      $statusTeks = (cekStatusRiwayat($row) === 'terlambat') ? 'Terlambat' : 'Tepat Waktu';
      echo "<tr>
              <td>'" . htmlspecialchars($row['no_identitas']) . "</td>
              <td>" . htmlspecialchars($row['nama']) . "</td>
              <td>'" . htmlspecialchars($row['kode_qr']) . "</td>
              <td>" . htmlspecialchars(formatWaktuTabel($row['waktu_mulai'], $durasiTeks)) . "</td>
              <td>" . htmlspecialchars(formatWaktuTabel($row['waktu_kembali'], $durasiTeks)) . "</td>
              <td>" . htmlspecialchars($statusTeks) . "</td>
            </tr>";
    }
    echo "</table>";
    exit;
  } else {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Nomor Identitas', 'Nama', 'Unit', 'Waktu Mulai', 'Waktu Kembali', 'Status']);
    foreach ($riwayat as $row) {
      $durasiTeks = hitungDurasiTeks($row);
      $statusTeks = (cekStatusRiwayat($row) === 'terlambat') ? 'Terlambat' : 'Tepat Waktu';
      fputcsv($out, [
        $row['no_identitas'],
        $row['nama'],
        $row['kode_qr'],
        formatWaktuTabel($row['waktu_mulai'], $durasiTeks),
        formatWaktuTabel($row['waktu_kembali'], $durasiTeks),
        $statusTeks,
      ]);
    }
    fclose($out);
    exit;
  }
}

$exportBaseParams = $_GET;
unset($exportBaseParams['export']);
$queryStr = http_build_query($exportBaseParams);
$prefixExport = $queryStr !== '' ? ('?' . $queryStr . '&export=') : '?export=';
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

<body class="admin" data-peran="superadmin">

  <div class="admin-shell">
    <!-- ===== SIDEBAR ===== -->
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">

      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Super Admin</div>
        </div>

        <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
          <span></span>
          <span></span>
          <span></span>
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
        <a href="tambah-petugas-admin.php">Tambah Petugas/Admin</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <!-- ===== KONTEN UTAMA ===== -->
    <main class="main">
      <header class="topbar-a" style="margin-bottom: 24px;">
        <div>
          <h1 class="page-title">Riwayat Peminjaman</h1>
          <p class="page-sub">Rekap seluruh peminjaman Go-bike</p>
        </div>
        <span class="pill">Super Admin</span>
      </header>

      <section class="panel riwayat">
        <div class="panel-head-tools">
          <h2>Data Riwayat</h2>

          <div class="toolbar-group">
            <form method="GET" action="" class="toolbar-form" id="filterForm">
              <input type="hidden" name="status" id="statusInput" value="<?= htmlspecialchars($filter_status) ?>">
              <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

              <!-- Filter Status -->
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

              <!-- Filter Tanggal & Jam -->
              <div class="calendar-btn-wrap <?= ($dari !== '' || $sampai !== '') ? 'has-date' : '' ?>" id="calendarBtn" title="<?= ($dari !== '' || $sampai !== '') ? 'Rentang: ' . htmlspecialchars($label_rentang) : 'Filter rentang tanggal & jam' ?>">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>
                </svg>
                <input type="text" id="waktuPicker" readonly aria-label="Filter rentang tanggal & jam">
              </div>

              <!-- Kotak Pencarian -->
              <div class="search-box">
                <input type="search" name="cari" placeholder="Cari NIM / Nama" value="<?= htmlspecialchars($search) ?>">
                <button type="submit">Cari</button>
              </div>
            </form>

            <!-- Dropdown Ekspor -->
            <div class="dd" id="ddExport">
              <button type="button" class="btn-export" aria-haspopup="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                  <polyline points="14 2 14 8 20 8"></polyline>
                  <line x1="12" y1="18" x2="12" y2="12"></line>
                  <polyline points="9 15 12 12 15 15"></polyline>
                </svg>
                Ekspor
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="width:12px;height:12px;">
                  <polyline points="6 9 12 15 18 9"></polyline>
                </svg>
              </button>
              <div class="dd-menu">
                <div class="dd-title">Format ekspor</div>
                <a href="<?= htmlspecialchars($prefixExport . 'excel') ?>">Ekspor Excel (.xls)</a>
                <a href="<?= htmlspecialchars($prefixExport . 'csv') ?>">Ekspor CSV (.csv)</a>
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
                    <td><strong><?= htmlspecialchars($row['no_identitas']) ?></strong></td>
                    <td><?= htmlspecialchars($row['nama']) ?></td>
                    <td><span class="chip chip-info"><?= htmlspecialchars($row['kode_qr']) ?></span></td>
                    <td class="col-waktu"><?= formatWaktuTabel($row['waktu_mulai'], $durasiTeks) ?></td>
                    <td class="col-waktu"><?= formatWaktuTabel($row['waktu_kembali'], $durasiTeks) ?></td>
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
        <button type="button" onclick="tutupDetail()">Keluar</button>
      </div>
    </div>
  </div>

  <!-- MODAL POP-UP LOGOUT -->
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

    // ---------- Dropdown filter & ekspor ----------
    document.querySelectorAll('.dd').forEach(function (dd) {
      const trigger = dd.querySelector('.tool-btn, .btn-export');
      trigger.addEventListener('click', function (e) {
        e.stopPropagation();
        document.querySelectorAll('.dd.open').forEach(function (o) {
          if (o !== dd) o.classList.remove('open');
        });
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
  </script>
</body>

</html>