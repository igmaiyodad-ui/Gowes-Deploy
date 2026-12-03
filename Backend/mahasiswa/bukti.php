<?php
session_start();

// ==========================================
// 1. KONEKSI DATABASE & PROTEKSI HALAMAN
// ==========================================
require_once '../config/koneksi.php'; 

if (!isset($_SESSION['id_peminjam'])) {
    header("Location: ../auth/login.php");
    exit;
}

$id_peminjam = $_SESSION['id_peminjam'];
$nama_user   = $_SESSION['nama'];
$inisial     = strtoupper(substr($nama_user, 0, 1));

// ==========================================
// 2. AMBIL ID PEMINJAMAN DARI URL
// ==========================================
$id_peminjaman = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id_peminjaman === 0) {
    header("Location: peminjaman.php");
    exit;
}

// ==========================================
// 3. QUERY DATA BUKTI PEMINJAMAN
// ==========================================
try {
    $sql = "SELECT 
                p.waktu_mulai, 
                p.batas_kembali,
                sp.kode_qr,
                sh.nama_shelter,
                sh.lokasi,
                pm.nama,
                pm.no_identitas
            FROM peminjaman p
            JOIN sepeda sp ON p.id_sepeda = sp.id_sepeda
            JOIN shelter sh ON sp.id_shelter = sh.id_shelter
            JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
            WHERE p.id_peminjaman = :id_peminjaman AND p.id_peminjam = :id_peminjam";
            
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':id_peminjaman' => $id_peminjaman,
        ':id_peminjam'   => $id_peminjam
    ]);
    $data = $stmt->fetch();

    if (!$data) {
        die("Data peminjaman tidak ditemukan atau Anda tidak memiliki akses.");
    }

    // Format Waktu (Contoh: 13.00 WIB)
    $waktu_mulai = date('H.i', strtotime($data['waktu_mulai']));
    $batas_kembali = date('H.i', strtotime($data['batas_kembali']));

} catch (PDOException $e) {
    die("Error Database: " . $e->getMessage());
}
?>

<!doctype html>
<html lang="id">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Bukti peminjaman · GOWES</title>
    <link rel="icon" href="../img/logo.png" />
    <link rel="stylesheet" href="../assets/css/fonts.css" />
    <link rel="stylesheet" href="../assets/css/tokens.css" />
    <link rel="stylesheet" href="../assets/css/base.css" />
    <link rel="stylesheet" href="../assets/css/components.css" />
    <link rel="stylesheet" href="../assets/css/mahasiswa.css" />
  </head>
  <body class="user">
    <header class="topbar">
      <a class="brand" href="dashboard.php">
        <img src="../img/logo.png" alt="GOWES" />
      </a>
      <nav class="topnav" aria-label="Menu utama">
        <a class="navitem" href="dashboard.php">
          <span class="ico">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9.6 10 3.5l7 6.1V16a1 1 0 0 1-1 1h-3.4v-4.6H7.4V17H4a1 1 0 0 1-1-1z" /></svg>
          </span>
          Dashboard
        </a>
        <a class="navitem on" href="peminjaman.php">
          <span class="ico">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="4.8" cy="13" r="3" /><circle cx="15.2" cy="13" r="3" /><path d="M4.8 13 8 7.2h4.2l3 5.8M8 7.2 7 5H5M12.2 7.2 10.6 13" /></svg>
          </span>
          Peminjaman
        </a>
        <a class="navitem" href="scan.php">
          <span class="ico">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7V4.5A1.5 1.5 0 0 1 4.5 3H7M13 3h2.5A1.5 1.5 0 0 1 17 4.5V7M17 13v2.5a1.5 1.5 0 0 1-1.5 1.5H13M7 17H4.5A1.5 1.5 0 0 1 3 15.5V13M6.5 10h7" /></svg>
          </span>
          Scan QR
        </a>
        <a class="navitem" href="profil.php">
          <span class="ico">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="6.6" r="3.2" /><path d="M3.8 17c.9-3.1 3.2-4.6 6.2-4.6s5.3 1.5 6.2 4.6" /></svg>
          </span>
          Profil
        </a>
      </nav>
      <div class="who">
        <span><?= htmlspecialchars($nama_user) ?></span>
        <span class="avatar-sm"><?= $inisial ?></span>
      </div>
    </header>

    <main class="page no-tab">
      <div class="col">
        <div class="title-row">
          <h1 class="title">
            <span class="m">Bukti peminjaman</span>
            <span class="d">Bukti Peminjaman</span>
          </h1>
          <span class="chip chip-ok">Berhasil</span>
        </div>

        <!-- KOTAK BESAR ID GO-BIKE -->
        <section class="bukti">
          <small>ID Go-bike</small>
          <div class="big"><?= htmlspecialchars($data['kode_qr']) ?></div>
          <div class="loc"><?= htmlspecialchars($data['nama_shelter']) ?> · <?= htmlspecialchars($data['lokasi']) ?></div>
        </section>

        <!-- DETAIL PEMINJAMAN -->
        <section class="card">
          <div class="rows">
            <div class="row">
              <span class="k">Nama</span>
              <span class="v"><?= htmlspecialchars($data['nama']) ?></span>
            </div>
            <div class="row">
              <span class="k">NIM</span>
              <span class="v"><?= htmlspecialchars($data['no_identitas']) ?></span>
            </div>
            <div class="row">
              <span class="k">Waktu mulai</span>
              <span class="v"><?= $waktu_mulai ?> WIB</span>
            </div>
            <div class="row">
              <span class="k">Batas pengembalian</span>
              <span class="v"><?= $batas_kembali ?> WIB</span>
            </div>
          </div>
        </section>

        <p class="hint">
          Tunjukkan layar ini ke petugas untuk mengambil kunci Go-bike.
        </p>

        <a class="btn btn-primary" href="peminjaman.php">
          <span class="m">Lihat peminjaman aktif</span>
          <span class="d">Lihat Peminjaman</span>
        </a>
      </div>
    </main>

    
    <script src="../js/common.js"></script>
    
  </body>
</html>