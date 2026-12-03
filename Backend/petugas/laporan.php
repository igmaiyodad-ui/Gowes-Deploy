<?php
session_start();
if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'petugas' && $_SESSION['role'] !== 'admin')) {
  header("Location: ../auth/login.php");
  exit;
}
require_once '../config/koneksi.php';

$is_admin = ($_SESSION['role'] === 'admin');
$id_shelter_petugas = isset($_SESSION['id_shelter']) ? (int) $_SESSION['id_shelter'] : 0;

// Logika Filter Pencarian, Kondisi & Tanggal
$search         = isset($_GET['cari']) ? trim($_GET['cari']) : '';
$filter_kondisi = isset($_GET['kondisi']) ? trim($_GET['kondisi']) : '';
$filter_date    = isset($_GET['date']) ? trim($_GET['date']) : '';

if (!in_array($filter_kondisi, ['baik', 'perawatan', 'rusak'], true)) {
  $filter_kondisi = '';
}
$tgl_obj = DateTime::createFromFormat('Y-m-d', $filter_date);
if (!$tgl_obj || $tgl_obj->format('Y-m-d') !== $filter_date) {
  $filter_date = '';
}

$where_clauses = [];
$params = [];

if (!$is_admin && $id_shelter_petugas > 0) {
  $where_clauses[] = "s.id_shelter = :id_shelter";
  $params[':id_shelter'] = $id_shelter_petugas;
}
if ($search !== '') {
  $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search OR s.kode_qr ILIKE :search)";
  $params[':search'] = "%$search%";
}
if ($filter_kondisi === 'baik') {
  $where_clauses[] = "((lk.nilai_ban + lk.nilai_rem + lk.nilai_rantai + lk.nilai_rangka_bodi) / 4.0) >= 4";
} elseif ($filter_kondisi === 'perawatan') {
  $where_clauses[] = "((lk.nilai_ban + lk.nilai_rem + lk.nilai_rantai + lk.nilai_rangka_bodi) / 4.0) >= 2.5 AND ((lk.nilai_ban + lk.nilai_rem + lk.nilai_rantai + lk.nilai_rangka_bodi) / 4.0) < 4";
} elseif ($filter_kondisi === 'rusak') {
  $where_clauses[] = "((lk.nilai_ban + lk.nilai_rem + lk.nilai_rantai + lk.nilai_rangka_bodi) / 4.0) < 2.5";
}
if ($filter_date !== '') {
  $where_clauses[] = "DATE(lk.tgl_lapor) = :filter_date";
  $params[':filter_date'] = $filter_date;
}

$where_sql = count($where_clauses) > 0 ? "WHERE " . implode(" AND ", $where_clauses) : "";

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

$bulan_indo = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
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
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css">
  <link rel="stylesheet" href="../assets/css/custom.css">
</head>

<body class="admin" data-peran="petugas">
  <div class="admin-shell">
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">
      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Petugas / Satpam</div>
        </div>
        <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
          <span></span>
          <span></span>
          <span></span>
        </label>
      </div>
      <nav class="menu" aria-label="Menu Petugas / Satpam">
        <a href="dashboard.php">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="laporan.php" class="on">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a" style="margin-bottom: 24px;">
        <div>
          <h1 class="page-title">Laporan Kondisi</h1>
          <p class="page-sub">Laporan yang dikirim mahasiswa setelah pengembalian</p>
        </div>
        <span class="pill"><?= $is_admin ? 'Admin' : 'Petugas - Satpam' ?></span>
      </header>

      <section class="panel riwayat tbl-plain">
        <div class="panel-head-tools">
          <h2>Laporan Kondisi Go-bike</h2>
          <div class="toolbar-group">
            <form method="GET" action="" class="toolbar-form" id="filterForm">
              <input type="hidden" name="kondisi" id="kondisiInput" value="<?= htmlspecialchars($filter_kondisi) ?>">
              <input type="hidden" name="date" id="dateInput" value="<?= htmlspecialchars($filter_date) ?>">

              <!-- Filter Kondisi -->
              <div class="dd" id="ddKondisi">
                <button type="button" class="tool-btn <?= $filter_kondisi !== '' ? 'active' : '' ?>" title="Filter kondisi" aria-label="Filter kondisi" aria-haspopup="true">
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="4" y1="21" x2="4" y2="14"></line><line x1="4" y1="10" x2="4" y2="3"></line><line x1="12" y1="21" x2="12" y2="12"></line><line x1="12" y1="8" x2="12" y2="3"></line><line x1="20" y1="21" x2="20" y2="16"></line><line x1="20" y1="12" x2="20" y2="3"></line><line x1="1" y1="14" x2="7" y2="14"></line><line x1="9" y1="8" x2="15" y2="8"></line><line x1="17" y1="16" x2="23" y2="16"></line>
                  </svg>
                </button>
                <div class="dd-menu" style="left: 0; right: auto;">
                  <div class="dd-title">Kondisi Sepeda</div>
                  <button type="button" data-kondisi="" class="<?= $filter_kondisi === '' ? 'sel' : '' ?>">Semua kondisi</button>
                  <button type="button" data-kondisi="baik" class="<?= $filter_kondisi === 'baik' ? 'sel' : '' ?>">Baik</button>
                  <button type="button" data-kondisi="perawatan" class="<?= $filter_kondisi === 'perawatan' ? 'sel' : '' ?>">Perlu perawatan</button>
                  <button type="button" data-kondisi="rusak" class="<?= $filter_kondisi === 'rusak' ? 'sel' : '' ?>">Rusak</button>
                </div>
              </div>

              <!-- Filter Tanggal -->
              <div class="calendar-btn-wrap <?= $filter_date !== '' ? 'has-date' : '' ?>" id="calendarBtn" title="<?= $filter_date !== '' ? 'Tanggal: ' . htmlspecialchars($filter_date) : 'Filter tanggal' ?>">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>
                </svg>
                <input type="text" id="waktuPicker" readonly aria-label="Filter tanggal">
              </div>

              <!-- Pencarian NIM / Nama -->
              <div class="search-box">
                <input type="search" name="cari" placeholder="Cari NIM / Nama" value="<?= htmlspecialchars($search) ?>">
                <button type="submit">Cari</button>
              </div>
            </form>
          </div>
        </div>

        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Tanggal</th>
                <th>Unit</th>
                <th>Nama</th>
                <th>Kondisi</th>
                <th>Keterangan</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($laporan) > 0): ?>
                <?php foreach ($laporan as $row): ?>
                  <?php
                  $ts = strtotime($row['tgl_lapor']);
                  $tgl = date('d', $ts) . ' ' . $bulan_indo[(int) date('m', $ts)] . ' ' . date('Y', $ts);
                  $rata = ($row['nilai_ban'] + $row['nilai_rem'] + $row['nilai_rantai'] + $row['nilai_rangka_bodi']) / 4;

                  if ($rata >= 4) {
                    $chip_class = 'chip-ok';
                    $status_text = 'Baik';
                  } elseif ($rata >= 2.5) {
                    $chip_class = 'chip-warn';
                    $status_text = 'Perlu perawatan';
                  } else {
                    $chip_class = 'chip-bad';
                    $status_text = 'Rusak';
                  }
                  ?>
                  <tr>
                    <td class="col-waktu"><?= $tgl ?></td>
                    <td><strong><?= htmlspecialchars($row['kode_qr']) ?></strong></td>
                    <td><?= htmlspecialchars($row['nama']) ?></td>
                    <td><span class="chip <?= $chip_class ?>"><?= $status_text ?></span></td>
                    <td><?= !empty($row['keterangan']) ? htmlspecialchars($row['keterangan']) : '-' ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="5" class="empty-state">Belum ada laporan kondisi.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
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
      <p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman petugas.</p>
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
    // ---------- Filter tanggal (Flatpickr) ----------
    const dateInput = document.getElementById('dateInput');
    const formFilter = document.getElementById('filterForm');
    let fpInst;

    flatpickr(document.getElementById('waktuPicker'), {
      locale: 'id',
      dateFormat: 'Y-m-d',
      defaultDate: dateInput.value || null,
      disableMobile: true,
      animate: true,
      position: 'auto right',
      onReady: function (selectedDates, dateStr, instance) {
        fpInst = instance;
        const footer = document.createElement('div');
        footer.className = 'fp-footer';
        footer.innerHTML =
          '<button type="button" class="fp-btn-clear">Hapus</button>' +
          '<button type="button" class="fp-btn-ok">Terapkan</button>';
        instance.calendarContainer.appendChild(footer);

        footer.querySelector('.fp-btn-clear').addEventListener('click', function () {
          dateInput.value = '';
          fpInst.clear();
          fpInst.close();
          formFilter.submit();
        });
        footer.querySelector('.fp-btn-ok').addEventListener('click', function () {
          dateInput.value = fpInst.selectedDates.length
            ? fpInst.formatDate(fpInst.selectedDates[0], 'Y-m-d')
            : '';
          fpInst.close();
          formFilter.submit();
        });
      }
    });

    // ---------- Dropdown filter kondisi ----------
    document.querySelectorAll('.dd').forEach(function (dd) {
      const trigger = dd.querySelector('.tool-btn');
      trigger.addEventListener('click', function (e) {
        e.stopPropagation();
        dd.classList.toggle('open');
      });
    });

    document.addEventListener('click', function (e) {
      if (!e.target.closest('.dd')) {
        document.querySelectorAll('.dd.open').forEach(function (o) { o.classList.remove('open'); });
      }
    });

    document.querySelectorAll('#ddKondisi .dd-menu button').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.getElementById('kondisiInput').value = btn.dataset.kondisi;
        formFilter.submit();
      });
    });
  </script>
</body>

</html>