<?php
session_start();

// ==========================================
// 1. KONEKSI DATABASE & PROTEKSI HALAMAN
// ==========================================
require_once '../config/koneksi.php'; 

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../auth/login.php");
    exit;
}

$nama_admin = isset($_SESSION['nama']) ? $_SESSION['nama'] : 'Admin - RT POLINEMA';
$pesan = '';

// ==========================================
// 2. PROSES TAMBAH, EDIT, & HAPUS PEMINJAM (POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        // --- TAMBAH PEMINJAM ---
        if ($action === 'add_peminjam') {
            $sql = "INSERT INTO peminjam (no_identitas, nama, no_telp, jurusan, password) 
                    VALUES (:no_identitas, :nama, :no_telp, :jurusan, :password)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':no_identitas' => trim($_POST['no_identitas']),
                ':nama'         => trim($_POST['nama']),
                ':no_telp'      => trim($_POST['no_telp']),
                ':jurusan'      => trim($_POST['jurusan']),
                ':password'     => password_hash($_POST['password'], PASSWORD_DEFAULT)
            ]);
            $pesan = "<div class='alert-success'>Peminjam berhasil ditambahkan!</div>";
        }

        // --- EDIT PEMINJAM (Termasuk Update Status) ---
        elseif ($action === 'edit_peminjam') {
            $id_peminjam = $_POST['id_peminjam'];
            $status = $_POST['status_aktif'];

            if (!empty($_POST['password'])) {
                $sql = "UPDATE peminjam 
                        SET no_identitas = :no_id, nama = :nama, no_telp = :telp, jurusan = :jurusan, status_aktif = :status, password = :password 
                        WHERE id_peminjam = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':no_id'    => trim($_POST['no_identitas']),
                    ':nama'     => trim($_POST['nama']),
                    ':telp'     => trim($_POST['no_telp']),
                    ':jurusan'  => $_POST['jurusan'],
                    ':status'   => $status,
                    ':password' => password_hash($_POST['password'], PASSWORD_DEFAULT),
                    ':id'       => $id_peminjam
                ]);
            } else {
                $sql = "UPDATE peminjam 
                        SET no_identitas = :no_id, nama = :nama, no_telp = :telp, jurusan = :jurusan, status_aktif = :status 
                        WHERE id_peminjam = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':no_id'   => trim($_POST['no_identitas']),
                    ':nama'    => trim($_POST['nama']),
                    ':telp'    => trim($_POST['no_telp']),
                    ':jurusan' => $_POST['jurusan'],
                    ':status'  => $status,
                    ':id'      => $id_peminjam
                ]);
            }
            $pesan = "<div class='alert-success'>Data Peminjam berhasil diperbarui!</div>";
        }

        // --- HAPUS PEMINJAM ---
        elseif ($action === 'delete_peminjam') {
            $stmt = $pdo->prepare("DELETE FROM peminjam WHERE id_peminjam = :id");
            $stmt->execute([':id' => $_POST['id']]);
            $pesan = "<div class='alert-success'>Peminjam berhasil dihapus!</div>";
        }

    } catch (PDOException $e) {
        $pesan = "<div class='alert-error'>Gagal memproses data: " . htmlspecialchars($e->getMessage()) . "</div>";
    }
}

// ==========================================
// 3. AMBIL DATA PEMINJAM UNTUK DITAMPILKAN
// ==========================================
try {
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
         LAYOUT & HEADER PANEL (SESUAI DESAIN GAMBAR)
         ========================================== */
      .panel {
          min-height: 290px;
      }

      .panel-head {
          display: flex;
          align-items: center;
          justify-content: space-between;
          flex-wrap: wrap;
          gap: 16px;
          margin-bottom: 22px;
      }

      .toolbar {
          display: flex;
          align-items: center;
          gap: 10px;
          flex-wrap: wrap;
      }

      /* Tombol + Tambah */
      .btn-aesthetic {
          display: inline-flex;
          align-items: center;
          justify-content: center;
          gap: 6px;
          height: 36px;
          padding: 0 16px;
          border-radius: 8px;
          font-size: 13px;
          font-weight: 700;
          cursor: pointer;
          transition: background 0.2s, box-shadow 0.2s;
          border: none;
          background: var(--gw-accent);
          color: #ffffff;
      }
      .btn-aesthetic:hover {
          background: var(--gw-accent-d);
          box-shadow: 0 4px 12px rgba(59, 47, 166, 0.25);
      }
      .btn-aesthetic svg {
          width: 14px;
          height: 14px;
      }

      /* Input Pencarian: Cari NIM / Nama */
      .search-form {
          display: flex;
          align-items: center;
          background: #fff;
          border: 1.5px solid var(--gw-accent);
          border-radius: 8px;
          padding: 0 12px;
          height: 36px;
          width: 220px;
          max-width: 100%;
          transition: box-shadow 0.2s;
      }
      .search-form:focus-within {
          box-shadow: 0 0 0 3px rgba(59, 47, 166, 0.12);
      }
      .search-form svg {
          color: #94a3b8;
          width: 15px;
          height: 15px;
          flex-shrink: 0;
      }
      .search-form input {
          border: none;
          background: transparent;
          outline: none;
          width: 100%;
          margin-left: 8px;
          font-size: 13px;
          color: var(--gw-text);
      }
      .search-form input::placeholder {
          color: #94a3b8;
      }

      /* Header Kolom Tabel dengan Ikon Sort */
      .th-sort {
          display: inline-flex;
          align-items: center;
          gap: 6px;
          cursor: pointer;
          user-select: none;
      }
      .th-sort svg {
          width: 14px;
          height: 14px;
          color: #94a3b8;
      }

      /* Badge Status */
      .badge-aktif {
          display: inline-block;
          padding: 4px 12px;
          border-radius: 999px;
          font-size: 12px;
          font-weight: 700;
          background: #dcfce7;
          color: #15803d;
      }
      .badge-nonaktif {
          display: inline-block;
          padding: 4px 12px;
          border-radius: 999px;
          font-size: 12px;
          font-weight: 700;
          background: #fee2e2;
          color: #b91c1c;
      }

      /* Tombol Aksi Kotak Membulat (Kuning Edit & Merah Hapus) */
      .action-group {
          display: flex;
          gap: 8px;
          align-items: center;
          justify-content: center;
      }
      .btn-action-icon {
          display: inline-flex;
          align-items: center;
          justify-content: center;
          width: 30px;
          height: 30px;
          border-radius: 7px;
          cursor: pointer;
          transition: 0.2s;
      }
      .btn-action-icon svg {
          width: 14px;
          height: 14px;
      }
      .btn-edit {
          background: #fef9c3;
          color: #d97706;
          border: 1px solid #fde68a;
      }
      .btn-edit:hover {
          background: #fef08a;
          color: #b45309;
      }
      .btn-delete {
          background: #fee2e2;
          color: #dc2626;
          border: 1px solid #fecaca;
      }
      .btn-delete:hover {
          background: #fecaca;
          color: #991b1b;
      }

      /* ==========================================
         STYLE MODAL
         ========================================== */
      .custom-overlay {
          display: none;
          position: fixed;
          top: 0; left: 0;
          width: 100%; height: 100%;
          background: rgba(15, 23, 42, 0.55);
          z-index: 99999;
          align-items: center;
          justify-content: center;
          backdrop-filter: blur(3px);
          padding: 16px;
          transform: translateZ(0);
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
      .custom-modal h2 {
          margin-top: 0;
          margin-bottom: 6px;
          font-size: 19px;
          font-weight: 800;
          color: var(--gw-text);
      }
      .custom-modal p {
          font-size: 13.5px;
          color: var(--gw-muted);
          margin-bottom: 20px;
      }
      
      .form-group {
          margin-bottom: 16px;
          text-align: left;
      }
      .form-group label {
          display: block;
          font-size: 13px;
          font-weight: 600;
          color: var(--gw-text);
          margin-bottom: 6px;
      }
      .form-group input, .form-group select {
          width: 100%;
          height: 42px;
          padding: 0 14px;
          border: 1px solid #cbd5e1;
          border-radius: 10px;
          font-size: 14px;
          color: var(--gw-text);
          outline: none;
          transition: all 0.2s;
          background-color: #fff;
      }
      .form-group input:focus, .form-group select:focus {
          border-color: var(--gw-accent);
          box-shadow: 0 0 0 3px rgba(59, 47, 166, 0.12);
      }
      
      .modal-actions {
          display: flex;
          justify-content: flex-end;
          gap: 12px;
          margin-top: 24px;
      }
      .btn-cancel {
          background: #f4f3fa;
          color: var(--gw-text);
          border: none;
          padding: 10px 20px;
          border-radius: 10px;
          font-weight: 600;
          cursor: pointer;
      }
      .btn-cancel:hover {
          background: var(--gw-soft);
      }
      .btn-submit {
          background: var(--gw-accent);
          color: #fff;
          border: none;
          padding: 10px 20px;
          border-radius: 10px;
          font-weight: 600;
          cursor: pointer;
          transition: 0.2s;
      }
      .btn-submit:hover {
          background: var(--gw-accent-d);
      }
      .btn-danger {
          background: #dc2626;
          color: #fff;
          border: none;
          padding: 10px 20px;
          border-radius: 10px;
          font-weight: 600;
          cursor: pointer;
      }
      .btn-danger:hover {
          background: #b91c1c;
      }
  </style>
</head>

<body class="admin" data-peran="admin">

  <div class="admin-shell">

    <!-- ===== SIDEBAR ADMIN ===== -->
    <aside class="sidebar">
      <input type="checkbox" id="nav-toggle" class="nav-toggle" aria-label="Buka atau tutup menu">

      <div class="sidebar-header">
        <div>
          <a class="logo" href="dashboard.php"><img src="../img/logo-white.png" alt="GOWES"></a>
          <div class="role">Admin / RT POLINEMA</div>
        </div>

        <label class="hamburger" for="nav-toggle" aria-label="Buka menu">
          <span></span>
          <span></span>
          <span></span>
        </label>
      </div>

      <nav class="menu" aria-label="Menu Admin">
        <a href="dashboard.php">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="sanksi.php">Sanksi</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
        <a href="manajemen-pengguna.php" class="on">Manajemen Pengguna</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <!-- ===== KONTEN UTAMA ===== -->
    <main class="main">
      <header class="topbar-a">
        <div>
          <h1 class="page-title">Manajemen Pengguna</h1>
          <p class="page-sub">Data Peminjam Go-bike</p>
        </div>
        <span class="pill">Admin - RT POLINEMA</span>
      </header>

      <?= $pesan ?>

      <!-- ===== TABEL DATA PEMINJAM GO-BIKE ===== -->
      <section class="panel">
        <div class="panel-head">
          <h2>Data Peminjam Go-bike</h2>
          <div class="toolbar">
            <button type="button" class="btn-aesthetic" onclick="openCustomModal('modal-peminjam')">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M10 4v12M4 10h12"/></svg>
                Tambah
            </button>
            <form class="search-form" onsubmit="event.preventDefault(); searchTable('table-peminjam', this.querySelector('input').value);">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="9" cy="9" r="5.4"/><path d="m13.2 13.2 3.6 3.6"/></svg>
                <input type="search" placeholder="Cari NIM / Nama" oninput="searchTable('table-peminjam', this.value)">
            </form>
          </div>
        </div>

        <div class="table-wrap">
          <table class="tbl" id="table-peminjam">
            <thead>
              <tr>
                <th onclick="sortTable('table-peminjam', 0)">
                  <span class="th-sort">
                    Nama
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M2 4h12M4 8h8M6 12h4"/></svg>
                  </span>
                </th>
                <th onclick="sortTable('table-peminjam', 1)">
                  <span class="th-sort">
                    Nomor Identitas
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M2 4h12M4 8h8M6 12h4"/></svg>
                  </span>
                </th>
                <th onclick="sortTable('table-peminjam', 2)">
                  <span class="th-sort">
                    No. Telepon
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M2 4h12M4 8h8M6 12h4"/></svg>
                  </span>
                </th>
                <th onclick="sortTable('table-peminjam', 3)">
                  <span class="th-sort">
                    Jurusan
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M2 4h12M4 8h8M6 12h4"/></svg>
                  </span>
                </th>
                <th style="text-align: center;">Status</th>
                <th style="text-align: center;">Aksi</th>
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
                        <td style="text-align: center;">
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
                  <tr><td colspan="6" style="text-align:center; color: #94a3b8; padding: 24px;">Belum ada data peminjam.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

    </main>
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
  <!-- MODAL KONFIRMASI HAPUS                     -->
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
      // FUNGSI PENCARIAN (CARI NIM / NAMA)
      // ==========================================
      function searchTable(tableId, query) {
          const table = document.getElementById(tableId);
          if (!table) return;

          const rows = table.querySelectorAll('tbody tr');
          const lowerQuery = query.toLowerCase().trim();

          rows.forEach(row => {
              if (row.querySelector('td[colspan]')) return;
              const nama = row.cells[0]?.innerText.toLowerCase() || '';
              const nim  = row.cells[1]?.innerText.toLowerCase() || '';
              const telp = row.cells[2]?.innerText.toLowerCase() || '';
              const jur  = row.cells[3]?.innerText.toLowerCase() || '';

              if (nama.includes(lowerQuery) || nim.includes(lowerQuery) || telp.includes(lowerQuery) || jur.includes(lowerQuery)) {
                  row.style.display = '';
              } else {
                  row.style.display = 'none';
              }
          });
      }

      // ==========================================
      // FUNGSI SORTING KOLOM TABEL
      // ==========================================
      let sortDirections = {};
      function sortTable(tableId, colIndex) {
          const table = document.getElementById(tableId);
          const tbody = table.querySelector('tbody');
          const rows = Array.from(tbody.querySelectorAll('tr')).filter(r => !r.querySelector('td[colspan]'));
          if (rows.length === 0) return;

          const dir = sortDirections[colIndex] === 'asc' ? 'desc' : 'asc';
          sortDirections[colIndex] = dir;

          rows.sort((a, b) => {
              const valA = a.cells[colIndex].innerText.trim().toLowerCase();
              const valB = b.cells[colIndex].innerText.trim().toLowerCase();
              return dir === 'asc' ? valA.localeCompare(valB) : valB.localeCompare(valA);
          });

          rows.forEach(row => tbody.appendChild(row));
      }

      // ==========================================
      // FUNGSI AUTO-HIDE NOTIFIKASI
      // ==========================================
      document.addEventListener("DOMContentLoaded", function() {
          const alerts = document.querySelectorAll('.alert-success, .alert-error');
          alerts.forEach(function(alert) {
              setTimeout(function() {
                  alert.style.transition = "opacity 0.5s ease, transform 0.5s ease";
                  alert.style.opacity = "0";
                  alert.style.transform = "translateY(-10px)";
                  setTimeout(function() {
                      alert.remove(); 
                  }, 500); 
              }, 3000);
          });
      });
  </script>
</body>
</html>