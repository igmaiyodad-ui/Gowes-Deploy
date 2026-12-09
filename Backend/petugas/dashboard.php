<?php
session_start();
date_default_timezone_set('Asia/Jakarta');

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'petugas') {
    header("Location: ../auth/login.php");
    exit;
}
require_once '../config/koneksi.php';

/**
 * Bangun data grafik untuk satu periode.
 * $mode: 'minggu' (7 hari), 'bulan' (30 hari), 'tahun' (12 bulan)
 */
function bangun_grafik(PDO $pdo, string $mode): array
{
    $bln = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $hr  = ['Min','Sen','Sel','Rab','Kam','Jum','Sab'];
    $keys = [];
    $labels = [];

    if ($mode === 'tahun') {
        $fmt = 'YYYY-MM';
        for ($i = 11; $i >= 0; $i--) {
            $ts = strtotime(date('Y-m-01') . " -$i months");
            $keys[]   = date('Y-m', $ts);
            $labels[] = $bln[(int)date('n', $ts) - 1] . ' ' . date('y', $ts);
        }
        $start  = $keys[0] . '-01';
        $satuan = 'bulan';
        $rentang = '12 bulan terakhir';
    } else {
        $fmt = 'YYYY-MM-DD';
        $n = ($mode === 'minggu') ? 7 : 30;
        for ($i = $n - 1; $i >= 0; $i--) {
            $ts = strtotime("-$i days");
            $keys[]   = date('Y-m-d', $ts);
            $labels[] = ($mode === 'minggu')
                ? $hr[(int)date('w', $ts)] . ' ' . date('j', $ts)
                : date('j', $ts) . ' ' . $bln[(int)date('n', $ts) - 1];
        }
        $start  = $keys[0];
        $satuan = 'hari';
        $rentang = "$n hari terakhir";
    }

    $idx = array_flip($keys);
    $n   = count($keys);
    $total = array_fill(0, $n, 0);

    $units = [];
    foreach ($pdo->query("SELECT id_sepeda, kode_qr FROM sepeda") as $r) {
        $units[$r['id_sepeda']] = ['label' => $r['kode_qr'], 'total' => 0];
    }
    $shelters = [];
    foreach ($pdo->query("SELECT id_shelter, nama_shelter FROM shelter ORDER BY nama_shelter") as $r) {
        $shelters[$r['id_shelter']] = ['label' => $r['nama_shelter'], 'data' => array_fill(0, $n, 0)];
    }

    $stmt = $pdo->prepare("SELECT to_char(pm.waktu_mulai, '$fmt') AS b, sp.id_sepeda, s.id_shelter,
                                  COUNT(*) AS total,
                                  SUM(CASE WHEN pm.waktu_kembali IS NOT NULL AND pm.waktu_kembali <= pm.batas_kembali THEN 1 ELSE 0 END) AS tepat,
                                  SUM(CASE WHEN pm.waktu_kembali > pm.batas_kembali THEN 1 ELSE 0 END) AS telat
                           FROM peminjaman pm
                           JOIN sepeda sp ON pm.id_sepeda = sp.id_sepeda
                           JOIN shelter s ON sp.id_shelter = s.id_shelter
                           WHERE pm.waktu_mulai >= CAST(:start AS date)
                           GROUP BY 1, sp.id_sepeda, s.id_shelter");
    $stmt->execute(['start' => $start]);

    $tepat = 0;
    $telat = 0;
    while ($r = $stmt->fetch()) {
        if (!isset($idx[$r['b']])) continue;
        $i = $idx[$r['b']];
        $c = (int)$r['total'];
        $total[$i] += $c;
        $tepat += (int)$r['tepat'];
        $telat += (int)$r['telat'];
        if (isset($units[$r['id_sepeda']]))    $units[$r['id_sepeda']]['total'] += $c;
        if (isset($shelters[$r['id_shelter']])) $shelters[$r['id_shelter']]['data'][$i] += $c;
    }

    // Semua unit, urut dari unit pertama sampai terakhir (urutan natural: 1, 2, ... 10)
    $sering = array_values($units);
    usort($sering, fn($a, $b) => strnatcasecmp($a['label'], $b['label']));

    return [
        'labels'  => $labels,
        'satuan'  => $satuan,
        'rentang' => $rentang,
        'total'   => $total,
        'shelter' => array_values($shelters),
        'pie'     => ['tepat' => $tepat, 'terlambat' => $telat],
        'sering'  => ['label' => array_column($sering, 'label'), 'nilai' => array_column($sering, 'total')],
    ];
}

// ==========================================
// KARTU STATISTIK
// (status_ketersediaan dibandingkan sebagai teks supaya aman untuk ENUM/VARCHAR)
// ==========================================
$now_sql = date('Y-m-d H:i:s');

// Definisi sama dengan kolom Status di unit.php:
// sedang dipinjam aktif = tidak tersedia; kolom 'Dipinjam' tanpa peminjaman aktif dianggap Tersedia
$unit_tidak_tersedia = (int) $pdo->query("SELECT COUNT(*) FROM sepeda s
    WHERE EXISTS (SELECT 1 FROM peminjaman p WHERE p.id_sepeda = s.id_sepeda AND p.waktu_kembali IS NULL)
       OR s.status_ketersediaan::text NOT IN ('Tersedia', 'Dipinjam')")->fetchColumn();
$total_unit   = (int) $pdo->query("SELECT COUNT(*) FROM sepeda")->fetchColumn();
$unit_tersedia = $total_unit - $unit_tidak_tersedia;
$sedang_rusak      = (int) $pdo->query("SELECT COUNT(*) FROM sepeda WHERE status_ketersediaan::text = 'Rusak'")->fetchColumn();
$sedang_perawatan  = (int) $pdo->query("SELECT COUNT(*) FROM sepeda WHERE status_ketersediaan::text = 'Perawatan'")->fetchColumn();

$st = $pdo->prepare("SELECT COUNT(*) FROM peminjaman
                     WHERE waktu_kembali IS NULL
                       AND status_peminjaman IN ('Dipinjam', 'Menunggu Kembali')
                       AND batas_kembali < :now");
$st->execute(['now' => $now_sql]);
$pengembalian_terlambat = (int) $st->fetchColumn();

$suspen_aktif = (int) $pdo->query("SELECT COUNT(*) FROM sanksi WHERE tgl_selesai >= CURRENT_DATE")->fetchColumn();

// ==========================================
// PEMINJAMAN AKTIF (belum dikembalikan)
// ==========================================
$sql_pinjam = "SELECT p.id_peminjaman, pm.nama AS nama_peminjam, s.kode_qr, sh.nama_shelter, p.batas_kembali
               FROM peminjaman p
               JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
               JOIN sepeda s ON p.id_sepeda = s.id_sepeda
               JOIN shelter sh ON s.id_shelter = sh.id_shelter
               WHERE p.waktu_kembali IS NULL
                 AND p.status_peminjaman IN ('Dipinjam', 'Menunggu Kembali')
               ORDER BY p.batas_kembali ASC
               LIMIT 5";
$peminjaman_aktif = $pdo->query($sql_pinjam)->fetchAll();

// ==========================================
// KEDUA SHELTER (tetap 2, bisa diklik)
// ==========================================
$shelters = $pdo->query("SELECT sh.id_shelter, sh.nama_shelter, sh.lokasi,
                                COUNT(s.id_sepeda) AS total,
                                SUM(CASE WHEN s.status_ketersediaan::text = 'Tersedia' THEN 1 ELSE 0 END) AS tersedia
                         FROM shelter sh
                         LEFT JOIN sepeda s ON sh.id_shelter = s.id_shelter
                         GROUP BY sh.id_shelter, sh.nama_shelter, sh.lokasi
                         ORDER BY sh.id_shelter")->fetchAll();

// Data untuk grafik (dipakai assets/js/grafik.js)
$grafik = [
  'default' => 'bulan',
  'minggu'  => bangun_grafik($pdo, 'minggu'),
  'bulan'   => bangun_grafik($pdo, 'bulan'),
  'tahun'   => bangun_grafik($pdo, 'tahun'),
];
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Dashboard Petugas · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  <link rel="stylesheet" href="../assets/css/fonts.css"><link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css"><link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css"><link rel="stylesheet" href="../assets/css/loader.css">
  <link rel="stylesheet" href="../assets/css/grafik.css?v=<?= @filemtime(__DIR__ . '/../assets/css/grafik.css') ?: time() ?>">

  <style>
    /* Kartu yang bisa diklik */
    a.stat-link, a.shelter-link { display: block; color: inherit; text-decoration: none; cursor: pointer;
      transition: transform .15s ease, box-shadow .15s ease; }
    a.stat-link:hover, a.shelter-link:hover { transform: translateY(-3px); box-shadow: 0 10px 28px rgba(60, 40, 160, .14); }
    a.stat-link:active, a.shelter-link:active { transform: translateY(-1px); }
    a.stat-link:focus-visible, a.shelter-link:focus-visible { outline: 3px solid var(--primary); outline-offset: 3px; }
    .go-hint { display: block; margin-top: 6px; font-size: 12px; color: var(--muted); }
    a.stat-link:hover .go-hint, a.shelter-link:hover .go-hint { color: var(--primary); }
    /* Tanpa garis bawah di semua tautan kartu & panel */
    a.stat-link, a.stat-link:hover, a.shelter-link, a.shelter-link:hover,
    a.stat-link *, a.shelter-link *, .panel-head .link, .panel-head .link:hover { text-decoration: none !important; }

    /* Header kolom yang bisa diurutkan */
    .tbl th.dsort { cursor: pointer; user-select: none; white-space: nowrap; }
    .tbl th.dsort .th-flex { display: inline-flex; align-items: center; gap: 6px; }
    .tbl th.dsort svg {
      display: inline-block;
      width: 14px; height: 14px;
      flex-shrink: 0;
      margin: 0;
      vertical-align: middle;
      opacity: .45;
      transition: transform .2s ease, opacity .2s ease;
    }
    .tbl th.dsort.asc svg, .tbl th.dsort.desc svg { opacity: 1; color: var(--primary); }
    .tbl th.dsort.desc svg { transform: scaleY(-1); }

    /* Semua kolom (termasuk Status) rata kiri */
    #tblDash thead th,
    #tblDash tbody td { text-align: left; }

    @media (max-width: 768px) {
      .main { padding: 16px !important; }
      .topbar-a { flex-direction: column; align-items: flex-start; gap: 10px; }
      .topbar-a h1 { font-size: 22px; line-height: 1.25; }
      .stats { grid-template-columns: repeat(2, 1fr); gap: 12px; margin-top: 16px; }
      .stat { padding: 14px 16px; }
      .stat .v { font-size: 28px; }
      .panel { padding: 16px; margin-top: 16px; }
      .grid-2 { grid-template-columns: 1fr; gap: 12px; margin-top: 16px; }
    }
  </style>

  <!-- Chart.js Library -->
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
        <a href="dashboard.php" class="on">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div>
          <h1>Dashboard Petugas</h1>
          <p>Senin–Jumat, 08.00–15.30 WIB</p>
        </div>
        <span class="pill">Petugas - Satpam</span>
      </header>

      <!-- ===== KARTU STATISTIK ===== -->
      <section class="stats">
        <a class="stat stat-link" href="unit.php?status=Tersedia" title="Lihat unit yang tersedia">
          <div class="k">Unit Tersedia</div>
          <div class="v" style="color:var(--primary)"><?= $unit_tersedia ?></div>
          <span class="go-hint">Lihat unit tersedia</span>
        </a>
        <a class="stat stat-link" href="unit.php?status=tidak-tersedia" title="Lihat unit yang tidak tersedia">
          <div class="k">Unit Tidak Tersedia</div>
          <div class="v" style="color:var(--primary)"><?= $unit_tidak_tersedia ?></div>
          <span class="go-hint">Lihat unit tidak tersedia</span>
        </a>
        <a class="stat stat-link" href="unit.php?status=Rusak" title="Lihat unit yang sedang rusak">
          <div class="k">Sedang Rusak</div>
          <div class="v" style="color:var(--primary)"><?= $sedang_rusak ?></div>
          <span class="go-hint">Lihat unit rusak</span>
        </a>
        <a class="stat stat-link" href="unit.php?status=Perawatan" title="Lihat unit yang sedang perawatan">
          <div class="k">Sedang Perawatan</div>
          <div class="v" style="color:var(--primary)"><?= $sedang_perawatan ?></div>
          <span class="go-hint">Lihat unit perawatan</span>
        </a>
        <a class="stat stat-link" href="pengembalian.php?status=terlambat" title="Lihat pengembalian yang terlambat">
          <div class="k">Pengembalian Terlambat</div>
          <div class="v" style="color:var(--primary)"><?= $pengembalian_terlambat ?></div>
          <span class="go-hint">Lihat yang terlambat</span>
        </a>
        <a class="stat stat-link" href="riwayat.php?status=suspen" title="Lihat peminjam yang sedang disuspen">
          <div class="k">Suspen Aktif</div>
          <div class="v" style="color:var(--primary)"><?= $suspen_aktif ?></div>
          <span class="go-hint">Lihat peminjam disuspen</span>
        </a>
      </section>

      <!-- ===== DUA SHELTER ===== -->
      <section class="grid-2">
        <?php foreach ($shelters as $sh): ?>
          <a class="shelter-card shelter-link" href="unit.php?shelter=<?= (int) $sh['id_shelter'] ?>" title="Lihat semua unit di <?= htmlspecialchars($sh['nama_shelter']) ?>">
            <h3><?= htmlspecialchars($sh['nama_shelter']) ?></h3>
            <p><?= htmlspecialchars($sh['lokasi']) ?></p>
            <b><?= (int) $sh['tersedia'] ?> dari <?= (int) $sh['total'] ?> unit tersedia</b>
            <span class="go-hint">Lihat unit di shelter ini</span>
          </a>
        <?php endforeach; ?>
        <?php if (!$shelters): ?>
          <div class="shelter-card">Belum ada data shelter.</div>
        <?php endif; ?>
      </section>

      <!-- ===== PEMINJAMAN AKTIF ===== -->
      <section class="panel">
        <div class="panel-head"><h2>Peminjaman Aktif</h2><a class="link" href="pengembalian.php">Lihat semua</a></div>
        <div class="table-wrap">
          <table class="tbl" id="tblDash">
            <thead>
              <tr>
                <?php
                $ikon = '<svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M2 3.5h12V5H2V3.5zm0 3.75h9v1.5H2v-1.5zM2 11h6v1.5H2V11z"/></svg>';
                ?>
                <th class="dsort" data-col="0"><span class="th-flex">Nama<?= $ikon ?></span></th>
                <th class="dsort" data-col="1"><span class="th-flex">Unit<?= $ikon ?></span></th>
                <th class="dsort" data-col="2"><span class="th-flex">Shelter<?= $ikon ?></span></th>
                <th class="dsort" data-col="3"><span class="th-flex">Batas Kembali<?= $ikon ?></span></th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody id="tbodyDash">
              <?php if (count($peminjaman_aktif) > 0): ?>
                <?php
                $now_ts = time();
                foreach ($peminjaman_aktif as $row):
                    $ts_batas = strtotime($row['batas_kembali']);
                    $diff     = $ts_batas - $now_ts;

                    // Aktif = belum dikembalikan. Mendekati batas = sisa 5 menit atau kurang.
                    if ($diff < 0) {
                        $label = 'Terlambat';       $chip_class = 'chip-bad';
                    } elseif ($diff <= 300) {
                        $label = 'Mendekati batas'; $chip_class = 'chip-warn';
                    } else {
                        $label = 'Aktif';           $chip_class = 'chip-ok';
                    }
                ?>
                  <tr data-batas="<?= $ts_batas ?>">
                    <td><?= htmlspecialchars($row['nama_peminjam']) ?></td>
                    <td><b><?= htmlspecialchars($row['kode_qr']) ?></b></td>
                    <td><?= htmlspecialchars($row['nama_shelter']) ?></td>
                    <td data-val="<?= $ts_batas ?>"><?= date('H.i', $ts_batas) ?> WIB</td>
                    <td class="col-status"><span class="chip <?= $chip_class ?>"><?= $label ?></span></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr><td colspan="5" style="text-align: center; color: var(--muted); padding: 24px;">Tidak ada peminjaman aktif saat ini.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <!-- STATISTIK PEMINJAMAN (GRAFIK) -->
      <section class="panel stat-panel">
        <div class="stat-head">
          <div>
            <h2>Statistik Peminjaman</h2>
            <p>Pantau layanan Go-bike lewat jumlah peminjaman, ketepatan pengembalian, peminjaman tiap shelter, dan unit yang paling sering dipinjam.</p>
          </div>
          <div class="periode" role="group" aria-label="Pilih periode grafik">
            <button type="button" data-periode="minggu">Mingguan</button>
            <button type="button" data-periode="bulan">Bulanan</button>
            <button type="button" data-periode="tahun">Tahunan</button>
          </div>
        </div>

        <div class="kpi-row">
          <div class="kpi"><div class="kk">Total peminjaman</div><div class="kv" id="kpiTotal">0</div><div class="ks" id="kpiTotalS">&nbsp;</div></div>
          <div class="kpi"><div class="kk">Rata-rata</div><div class="kv" id="kpiRata">0</div><div class="ks" id="kpiRataS">&nbsp;</div></div>
          <div class="kpi"><div class="kk">Tepat waktu</div><div class="kv" id="kpiTepat">-</div><div class="ks" id="kpiTepatS">&nbsp;</div></div>
          <div class="kpi"><div class="kk">Puncak tertinggi</div><div class="kv" id="kpiPuncak">-</div><div class="ks" id="kpiPuncakS">&nbsp;</div></div>
        </div>

        <div class="chart-card">
          <h3>Jumlah Peminjaman</h3>
          <p class="sub" id="subJumlah">&nbsp;</p>
          <div class="chart-box tall"><canvas id="chartJumlah"></canvas></div>
        </div>

        <div class="chart-row">
          <div class="chart-card">
            <h3>Tepat Waktu vs Terlambat</h3>
            <p class="sub" id="subPie">&nbsp;</p>
            <div class="chart-box mid"><canvas id="chartPie"></canvas></div>
          </div>
          <div class="chart-card">
            <h3>Peminjaman Per Shelter</h3>
            <p class="sub" id="subShelter">&nbsp;</p>
            <div class="chart-box mid"><canvas id="chartShelter"></canvas></div>
          </div>
        </div>

        <div class="chart-card full">
          <h3>Unit Paling Sering Dipinjam</h3>
          <p class="sub" id="subSering">&nbsp;</p>
          <div class="chart-box bars scroll" id="seringBox">
            <div class="chart-inner" id="seringInner"><canvas id="chartSering"></canvas></div>
          </div>
        </div>
      </section>
    </main>
  </div>

  <div class="modal-overlay" id="logoutModal">
      <div class="modal-content">
          <div class="modal-icon"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg></div>
          <h2>Konfirmasi Keluar</h2><p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman petugas.</p>
          <div class="modal-actions">
              <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
              <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
          </div>
      </div>
  </div>

  <!-- DATA & SCRIPT GRAFIK -->
  <script>window.GRAFIK_DATA = <?= json_encode($grafik, JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
  <script src="../assets/js/grafik.js?v=<?= @filemtime(__DIR__ . '/../assets/js/grafik.js') ?: time() ?>"></script>

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
  <script src="../assets/js/loader.js"></script>

  <script>
    // ==========================================
    // STATUS PEMINJAMAN AKTIF REAL-TIME
    // Aktif -> Mendekati batas (<= 5 menit) -> Terlambat
    // ==========================================
    setInterval(function () {
      var now = Math.floor(Date.now() / 1000);
      document.querySelectorAll('#tbodyDash tr[data-batas]').forEach(function (tr) {
        var diff = parseInt(tr.dataset.batas, 10) - now;
        var cell = tr.querySelector('.col-status');
        if (!cell) return;
        cell.innerHTML = diff < 0
          ? '<span class="chip chip-bad">Terlambat</span>'
          : diff <= 300
            ? '<span class="chip chip-warn">Mendekati batas</span>'
            : '<span class="chip chip-ok">Aktif</span>';
      });
    }, 1000);

    // ==========================================
    // SORTING KOLOM TABEL
    // ==========================================
    document.querySelectorAll('#tblDash th.dsort').forEach(function (th) {
      th.addEventListener('click', function () {
        var tbody = document.getElementById('tbodyDash');
        var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr[data-batas]'));
        if (!rows.length) return;

        var col = Number(th.dataset.col);
        var asc = !th.classList.contains('asc');
        document.querySelectorAll('#tblDash th.dsort').forEach(function (h) { h.classList.remove('asc', 'desc'); });
        th.classList.add(asc ? 'asc' : 'desc');

        function nilai(tr) {
          var td = tr.children[col];
          return td.dataset.val !== undefined ? Number(td.dataset.val) : td.innerText.trim();
        }
        rows.sort(function (a, b) {
          var x = nilai(a), y = nilai(b);
          var c = (typeof x === 'number' && typeof y === 'number')
            ? x - y
            : String(x).localeCompare(String(y), 'id', { numeric: true });
          return asc ? c : -c;
        });
        rows.forEach(function (r) { tbody.appendChild(r); });
      });
    });

    // ---------- Auto-refresh tiap 30 detik (data kartu & tabel tetap segar) ----------
    setInterval(function () {
      var sibuk = document.querySelector('.modal-overlay.active')
        || (document.activeElement && /INPUT|SELECT|TEXTAREA/.test(document.activeElement.tagName));
      if (!sibuk) location.reload();
    }, 30000);
  </script>
</body>
</html>