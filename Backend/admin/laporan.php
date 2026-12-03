<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
  header("Location: ../auth/login.php");
  exit;
}
require_once '../config/koneksi.php';

if (!function_exists('labelKondisi')) {
  function labelKondisi($ban, $rem, $rantai, $rangka): array
  {
    $rata = ($ban + $rem + $rantai + $rangka) / 4;
    if ($rata >= 4) return ['Baik', 'chip-ok'];
    if ($rata >= 2.5) return ['Perlu perawatan', 'chip-warn'];
    return ['Rusak', 'chip-bad'];
  }
}

$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$filter_kondisi = isset($_GET['kondisi']) ? trim($_GET['kondisi']) : '';
if (!in_array($filter_kondisi, ['baik', 'perawatan', 'rusak'], true)) {
  $filter_kondisi = '';
}

// Filter rentang waktu: dari & sampai (format Y-m-dTH:i, contoh 2026-12-03T08:00)
function parseRentang($v) {
  return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}
$dari = parseRentang(isset($_GET['dari']) ? trim($_GET['dari']) : '');
$sampai = parseRentang(isset($_GET['sampai']) ? trim($_GET['sampai']) : '');
$label_rentang = '';
if ($dari !== '' || $sampai !== '') {
  $label_rentang = ($dari !== '' ? date('d/m/Y H:i', strtotime(str_replace('T', ' ', $dari))) : '...')
    . ' s/d ' . ($sampai !== '' ? date('d/m/Y H:i', strtotime(str_replace('T', ' ', $sampai))) : '...');
}

$where_clauses = [];
$params = [];

if (!empty($search)) {
  $where_clauses[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search OR s.kode_qr ILIKE :search)";
  $params[':search'] = "%$search%";
}

// Filter rentang waktu (berdasarkan tanggal lapor)
if ($dari !== '') {
  $where_clauses[] = "lk.tgl_lapor >= :dari";
  $params[':dari'] = str_replace('T', ' ', $dari) . ':00';
}
if ($sampai !== '') {
  // batas akhir inklusif sampai menit yang dipilih
  $dt = new DateTime(str_replace('T', ' ', $sampai));
  $dt->modify('+1 minute');
  $where_clauses[] = "lk.tgl_lapor < :sampai";
  $params[':sampai'] = $dt->format('Y-m-d H:i:s');
}

// Filter kondisi: rata-rata 4 komponen (sama dengan labelKondisi)
$avg_sql = "((lk.nilai_ban + lk.nilai_rem + lk.nilai_rantai + lk.nilai_rangka_bodi) / 4.0)";
if ($filter_kondisi === 'baik') {
  $where_clauses[] = "$avg_sql >= 4";
} elseif ($filter_kondisi === 'perawatan') {
  $where_clauses[] = "($avg_sql >= 2.5 AND $avg_sql < 4)";
} elseif ($filter_kondisi === 'rusak') {
  $where_clauses[] = "$avg_sql < 2.5";
}

$where_sql = count($where_clauses) > 0 ? "WHERE " . implode(" AND ", $where_clauses) : "";

try {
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
} catch (PDOException $e) {
  die("Error mengambil data laporan: " . $e->getMessage());
}

$label_kondisi = ['' => 'Semua kondisi', 'baik' => 'Baik', 'perawatan' => 'Perlu perawatan', 'rusak' => 'Rusak'];
$bulan_indo = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Laporan kondisi · GOWES</title>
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
      <nav class="menu" aria-label="Menu Admin / RT POLINEMA">
        <a href="dashboard.php">Dashboard</a>
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="sanksi.php">Sanksi</a>
        <a href="laporan.php" class="on">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <main class="main">
      <header class="topbar-a">
        <div>
          <h1>Laporan Kondisi</h1>
          <p>Laporan yang dikirim mahasiswa setelah pengembalian</p>
        </div>
        <span class="pill">Admin - RT POLINEMA</span>
      </header>

      <section class="panel">
        <div class="panel-head-tools">
          <h2>Laporan Terbaru</h2>
          <form method="GET" action="" class="toolbar-group" id="filterForm">
            <input type="hidden" name="kondisi" id="kondisiInput" value="<?= htmlspecialchars($filter_kondisi) ?>">
            <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
            <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

            <div class="dd" id="ddFilter">
              <button type="button" class="tool-btn <?= $filter_kondisi !== '' ? 'active' : '' ?>" title="Filter kondisi: <?= htmlspecialchars($label_kondisi[$filter_kondisi]) ?>" aria-label="Filter kondisi" aria-haspopup="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <line x1="4" y1="21" x2="4" y2="14"></line><line x1="4" y1="10" x2="4" y2="3"></line><line x1="12" y1="21" x2="12" y2="12"></line><line x1="12" y1="8" x2="12" y2="3"></line><line x1="20" y1="21" x2="20" y2="16"></line><line x1="20" y1="12" x2="20" y2="3"></line><line x1="1" y1="14" x2="7" y2="14"></line><line x1="9" y1="8" x2="15" y2="8"></line><line x1="17" y1="16" x2="23" y2="16"></line>
                </svg>
              </button>
              <div class="dd-menu" style="left: 0; right: auto;">
                <div class="dd-title">Kondisi unit</div>
                <?php foreach ($label_kondisi as $val => $teks): ?>
                  <button type="button" data-kondisi="<?= $val ?>" class="<?= $filter_kondisi === $val ? 'sel' : '' ?>"><?= $teks ?></button>
                <?php endforeach; ?>
              </div>
            </div>

            <div class="calendar-btn-wrap <?= ($dari !== '' || $sampai !== '') ? 'has-date' : '' ?>" id="calendarBtn"
              title="<?= ($dari !== '' || $sampai !== '') ? 'Rentang: ' . htmlspecialchars($label_rentang) : 'Filter rentang tanggal & jam' ?>">
              <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                <line x1="16" y1="2" x2="16" y2="6"></line>
                <line x1="8" y1="2" x2="8" y2="6"></line>
                <line x1="3" y1="10" x2="21" y2="10"></line>
              </svg>
              <input type="text" id="waktuPicker" readonly aria-label="Filter rentang tanggal & jam">
            </div>

            <div class="input-wrapper">
              <input type="search" name="search" class="inp-cari" placeholder="Cari NIM / Nama / Unit..." value="<?= htmlspecialchars($search) ?>">
              <button type="submit" class="btn-cari">Cari</button>
            </div>
          </form>
        </div>

        <div class="table-wrap">
          <table class="tbl">
            <thead>
              <tr>
                <th>Tanggal</th>
                <th>Unit</th>
                <th>Nomor Identitas</th>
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
                  [$status_text, $chip_class] = labelKondisi(
                    $row['nilai_ban'], $row['nilai_rem'], $row['nilai_rantai'], $row['nilai_rangka_bodi']
                  );
                  ?>
                  <tr>
                    <td><?= $tgl ?></td>
                    <td><strong><?= htmlspecialchars($row['kode_qr']) ?></strong></td>
                    <td><?= htmlspecialchars($row['no_identitas']) ?></td>
                    <td><span class="chip <?= $chip_class ?>"><?= $status_text ?></span></td>
                    <td><?= !empty($row['keterangan']) ? htmlspecialchars($row['keterangan']) : '-' ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="5" style="text-align:center; color: var(--muted); padding: 30px;">Belum ada laporan kondisi.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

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
      <p>Apakah Anda yakin ingin keluar dari akun ini? Anda harus login kembali untuk mengakses halaman admin.</p>
      <div class="modal-actions">
        <button type="button" class="btn-cancel" onclick="closeLogoutModal()">Batal</button>
        <a href="../auth/login.php?logout=true" class="btn-confirm">Ya, Keluar</a>
      </div>
    </div>
  </div>

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/l10n/id.js"></script>
  <script>
    // ---------- Rentang tanggal & jam (Flatpickr range) ----------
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

    let fpInst, elJamDari, elJamSampai, elRingkasan;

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
      elRingkasan.textContent = a + ' ' + elJamDari.value + '  →  ' + b + ' ' + elJamSampai.value;
    }

    function pilihPreset(p) {
      const s = new Date();
      const e = new Date();
      if (p === 'yesterday') { s.setDate(s.getDate() - 1); e.setDate(e.getDate() - 1); }
      else if (p === '7') { s.setDate(s.getDate() - 6); }
      else if (p === 'month') { s.setDate(1); }
      fpInst.setDate([s, e], true);
      fpInst.jumpToDate(s);
      elJamDari.value = '00:00';
      elJamSampai.value = '23:59';
      ringkasan();
    }

    function terapkanRentang() {
      if (!fpInst.selectedDates.length) fpInst.setDate(new Date(), true);
      const d = fpInst.selectedDates;
      const tglA = fpInst.formatDate(d[0], 'Y-m-d');
      const tglB = fpInst.formatDate(d[d.length - 1], 'Y-m-d');
      const jamA = elJamDari.value || '00:00';
      const jamB = elJamSampai.value || '23:59';

      if (tglA === tglB && jamA > jamB) {
        ringkasan('Jam awal harus lebih kecil dari jam akhir');
        return;
      }
      dariInput.value = tglA + 'T' + jamA;
      sampaiInput.value = tglB + 'T' + jamB;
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
          '<div class="fp-time">' +
          '<label>Dari jam<input type="time" id="fpJamDari"></label>' +
          '<label>Sampai jam<input type="time" id="fpJamSampai"></label>' +
          '</div>' +
          '<div class="fp-summary" id="fpSummary"></div>' +
          '<div class="fp-footer">' +
          '<button type="button" class="fp-btn-clear">Hapus</button>' +
          '<button type="button" class="fp-btn-ok">Terapkan</button>' +
          '</div>';
        instance.calendarContainer.appendChild(panel);

        elJamDari = panel.querySelector('#fpJamDari');
        elJamSampai = panel.querySelector('#fpJamSampai');
        elRingkasan = panel.querySelector('#fpSummary');
        elJamDari.value = awalDari ? awalDari.jam : '00:00';
        elJamSampai.value = awalSampai ? awalSampai.jam : '23:59';

        elJamDari.addEventListener('input', function () { ringkasan(); });
        elJamSampai.addEventListener('input', function () { ringkasan(); });
        panel.querySelectorAll('.fp-presets button').forEach(function (b) {
          b.addEventListener('click', function () { pilihPreset(b.dataset.p); });
        });
        panel.querySelector('.fp-btn-clear').addEventListener('click', hapusRentang);
        panel.querySelector('.fp-btn-ok').addEventListener('click', terapkanRentang);

        ringkasan();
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

    document.querySelectorAll('#ddFilter .dd-menu button').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.getElementById('kondisiInput').value = btn.dataset.kondisi;
        document.getElementById('filterForm').submit();
      });
    });
  </script>
</body>

</html>