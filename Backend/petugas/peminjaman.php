<?php
session_start();
date_default_timezone_set('Asia/Jakarta');

if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], ['admin', 'petugas'], true)) {
  header("Location: ../auth/login.php");
  exit;
}

require_once '../config/koneksi.php';

$is_admin = ($_SESSION['role'] === 'admin');
$id_shelter_petugas = (int) ($_SESSION['id_shelter'] ?? 0);

function notif_redirect(string $pesan, string $tujuan = 'peminjaman.php'): void
{
  echo "<script>alert(" . json_encode($pesan, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) . "); window.location=" . json_encode($tujuan) . ";</script>";
  exit;
}

// Batas kembali = mulai + durasi, paling lambat 15.30 di hari yang sama
function hitungBatas(int $mulai, int $durasi): int
{
  return min($mulai + $durasi * 3600, strtotime(date('Y-m-d', $mulai) . ' 15:30'));
}

if (!$is_admin && $id_shelter_petugas === 0) {
  notif_redirect('Akun petugas Anda belum ditugaskan ke shelter manapun.', '../auth/login.php?logout=true');
}

// ==========================================
// KONFIRMASI PINJAM (Menunggu -> Dipinjam)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['konfirmasi_pinjam'])) {
  if ($is_admin) {
    notif_redirect('Hanya petugas yang dapat mengonfirmasi peminjaman.');
  }

  $id_peminjaman = (int) $_POST['konfirmasi_pinjam'];

  try {
    $cek = $pdo->prepare("SELECT s.id_shelter, s.id_sepeda, p.durasi_pinjam, p.status_peminjaman
                          FROM peminjaman p
                          JOIN sepeda s ON p.id_sepeda = s.id_sepeda
                          WHERE p.id_peminjaman = :id");
    $cek->execute(['id' => $id_peminjaman]);
    $d = $cek->fetch();

    if (!$d || (int) $d['id_shelter'] !== $id_shelter_petugas) {
      notif_redirect('Akses Ditolak.');
    }
    if ($d['status_peminjaman'] !== 'Menunggu') {
      notif_redirect('Peminjaman ini sudah diproses.');
    }

    $mulai = time();
    if ($mulai >= strtotime('15:30')) {
      notif_redirect('Sudah lewat pukul 15.30, peminjaman tidak bisa dikonfirmasi.');
    }
    $batas = hitungBatas($mulai, (int) $d['durasi_pinjam']);

    $pdo->beginTransaction();

    $stmt = $pdo->prepare("UPDATE peminjaman
                           SET status_peminjaman = 'Dipinjam', waktu_mulai = :mulai, batas_kembali = :batas
                           WHERE id_peminjaman = :id AND status_peminjaman = 'Menunggu'");
    $stmt->execute([
      'mulai' => date('Y-m-d H:i:s', $mulai),
      'batas' => date('Y-m-d H:i:s', $batas),
      'id'    => $id_peminjaman,
    ]);

    if ($stmt->rowCount() === 0) {
      $pdo->rollBack();
      notif_redirect('Peminjaman ini sudah diproses.');
    }

    $pdo->prepare("UPDATE sepeda SET status_ketersediaan = 'Dipinjam' WHERE id_sepeda = :s")
      ->execute(['s' => $d['id_sepeda']]);

    $pdo->commit();

    notif_redirect('Peminjaman berhasil dikonfirmasi! Data dipindahkan ke menu Pengembalian.', 'pengembalian.php');
  } catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Konfirmasi pinjam gagal: ' . $e->getMessage());
    notif_redirect('Gagal memproses peminjaman. Silakan coba lagi.');
  }
}

// ==========================================
// FILTER + AMBIL DATA PEMINJAMAN
// ==========================================
function parseRentang(string $v): string
{
  return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}

$search      = trim($_GET['search'] ?? $_GET['cari'] ?? '');
$filter_unit = trim($_GET['unit'] ?? '');
$dari        = parseRentang(trim($_GET['dari'] ?? ''));
$sampai      = parseRentang(trim($_GET['sampai'] ?? ''));

$where  = ["p.waktu_kembali IS NULL", "p.status_peminjaman = 'Menunggu'"];
$params = [];

if (!$is_admin) {
  $where[] = "s.id_shelter = :id_shelter";
  $params['id_shelter'] = $id_shelter_petugas;
}
if ($search !== '') {
  $where[] = "(pm.no_identitas ILIKE :search OR pm.nama ILIKE :search OR s.kode_qr ILIKE :search)";
  $params['search'] = "%$search%";
}
if ($filter_unit !== '') {
  $where[] = "s.kode_qr = :unit";
  $params['unit'] = $filter_unit;
}
if ($dari !== '') {
  $where[] = "p.waktu_mulai >= :dari";
  $params['dari'] = str_replace('T', ' ', $dari) . ':00';
}
if ($sampai !== '') {
  $where[] = "p.waktu_mulai < :sampai";
  $params['sampai'] = (new DateTime($sampai))->modify('+1 minute')->format('Y-m-d H:i:s');
}

$stmt = $pdo->prepare("SELECT p.id_peminjaman, p.waktu_mulai, p.batas_kembali, p.durasi_pinjam,
                              pm.no_identitas, pm.nama, pm.no_telp, pm.jurusan, s.kode_qr, sh.nama_shelter
                       FROM peminjaman p
                       JOIN peminjam pm ON p.id_peminjam = pm.id_peminjam
                       JOIN sepeda s ON p.id_sepeda = s.id_sepeda
                       JOIN shelter sh ON s.id_shelter = sh.id_shelter
                       WHERE " . implode(' AND ', $where) . "
                       ORDER BY p.waktu_mulai DESC");
$stmt->execute($params);
$peminjaman_menunggu = $stmt->fetchAll();

// Daftar unit untuk filter
if ($is_admin) {
  $stmt_u = $pdo->query("SELECT kode_qr FROM sepeda ORDER BY kode_qr");
} else {
  $stmt_u = $pdo->prepare("SELECT kode_qr FROM sepeda WHERE id_shelter = :sh ORDER BY kode_qr");
  $stmt_u->execute(['sh' => $id_shelter_petugas]);
}
$daftar_unit = $stmt_u->fetchAll(PDO::FETCH_COLUMN);
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Peminjaman · GOWES</title>
  <link rel="icon" href="../img/logo.png">
  <link rel="stylesheet" href="../assets/css/fonts.css">
  <link rel="stylesheet" href="../assets/css/tokens.css">
  <link rel="stylesheet" href="../assets/css/base.css">
  <link rel="stylesheet" href="../assets/css/components.css">
  <link rel="stylesheet" href="../assets/css/panel.css">
  <link rel="stylesheet" href="../assets/css/loader.css">
  <link rel="stylesheet" href="../assets/css/custom.css">
  <style>
    /* Tombol aksi menyamping */
    #tblMenunggu td .actions { display: flex !important; flex-direction: row !important; flex-wrap: nowrap !important; align-items: center; gap: 8px; }
    #tblMenunggu td .actions form { display: inline-flex; margin: 0; }
    #tblMenunggu td .actions .btn-action { width: auto !important; flex: 0 0 auto; margin: 0; white-space: nowrap; }
  </style>
</head>

<body class="admin" data-peran="petugas">
  <div class="admin-shell">

    <!-- SIDEBAR -->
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
        <a href="unit.php">Unit Go-bike</a>
        <a href="peminjaman.php" class="on">Peminjaman</a>
        <a href="pengembalian.php">Pengembalian</a>
        <a href="laporan.php">Laporan Kondisi</a>
        <a href="riwayat.php">Riwayat Peminjaman</a>
      </nav>
      <a class="menu-logout" href="javascript:void(0);" onclick="openLogoutModal()">Keluar</a>
    </aside>

    <!-- KONTEN UTAMA -->
    <main class="main">
      <header class="topbar-a">
        <div>
          <h1 class="page-title">Peminjaman</h1>
          <p class="page-sub">Verifikasi bukti digital dan konfirmasi peminjaman</p>
        </div>
        <span class="pill"><?= $is_admin ? 'Admin' : 'Petugas - Satpam' ?></span>
      </header>

      <!-- PENCARIAN & FILTER -->
      <section class="panel panel-verifikasi">
        <div class="panel-head">
          <h2>Verifikasi Bukti</h2>
          <div class="tools">
            <form method="GET" action="" id="filterForm" style="display: contents;">
              <input type="hidden" name="unit" id="unitInput" value="<?= htmlspecialchars($filter_unit) ?>">
              <input type="hidden" name="dari" id="dariInput" value="<?= htmlspecialchars($dari) ?>">
              <input type="hidden" name="sampai" id="sampaiInput" value="<?= htmlspecialchars($sampai) ?>">

              <label class="tool-search-rect">
                <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                  <circle cx="9" cy="9" r="5.5" />
                  <path d="m13.2 13.2 3.6 3.6" />
                </svg>
                <input id="cari" name="search" type="search" placeholder="Cari NIM / Nama" aria-label="Cari NIM atau Nama" value="<?= htmlspecialchars($search) ?>">
              </label>
              <button type="submit" hidden tabindex="-1" aria-hidden="true"></button>

              <div class="fx-wrap" id="fxWrap">
                <button type="button" class="btn-sm solid filter-btn rect" id="fxBtn" aria-expanded="false" aria-controls="fxPanel">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round">
                    <path d="M4 6h16M7 12h10M10 18h4" />
                  </svg>
                  Filter <span class="fp-badge" id="fxBadge" hidden>0</span>
                </button>

                <div class="fx-backdrop" id="fxBackdrop" hidden></div>

                <div class="fx-panel" id="fxPanel" role="dialog" aria-label="Filter peminjaman" hidden>
                  <div class="fx-head">
                    <strong>Filter</strong>
                    <button type="button" class="fx-x" id="fxClose" aria-label="Tutup">&times;</button>
                  </div>

                  <div class="fx-body">
                    <section class="fx-sec">
                      <h3>Tanggal pesan</h3>
                      <div class="fx-chips" id="fxPreset">
                        <button type="button" class="fx-chip" data-preset="">Semua</button>
                        <button type="button" class="fx-chip" data-preset="hari-ini">Hari ini</button>
                        <button type="button" class="fx-chip" data-preset="kemarin">Kemarin</button>
                        <button type="button" class="fx-chip" data-preset="7">7 hari</button>
                        <button type="button" class="fx-chip" data-preset="30">30 hari</button>
                        <button type="button" class="fx-chip" data-preset="bulan-ini">Bulan ini</button>
                      </div>
                      <div class="fx-dates">
                        <label>Dari <input type="date" id="fxDari"></label>
                        <span class="fx-dash">–</span>
                        <label>Sampai <input type="date" id="fxSampai"></label>
                      </div>

                      <h3 class="fx-sub">Jam</h3>
                      <div class="fx-chips" id="fxJamPreset">
                        <button type="button" class="fx-chip" data-jam="00:00-23:59">Seharian</button>
                        <button type="button" class="fx-chip" data-jam="06:00-11:59">Pagi</button>
                        <button type="button" class="fx-chip" data-jam="12:00-14:59">Siang</button>
                        <button type="button" class="fx-chip" data-jam="15:00-17:59">Sore</button>
                        <button type="button" class="fx-chip" data-jam="18:00-23:59">Malam</button>
                      </div>
                      <div class="fx-dates">
                        <label>Dari jam <input type="time" id="fxJamDari" value="00:00" disabled></label>
                        <span class="fx-dash">–</span>
                        <label>Sampai jam <input type="time" id="fxJamSampai" value="23:59" disabled></label>
                      </div>
                    </section>

                    <section class="fx-sec fx-two">
                      <label>Unit
                        <select id="fxUnit">
                          <option value="">Semua unit</option>
                          <?php foreach ($daftar_unit as $u): ?>
                            <option value="<?= htmlspecialchars($u) ?>"><?= htmlspecialchars($u) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </label>
                    </section>
                  </div>

                  <div class="fx-foot">
                    <span class="fx-info" id="fxInfo">Belum ada filter</span>
                    <button type="button" class="fx-btn ghost" id="fxReset">Atur ulang</button>
                    <button type="button" class="fx-btn" id="fxApply">Terapkan</button>
                  </div>
                </div>
              </div>
            </form>
          </div>
        </div>
        <div class="fx-aktif" id="fxAktif" hidden></div>
      </section>

      <!-- MENUNGGU KONFIRMASI -->
      <section class="panel">
        <div class="panel-head">
          <h2>Menunggu Konfirmasi</h2>
        </div>
        <div class="table-wrap clean-wrap">
          <table class="tbl tbl-clean" id="tblMenunggu">
            <thead>
              <tr>
                <th>Nama</th>
                <th>Unit</th>
                <th>Waktu Peminjaman</th>
                <th>Status</th>
                <th>Aksi</th>
                <th>Info</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($peminjaman_menunggu as $row): ?>
                <?php
                $mulai = strtotime($row['waktu_mulai']);
                // batas_kembali masih kosong sebelum di-ACC, jadi dihitung sebagai perkiraan
                $batas = !empty($row['batas_kembali'])
                  ? strtotime($row['batas_kembali'])
                  : hitungBatas($mulai, (int) $row['durasi_pinjam']);
                $detail = [
                  'Nim'     => $row['no_identitas'],
                  'Nama'    => $row['nama'],
                  'Telp'    => $row['no_telp'] ?: '-',
                  'Jurusan' => $row['jurusan'] ?: '-',
                  'Unit'    => $row['kode_qr'],
                  'Shelter' => $row['nama_shelter'] ?: '-',
                  'Mulai'   => date('d/m/Y H.i', $mulai),
                  'Batas'   => date('d/m/Y H.i', $batas),
                  'Durasi'  => (int) $row['durasi_pinjam'] . ' jam',
                  'Status'  => 'Menunggu Pinjam',
                ];
                ?>
                <tr>
                  <td><?= htmlspecialchars($row['nama']) ?></td>
                  <td class="unit-bold"><?= htmlspecialchars($row['kode_qr']) ?></td>
                  <td><?= date('H.i', $mulai) ?></td>
                  <td><span class="status-pill menunggu">Menunggu Pinjam</span></td>
                  <td>
                    <div class="actions">
                      <button type="button" class="btn-action btn-ktm" onclick="terimaKTM(this)" <?= $is_admin ? 'disabled' : '' ?>>KTM Diterima</button>
                      <form method="POST" action="" onsubmit="return confirm('Serahkan sepeda?')">
                        <input type="hidden" name="konfirmasi_pinjam" value="<?= (int) $row['id_peminjaman'] ?>">
                        <button type="submit" class="btn-action btn-konfirmasi" disabled>Konfirmasi Pinjam</button>
                      </form>
                    </div>
                  </td>
                  <td>
                    <button type="button" class="btn-detail-soft" data-detail="<?= htmlspecialchars(json_encode($detail, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" onclick="bukaDetail(this)">Detail</button>
                  </td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$peminjaman_menunggu): ?>
                <tr>
                  <td colspan="6">Tidak ada peminjaman yang menunggu konfirmasi.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </div>

  <!-- MODAL DETAIL -->
  <div class="dm-overlay" id="detailModal" aria-hidden="true">
    <div class="dm-card" role="dialog" aria-modal="true" aria-labelledby="dmTitle">
      <div class="dm-head">
        <h3 id="dmTitle">Detail Peminjaman</h3>
      </div>
      <div class="dm-list">
        <?php foreach (['Nim' => 'No. Identitas', 'Nama' => 'Nama', 'Telp' => 'No. Telp', 'Jurusan' => 'Jurusan', 'Unit' => 'Unit', 'Shelter' => 'Shelter', 'Mulai' => 'Waktu Pesan', 'Batas' => 'Batas Kembali', 'Durasi' => 'Durasi', 'Status' => 'Status'] as $key => $label): ?>
          <div class="dm-row"><span><?= $label ?></span><span id="dm<?= $key ?>"></span></div>
        <?php endforeach; ?>
      </div>
      <div class="dm-foot">
        <button type="button" onclick="tutupDetail()">Keluar</button>
      </div>
    </div>
  </div>

  <!-- MODAL LOGOUT -->
  <div class="modal-overlay" id="logoutModal">
    <div class="modal-content">
      <div class="modal-icon">
        <svg fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9" />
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

  <script src="../assets/js/common.js"></script>
  <script src="../assets/js/logout-modal.js"></script>
  <script>
    // ---------- KTM diterima ----------
    function terimaKTM(btn) {
      btn.classList.add('success');
      btn.innerHTML = 'KTM Diterima ✓';
      btn.disabled = true;
      const submit = btn.closest('.actions').querySelector('.btn-konfirmasi');
      if (submit) submit.disabled = false;
    }

    // ---------- Modal detail ----------
    const detailModal = document.getElementById('detailModal');
    function bukaDetail(btn) {
      const d = JSON.parse(btn.dataset.detail);
      Object.keys(d).forEach(k => document.getElementById('dm' + k).textContent = d[k]);
      detailModal.classList.add('show');
      detailModal.setAttribute('aria-hidden', 'false');
    }
    function tutupDetail() {
      detailModal.classList.remove('show');
      detailModal.setAttribute('aria-hidden', 'true');
    }
    detailModal.addEventListener('click', e => { if (e.target === detailModal) tutupDetail(); });

    // ---------- Panel filter ----------
    (function () {
      const $ = id => document.getElementById(id);
      const wrap = $('fxWrap'), btn = $('fxBtn'), panel = $('fxPanel'), back = $('fxBackdrop');
      const badge = $('fxBadge'), info = $('fxInfo'), boxAktif = $('fxAktif');
      const inDari = $('fxDari'), inSampai = $('fxSampai');
      const inJamDari = $('fxJamDari'), inJamSampai = $('fxJamSampai');
      const selUnit = $('fxUnit'), boxPreset = $('fxPreset'), boxJam = $('fxJamPreset');
      const H = { unit: $('unitInput'), dari: $('dariInput'), sampai: $('sampaiInput') };
      const JAM_AWAL = '00:00', JAM_AKHIR = '23:59';
      let draft = {};

      const pad = n => String(n).padStart(2, '0');
      const iso = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
      const tgl = v => v ? v.split('T')[0] : '';
      const jam = (v, def) => v.split('T')[1] || def;
      const titik = j => j.replace(':', '.');

      function rentang(p) {
        const t = new Date(), a = new Date();
        if (p === 'hari-ini') return { dari: iso(t), sampai: iso(t) };
        if (p === 'kemarin') { a.setDate(t.getDate() - 1); return { dari: iso(a), sampai: iso(a) }; }
        if (p === '7' || p === '30') { a.setDate(t.getDate() - (p - 1)); return { dari: iso(a), sampai: iso(t) }; }
        if (p === 'bulan-ini') return { dari: iso(new Date(t.getFullYear(), t.getMonth(), 1)), sampai: iso(t) };
        return { dari: '', sampai: '' };
      }
      function cantik(s) {
        const [y, m, d] = s.split('-').map(Number);
        return new Date(y, m - 1, d).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
      }
      function teksTanggal(n) {
        const a = n.dari ? cantik(n.dari) + (n.dariJam !== JAM_AWAL ? ' ' + titik(n.dariJam) : '') : '';
        const b = n.sampai ? cantik(n.sampai) + (n.sampaiJam !== JAM_AKHIR ? ' ' + titik(n.sampaiJam) : '') : '';
        if (a && b) {
          if (n.dari !== n.sampai) return a + ' – ' + b;
          return (n.dariJam !== JAM_AWAL || n.sampaiJam !== JAM_AKHIR)
            ? cantik(n.dari) + ', ' + titik(n.dariJam) + '–' + titik(n.sampaiJam)
            : cantik(n.dari);
        }
        if (a) return 'Mulai ' + a;
        return b ? 'Sampai ' + b : '';
      }
      const terapan = () => ({
        unit: H.unit.value,
        dari: tgl(H.dari.value), sampai: tgl(H.sampai.value),
        dariJam: jam(H.dari.value, JAM_AWAL), sampaiJam: jam(H.sampai.value, JAM_AKHIR)
      });
      const jumlah = d => (d.unit ? 1 : 0) + ((d.dari || d.sampai) ? 1 : 0);
      function pesan(teks, err) {
        info.textContent = teks;
        info.classList.toggle('err', !!err);
      }

      function gambar() {
        boxPreset.querySelectorAll('.fx-chip').forEach(c => {
          const r = rentang(c.dataset.preset);
          c.classList.toggle('on', r.dari === draft.dari && r.sampai === draft.sampai);
        });
        inDari.value = draft.dari; inDari.max = draft.sampai || '';
        inSampai.value = draft.sampai; inSampai.min = draft.dari || '';
        inJamDari.disabled = !draft.dari; inJamDari.value = draft.dariJam;
        inJamSampai.disabled = !draft.sampai; inJamSampai.value = draft.sampaiJam;
        boxJam.querySelectorAll('.fx-chip').forEach(c => {
          c.classList.toggle('on', c.dataset.jam === draft.dariJam + '-' + draft.sampaiJam);
        });
        selUnit.value = draft.unit;
        const n = jumlah(draft);
        pesan(n ? n + ' filter dipilih' : 'Belum ada filter');
      }

      function buka(b) {
        panel.hidden = !b;
        back.hidden = !b;
        btn.setAttribute('aria-expanded', String(b));
        if (b) { draft = terapan(); gambar(); }
      }

      function kirim(n) {
        const dJam = n.dariJam || JAM_AWAL, sJam = n.sampaiJam || JAM_AKHIR;
        if (n.dari && n.dari === n.sampai && dJam > sJam) {
          pesan('Jam awal harus lebih kecil dari jam akhir', true);
          return;
        }
        H.unit.value = n.unit || '';
        H.dari.value = n.dari ? n.dari + 'T' + dJam : '';
        H.sampai.value = n.sampai ? n.sampai + 'T' + sJam : '';
        $('filterForm').submit();
      }

      function renderAktif() {
        const now = terapan(), n = jumlah(now);
        btn.classList.toggle('active', n > 0);
        badge.textContent = n;
        badge.hidden = n === 0;

        const items = [];
        if (now.dari || now.sampai) items.push({ t: 'Tanggal: ' + teksTanggal(now), hapus: ['dari', 'sampai', 'dariJam', 'sampaiJam'] });
        if (now.unit) items.push({ t: 'Unit: ' + now.unit, hapus: ['unit'] });

        boxAktif.innerHTML = '';
        boxAktif.hidden = items.length === 0;
        items.forEach(it => {
          const el = document.createElement('span');
          el.className = 'fx-tag';
          el.textContent = it.t;
          const x = document.createElement('button');
          x.type = 'button';
          x.setAttribute('aria-label', 'Hapus filter ' + it.t);
          x.textContent = '×';
          x.onclick = () => {
            const d = terapan();
            it.hapus.forEach(k => d[k] = '');
            kirim(d);
          };
          el.appendChild(x);
          boxAktif.appendChild(el);
        });
        if (items.length > 1) {
          const all = document.createElement('button');
          all.type = 'button';
          all.className = 'fx-clear';
          all.textContent = 'Hapus semua';
          all.onclick = () => kirim({});
          boxAktif.appendChild(all);
        }
      }

      document.addEventListener('click', e => {
        const t = e.target;
        if (t.closest('#fxBtn')) { e.preventDefault(); buka(panel.hidden); return; }
        if (t.closest('#fxClose, #fxBackdrop')) { buka(false); return; }
        if (!panel.hidden && !wrap.contains(t)) buka(false);
      }, true);
      document.addEventListener('keydown', e => {
        if (e.key === 'Escape') { buka(false); tutupDetail(); }
      });

      boxPreset.addEventListener('click', e => {
        const c = e.target.closest('.fx-chip');
        if (!c) return;
        const r = rentang(c.dataset.preset);
        draft.dari = r.dari; draft.sampai = r.sampai;
        if (!r.dari) { draft.dariJam = JAM_AWAL; draft.sampaiJam = JAM_AKHIR; }
        gambar();
      });
      boxJam.addEventListener('click', e => {
        const c = e.target.closest('.fx-chip');
        if (!c) return;
        if (!draft.dari && !draft.sampai) Object.assign(draft, rentang('hari-ini'));
        [draft.dariJam, draft.sampaiJam] = c.dataset.jam.split('-');
        gambar();
      });
      inDari.onchange = () => {
        draft.dari = inDari.value;
        if (draft.dari && draft.sampai && draft.dari > draft.sampai) draft.sampai = draft.dari;
        gambar();
      };
      inSampai.onchange = () => {
        draft.sampai = inSampai.value;
        if (draft.dari && draft.sampai && draft.sampai < draft.dari) draft.dari = draft.sampai;
        gambar();
      };
      inJamDari.onchange = () => { draft.dariJam = inJamDari.value || JAM_AWAL; gambar(); };
      inJamSampai.onchange = () => { draft.sampaiJam = inJamSampai.value || JAM_AKHIR; gambar(); };
      selUnit.onchange = () => { draft.unit = selUnit.value; gambar(); };
      $('fxApply').onclick = () => kirim(draft);
      $('fxReset').onclick = () => kirim({});

      draft = terapan();
      gambar();
      renderAktif();
    })();

    // ---------- Auto-refresh tiap 15 detik ----------
    // Ditahan kalau modal/filter terbuka, input difokus, atau KTM sudah ditandai
    setInterval(() => {
      const sibuk = document.querySelector('.dm-overlay.show, .modal-overlay.active, .fx-panel:not([hidden]), .btn-ktm.success')
        || (document.activeElement && document.activeElement.tagName === 'INPUT');
      if (!sibuk) location.reload();
    }, 15000);
  </script>
</body>

</html>