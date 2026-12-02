<?php
session_start();
date_default_timezone_set('Asia/Jakarta');

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
  header("Location: ../auth/login.php");
  exit;
}
require_once '../config/koneksi.php';

$username = $_SESSION['username'] ?? 'admin';

// ===== STATISTIK =====
$unit_tersedia = (int) $pdo->query(
  "SELECT COUNT(*) FROM sepeda WHERE status_ketersediaan = 'Tersedia'"
)->fetchColumn();

$sedang_dipinjam = (int) $pdo->query(
  "SELECT COUNT(*) FROM peminjaman WHERE waktu_kembali IS NULL"
)->fetchColumn();

$terlambat = (int) $pdo->query(
  "SELECT COUNT(*) FROM peminjaman
   WHERE waktu_kembali IS NULL AND batas_kembali < NOW()"
)->fetchColumn();

$suspen_aktif = (int) $pdo->query(
  "SELECT COUNT(*) FROM sanksi
   WHERE CURRENT_DATE BETWEEN tgl_mulai AND tgl_selesai"
)->fetchColumn();

// ===== PEMINJAMAN AKTIF (maks 5) =====
$aktif = $pdo->query(
  "SELECT p.batas_kembali, p.status_peminjaman, pm.no_identitas, s.kode_qr, sh.nama_shelter
   FROM peminjaman p
   JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
   JOIN sepeda s ON p.id_sepeda = s.id_sepeda
   JOIN shelter sh ON p.id_shelter = sh.id_shelter
   WHERE p.waktu_kembali IS NULL
   ORDER BY p.waktu_mulai DESC LIMIT 5"
)->fetchAll();

// ===== KETERSEDIAAN PER SHELTER =====
$shelters = $pdo->query(
  "SELECT sh.nama_shelter, sh.lokasi,
          COUNT(s.id_sepeda) AS total,
          COUNT(s.id_sepeda) FILTER (WHERE s.status_ketersediaan = 'Tersedia') AS tersedia
   FROM shelter sh
   LEFT JOIN sepeda s ON s.id_shelter = sh.id_shelter
   GROUP BY sh.id_shelter, sh.nama_shelter, sh.lokasi
   ORDER BY sh.nama_shelter"
)->fetchAll();
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Dashboard · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">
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

      <nav class="menu">
        <a href="dashboard.php" class="on">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="sanksi.php">Sanksi</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
        <a href="data_peminjaman.php">Data Peminjam</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div>
          <h1>Dashboard Admin</h1>
          <p>Login sebagai: <b><?= htmlspecialchars($username) ?></b></p>
        </div>
        <span class="pill">Admin – RT POLINEMA</span>
      </header>

      <!-- STATISTIK -->
      <section class="stats">
        <div class="stat">
          <div class="k">Unit tersedia</div>
          <div class="v" style="color: var(--primary);"><?= $unit_tersedia ?></div>
        </div>
        <div class="stat">
          <div class="k">Sedang dipinjam</div>
          <div class="v"><?= $sedang_dipinjam ?></div>
        </div>
        <div class="stat">
          <div class="k">Terlambat</div>
          <div class="v" style="color: var(--orange);"><?= $terlambat ?></div>
        </div>
        <div class="stat">
          <div class="k">Suspen aktif</div>
          <div class="v" style="color: var(--red);"><?= $suspen_aktif ?></div>
        </div>
      </section>

      <!-- PEMINJAMAN AKTIF -->
      <section class="panel">
        <div class="panel-head">
          <h2>Peminjaman aktif</h2>
          <a href="peminjaman.php" class="link">Lihat semua</a>
        </div>
        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Nomor Identitas</th>
                <th>Unit</th>
                <th>Shelter</th>
                <th>Batas kembali</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($aktif) > 0): ?>
                <?php foreach ($aktif as $row): ?>
                  <?php
                  $status_db = $row['status_peminjaman'] ?? 'Menunggu';
                  $selisih = strtotime($row['batas_kembali']) - time();

                  if ($status_db === 'Menunggu') {
                    $chip_class = 'chip-info'; $chip_text = 'Menunggu Pinjam';
                  } elseif ($status_db === 'Menunggu Kembali') {
                    $chip_class = 'chip-info'; $chip_text = 'Menunggu Kembali';
                  } elseif ($selisih < 0) {
                    $chip_class = 'chip-bad'; $chip_text = 'Terlambat';
                  } elseif ($selisih < 1800) {
                    $chip_class = 'chip-warn'; $chip_text = 'Mendekati Batas';
                  } else {
                    $chip_class = 'chip-ok'; $chip_text = 'Dipinjam';
                  }
                  ?>
                  <tr>
                    <td><strong><?= htmlspecialchars($row['no_identitas']) ?></strong></td>
                    <td><?= htmlspecialchars($row['kode_qr']) ?></td>
                    <td><?= htmlspecialchars($row['nama_shelter']) ?></td>
                    <td><?= date('H.i', strtotime($row['batas_kembali'])) ?></td>
                    <td><span class="chip <?= $chip_class ?>"><?= $chip_text ?></span></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="5" style="text-align: center; color: var(--muted); padding: 32px;">
                    Tidak ada peminjaman aktif saat ini.
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <!-- KETERSEDIAAN PER SHELTER -->
      <section class="grid-2">
        <?php foreach ($shelters as $sh): ?>
          <div class="shelter-card">
            <h3><?= htmlspecialchars($sh['nama_shelter']) ?></h3>
            <p><?= htmlspecialchars($sh['lokasi']) ?></p>
            <b><?= (int) $sh['tersedia'] ?> dari <?= (int) $sh['total'] ?> unit tersedia</b>
          </div>
        <?php endforeach; ?>
      </section>
    </main>
  </div>

  <!-- MODAL LOGOUT -->
  <div class="modal-overlay" id="logoutModal">
    <div class="modal-content">
      <div class="modal-icon">
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"
          stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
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

  <script>
    function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
    function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
  </script>
</body>

</html>
