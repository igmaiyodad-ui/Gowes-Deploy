<?php
session_start();

// ==========================================
// 1. PROTEKSI HALAMAN (SUPERADMIN)
// ==========================================
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'superadmin') {
    header("Location: ../auth/login.php"); 
    exit;
}

// ==========================================
// 2. KONEKSI DATABASE
// ==========================================
require_once '../config/koneksi.php';

// ==========================================
// 3. LOGIKA FILTER & PENCARIAN
// ==========================================
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

function parseRentang($v) {
    return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}
$dari = parseRentang(isset($_GET['dari']) ? trim($_GET['dari']) : '');
$sampai = parseRentang(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');
$label_rentang = '';
if ($dari !== '' || $sampai !== '') {
    $label_rentang = ($dari !== '' ? date('d/m/Y', strtotime(str_replace('T', ' ', $dari))) : '...')
        . ' s/d ' . ($sampai !== '' ? date('d/m/Y', strtotime(str_replace('T', ' ', $sampai))) : '...');
}

try {
    $sql = "SELECT s.*, pm.nama, pm.no_identitas,
            (SELECT COUNT(*) FROM peminjaman p WHERE p.id_peminjam = pm.id_peminjam AND p.status_keterlambatan = 'Terlambat') as total_terlambat
            FROM sanksi s
            JOIN peminjam pm ON s.id_peminjam = pm.id_peminjam";
            
    $where_clauses = [];
    $params = [];

    if (!empty($search)) {
        $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search)";
        $params[':search'] = "%$search%";
    }

    if ($dari !== '') {
        $where_clauses[] = "s.tgl_selesai >= :dari";
        $params[':dari'] = substr($dari, 0, 10);
    }

    if ($sampai !== '') {
        $where_clauses[] = "s.tgl_mulai <= :sampai";
        $params[':sampai'] = substr($sampai, 0, 10);
    }

    if (count($where_clauses) > 0) {
        $sql .= " WHERE " . implode(" AND ", $where_clauses);
    }

    $sql .= " ORDER BY s.tgl_selesai DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $sanksi = $stmt->fetchAll();
    
} catch (PDOException $e) {
    die("Error mengambil data sanksi: " . $e->getMessage());
}

$bulan_indo = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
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
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css">
  <link rel="stylesheet" href="../assets/css/custom.css">
</head>
<body class="admin" data-peran="superadmin">
  <div class="admin-shell">
    
    <!-- ===== SIDEBAR SUPER ADMIN ===== -->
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
        <a href="sanksi.php" class="on">Sanksi</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
        <a href="tambah-petugas-admin.php">Manajemen Pengguna</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <!-- ===== KONTEN UTAMA ===== -->
    <main class="main">
      <header class="topbar-a">
        <div>
          <h1 class="page-title">Sanksi</h1>
          <p class="page-sub">Teguran 1: suspen 3 hari · Teguran 2: 1 minggu · Teguran 3: permanen</p>
        </div>
        <span class="pill">Super Admin</span>
      </header>

      <section class="panel">
        <div class="panel-head-tools">
          <h2>Rekap Sanksi</h2>
          
          <div class="toolbar-group">
            <form method="GET" action="" class="toolbar-form" id="filterForm">
              <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

              <!-- Filter Tanggal -->
              <div class="calendar-btn-wrap <?= ($dari !== '' || $sampai !== '') ? 'has-date' : '' ?>" id="calendarBtn" title="<?= ($dari !== '' || $sampai !== '') ? 'Rentang: ' . htmlspecialchars($label_rentang) : 'Filter rentang tanggal' ?>">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                  <line x1="16" y1="2" x2="16" y2="6"></line>
                  <line x1="8" y1="2" x2="8" y2="6"></line>
                  <line x1="3" y1="10" x2="21" y2="10"></line>
                </svg>
                <input type="text" id="waktuPicker" readonly aria-label="Filter rentang tanggal">
              </div>

              <!-- Pencarian -->
              <div class="search-box">
                <input type="search" name="search" placeholder="Cari NIM / Nama" value="<?= htmlspecialchars($search) ?>">
                <button type="submit">Cari</button>
              </div>
            </form>
          </div>
        </div>

        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Nomor Identitas</th>
                <th>Nama</th>
                <th>Status Terlambat</th>
                <th>Periode Suspen</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($sanksi) > 0): ?>
                <?php foreach ($sanksi as $row): ?>
                  <?php 
                    $tgl_mulai = strtotime($row['tgl_mulai']);
                    $tgl_selesai = strtotime($row['tgl_selesai']);
                    $format_mulai = date('d', $tgl_mulai) . ' ' . $bulan_indo[(int)date('m', $tgl_mulai)];
                    $format_selesai = date('d', $tgl_selesai) . ' ' . $bulan_indo[(int)date('m', $tgl_selesai)];
                    
                    $hari_ini = date('Y-m-d');
                    $is_aktif = ($hari_ini >= $row['tgl_mulai'] && $hari_ini <= $row['tgl_selesai']);
                    $status_class = $is_aktif ? 'chip-bad' : 'chip-ok';
                  ?>
                  <tr>
                    <td><strong><?= htmlspecialchars($row['no_identitas']) ?></strong></td>
                    <td><?= htmlspecialchars($row['nama']) ?></td>
                    <td>
                      <span style="font-size: 13px; margin-right: 8px;"><?= $row['total_terlambat'] ?> kali</span>
                      <span class="chip <?= $status_class ?>"><?= htmlspecialchars($row['jenis_tanggungan']) ?></span>
                    </td>
                    <td>
                      <?php if($is_aktif): ?>
                        <?= $format_mulai ?> – <?= $format_selesai ?> <?= date('Y', $tgl_selesai) ?>
                      <?php else: ?>
                        <span style="color: var(--gw-muted);">Selesai (<?= $format_mulai ?> – <?= $format_selesai ?>)</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                    <td colspan="4" class="empty-state">
                        Tidak ada data sanksi ditemukan.
                    </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <!-- MODAL POP-UP LOGOUT -->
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
          <p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman superadmin.</p>
          <div class="modal-actions">
              <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
              <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
          </div>
      </div>
  </div>

  <script src="../assets/js/logout-modal.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/l10n/id.js"></script>
  <script>
    // ---------- Rentang tanggal (Flatpickr range) ----------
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

    let fpInst, elRingkasan;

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
      elRingkasan.textContent = a + '  →  ' + b;
    }

    function pilihPreset(p) {
      const s = new Date();
      const e = new Date();
      if (p === 'yesterday') { s.setDate(s.getDate() - 1); e.setDate(e.getDate() - 1); }
      else if (p === '7') { s.setDate(s.getDate() - 6); }
      else if (p === 'month') { s.setDate(1); }
      fpInst.setDate([s, e], true);
      fpInst.jumpToDate(s);
      ringkasan();
    }

    function terapkanRentang() {
      if (!fpInst.selectedDates.length) fpInst.setDate(new Date(), true);
      const d = fpInst.selectedDates;
      const tglA = fpInst.formatDate(d[0], 'Y-m-d');
      const tglB = fpInst.formatDate(d[d.length - 1], 'Y-m-d');

      dariInput.value = tglA + 'T00:00';
      sampaiInput.value = tglB + 'T23:59';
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
          '<div class="fp-summary" id="fpSummary"></div>' +
          '<div class="fp-footer">' +
          '<button type="button" class="fp-btn-clear">Hapus</button>' +
          '<button type="button" class="fp-btn-ok">Terapkan</button>' +
          '</div>';
        instance.calendarContainer.appendChild(panel);

        elRingkasan = panel.querySelector('#fpSummary');
        panel.querySelectorAll('.fp-presets button').forEach(function (b) {
          b.addEventListener('click', function () { pilihPreset(b.dataset.p); });
        });
        panel.querySelector('.fp-btn-clear').addEventListener('click', hapusRentang);
        panel.querySelector('.fp-btn-ok').addEventListener('click', terapkanRentang);

        ringkasan();
      }
    });
  </script>
</body>
</html>