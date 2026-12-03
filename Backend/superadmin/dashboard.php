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
// 2. LOGIKA PENGAMBILAN DATA STATISTIK
// ==========================================
try {
    // Unit tersedia
    $stmt = $pdo->query("SELECT COUNT(*) FROM sepeda WHERE status_ketersediaan = 'Tersedia'");
    $unit_tersedia = $stmt->fetchColumn();

    // Unit tidak tersedia (Dipinjam / Perawatan)
    $stmt = $pdo->query("SELECT COUNT(*) FROM sepeda WHERE status_ketersediaan != 'Tersedia'");
    $unit_tidak_tersedia = $stmt->fetchColumn();

    // Peminjaman terlambat aktif
    $stmt = $pdo->query("SELECT COUNT(*) FROM peminjaman WHERE waktu_kembali IS NULL AND CURRENT_TIMESTAMP > batas_kembali");
    $peminjaman_terlambat = $stmt->fetchColumn();

    // User suspen aktif
    $stmt = $pdo->query("SELECT COUNT(*) FROM sanksi WHERE CURRENT_DATE BETWEEN tgl_mulai AND tgl_selesai");
    $user_suspen = $stmt->fetchColumn();

    // Petugas aktif
    $stmt = $pdo->query("SELECT COUNT(*) FROM petugas");
    $petugas_aktif = $stmt->fetchColumn();

    // Admin aktif
    $stmt = $pdo->query("SELECT COUNT(*) FROM admin");
    $admin_aktif = $stmt->fetchColumn();

    // ==========================================
    // 3. DATA UNTUK GRAFIK (CHARTS)
    // ==========================================
    
    // A. Data Grafik Status Unit (Doughnut)
    $status_unit = ['Tersedia' => 0, 'Dipinjam' => 0, 'Perawatan' => 0];
    $stmt_status = $pdo->query("SELECT status_ketersediaan, COUNT(*) as total FROM sepeda GROUP BY status_ketersediaan");
    while ($row = $stmt_status->fetch()) {
        $status_unit[$row['status_ketersediaan']] = (int)$row['total'];
    }

    // B. Data Grafik Peminjaman Aktif per Shelter (Bar)
    $sql_shelter_chart = "SELECT s.nama_shelter, COUNT(pm.id_peminjaman) as total_aktif
                          FROM shelter s
                          LEFT JOIN sepeda sp ON s.id_shelter = sp.id_shelter
                          LEFT JOIN peminjaman pm ON sp.id_sepeda = pm.id_sepeda AND pm.waktu_kembali IS NULL
                          GROUP BY s.id_shelter, s.nama_shelter";
    $stmt_shelter_chart = $pdo->query($sql_shelter_chart);
    $shelter_chart_labels = [];
    $shelter_chart_data = [];
    while ($row = $stmt_shelter_chart->fetch()) {
        $shelter_chart_labels[] = $row['nama_shelter'];
        $shelter_chart_data[] = (int)$row['total_aktif'];
    }

    // C. Data Grafik Tren Peminjaman 7 Hari Terakhir (Line)
    // Ambil data mentah
    $stmt_tren = $pdo->query("SELECT DATE(waktu_mulai) as tgl, COUNT(*) as total 
                              FROM peminjaman 
                              WHERE waktu_mulai >= CURRENT_DATE - INTERVAL '6 days' 
                              GROUP BY DATE(waktu_mulai)");
    $tren_raw = [];
    while ($row = $stmt_tren->fetch()) {
        $tren_raw[$row['tgl']] = (int)$row['total'];
    }

    // Isi tanggal yang kosong dengan 0 agar grafik rapi
    $tren_labels = [];
    $tren_data = [];
    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));
        $tren_labels[] = date('d M', strtotime($date));
        $tren_data[] = isset($tren_raw[$date]) ? $tren_raw[$date] : 0;
    }

    // ==========================================
    // 4. LOGIKA PENGAMBILAN DATA SHELTER
    // ==========================================
    $sql_shelter = "SELECT 
                        s.nama_shelter, 
                        s.lokasi, 
                        COUNT(sp.id_sepeda) AS total_unit,
                        SUM(CASE WHEN sp.status_ketersediaan = 'Tersedia' THEN 1 ELSE 0 END) AS unit_tersedia
                    FROM shelter s
                    LEFT JOIN sepeda sp ON s.id_shelter = sp.id_shelter
                    GROUP BY s.id_shelter, s.nama_shelter, s.lokasi";
    $stmt = $pdo->query($sql_shelter);
    $shelters = $stmt->fetchAll();

    // ==========================================
    // 5. LOGIKA PENGAMBILAN DATA PEMINJAMAN AKTIF
    // ==========================================
    $sql_peminjaman = "SELECT 
                            p.no_identitas, 
                            sp.kode_qr, 
                            s.nama_shelter, 
                            pm.batas_kembali 
                       FROM peminjaman pm
                       JOIN peminjam p ON pm.id_peminjam = p.id_peminjam
                       JOIN sepeda sp ON pm.id_sepeda = sp.id_sepeda
                       JOIN shelter s ON sp.id_shelter = s.id_shelter
                       WHERE pm.waktu_kembali IS NULL
                       ORDER BY pm.batas_kembali ASC
                       LIMIT 5";
    $stmt = $pdo->query($sql_peminjaman);
    $peminjaman_aktif = $stmt->fetchAll();

} catch (PDOException $e) {
    die("Error Database: " . $e->getMessage());
}
?>

<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Dashboard Super Admin · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  
  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">

  <!-- Chart.js Library -->
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

  <style>
    /* ========================================= */
    /* CUSTOM STYLING UNTUK DASHBOARD            */
    /* ========================================= */
    .stats {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
      gap: 16px;
      margin-bottom: 24px;
    }
    
    .stat {
      background: #fff;
      padding: 20px;
      border-radius: 12px;
      border: 1px solid #f1f5f9;
      box-shadow: 0 2px 10px rgba(0,0,0,0.02);
      transition: transform 0.2s, box-shadow 0.2s;
    }
    
    .stat:hover {
      transform: translateY(-2px);
      box-shadow: 0 8px 20px rgba(0,0,0,0.05);
    }

    .stat .k {
      font-size: 13px;
      color: #64748b;
      font-weight: 500;
      margin-bottom: 8px;
    }
    
    .stat .v {
      font-size: 28px;
      font-weight: 700;
      line-height: 1;
    }

    /* Layout Grid untuk Grafik */
    .grid-charts {
      display: grid;
      grid-template-columns: 1fr 2fr;
      gap: 20px;
      margin-bottom: 24px;
    }

    @media (max-width: 992px) {
      .grid-charts { grid-template-columns: 1fr; }
    }

    .chart-card {
      background: #fff;
      padding: 20px;
      border-radius: 12px;
      border: 1px solid #f1f5f9;
      box-shadow: 0 2px 10px rgba(0,0,0,0.02);
      display: flex;
      flex-direction: column;
    }

    .chart-card h3 {
      font-size: 15px;
      color: #1e293b;
      margin: 0 0 16px 0;
      font-weight: 600;
    }

    .chart-container {
      position: relative;
      height: 250px;
      width: 100%;
    }

    /* Styling Shelter Card bawaan Anda */
    .shelter-card {
      background: #fff;
      border: 1px solid #f1f5f9;
      padding: 20px;
      border-radius: 12px;
      box-shadow: 0 2px 10px rgba(0,0,0,0.02);
    }
    .shelter-card h3 { font-size: 16px; color: #1e293b; margin: 0 0 8px 0; }
    .shelter-card p { font-size: 13px; color: #64748b; margin: 0 0 16px 0; }
    .shelter-card b { font-size: 14px; color: var(--primary); }

    .grid-2 {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
      gap: 20px;
      margin-bottom: 24px;
    }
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
          <span></span><span></span><span></span>
        </label>
      </div>

      <nav class="menu" aria-label="Menu Super Admin">
        <a href="dashboard.php" class="on">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="sanksi.php">Sanksi</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
        <a href="tambah-petugas-admin.php">Tambah Petugas/Admin</a>
      </nav>

      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <!-- ===== KONTEN UTAMA ===== -->
    <main class="main">
      <header class="topbar-a">
        <div>
          <h1>Dashboard Super Admin</h1>
          <p>Senin–Jumat, 08.00–15.30 WIB</p>
        </div>
        <span class="pill">SuperAdmin</span>
      </header>

      <!-- STATISTIK CARDS -->
      <section class="stats">
        <div class="stat">
          <div class="k">Unit sepeda tersedia</div>
          <div class="v" style="color:#10b981"><?= $unit_tersedia ?></div>
        </div>
        <div class="stat">
          <div class="k">Unit sepeda tidak tersedia</div>
          <div class="v" style="color:#475569"><?= $unit_tidak_tersedia ?></div>
        </div>
        <div class="stat">
          <div class="k">Pengembalian Terlambat</div>
          <div class="v" style="color:#f59e0b"><?= $peminjaman_terlambat ?></div>
        </div>
        <div class="stat">
          <div class="k">User suspen aktif</div>
          <div class="v" style="color:#ef4444"><?= $user_suspen ?></div>
        </div>
        <div class="stat">
          <div class="k">Petugas Aktif</div>
          <div class="v" style="color:var(--primary)"><?= $petugas_aktif ?></div>
        </div>
        <div class="stat">
          <div class="k">Admin Aktif</div>
          <div class="v" style="color:var(--primary)"><?= $admin_aktif ?></div>
        </div>
      </section>

      <!-- BAGIAN GRAFIK (CHARTS) -->
      <section class="grid-charts">
        <!-- Grafik 1: Doughnut Status Unit -->
        <div class="chart-card">
          <h3>Status Keseluruhan Unit</h3>
          <div class="chart-container">
            <canvas id="chartStatusUnit"></canvas>
          </div>
        </div>

        <!-- Grafik 2: Line Tren Peminjaman -->
        <div class="chart-card">
          <h3>Tren Peminjaman (7 Hari Terakhir)</h3>
          <div class="chart-container">
            <canvas id="chartTren"></canvas>
          </div>
        </div>
      </section>

      <!-- BAGIAN GRAFIK 2 & SHELTER -->
      <section class="grid-charts" style="grid-template-columns: 1fr 2fr;">
         <!-- Grafik 3: Bar Peminjaman per Shelter -->
         <div class="chart-card">
          <h3>Beban Kerja Shelter (Peminjaman Aktif)</h3>
          <div class="chart-container">
            <canvas id="chartShelter"></canvas>
          </div>
        </div>

        <!-- List Shelter (Kanan) -->
        <div>
          <h3 style="font-size: 16px; color: #1e293b; margin: 0 0 16px 0;">Ringkasan Shelter</h3>
          <div class="grid-2" style="grid-template-columns: 1fr; gap: 12px; margin-bottom: 0;">
            <?php if(count($shelters) > 0): ?>
                <?php foreach($shelters as $shelter): ?>
                    <div class="shelter-card" style="display: flex; justify-content: space-between; align-items: center; padding: 16px;">
                      <div>
                        <h3 style="margin: 0 0 4px 0;"><?= htmlspecialchars($shelter['nama_shelter']) ?></h3>
                        <p style="margin: 0; font-size: 12px;"><?= htmlspecialchars($shelter['lokasi']) ?></p>
                      </div>
                      <div style="text-align: right;">
                        <span style="font-size: 12px; color: #64748b; display: block; margin-bottom: 4px;">Tersedia</span>
                        <b style="font-size: 16px; color: var(--primary);"><?= $shelter['unit_tersedia'] ?> / <?= $shelter['total_unit'] ?></b>
                      </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="shelter-card"><p>Belum ada data shelter.</p></div>
            <?php endif; ?>
          </div>
        </div>
      </section>

      <!-- TABEL PEMINJAMAN AKTIF -->
      <section class="panel">
        <div class="panel-head">
          <h2>Peminjaman Aktif Terbaru</h2>
          <a class="link" href="peminjaman.php">Lihat semua</a>
        </div>
        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Nomor Identitas</th>
                <th>Unit</th>
                <th>Shelter</th>
                <th>Batas Kembali</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if(count($peminjaman_aktif) > 0): ?>
                  <?php foreach($peminjaman_aktif as $row): ?>
                      <tr>
                        <td><strong><?= htmlspecialchars($row['no_identitas']) ?></strong></td>
                        <td><?= htmlspecialchars($row['kode_qr']) ?></td>
                        <td><?= htmlspecialchars($row['nama_shelter']) ?></td>
                        <td><?= date('H:i', strtotime($row['batas_kembali'])) ?> WIB</td>
                        
                        <?php 
                            $sekarang = new DateTime();
                            $batas = new DateTime($row['batas_kembali']);
                            $selisih = $sekarang->diff($batas);
                            
                            if ($sekarang > $batas) {
                                echo '<td><span class="chip chip-bad">Terlambat</span></td>';
                            } elseif ($selisih->h == 0 && $selisih->i <= 30 && $sekarang < $batas) {
                                echo '<td><span class="chip chip-warn">Mendekati batas</span></td>';
                            } else {
                                echo '<td><span class="chip chip-ok">Aktif</span></td>';
                            }
                        ?>
                      </tr>
                  <?php endforeach; ?>
              <?php else: ?>
                  <tr>
                      <td colspan="5" style="text-align: center; padding: 20px; color: var(--muted);">Tidak ada peminjaman aktif saat ini.</td>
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

  <!-- SCRIPT CHART.JS -->
  <script>
    // Warna Tema
    const colorPrimary = '#4f46e5';
    const colorSuccess = '#10b981';
    const colorWarning = '#f59e0b';
    const colorDanger  = '#ef4444';
    const colorGray    = '#cbd5e1';

    // 1. Chart Doughnut: Status Unit
    const ctxStatus = document.getElementById('chartStatusUnit').getContext('2d');
    new Chart(ctxStatus, {
      type: 'doughnut',
      data: {
        labels: ['Tersedia', 'Dipinjam', 'Perawatan'],
        datasets: [{
          data: [<?= $status_unit['Tersedia'] ?>, <?= $status_unit['Dipinjam'] ?>, <?= $status_unit['Perawatan'] ?>],
          backgroundColor: [colorSuccess, colorPrimary, colorWarning],
          borderWidth: 0,
          hoverOffset: 4
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '70%',
        plugins: {
          legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8 } }
        }
      }
    });

    // 2. Chart Line: Tren Peminjaman
    const ctxTren = document.getElementById('chartTren').getContext('2d');
    new Chart(ctxTren, {
      type: 'line',
      data: {
        labels: <?= json_encode($tren_labels) ?>,
        datasets: [{
          label: 'Jumlah Peminjaman',
          data: <?= json_encode($tren_data) ?>,
          borderColor: colorPrimary,
          backgroundColor: 'rgba(79, 70, 229, 0.1)',
          borderWidth: 2,
          pointBackgroundColor: colorPrimary,
          pointRadius: 4,
          fill: true,
          tension: 0.4 // Membuat garis melengkung halus
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { display: false }
        },
        scales: {
          y: { beginAtZero: true, ticks: { stepSize: 1 } },
          x: { grid: { display: false } }
        }
      }
    });

    // 3. Chart Bar: Peminjaman per Shelter
    const ctxShelter = document.getElementById('chartShelter').getContext('2d');
    new Chart(ctxShelter, {
      type: 'bar',
      data: {
        labels: <?= json_encode($shelter_chart_labels) ?>,
        datasets: [{
          label: 'Peminjaman Aktif',
          data: <?= json_encode($shelter_chart_data) ?>,
          backgroundColor: colorPrimary,
          borderRadius: 6,
          barThickness: 30
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { display: false }
        },
        scales: {
          y: { beginAtZero: true, ticks: { stepSize: 1 } },
          x: { grid: { display: false } }
        }
      }
    });
  </script>

  <script>
      function openLogoutModal() {
          document.getElementById('logoutModal').classList.add('active');
      }
      function closeLogoutModal() {
          document.getElementById('logoutModal').classList.remove('active');
      }
  </script>
  <script src="../assets/js/tabel.js"></script>
</body>

</html>