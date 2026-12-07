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
$id_superadmin = isset($_SESSION['id_superadmin']) ? $_SESSION['id_superadmin'] : 1;
$pesan = '';

// ==========================================
// 2. PROSES TAMBAH, EDIT, & HAPUS DATA (POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        // --- TAMBAH DATA ---
        if ($action === 'add_petugas') {
            $sql = "INSERT INTO petugas (id_superadmin, id_shelter, username, password) VALUES (:id_super, :id_shelter, :username, :password)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':id_super' => $id_superadmin,
                ':id_shelter' => $_POST['shelter'],
                ':username' => trim($_POST['username']), // Ubah ke username
                ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT)
            ]);
            $pesan = "<div class='alert-success'>Petugas berhasil ditambahkan!</div>";
            
        } elseif ($action === 'add_admin') {
            $sql = "INSERT INTO admin (id_superadmin, username, password) VALUES (:id_super, :username, :password)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':id_super' => $id_superadmin,
                ':username' => trim($_POST['username']), // Ubah ke username
                ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT)
            ]);
            $pesan = "<div class='alert-success'>Admin berhasil ditambahkan!</div>";

        } elseif ($action === 'add_peminjam') {
            $sql = "INSERT INTO peminjam (no_identitas, nama, no_telp, jurusan, password) VALUES (:no_identitas, :nama, :no_telp, :jurusan, :password)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':no_identitas' => trim($_POST['no_identitas']),
                ':nama' => trim($_POST['nama']),
                ':no_telp' => trim($_POST['no_telp']),
                ':jurusan' => trim($_POST['jurusan']),
                ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT)
            ]);
            $pesan = "<div class='alert-success'>Peminjam berhasil ditambahkan!</div>";
        }

        // --- EDIT DATA (Termasuk Update Status) ---
        elseif ($action === 'edit_petugas') {
            $id_petugas = $_POST['id_petugas'];
            $status = $_POST['status_aktif'];
            
            if (!empty($_POST['password'])) {
                $sql = "UPDATE petugas SET id_shelter = :shelter, username = :username, status_aktif = :status, password = :password WHERE id_petugas = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':shelter' => $_POST['shelter'], ':username' => trim($_POST['username']), ':status' => $status, ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT), ':id' => $id_petugas]);
            } else {
                $sql = "UPDATE petugas SET id_shelter = :shelter, username = :username, status_aktif = :status WHERE id_petugas = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':shelter' => $_POST['shelter'], ':username' => trim($_POST['username']), ':status' => $status, ':id' => $id_petugas]);
            }
            $pesan = "<div class='alert-success'>Data Petugas berhasil diperbarui!</div>";

        } elseif ($action === 'edit_admin') {
            $id_admin = $_POST['id_admin'];
            $status = $_POST['status_aktif'];

            if (!empty($_POST['password'])) {
                $sql = "UPDATE admin SET username = :username, status_aktif = :status, password = :password WHERE id_admin = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':username' => trim($_POST['username']), ':status' => $status, ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT), ':id' => $id_admin]);
            } else {
                $sql = "UPDATE admin SET username = :username, status_aktif = :status WHERE id_admin = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':username' => trim($_POST['username']), ':status' => $status, ':id' => $id_admin]);
            }
            $pesan = "<div class='alert-success'>Data Admin berhasil diperbarui!</div>";

        } elseif ($action === 'edit_peminjam') {
            $id_peminjam = $_POST['id_peminjam'];
            $status = $_POST['status_aktif'];

            if (!empty($_POST['password'])) {
                $sql = "UPDATE peminjam SET no_identitas = :no_id, nama = :nama, no_telp = :telp, jurusan = :jurusan, status_aktif = :status, password = :password WHERE id_peminjam = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':no_id' => trim($_POST['no_identitas']), ':nama' => trim($_POST['nama']), ':telp' => trim($_POST['no_telp']), ':jurusan' => $_POST['jurusan'], ':status' => $status, ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT), ':id' => $id_peminjam]);
            } else {
                $sql = "UPDATE peminjam SET no_identitas = :no_id, nama = :nama, no_telp = :telp, jurusan = :jurusan, status_aktif = :status WHERE id_peminjam = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':no_id' => trim($_POST['no_identitas']), ':nama' => trim($_POST['nama']), ':telp' => trim($_POST['no_telp']), ':jurusan' => $_POST['jurusan'], ':status' => $status, ':id' => $id_peminjam]);
            }
            $pesan = "<div class='alert-success'>Data Peminjam berhasil diperbarui!</div>";
        }

        // --- HAPUS DATA ---
        elseif ($action === 'delete_petugas') {
            $stmt = $pdo->prepare("DELETE FROM petugas WHERE id_petugas = :id");
            $stmt->execute([':id' => $_POST['id']]);
            $pesan = "<div class='alert-success'>Petugas berhasil dihapus!</div>";

        } elseif ($action === 'delete_admin') {
            $stmt = $pdo->prepare("DELETE FROM admin WHERE id_admin = :id");
            $stmt->execute([':id' => $_POST['id']]);
            $pesan = "<div class='alert-success'>Admin berhasil dihapus!</div>";

        } elseif ($action === 'delete_peminjam') {
            $stmt = $pdo->prepare("DELETE FROM peminjam WHERE id_peminjam = :id");
            $stmt->execute([':id' => $_POST['id']]);
            $pesan = "<div class='alert-success'>Peminjam berhasil dihapus!</div>";
        }

    } catch (PDOException $e) {
        $pesan = "<div class='alert-error'>Gagal memproses data: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
}

// ==========================================
// 3. AMBIL DATA UNTUK DITAMPILKAN
// ==========================================
try {
    $shelters = $pdo->query("SELECT id_shelter, nama_shelter, lokasi FROM shelter ORDER BY nama_shelter ASC")->fetchAll();
    
    $sql_petugas = "SELECT p.id_petugas, p.id_shelter, p.username, p.status_aktif, s.nama_shelter 
                    FROM petugas p 
                    JOIN shelter s ON p.id_shelter = s.id_shelter 
                    ORDER BY s.nama_shelter ASC";
    $petugas_list = $pdo->query($sql_petugas)->fetchAll();

    $admin_list = $pdo->query("SELECT id_admin, username, status_aktif FROM admin ORDER BY username ASC")->fetchAll();
    
    $peminjam_list = $pdo->query("SELECT id_peminjam, no_identitas, nama, no_telp, jurusan, status_aktif FROM peminjam ORDER BY nama ASC")->fetchAll();

} catch (PDOException $e) {
    die("Error Database: " . $e->getMessage());
}
?>

<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Manajemen Pengguna · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  
  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">
  <link rel="stylesheet" href="../assets/css/custom.css"> 

  <style>
      /* ==========================================
         PERBAIKAN LAYOUT (AGAR TIDAK NUMPUK)
         ========================================== */
      .panel-head {
          display: flex;
          align-items: center;
          justify-content: space-between;
          flex-wrap: wrap; /* Agar turun ke bawah jika layar sempit */
          gap: 16px;
          margin-bottom: 20px;
      }

      .toolbar {
          display: flex;
          align-items: center;
          gap: 12px; /* Jarak antara tombol Add dan Search */
          flex-wrap: wrap;
      }

      /* Style khusus halaman ini (Tombol & Search) */
      .btn-aesthetic {
          display: inline-flex; align-items: center; justify-content: center; gap: 8px;
          height: 38px; padding: 0 20px; border-radius: 10px;
          font-size: 13px; font-weight: 700; cursor: pointer;
          transition: background 0.2s, box-shadow 0.2s; border: none;
          background: var(--gw-accent); color: #ffffff;
      }
      .btn-aesthetic:hover { background: var(--gw-accent-d); box-shadow: 0 4px 12px rgba(59, 47, 166, 0.25); }
      .btn-aesthetic svg { width: 16px; height: 16px; }

      .search-form {
          display: flex; align-items: center; background: #fff;
          border: 1.5px solid var(--gw-accent); border-radius: 10px;
          padding: 0 14px; height: 38px; width: 260px; max-width: 100%;
          transition: box-shadow 0.2s;
      }
      .search-form:focus-within { box-shadow: 0 0 0 3px rgba(59, 47, 166, 0.12); }
      .search-form svg { color: var(--gw-accent); width: 18px; height: 18px; flex-shrink: 0; }
      .search-form input {
          border: none; background: transparent; outline: none; width: 100%;
          margin-left: 10px; font-size: 13px; color: var(--gw-text);
      }
      .search-form input::placeholder { color: #a3a2bd; }

      .action-group { display: flex; gap: 8px; align-items: center; justify-content: flex-end; }
      .btn-action-icon {
          display: inline-flex; align-items: center; justify-content: center;
          width: 32px; height: 32px; border-radius: 999px; border: none;
          cursor: pointer; transition: 0.2s;
      }
      .btn-action-icon svg { width: 15px; height: 15px; }
      .btn-edit { background: var(--gw-soft); color: var(--gw-accent); }
      .btn-edit:hover { background: #d8d4f5; color: var(--gw-accent-d); }
      .btn-delete { background: #fee2e2; color: #b91c1c; }
      .btn-delete:hover { background: #fecaca; color: #991b1b; }

      /* ==========================================
         STYLE MODAL (DIPERBAIKI AGAR SEPERTI KARTU)
         ========================================== */
      .custom-overlay {
          display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%;
          background: rgba(15, 23, 42, 0.55); z-index: 99999;
          align-items: center; justify-content: center; backdrop-filter: blur(3px); padding: 16px;
          transform: translateZ(0); /* Fix render mobile */
      }
      .custom-modal {
          background: #fff; 
          width: 100%; 
          max-width: 440px; 
          padding: 28px;
          border-radius: 20px; 
          box-shadow: 0 20px 40px rgba(27, 24, 80, 0.2);
          animation: modalSlideIn 0.25s ease;
          max-height: 90vh; 
          overflow-y: auto;
      }
      @keyframes modalSlideIn { 
          from { transform: translateY(16px); opacity: 0; } 
          to { transform: translateY(0); opacity: 1; } 
      }
      .custom-modal h2 { margin-top: 0; margin-bottom: 6px; font-size: 19px; font-weight: 800; color: var(--gw-text); }
      .custom-modal p { font-size: 13.5px; color: var(--gw-muted); margin-bottom: 20px; }
      
      .form-group { margin-bottom: 16px; text-align: left; }
      .form-group label { display: block; font-size: 13px; font-weight: 600; color: var(--gw-text); margin-bottom: 6px; }
      .form-group input, .form-group select {
          width: 100%; height: 42px; padding: 0 14px; border: 1px solid #cbd5e1;
          border-radius: 10px; font-size: 14px; color: var(--gw-text); outline: none; transition: all 0.2s;
          background-color: #fff;
      }
      .form-group input:focus, .form-group select:focus { border-color: var(--gw-accent); box-shadow: 0 0 0 3px rgba(59, 47, 166, 0.12); }
      
      .modal-actions { display: flex; justify-content: flex-end; gap: 12px; margin-top: 24px; }
      .btn-cancel { background: #f4f3fa; color: var(--gw-text); border: none; padding: 10px 20px; border-radius: 10px; font-weight: 600; cursor: pointer; }
      .btn-cancel:hover { background: var(--gw-soft); }
      
      /* Tombol Simpan Berwarna Biru/Ungu Utama */
      .btn-submit { background: var(--gw-accent); color: #fff; border: none; padding: 10px 20px; border-radius: 10px; font-weight: 600; cursor: pointer; transition: 0.2s;}
      .btn-submit:hover { background: var(--gw-accent-d); }
      
      .btn-danger { background: #dc2626; color: #fff; border: none; padding: 10px 20px; border-radius: 10px; font-weight: 600; cursor: pointer; }
      .btn-danger:hover { background: #b91c1c; }
  </style>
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
        <a href="riwayat.php">Riwayat Peminjaman</a>
        <a href="tambah-petugas-admin.php" class="on">Manajemen Pengguna</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <!-- ===== KONTEN UTAMA ===== -->
    <main class="main">
      <header class="topbar-a">
        <div>
          <h1 class="page-title">Manajemen Pengguna</h1>
          <p class="page-sub">Data Petugas, Admin, dan Peminjam Go-bike</p>
        </div>
        <span class="pill">Super Admin</span>
      </header>

      <?= $pesan ?>

      <!-- ===== TABEL PETUGAS ===== -->
      <section class="panel">
        <div class="panel-head">
          <h2>Data Petugas Go-bike</h2>
          <div class="toolbar">
            <button type="button" class="btn-aesthetic" onclick="openCustomModal('modal-petugas')">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M10 4v12M4 10h12"/></svg>
                Add
            </button>
            <!-- Tambahan onsubmit untuk search -->
            <form class="search-form" onsubmit="event.preventDefault(); searchTable('table-petugas', this.querySelector('input').value);">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="9" cy="9" r="5.4"/><path d="m13.2 13.2 3.6 3.6"/></svg>
                <input type="search" placeholder="Search lalu tekan Enter">
            </form>
          </div>
        </div>
        <div class="table-wrap">
          <!-- Tambahkan ID pada tabel -->
          <table class="tbl" id="table-petugas">
            <thead>
              <tr>
                <th>Shelter</th>
                <th>Username</th>
                <th>Status</th>
                <th style="text-align: right;">Aksi</th>
              </tr>
            </thead>
            <tbody>
              <?php if(count($petugas_list) > 0): ?>
                  <?php foreach($petugas_list as $ptg): ?>
                      <tr>
                        <td><?= htmlspecialchars($ptg['nama_shelter']) ?></td>
                        <td><?= htmlspecialchars($ptg['username']) ?></td>
                        <td>
                            <span class="badge-<?= strtolower($ptg['status_aktif']) === 'aktif' ? 'aktif' : 'nonaktif' ?>">
                                <?= htmlspecialchars($ptg['status_aktif']) ?>
                            </span>
                        </td>
                        <td>
                            <div class="action-group">
                                <!-- Ubah data-nim menjadi data-username -->
                                <button class="btn-action-icon btn-edit" title="Edit Data" 
                                    onclick="openEditModal(this, 'modal-edit-petugas')"
                                    data-id_petugas="<?= $ptg['id_petugas'] ?>"
                                    data-shelter="<?= $ptg['id_shelter'] ?>"
                                    data-username="<?= htmlspecialchars($ptg['username']) ?>"
                                    data-status_aktif="<?= htmlspecialchars($ptg['status_aktif']) ?>">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                </button>
                                <button class="btn-action-icon btn-delete" title="Hapus Data"
                                    onclick="openDeleteModal('delete_petugas', <?= $ptg['id_petugas'] ?>, 'Petugas (<?= htmlspecialchars($ptg['username']) ?>)')">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                                </button>
                            </div>
                        </td>
                      </tr>
                  <?php endforeach; ?>
              <?php else: ?>
                  <tr><td colspan="4" style="text-align:center; color: #94a3b8;">Belum ada data petugas.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <!-- ===== TABEL ADMIN ===== -->
      <section class="panel">
        <div class="panel-head">
          <h2>Data Admin Go-bike</h2>
          <div class="toolbar">
            <button type="button" class="btn-aesthetic" onclick="openCustomModal('modal-admin')">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M10 4v12M4 10h12"/></svg>
                Add
            </button>
            <form class="search-form" onsubmit="event.preventDefault(); searchTable('table-admin', this.querySelector('input').value);">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="9" cy="9" r="5.4"/><path d="m13.2 13.2 3.6 3.6"/></svg>
                <input type="search" placeholder="Search lalu tekan Enter">
            </form>
          </div>
        </div>
        <div class="table-wrap">
          <table class="tbl" id="table-admin">
            <thead>
              <tr>
                <th>Shelter</th>
                <th>Username</th>
                <th>Status</th>
                <th style="text-align: right;">Aksi</th>
              </tr>
            </thead>
            <tbody>
              <?php if(count($admin_list) > 0): ?>
                  <?php foreach($admin_list as $adm): ?>
                      <tr>
                        <td style="color: #94a3b8;">-</td>
                        <td><?= htmlspecialchars($adm['username']) ?></td>
                        <td>
                            <span class="badge-<?= strtolower($adm['status_aktif']) === 'aktif' ? 'aktif' : 'nonaktif' ?>">
                                <?= htmlspecialchars($adm['status_aktif']) ?>
                            </span>
                        </td>
                        <td>
                            <div class="action-group">
                                <!-- Ubah data-nim menjadi data-username -->
                                <button class="btn-action-icon btn-edit" title="Edit Data" 
                                    onclick="openEditModal(this, 'modal-edit-admin')"
                                    data-id_admin="<?= $adm['id_admin'] ?>"
                                    data-username="<?= htmlspecialchars($adm['username']) ?>"
                                    data-status_aktif="<?= htmlspecialchars($adm['status_aktif']) ?>">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                </button>
                                <button class="btn-action-icon btn-delete" title="Hapus Data"
                                    onclick="openDeleteModal('delete_admin', <?= $adm['id_admin'] ?>, 'Admin (<?= htmlspecialchars($adm['username']) ?>)')">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                                </button>
                            </div>
                        </td>
                      </tr>
                  <?php endforeach; ?>
              <?php else: ?>
                  <tr><td colspan="4" style="text-align:center; color: #94a3b8;">Belum ada data admin.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <!-- ===== TABEL PEMINJAM ===== -->
      <section class="panel">
        <div class="panel-head">
          <h2>Data Peminjam Go-bike</h2>
          <div class="toolbar">
            <button type="button" class="btn-aesthetic" onclick="openCustomModal('modal-peminjam')">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M10 4v12M4 10h12"/></svg>
                Add
            </button>
            <form class="search-form" onsubmit="event.preventDefault(); searchTable('table-peminjam', this.querySelector('input').value);">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="9" cy="9" r="5.4"/><path d="m13.2 13.2 3.6 3.6"/></svg>
                <input type="search" placeholder="Search lalu tekan Enter">
            </form>
          </div>
        </div>
        <div class="table-wrap">
          <table class="tbl" id="table-peminjam">
            <thead>
              <tr>
                <th>Nama</th>
                <th>Nomor Identitas</th>
                <th>No. Telp</th>
                <th>Jurusan</th>
                <th>Status</th>
                <th style="text-align: right;">Aksi</th>
              </tr>
            </thead>
            <tbody>
              <?php if(count($peminjam_list) > 0): ?>
                  <?php foreach($peminjam_list as $pmj): ?>
                      <tr>
                        <td><?= htmlspecialchars($pmj['nama']) ?></td>
                        <td><?= htmlspecialchars($pmj['no_identitas']) ?></td>
                        <td><?= htmlspecialchars($pmj['no_telp']) ?></td>
                        <td><?= htmlspecialchars($pmj['jurusan']) ?></td>
                        <td>
                            <span class="badge-<?= strtolower($pmj['status_aktif']) === 'aktif' ? 'aktif' : 'nonaktif' ?>">
                                <?= htmlspecialchars($pmj['status_aktif']) ?>
                            </span>
                        </td>
                        <td>
                            <div class="action-group">
                                <button class="btn-action-icon btn-edit" title="Edit Data" 
                                    onclick="openEditModal(this, 'modal-edit-peminjam')"
                                    data-id_peminjam="<?= $pmj['id_peminjam'] ?>"
                                    data-no_identitas="<?= htmlspecialchars($pmj['no_identitas']) ?>"
                                    data-nama="<?= htmlspecialchars($pmj['nama']) ?>"
                                    data-no_telp="<?= htmlspecialchars($pmj['no_telp']) ?>"
                                    data-jurusan="<?= htmlspecialchars($pmj['jurusan']) ?>"
                                    data-status_aktif="<?= htmlspecialchars($pmj['status_aktif']) ?>">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                </button>
                                <button class="btn-action-icon btn-delete" title="Hapus Data"
                                    onclick="openDeleteModal('delete_peminjam', <?= $pmj['id_peminjam'] ?>, 'Peminjam (<?= htmlspecialchars($pmj['nama']) ?>)')">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                                </button>
                            </div>
                        </td>
                      </tr>
                  <?php endforeach; ?>
              <?php else: ?>
                  <tr><td colspan="6" style="text-align:center; color: #94a3b8;">Belum ada data peminjam.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

    </main>
  </div>

  <!-- ========================================== -->
  <!-- MODAL TAMBAH PETUGAS                       -->
  <!-- ========================================== -->
  <div class="custom-overlay" id="modal-petugas">
      <div class="custom-modal">
          <h2>Tambah Petugas Go-bike</h2>
          <p>Isi data petugas baru di bawah ini.</p>
          <form method="POST" action="">
            <input type="hidden" name="action" value="add_petugas">
            <div class="form-group">
              <label>Letak Shelter</label>
              <select name="shelter" required>
                <option value="" disabled selected>Pilih shelter...</option>
                <?php foreach($shelters as $s): ?>
                    <option value="<?= $s['id_shelter'] ?>"><?= htmlspecialchars($s['nama_shelter']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <!-- Ubah Label & Name menjadi Username -->
              <label>Username</label>
              <input type="text" name="username" placeholder="Masukkan Username" required>
            </div>
            <div class="form-group">
              <label>Password</label>
              <input type="password" name="password" placeholder="Masukkan Password" required>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-petugas')">Batal</button>
                <button type="submit" class="btn-submit">Simpan Petugas</button>
            </div>
          </form>
      </div>
  </div>

  <!-- ========================================== -->
  <!-- MODAL EDIT PETUGAS                         -->
  <!-- ========================================== -->
  <div class="custom-overlay" id="modal-edit-petugas">
      <div class="custom-modal">
          <h2>Edit Data Petugas</h2>
          <p>Perbarui informasi petugas di bawah ini.</p>
          <form method="POST" action="">
            <input type="hidden" name="action" value="edit_petugas">
            <input type="hidden" name="id_petugas" id="edit-petugas-id">
            <div class="form-group">
              <label>Letak Shelter</label>
              <select name="shelter" id="edit-petugas-shelter" required>
                <?php foreach($shelters as $s): ?>
                    <option value="<?= $s['id_shelter'] ?>"><?= htmlspecialchars($s['nama_shelter']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <!-- Ubah Label & Name menjadi Username -->
              <label>Username</label>
              <input type="text" name="username" id="edit-petugas-username" required>
            </div>
            <div class="form-group">
              <label>Status Akun</label>
              <select name="status_aktif" required>
                  <option value="Aktif">Aktif</option>
                  <option value="Nonaktif">Nonaktif</option>
              </select>
            </div>
            <div class="form-group">
              <label>Password Baru <span style="font-weight: 400; color: #94a3b8;">(Kosongkan jika tidak diubah)</span></label>
              <input type="password" name="password" placeholder="Masukkan Password Baru">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-edit-petugas')">Batal</button>
                <button type="submit" class="btn-submit">Simpan Perubahan</button>
            </div>
          </form>
      </div>
  </div>

  <!-- ========================================== -->
  <!-- MODAL TAMBAH ADMIN                         -->
  <!-- ========================================== -->
  <div class="custom-overlay" id="modal-admin">
      <div class="custom-modal">
          <h2>Tambah Admin Go-bike</h2>
          <p>Isi data admin baru di bawah ini.</p>
          <form method="POST" action="">
            <input type="hidden" name="action" value="add_admin">
            <div class="form-group">
              <!-- Ubah Label & Name menjadi Username -->
              <label>Username</label>
              <input type="text" name="username" placeholder="Masukkan Username" required>
            </div>
            <div class="form-group">
              <label>Password</label>
              <input type="password" name="password" placeholder="Masukkan Password" required>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-admin')">Batal</button>
                <button type="submit" class="btn-submit">Simpan Admin</button>
            </div>
          </form>
      </div>
  </div>

  <!-- ========================================== -->
  <!-- MODAL EDIT ADMIN                           -->
  <!-- ========================================== -->
  <div class="custom-overlay" id="modal-edit-admin">
      <div class="custom-modal">
          <h2>Edit Data Admin</h2>
          <p>Perbarui informasi admin di bawah ini.</p>
          <form method="POST" action="">
            <input type="hidden" name="action" value="edit_admin">
            <input type="hidden" name="id_admin" id="edit-admin-id">
            <div class="form-group">
              <!-- Ubah Label & Name menjadi Username -->
              <label>Username</label>
              <input type="text" name="username" id="edit-admin-username" required>
            </div>
            <div class="form-group">
              <label>Status Akun</label>
              <select name="status_aktif" required>
                  <option value="Aktif">Aktif</option>
                  <option value="Nonaktif">Nonaktif</option>
              </select>
            </div>
            <div class="form-group">
              <label>Password Baru <span style="font-weight: 400; color: #94a3b8;">(Kosongkan jika tidak diubah)</span></label>
              <input type="password" name="password" placeholder="Masukkan Password Baru">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-edit-admin')">Batal</button>
                <button type="submit" class="btn-submit">Simpan Perubahan</button>
            </div>
          </form>
      </div>
  </div>

  <!-- ========================================== -->
  <!-- MODAL TAMBAH PEMINJAM                      -->
  <!-- ========================================== -->
  <div class="custom-overlay" id="modal-peminjam">
      <div class="custom-modal">
          <h2>Tambah Peminjam Go-bike</h2>
          <p>Isi data peminjam baru di bawah ini.</p>
          <form method="POST" action="">
            <input type="hidden" name="action" value="add_peminjam">
            <div class="form-group">
              <label>Nomor Identitas (NIM)</label>
              <input type="text" name="no_identitas" placeholder="Masukkan NIM" required>
            </div>
            <div class="form-group">
              <label>Nama Lengkap</label>
              <input type="text" name="nama" placeholder="Masukkan Nama Lengkap" required>
            </div>
            <div class="form-group">
              <label>No. Telepon</label>
              <input type="text" name="no_telp" placeholder="Masukkan No. Telepon" required>
            </div>
            <div class="form-group">
              <label>Jurusan</label>
              <select name="jurusan" required>
                <option value="" disabled selected>Pilih Jurusan...</option>
                <option value="Teknik Sipil">Teknik Sipil</option>
                <option value="Teknik Mesin">Teknik Mesin</option>
                <option value="Teknik Elektro">Teknik Elektro</option>
                <option value="Teknik Kimia">Teknik Kimia</option>
                <option value="Akuntansi">Akuntansi</option>
                <option value="Administrasi Niaga">Administrasi Niaga</option>
                <option value="Teknologi Informasi">Teknologi Informasi</option>
              </select>
            </div>
            <div class="form-group">
              <label>Password</label>
              <input type="password" name="password" placeholder="Masukkan Password" required>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-peminjam')">Batal</button>
                <button type="submit" class="btn-submit">Simpan Peminjam</button>
            </div>
          </form>
      </div>
  </div>

  <!-- ========================================== -->
  <!-- MODAL EDIT PEMINJAM                        -->
  <!-- ========================================== -->
  <div class="custom-overlay" id="modal-edit-peminjam">
      <div class="custom-modal">
          <h2>Edit Data Peminjam</h2>
          <p>Perbarui informasi peminjam di bawah ini.</p>
          <form method="POST" action="">
            <input type="hidden" name="action" value="edit_peminjam">
            <input type="hidden" name="id_peminjam" id="edit-peminjam-id">
            <div class="form-group">
              <label>Nomor Identitas (NIM)</label>
              <input type="text" name="no_identitas" id="edit-peminjam-no_identitas" required>
            </div>
            <div class="form-group">
              <label>Nama Lengkap</label>
              <input type="text" name="nama" id="edit-peminjam-nama" required>
            </div>
            <div class="form-group">
              <label>No. Telepon</label>
              <input type="text" name="no_telp" id="edit-peminjam-no_telp" required>
            </div>
            <div class="form-group">
              <label>Jurusan</label>
              <select name="jurusan" id="edit-peminjam-jurusan" required>
                <option value="Teknik Sipil">Teknik Sipil</option>
                <option value="Teknik Mesin">Teknik Mesin</option>
                <option value="Teknik Elektro">Teknik Elektro</option>
                <option value="Teknik Kimia">Teknik Kimia</option>
                <option value="Akuntansi">Akuntansi</option>
                <option value="Administrasi Niaga">Administrasi Niaga</option>
                <option value="Teknologi Informasi">Teknologi Informasi</option>
              </select>
            </div>
            <div class="form-group">
              <label>Status Akun</label>
              <select name="status_aktif" required>
                  <option value="Aktif">Aktif</option>
                  <option value="Nonaktif">Nonaktif</option>
              </select>
            </div>
            <div class="form-group">
              <label>Password Baru <span style="font-weight: 400; color: #94a3b8;">(Kosongkan jika tidak diubah)</span></label>
              <input type="password" name="password" placeholder="Masukkan Password Baru">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-edit-peminjam')">Batal</button>
                <button type="submit" class="btn-submit">Simpan Perubahan</button>
            </div>
          </form>
      </div>
  </div>

  <!-- ========================================== -->
  <!-- MODAL KONFIRMASI HAPUS (GENERIK)           -->
  <!-- ========================================== -->
  <div class="custom-overlay" id="modal-delete">
      <div class="custom-modal">
          <h2>Konfirmasi Hapus</h2>
          <p>Apakah Anda yakin ingin menghapus <strong id="delete-target-name"></strong> secara permanen? Tindakan ini tidak dapat dibatalkan.</p>
          <form method="POST" action="">
            <input type="hidden" name="action" id="delete-action">
            <input type="hidden" name="id" id="delete-id">
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-delete')">Batal</button>
                <button type="submit" class="btn-danger">Ya, Hapus</button>
            </div>
          </form>
      </div>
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
          <p>Apakah Anda yakin ingin keluar dari akun ini?</p>
          <div class="modal-actions">
              <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
              <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
          </div>
      </div>
  </div>

  <script>
      // Buka Tutup Custom Modal
      function openCustomModal(id) {
          document.getElementById(id).style.display = 'flex';
      }
      function closeCustomModal(id) {
          document.getElementById(id).style.display = 'none';
      }

      // Isi Form Edit Otomatis berdasarkan atribut data-*
      function openEditModal(button, modalId) {
          const modal = document.getElementById(modalId);
          
          for (const key in button.dataset) {
              const inputField = modal.querySelector(`[name="${key}"]`);
              if (inputField) {
                  inputField.value = button.dataset[key];
              }
          }
          modal.style.display = 'flex';
      }

      // Buka Modal Konfirmasi Hapus
      function openDeleteModal(action, id, name) {
          document.getElementById('delete-action').value = action;
          document.getElementById('delete-id').value = id;
          document.getElementById('delete-target-name').textContent = name;
          openCustomModal('modal-delete');
      }

      // Buka Tutup Logout Modal
      function openLogoutModal() { 
          document.getElementById('logoutModal').classList.add('active'); 
      }
      function closeLogoutModal() { 
          document.getElementById('logoutModal').classList.remove('active'); 
      }

      // ==========================================
      // FUNGSI PENCARIAN (SEARCH) DENGAN ENTER
      // ==========================================
      function searchTable(tableId, query) {
          const table = document.getElementById(tableId);
          if (!table) return;

          const rows = table.querySelectorAll('tbody tr');
          const lowerQuery = query.toLowerCase();

          rows.forEach(row => {
              // Lewati baris "kosong" (empty state)
              if (row.querySelector('td[colspan]')) return;

              const text = row.innerText.toLowerCase();
              if (text.includes(lowerQuery)) {
                  row.style.display = ''; // Tampilkan jika cocok
              } else {
                  row.style.display = 'none'; // Sembunyikan jika tidak cocok
              }
          });
      }

      // ==========================================
      // FUNGSI AUTO-HIDE NOTIFIKASI
      // ==========================================
      document.addEventListener("DOMContentLoaded", function() {
          // Mencari semua elemen dengan class alert-success atau alert-error
          const alerts = document.querySelectorAll('.alert-success, .alert-error');
          
          alerts.forEach(function(alert) {
              // Set waktu 3 detik (3000 milidetik) sebelum notifikasi mulai memudar
              setTimeout(function() {
                  // Efek transisi halus (memudar dan sedikit naik)
                  alert.style.transition = "opacity 0.5s ease, transform 0.5s ease";
                  alert.style.opacity = "0";
                  alert.style.transform = "translateY(-10px)";
                  
                  // Menghapus elemen dari DOM setelah animasi selesai (0.5 detik kemudian)
                  setTimeout(function() {
                      alert.remove(); 
                  }, 500); 
                  
              }, 3000); // 3000 = 3 detik. Ubah angka ini jika ingin lebih lama/cepat.
          });
      });
  </script>
</body>
</html>
