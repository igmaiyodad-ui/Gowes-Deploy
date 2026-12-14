<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'petugas') {
    header("Location: ../auth/login.php");
    exit;
}
require_once '../config/koneksi.php';

$id_shelter_petugas = isset($_SESSION['id_shelter']) ? (int) $_SESSION['id_shelter'] : 0;
if ($id_shelter_petugas === 0) {
    echo "<script>alert('Akun petugas Anda belum ditugaskan ke shelter manapun.'); window.location='../auth/login.php?logout=true';</script>";
    exit;
}

// Logika kondisi (sama dengan admin & laporan.php)
if (!function_exists('labelKondisi')) {
    function labelKondisi($ban, $rem, $rantai, $rangka): array
    {
        $rata = ($ban + $rem + $rantai + $rangka) / 4;
        if ($rata >= 4)
            return ['Baik', 'chip-ok'];
        if ($rata >= 2.5)
            return ['Perlu perawatan', 'chip-warn'];
        return ['Rusak', 'chip-bad'];
    }
}

// ==========================================
// FILTER (?status= dan ?shelter=)
// ==========================================
$status_diizinkan = [
    'Tersedia'       => 'Unit Tersedia',
    'tidak-tersedia' => 'Unit Tidak Tersedia',
    'Rusak'          => 'Unit Rusak',
    'Perawatan'      => 'Unit Perawatan',
];
$status_req   = $_GET['status'] ?? '';
$status_aktif = isset($status_diizinkan[$status_req]) ? $status_req : '';

// Default: shelter milik petugas. Shelter lain hanya bisa dilihat
// lewat link dari dashboard (?shelter=ID), dan itu mode lihat saja.
$shelter_req        = isset($_GET['shelter']) ? (int) $_GET['shelter'] : 0;
$id_shelter_tampil  = $id_shelter_petugas;
$lihat_shelter_lain = false;

if ($shelter_req > 0 && $shelter_req !== $id_shelter_petugas) {
    $cek = $pdo->prepare("SELECT 1 FROM shelter WHERE id_shelter = ?");
    $cek->execute([$shelter_req]);
    if ($cek->fetchColumn()) {
        $id_shelter_tampil  = $shelter_req;
        $lihat_shelter_lain = true;
    }
}

$q = $pdo->prepare("SELECT nama_shelter FROM shelter WHERE id_shelter = ?");
$q->execute([$id_shelter_tampil]);
$nama_shelter_filter = (string) $q->fetchColumn();

try {
    $sql = "SELECT s.id_sepeda, s.kode_qr, s.id_shelter, sh.nama_shelter,
                   CASE
                       WHEN EXISTS (SELECT 1 FROM peminjaman p
                                    WHERE p.id_sepeda = s.id_sepeda AND p.waktu_kembali IS NULL)
                           THEN 'Dipinjam'
                       WHEN s.status_ketersediaan::text = 'Dipinjam' THEN 'Tersedia'
                       ELSE s.status_ketersediaan::text
                   END AS status_tampil,
                   lt.nilai_ban, lt.nilai_rem, lt.nilai_rantai, lt.nilai_rangka_bodi
            FROM sepeda s
            JOIN shelter sh ON s.id_shelter = sh.id_shelter
            LEFT JOIN LATERAL (
                SELECT lk.nilai_ban, lk.nilai_rem, lk.nilai_rantai, lk.nilai_rangka_bodi
                FROM laporan_kondisi lk
                JOIN peminjaman p ON lk.id_peminjaman = p.id_peminjaman
                WHERE p.id_sepeda = s.id_sepeda
                ORDER BY lk.tgl_lapor DESC, lk.id_laporankondisi DESC
                LIMIT 1
            ) lt ON true
            WHERE s.id_shelter = :sid
            ORDER BY s.id_sepeda ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['sid' => $id_shelter_tampil]);
    $units = $stmt->fetchAll();
} catch (PDOException $e) {
    die("Error mengambil data unit: " . $e->getMessage());
}

// Penyaringan status di PHP, memakai status_tampil (sama dengan yang tampil di tabel)
$units = array_values(array_filter($units, function ($u) use ($status_aktif) {
    $st = $u['status_tampil'];
    if ($status_aktif === 'tidak-tersedia') return $st !== 'Tersedia';
    if ($status_aktif !== '') return $st === $status_aktif;
    return true;
}));

$filter_teks = [];
if ($status_aktif !== '') $filter_teks[] = $status_diizinkan[$status_aktif];
if ($lihat_shelter_lain)  $filter_teks[] = $nama_shelter_filter . ' (hanya lihat)';
$ada_filter = count($filter_teks) > 0;
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Unit Go-bike · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  <link rel="stylesheet" href="../assets/css/fonts.css"><link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css"><link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css"><link rel="stylesheet" href="../assets/css/loader.css">
  <style>
    :root {
      --gowes-indigo: #231F7B;
      --gowes-indigo-hover: #1B1763;
      --gowes-soft: #E5E7FB;
      --gowes-soft-hover: #D4D7F9;
    }

    /* Banner filter aktif */
    .toast-banner {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      padding: 12px 16px;
      border-radius: 10px;
      font-size: 13.5px;
      font-weight: 600;
      margin-bottom: 16px;
    }
    .toast-banner.info {
      background: #E5E7FB;
      color: #231F7B;
      border: 1px solid #D4D7F9;
    }
    .toast-banner.info a {
      color: inherit;
      font-weight: 700;
      text-decoration: none;
      white-space: nowrap;
    }

    /* Header Daftar Unit + Search + Filter */
    .panel-head-unit {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 18px;
      flex-wrap: wrap;
    }
    .panel-head-unit h2 {
      margin: 0;
      font-size: 18px;
      font-weight: 700;
      color: #111827;
    }
    .toolbar-unit {
      display: flex;
      align-items: center;
      gap: 10px;
      position: relative;
    }
    .search-unit {
      position: relative;
      display: flex;
      align-items: center;
    }
    .search-unit svg {
      position: absolute;
      left: 13px;
      width: 16px;
      height: 16px;
      color: #6B7280;
      pointer-events: none;
    }
    .search-unit input {
      height: 40px;
      width: 245px;
      padding: 0 34px 0 38px;
      border: 1.5px solid var(--gowes-indigo);
      border-radius: 9px;
      font-size: 13.5px;
      color: #111827;
      background: #FFFFFF;
      outline: none;
      transition: box-shadow 0.15s ease;
    }
    .search-unit input::placeholder { color: #6B7280; }
    .search-unit input:focus { box-shadow: 0 0 0 3px rgba(35, 31, 123, 0.14); }
    .btn-clear-search {
      position: absolute;
      right: 10px;
      background: none;
      border: none;
      color: #9CA3AF;
      font-size: 16px;
      line-height: 1;
      cursor: pointer;
      display: none;
      padding: 2px;
    }
    .btn-clear-search.show { display: block; }
    .btn-clear-search:hover { color: #374151; }

    .btn-filter-unit {
      height: 40px;
      padding: 0 16px;
      background: var(--gowes-indigo);
      color: #FFFFFF;
      border: none;
      border-radius: 9px;
      font-size: 13.5px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      cursor: pointer;
      transition: background 0.15s ease;
      position: relative;
    }
    .btn-filter-unit:hover { background: var(--gowes-indigo-hover); }
    .filter-badge-count {
      display: none;
      align-items: center;
      justify-content: center;
      min-width: 18px;
      height: 18px;
      padding: 0 5px;
      border-radius: 999px;
      background: #FFFFFF;
      color: var(--gowes-indigo);
      font-size: 11px;
      font-weight: 700;
    }
    .filter-badge-count.show { display: inline-flex; }

    /* Dropdown Filter */
    .filter-popover {
      display: none;
      position: absolute;
      top: calc(100% + 8px);
      right: 0;
      width: 250px;
      background: #FFFFFF;
      border: 1px solid #E5E7EB;
      border-radius: 12px;
      box-shadow: 0 12px 30px rgba(17, 24, 39, 0.14);
      padding: 16px;
      z-index: 40;
    }
    .filter-popover.show { display: block; }
    .filter-item { margin-bottom: 12px; }
    .filter-item label {
      display: block;
      font-size: 12px;
      font-weight: 600;
      color: #4B5563;
      margin-bottom: 5px;
    }
    .filter-item select {
      width: 100%;
      height: 36px;
      padding: 0 10px;
      border: 1px solid #D1D5DB;
      border-radius: 8px;
      font-size: 13px;
      color: #111827;
      background: #FFFFFF;
      outline: none;
    }
    .filter-item select:focus { border-color: var(--gowes-indigo); }
    .filter-footer {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      padding-top: 6px;
      border-top: 1px solid #F3F4F6;
    }
    .btn-filter-reset {
      padding: 6px 12px;
      border-radius: 7px;
      border: 1px solid #E5E7EB;
      background: #F9FAFB;
      color: #374151;
      font-size: 12.5px;
      font-weight: 600;
      cursor: pointer;
    }
    .btn-filter-reset:hover { background: #F3F4F6; }
    .btn-filter-close {
      padding: 6px 14px;
      border-radius: 7px;
      border: none;
      background: var(--gowes-indigo);
      color: #FFFFFF;
      font-size: 12.5px;
      font-weight: 600;
      cursor: pointer;
    }

    /* Tabel & Header Sortable */
    .tbl-unit { width: 100%; border-collapse: collapse; }
    .tbl-unit thead tr { background: #F8FAFC; }
    .tbl-unit thead th {
      text-align: left;
      font-size: 13px;
      font-weight: 600;
      color: #6B7280;
      padding: 13px 16px;
      border-bottom: 1px solid #ECEEF2;
      white-space: nowrap;
    }
    .tbl-unit thead th.sortable {
      cursor: pointer;
      user-select: none;
      transition: color 0.15s ease;
    }
    .tbl-unit thead th.sortable:hover { color: #111827; }
    .th-flex { display: inline-flex; align-items: center; gap: 6px; }
    .sort-bars {
      width: 14px;
      height: 14px;
      color: #9CA3AF;
      flex-shrink: 0;
      transition: transform 0.2s ease, color 0.2s ease;
    }
    .tbl-unit thead th.asc,
    .tbl-unit thead th.desc { color: #111827; }
    .tbl-unit thead th.asc .sort-bars,
    .tbl-unit thead th.desc .sort-bars { color: var(--gowes-indigo); }
    .tbl-unit thead th.desc .sort-bars { transform: scaleY(-1); }
    .tbl-unit tbody td {
      padding: 16px;
      border-bottom: 1px solid #F1F3F6;
      font-size: 14px;
      color: #1F2937;
      vertical-align: middle;
    }
    .tbl-unit tbody tr:hover { background: #FAFBFD; }
    .tbl-unit tbody tr:last-child td { border-bottom: none; }
    .unit-code { font-weight: 600; color: #111827; }

    /* Pill / Chip Status & Kondisi */
    .badge-pill {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 5px 15px;
      border-radius: 999px;
      font-size: 12.5px;
      font-weight: 600;
      line-height: 1.25;
      white-space: nowrap;
    }
    .badge-tersedia,
    .badge-baik { background: #DCFCE7; color: #16A34A; }
    .badge-dipinjam { background: #E5E7FB; color: var(--gowes-indigo); }
    .badge-perawatan,
    .badge-perlu { background: #FEF3C7; color: #B45309; }
    .badge-rusak { background: #FEE2E2; color: #DC2626; }

    @media (max-width: 768px) {
      .main { padding: 16px !important; }
      .topbar-a { flex-direction: column; align-items: flex-start; gap: 10px; }
      .topbar-a h1 { font-size: 22px; line-height: 1.25; }
      .panel { padding: 16px; margin-top: 16px; }
      .panel-head-unit { flex-direction: column; align-items: stretch; }
      .toolbar-unit { width: 100%; }
      .search-unit { flex: 1; }
      .search-unit input { width: 100%; }
      .table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
      .tbl-unit { min-width: 560px; }
    }
  </style>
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
        <label class="hamburger" for="nav-toggle" aria-label="Buka menu"><span></span><span></span><span></span></label>
      </div>
      <nav class="menu" aria-label="Menu Petugas / Satpam">
        <a href="dashboard.php">Dashboard</a>
        <a href="unit.php" class="on">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div><h1>Unit Go-bike</h1><p>Kelola data unit dan status ketersediaan · <?= htmlspecialchars($nama_shelter_filter) ?></p></div>
        <span class="pill">Petugas - Satpam</span>
      </header>

      <section class="panel">
        <?php if ($ada_filter): ?>
          <div class="toast-banner info">
            <span>
              Menampilkan: <b><?= htmlspecialchars(implode(' · ', $filter_teks)) ?></b>
              (<span id="bannerCount"><?= count($units) ?></span> unit)
            </span>
            <a href="unit.php">Kembali ke unit shelter saya</a>
          </div>
        <?php endif; ?>

        <div class="panel-head-unit">
          <h2>Daftar Unit</h2>
          <div class="toolbar-unit">
            <div class="search-unit">
              <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="8"></circle>
                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
              </svg>
              <input type="text" id="searchUnit" placeholder="Cari ID Go-bike / Shelter" autocomplete="off">
              <button type="button" class="btn-clear-search" id="btnClearSearch" aria-label="Hapus pencarian">&times;</button>
            </div>

            <button type="button" class="btn-filter-unit" id="btnFilterUnit">
              <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round">
                <line x1="4" y1="6" x2="20" y2="6"></line>
                <line x1="7" y1="12" x2="17" y2="12"></line>
                <line x1="10" y1="18" x2="14" y2="18"></line>
              </svg>
              Filter
              <span class="filter-badge-count" id="filterBadgeCount">0</span>
            </button>

            <div class="filter-popover" id="filterPopover">
              <div class="filter-item">
                <label for="filterStatus">Status</label>
                <select id="filterStatus">
                  <option value="">Semua Status</option>
                  <option value="Tersedia">Tersedia</option>
                  <option value="Dipinjam">Dipinjam</option>
                  <option value="Perawatan">Perawatan</option>
                  <option value="Rusak">Rusak</option>
                </select>
              </div>
              <div class="filter-item">
                <label for="filterKondisi">Kondisi terakhir</label>
                <select id="filterKondisi">
                  <option value="">Semua Kondisi</option>
                  <option value="Baik">Baik</option>
                  <option value="Perlu perawatan">Perlu perawatan</option>
                  <option value="Rusak">Rusak</option>
                </select>
              </div>
              <div class="filter-footer">
                <button type="button" class="btn-filter-reset" id="btnResetFilter">Reset</button>
                <button type="button" class="btn-filter-close" id="btnCloseFilter">Terapkan</button>
              </div>
            </div>
          </div>
        </div>

        <div class="table-wrap">
          <table class="tbl tbl-unit" id="tableUnit">
            <thead>
              <tr>
                <th class="sortable asc" data-col="0">
                  <span class="th-flex">ID Go-bike
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="1">
                  <span class="th-flex">Shelter
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="2">
                  <span class="th-flex">Status
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
                <th class="sortable" data-col="3">
                  <span class="th-flex">Kondisi terakhir
                    <svg class="sort-bars" viewBox="0 0 16 16" fill="currentColor"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>
                  </span>
                </th>
              </tr>
            </thead>
            <tbody id="tbodyUnit">
              <?php if (count($units) > 0): ?>
                <?php foreach ($units as $row): ?>
                  <?php
                    $status_now = $row['status_tampil'];
                    if ($status_now === 'Dipinjam') {
                        $status_badge = 'badge-dipinjam';
                    } elseif ($status_now === 'Perawatan') {
                        $status_badge = 'badge-perawatan';
                    } elseif ($status_now === 'Rusak') {
                        $status_badge = 'badge-rusak';
                    } else {
                        $status_badge = 'badge-tersedia';
                    }

                    if ($row['nilai_ban'] !== null) {
                        [$kondisi_text, $kondisi_class] = labelKondisi(
                            $row['nilai_ban'], $row['nilai_rem'], $row['nilai_rantai'], $row['nilai_rangka_bodi']
                        );
                    } else {
                        $kondisi_text = 'Baik';
                        $kondisi_class = 'chip-ok';
                    }

                    $kondisi_badge = ($kondisi_text === 'Baik')
                        ? 'badge-baik'
                        : (($kondisi_text === 'Perlu perawatan') ? 'badge-perlu' : 'badge-rusak');
                  ?>
                  <tr data-status="<?= htmlspecialchars($status_now) ?>"
                      data-kondisi="<?= htmlspecialchars($kondisi_text) ?>">
                    <td class="unit-code"><?= htmlspecialchars($row['kode_qr']) ?></td>
                    <td><?= htmlspecialchars($row['nama_shelter']) ?></td>
                    <td><span class="badge-pill <?= $status_badge ?>"><?= htmlspecialchars($status_now) ?></span></td>
                    <td><span class="badge-pill <?= $kondisi_badge ?>"><?= htmlspecialchars($kondisi_text) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr><td colspan="4" style="text-align:center; padding: 24px; color: var(--muted);">
                  <?= $ada_filter ? 'Tidak ada unit yang sesuai dengan filter ini.' : 'Belum ada unit.' ?>
                </td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <!-- Modal Logout -->
  <div class="modal-overlay" id="logoutModal">
      <div class="modal-content">
          <div class="modal-icon"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg></div>
          <h2>Konfirmasi Keluar</h2><p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman petugas.</p>
          <div class="modal-actions"><button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button><a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a></div>
      </div>
  </div>

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
  <script src="../assets/js/loader.js"></script>
  <script>
    // Popover Filter
    const btnFilterUnit = document.getElementById('btnFilterUnit');
    const filterPopover = document.getElementById('filterPopover');
    const btnCloseFilter = document.getElementById('btnCloseFilter');

    btnFilterUnit.addEventListener('click', (e) => {
      e.stopPropagation();
      filterPopover.classList.toggle('show');
    });
    btnCloseFilter.addEventListener('click', () => {
      filterPopover.classList.remove('show');
    });
    document.addEventListener('click', (e) => {
      if (!filterPopover.contains(e.target) && !btnFilterUnit.contains(e.target)) {
        filterPopover.classList.remove('show');
      }
    });

    // Pencarian & Filter Real-time (di atas data yang sudah difilter dari server)
    const searchUnit = document.getElementById('searchUnit');
    const btnClearSearch = document.getElementById('btnClearSearch');
    const filterStatus = document.getElementById('filterStatus');
    const filterKondisi = document.getElementById('filterKondisi');
    const filterBadgeCount = document.getElementById('filterBadgeCount');
    const btnResetFilter = document.getElementById('btnResetFilter');
    const tbodyUnit = document.getElementById('tbodyUnit');

    function updateFilterBadge() {
      let activeCount = 0;
      if (filterStatus.value) activeCount++;
      if (filterKondisi.value) activeCount++;
      filterBadgeCount.textContent = activeCount;
      filterBadgeCount.classList.toggle('show', activeCount > 0);
    }

    function filterRows() {
      const q = searchUnit.value.toLowerCase().trim();
      const st = filterStatus.value;
      const kd = filterKondisi.value;
      const rows = Array.from(tbodyUnit.querySelectorAll('tr[data-status]'));
      let shown = 0;

      btnClearSearch.classList.toggle('show', q.length > 0);
      updateFilterBadge();

      rows.forEach(tr => {
        const kode = tr.children[0].innerText.toLowerCase();
        const shelter = tr.children[1].innerText.toLowerCase();
        const status = tr.children[2].innerText.toLowerCase();
        const kondisi = tr.children[3].innerText.toLowerCase();

        const matchText = !q || kode.includes(q) || shelter.includes(q) || status.includes(q) || kondisi.includes(q);
        const matchSt = !st || tr.dataset.status === st;
        const matchKd = !kd || tr.dataset.kondisi === kd;

        if (matchText && matchSt && matchKd) {
          tr.style.display = '';
          shown++;
        } else {
          tr.style.display = 'none';
        }
      });

      const bc = document.getElementById('bannerCount');
      if (bc) bc.textContent = shown;

      let emptyMsg = document.getElementById('emptyFilterRow');
      if (rows.length > 0 && shown === 0) {
        if (!emptyMsg) {
          emptyMsg = document.createElement('tr');
          emptyMsg.id = 'emptyFilterRow';
          emptyMsg.innerHTML = '<td colspan="4" style="text-align:center; padding:24px; color:var(--muted);">Tidak ada unit yang sesuai dengan pencarian atau filter.</td>';
          tbodyUnit.appendChild(emptyMsg);
        }
      } else if (emptyMsg) {
        emptyMsg.remove();
      }
    }

    searchUnit.addEventListener('input', filterRows);
    btnClearSearch.addEventListener('click', () => {
      searchUnit.value = '';
      searchUnit.focus();
      filterRows();
    });
    filterStatus.addEventListener('change', filterRows);
    filterKondisi.addEventListener('change', filterRows);
    btnResetFilter.addEventListener('click', () => {
      searchUnit.value = '';
      filterStatus.value = '';
      filterKondisi.value = '';
      filterRows();
    });

    // Sorting Kolom (ID Go-bike, Shelter, Status, Kondisi terakhir)
    document.querySelectorAll('#tableUnit th.sortable').forEach(th => {
      th.addEventListener('click', () => {
        const col = Number(th.dataset.col);
        const asc = !th.classList.contains('asc');
        document.querySelectorAll('#tableUnit th.sortable').forEach(h => h.classList.remove('asc', 'desc'));
        th.classList.add(asc ? 'asc' : 'desc');

        const rows = Array.from(tbodyUnit.querySelectorAll('tr[data-status]'));
        rows.sort((a, b) => {
          const tA = a.children[col].innerText.trim();
          const tB = b.children[col].innerText.trim();
          return asc
            ? tA.localeCompare(tB, 'id', { numeric: true })
            : tB.localeCompare(tA, 'id', { numeric: true });
        });
        rows.forEach(r => tbodyUnit.appendChild(r));
        filterRows();
      });
    });
  </script>
</body>
</html>