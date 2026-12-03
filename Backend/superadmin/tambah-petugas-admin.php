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
                ':username' => trim($_POST['nim']),
                ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT)
            ]);
            $pesan = "<div class='alert-success'>Petugas berhasil ditambahkan!</div>";
            
        } elseif ($action === 'add_admin') {
            $sql = "INSERT INTO admin (id_superadmin, username, password) VALUES (:id_super, :username, :password)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':id_super' => $id_superadmin,
                ':username' => trim($_POST['nim']),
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

        // --- EDIT DATA ---
        elseif ($action === 'edit_petugas') {
            $id_petugas = $_POST['id_petugas'];
            if (!empty($_POST['password'])) {
                $sql = "UPDATE petugas SET id_shelter = :shelter, username = :username, password = :password WHERE id_petugas = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':shelter' => $_POST['shelter'], ':username' => trim($_POST['nim']), ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT), ':id' => $id_petugas]);
            } else {
                $sql = "UPDATE petugas SET id_shelter = :shelter, username = :username WHERE id_petugas = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':shelter' => $_POST['shelter'], ':username' => trim($_POST['nim']), ':id' => $id_petugas]);
            }
            $pesan = "<div class='alert-success'>Data Petugas berhasil diperbarui!</div>";

        } elseif ($action === 'edit_admin') {
            $id_admin = $_POST['id_admin'];
            if (!empty($_POST['password'])) {
                $sql = "UPDATE admin SET username = :username, password = :password WHERE id_admin = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':username' => trim($_POST['nim']), ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT), ':id' => $id_admin]);
            } else {
                $sql = "UPDATE admin SET username = :username WHERE id_admin = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':username' => trim($_POST['nim']), ':id' => $id_admin]);
            }
            $pesan = "<div class='alert-success'>Data Admin berhasil diperbarui!</div>";

        } elseif ($action === 'edit_peminjam') {
            $id_peminjam = $_POST['id_peminjam'];
            if (!empty($_POST['password'])) {
                $sql = "UPDATE peminjam SET no_identitas = :no_id, nama = :nama, no_telp = :telp, jurusan = :jurusan, password = :password WHERE id_peminjam = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':no_id' => trim($_POST['no_identitas']), ':nama' => trim($_POST['nama']), ':telp' => trim($_POST['no_telp']), ':jurusan' => $_POST['jurusan'], ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT), ':id' => $id_peminjam]);
            } else {
                $sql = "UPDATE peminjam SET no_identitas = :no_id, nama = :nama, no_telp = :telp, jurusan = :jurusan WHERE id_peminjam = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':no_id' => trim($_POST['no_identitas']), ':nama' => trim($_POST['nama']), ':telp' => trim($_POST['no_telp']), ':jurusan' => $_POST['jurusan'], ':id' => $id_peminjam]);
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
        // Tangkap error jika data tidak bisa dihapus karena terikat Foreign Key (misal: petugas sudah menangani peminjaman)
        $pesan = "<div class='alert-error'>Gagal memproses data: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
}

// ==========================================
// 3. AMBIL DATA UNTUK DITAMPILKAN
// ==========================================
try {
    $shelters = $pdo->query("SELECT id_shelter, nama_shelter, lokasi FROM shelter ORDER BY nama_shelter ASC")->fetchAll();
    
    // Tambahkan ID di query agar bisa digunakan untuk Edit & Hapus
    $sql_petugas = "SELECT p.id_petugas, p.id_shelter, p.username, s.nama_shelter 
                    FROM petugas p 
                    JOIN shelter s ON p.id_shelter = s.id_shelter 
                    ORDER BY s.nama_shelter ASC";
    $petugas_list = $pdo->query($sql_petugas)->fetchAll();

    $admin_list = $pdo->query("SELECT id_admin, username FROM admin ORDER BY username ASC")->fetchAll();
    
    $peminjam_list = $pdo->query("SELECT id_peminjam, no_identitas, nama, no_telp, jurusan FROM peminjam ORDER BY nama ASC")->fetchAll();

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
  
  <style>
      .alert-success { background: #ecfdf5; color: #047857; padding: 14px 20px; border-radius: 10px; margin-bottom: 20px; border: 1px solid #a7f3d0; font-size: 14px; font-weight: 500; }
      .alert-error { background: #fef2f2; color: #b91c1c; padding: 14px 20px; border-radius: 10px; margin-bottom: 20px; border: 1px solid #fecaca; font-size: 14px; font-weight: 500; }

      .panel {
          border-radius: 16px;
          box-shadow: 0 4px 24px rgba(0, 0, 0, 0.03);
          border: 1px solid #f1f5f9;
          background: #ffffff;
          margin-bottom: 24px;
      }
      .panel-head {
          display: flex;
          justify-content: space-between;
          align-items: center;
          flex-wrap: wrap;
          gap: 12px;
          padding: 24px;
          border-bottom: 1px solid #f8fafc;
      }
      .panel-head h2 {
          font-size: 18px;
          color: #1e293b;
          font-weight: 600;
          margin: 0;
      }

      .toolbar {
          display: flex;
          align-items: center;
          gap: 12px;
          flex-wrap: wrap;
      }
      .btn-aesthetic {
          display: inline-flex;
          align-items: center;
          justify-content: center;
          gap: 8px;
          height: 40px;
          padding: 0 20px;
          border-radius: 10px;
          font-size: 13px;
          font-weight: 600;
          cursor: pointer;
          transition: all 0.2s ease;
          border: none;
          background: #4f46e5;
          color: #ffffff;
      }
      .btn-aesthetic:hover {
          background: #4338ca;
          transform: translateY(-1px);
          box-shadow: 0 4px 12px rgba(79, 70, 229, 0.2);
      }
      .btn-aesthetic svg {
          width: 16px;
          height: 16px;
      }
      
      .search-form {
          display: flex;
          align-items: center;
          background: #f8fafc;
          border: 1px solid #e2e8f0;
          border-radius: 10px;
          padding: 0 16px;
          height: 40px;
          width: 250px;
          max-width: 100%;
          transition: border 0.2s;
      }
      .search-form:focus-within {
          border-color: #4f46e5;
          background: #fff;
          box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
      }
      .search-form svg {
          color: #94a3b8;
          width: 18px;
          height: 18px;
      }
      .search-form input {
          border: none;
          background: transparent;
          outline: none;
          width: 100%;
          margin-left: 10px;
          font-size: 13px;
          color: #334155;
      }
      .search-form input::placeholder {
          color: #94a3b8;
      }

      /* ========================================= */
      /* FITUR SCROLL PADA TABEL                   */
      /* ========================================= */
      .table-wrap {
          padding: 0 24px 24px 24px;
          max-height: 350px; 
          overflow-y: auto;  
          overflow-x: auto;  
      }

      .table-wrap::-webkit-scrollbar { width: 8px; height: 8px; }
      .table-wrap::-webkit-scrollbar-track { background: #f1f5f9; border-radius: 4px; }
      .table-wrap::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
      .table-wrap::-webkit-scrollbar-thumb:hover { background: #94a3b8; }

      .tbl {
          width: 100%;
          border-collapse: separate; 
          border-spacing: 0;
      }
      
      .tbl th {
          color: #64748b;
          font-size: 13px;
          font-weight: 500;
          padding: 16px 12px;
          text-align: left;
          
          position: sticky;
          top: 0;
          background-color: #ffffff;
          z-index: 10;
          border-bottom: 1px solid #e2e8f0;
          box-shadow: 0 1px 0 #e2e8f0; 
      }
      
      .tbl td {
          padding: 18px 12px;
          font-size: 14px;
          color: #334155;
          border-bottom: 1px solid #f1f5f9;
          vertical-align: middle;
      }
      .tbl tr:last-child td {
          border-bottom: none;
      }

      .badge-aktif {
          display: inline-flex;
          align-items: center;
          padding: 6px 14px;
          background: #dcfce7;
          color: #15803d;
          border-radius: 20px;
          font-size: 12px;
          font-weight: 600;
          letter-spacing: 0.3px;
      }

      /* ========================================= */
      /* TOMBOL AKSI (EDIT & HAPUS)                */
      /* ========================================= */
      .action-group {
          display: flex;
          gap: 8px;
          align-items: center;
      }
      .btn-action-icon {
          display: inline-flex;
          align-items: center;
          justify-content: center;
          width: 32px;
          height: 32px;
          border-radius: 8px;
          border: none;
          cursor: pointer;
          transition: 0.2s;
      }
      .btn-action-icon svg { width: 16px; height: 16px; }
      
      .btn-edit {
          background: #fef3c7;
          color: #b45309;
      }
      .btn-edit:hover { background: #fde68a; color: #92400e; }
      
      .btn-delete {
          background: #fee2e2;
          color: #b91c1c;
      }
      .btn-delete:hover { background: #fecaca; color: #991b1b; }

      /* ========================================= */
      /* MODAL STYLING                             */
      /* ========================================= */
      .custom-overlay {
          display: none;
          position: fixed;
          top: 0; left: 0; width: 100%; height: 100%;
          background: rgba(15, 23, 42, 0.6);
          z-index: 9999;
          align-items: center;
          justify-content: center;
          backdrop-filter: blur(4px);
      }
      .custom-modal {
          background: #fff;
          width: 90%;
          max-width: 440px;
          padding: 28px;
          border-radius: 16px;
          box-shadow: 0 20px 40px rgba(0,0,0,0.2);
          animation: modalSlideIn 0.3s ease;
      }
      @keyframes modalSlideIn {
          from { transform: translateY(20px); opacity: 0; }
          to { transform: translateY(0); opacity: 1; }
      }
      .custom-modal h2 {
          margin-top: 0;
          margin-bottom: 6px;
          font-size: 20px;
          color: #1e293b;
      }
      .custom-modal p {
          font-size: 14px;
          color: #64748b;
          margin-bottom: 20px;
      }
      .form-group {
          margin-bottom: 16px;
          text-align: left;
      }
      .form-group label {
          display: block;
          font-size: 13px;
          font-weight: 500;
          color: #475569;
          margin-bottom: 6px;
      }
      .form-group input, .form-group select {
          width: 100%;
          height: 42px;
          padding: 0 14px;
          border: 1px solid #cbd5e1;
          border-radius: 10px;
          font-size: 14px;
          outline: none;
          transition: all 0.2s;
      }
      .form-group input:focus, .form-group select:focus {
          border-color: #4f46e5;
          box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
      }
      .modal-actions {
          display: flex;
          justify-content: flex-end;
          gap: 12px;
          margin-top: 24px;
      }
      .btn-cancel {
          background: #f1f5f9;
          color: #475569;
          border: none;
          padding: 10px 20px;
          border-radius: 10px;
          font-weight: 600;
          cursor: pointer;
          transition: background 0.2s;
      }
      .btn-cancel:hover { background: #e2e8f0; }
      .btn-submit {
          background: #4f46e5;
          color: #fff;
          border: none;
          padding: 10px 20px;
          border-radius: 10px;
          font-weight: 600;
          cursor: pointer;
          transition: background 0.2s;
      }
      .btn-submit:hover { background: #4338ca; }
      
      /* Tombol Khusus Hapus di Modal */
      .btn-danger {
          background: #dc2626;
          color: #fff;
          border: none;
          padding: 10px 20px;
          border-radius: 10px;
          font-weight: 600;
          cursor: pointer;
          transition: background 0.2s;
      }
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
          <h1>Manajemen Pengguna</h1>
          <p>Data Petugas, Admin, dan Peminjam Go-bike</p>
        </div>
        <span class="pill">SuperAdmin</span>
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
            <form class="search-form" onsubmit="return false;">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="9" cy="9" r="5.4"/><path d="m13.2 13.2 3.6 3.6"/></svg>
                <input type="search" placeholder="Search">
            </form>
          </div>
        </div>
        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Shelter</th>
                <th>Nomor Identitas</th>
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
                        <td><span class="badge-aktif">Aktif</span></td>
                        <td>
                            <div class="action-group" style="justify-content: flex-end;">
                                <button class="btn-action-icon btn-edit" title="Edit Data" 
                                    onclick="openEditModal(this, 'modal-edit-petugas')"
                                    data-id_petugas="<?= $ptg['id_petugas'] ?>"
                                    data-shelter="<?= $ptg['id_shelter'] ?>"
                                    data-nim="<?= htmlspecialchars($ptg['username']) ?>">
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
            <form class="search-form" onsubmit="return false;">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="9" cy="9" r="5.4"/><path d="m13.2 13.2 3.6 3.6"/></svg>
                <input type="search" placeholder="Search">
            </form>
          </div>
        </div>
        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Shelter</th>
                <th>Nomor Identitas</th>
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
                        <td><span class="badge-aktif">Aktif</span></td>
                        <td>
                            <div class="action-group" style="justify-content: flex-end;">
                                <button class="btn-action-icon btn-edit" title="Edit Data" 
                                    onclick="openEditModal(this, 'modal-edit-admin')"
                                    data-id_admin="<?= $adm['id_admin'] ?>"
                                    data-nim="<?= htmlspecialchars($adm['username']) ?>">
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
            <form class="search-form" onsubmit="return false;">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="9" cy="9" r="5.4"/><path d="m13.2 13.2 3.6 3.6"/></svg>
                <input type="search" placeholder="Search">
            </form>
          </div>
        </div>
        <div class="table-wrap">
          <table class="tbl">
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
                        <td><span class="badge-aktif">Aktif</span></td>
                        <td>
                            <div class="action-group" style="justify-content: flex-end;">
                                <button class="btn-action-icon btn-edit" title="Edit Data" 
                                    onclick="openEditModal(this, 'modal-edit-peminjam')"
                                    data-id_peminjam="<?= $pmj['id_peminjam'] ?>"
                                    data-no_identitas="<?= htmlspecialchars($pmj['no_identitas']) ?>"
                                    data-nama="<?= htmlspecialchars($pmj['nama']) ?>"
                                    data-no_telp="<?= htmlspecialchars($pmj['no_telp']) ?>"
                                    data-jurusan="<?= htmlspecialchars($pmj['jurusan']) ?>">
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
              <label>Nomor Identitas (Username)</label>
              <input type="text" name="nim" placeholder="Masukkan NIM / Username" required>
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
              <label>Nomor Identitas (Username)</label>
              <input type="text" name="nim" id="edit-petugas-nim" required>
            </div>
            <div class="form-group">
              <label>Password Baru <span style="font-weight: 400; color: #94a3b8;">(Kosongkan jika tidak diubah)</span></label>
              <input type="password" name="password" placeholder="Masukkan Password Baru">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-edit-petugas')">Batal</button>
                <button type="submit" class="btn-submit" style="background: #d97706;">Simpan Perubahan</button>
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
              <label>Nomor Identitas (Username)</label>
              <input type="text" name="nim" placeholder="Masukkan NIM / Username" required>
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
              <label>Nomor Identitas (Username)</label>
              <input type="text" name="nim" id="edit-admin-nim" required>
            </div>
            <div class="form-group">
              <label>Password Baru <span style="font-weight: 400; color: #94a3b8;">(Kosongkan jika tidak diubah)</span></label>
              <input type="password" name="password" placeholder="Masukkan Password Baru">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-edit-admin')">Batal</button>
                <button type="submit" class="btn-submit" style="background: #d97706;">Simpan Perubahan</button>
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
              <label>Password Baru <span style="font-weight: 400; color: #94a3b8;">(Kosongkan jika tidak diubah)</span></label>
              <input type="password" name="password" placeholder="Masukkan Password Baru">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomModal('modal-edit-peminjam')">Batal</button>
                <button type="submit" class="btn-submit" style="background: #d97706;">Simpan Perubahan</button>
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
      // Buka Tutup Modal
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
  </script>
  
  <script src="../assets/js/tabel.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
</body>

</html>