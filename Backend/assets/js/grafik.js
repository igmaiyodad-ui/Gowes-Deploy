/* GRAFIK dashboard. Data dari window.GRAFIK_DATA (diisi PHP lewat json_encode):
   { default:'bulan', minggu:{...}, bulan:{...}, tahun:{...} }
   Tiap periode: labels, satuan, rentang, total[], shelter[{label,data[]}],
                 pie{tepat,terlambat}, sering{label[],nilai[]} */
(function () {
  if (typeof Chart === 'undefined' || !window.GRAFIK_DATA) return;
  var RAW = window.GRAFIK_DATA;

  var C = { p: '#3a32a5', pd: '#241f78', pl: '#b9b6ea', grid: '#ececf5', ink: '#1a1a2e', muted: '#7a7a90', bad: '#b9b6ea' };
  var SH = ['#3a32a5', '#8f8ad8', '#241f78', '#c9c7f2', '#d64545', '#8a6a00'];
  Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
  Chart.defaults.font.size = 11;
  Chart.defaults.color = C.muted;
  Chart.defaults.maintainAspectRatio = false;
  Chart.defaults.responsive = true;
  Chart.defaults.animation.duration = 450;

  function $(id) { return document.getElementById(id); }
  function num(n) { return Number(n).toLocaleString('id-ID'); }
  function sum(a) { return a.reduce(function (x, y) { return x + y; }, 0); }

  var grid = { color: C.grid };
  var legend = { position: 'bottom', labels: { usePointStyle: true, pointStyle: 'circle', boxWidth: 8, boxHeight: 8, padding: 14 } };
  var tooltip = { backgroundColor: C.pd, padding: 10, cornerRadius: 8, boxPadding: 4, titleFont: { weight: '700' } };

  /* Teks "Belum ada data" bila semua nilai 0 */
  var kosong = { id: 'kosong', afterDraw: function (ch) {
    var ada = ch.data.datasets.some(function (d) { return sum(d.data) > 0; });
    if (ada) return;
    var a = ch.chartArea, x = ch.ctx;
    x.save(); x.fillStyle = C.muted; x.font = '12px ' + Chart.defaults.font.family;
    x.textAlign = 'center'; x.textBaseline = 'middle';
    x.fillText('Belum ada data pada periode ini', (a.left + a.right) / 2, (a.top + a.bottom) / 2);
    x.restore();
  } };

  /* Pie 3D: elips miring, sisi tebal bergradasi (seperti tabung), label di luar dengan garis penunjuk */
  var TILT = 0.62, LABEL_W = 96;
  function shade(hex, f) {
    var n = parseInt(hex.slice(1), 16);
    function c(v) { return Math.max(0, Math.min(255, Math.round(v * f))); }
    return 'rgb(' + c(n >> 16) + ',' + c((n >> 8) & 255) + ',' + c(n & 255) + ')';
  }
  // Geometri: Z = pembesaran agar elips pas di kartu (menyisakan ruang label kiri-kanan), depth = tebal sisi
  function geo3d(ch) {
    var a = ch.getDatasetMeta(0).data[0], ca = ch.chartArea;
    if (!a || !ca || !a.outerRadius) return null;
    var R = a.outerRadius, w = ca.right - ca.left, h = ca.bottom - ca.top;
    var depth = Math.max(14, Math.min(36, h * 0.15));
    var zw = Math.max(w * 0.42, w - 2 * LABEL_W) / (2 * R);
    var zh = (h - depth - 20) / (2 * R * TILT);
    return { cx: a.x, cy: a.y, R: R, depth: depth, Z: Math.max(Math.min(zw, zh), 0.4), off: -depth / 2 };
  }
  Chart.Tooltip.positioners.pie3d = function (items) {
    if (!items.length) return false;
    var g = geo3d(this.chart), p = items[0].element.tooltipPosition();
    return g ? { x: g.cx + g.Z * (p.x - g.cx), y: g.cy + g.off + g.Z * TILT * (p.y - g.cy) } : false;
  };
  var pie3d = {
    id: 'pie3d',
    beforeEvent: function (ch, args) {          // koreksi posisi kursor agar hover pas
      var g = geo3d(ch), e = args.event;
      if (!g || !e || e.x == null || e.y == null) return;
      e.x = g.cx + (e.x - g.cx) / g.Z;
      e.y = g.cy + (e.y - g.cy - g.off) / (g.Z * TILT);
    },
    beforeDatasetsDraw: function (ch) {         // sisi tebal bergradasi di bawah permukaan
      var g = geo3d(ch); ch.$p3 = !!g; if (!g) return;
      var x = ch.ctx, arcs = ch.getDatasetMeta(0).data, cols = ch.data.datasets[0].backgroundColor;
      var tebal = Math.round(g.depth);
      x.save();
      x.translate(g.cx, g.cy + g.off); x.scale(g.Z, g.Z * TILT); x.translate(-g.cx, -g.cy);
      var fills = cols.map(function (c) {       // gelap di kiri, terang di kanan
        var gr = x.createLinearGradient(g.cx - g.R, 0, g.cx + g.R, 0);
        gr.addColorStop(0, shade(c, .3)); gr.addColorStop(.45, shade(c, .62));
        gr.addColorStop(.82, shade(c, 1.18)); gr.addColorStop(1, shade(c, .8));
        return gr;
      });
      for (var k = tebal; k >= 1; k--) {
        var dy = k / (g.Z * TILT);
        if (k === tebal) { x.shadowColor = 'rgba(36,31,120,.3)'; x.shadowBlur = 16; x.shadowOffsetY = 8; }
        arcs.forEach(function (el, i) {
          if (!el.circumference) return;
          x.beginPath(); x.moveTo(el.x, el.y + dy);
          x.arc(el.x, el.y + dy, el.outerRadius, el.startAngle, el.endAngle);
          x.closePath(); x.fillStyle = fills[i]; x.fill();
        });
        if (k === tebal) x.shadowColor = 'transparent';
      }
    },
    afterDatasetsDraw: function (ch) {          // kembalikan transformasi, lalu gambar label di luar pie
      if (!ch.$p3) return;
      var x = ch.ctx, g = geo3d(ch), arcs = ch.getDatasetMeta(0).data, ds = ch.data.datasets[0], vals = ds.data, tot = sum(vals);
      x.restore();
      if (!tot) return;
      var fam = Chart.defaults.font.family;
      arcs.forEach(function (el, i) {
        if (!(vals[i] > 0)) return;
        var col = ds.backgroundColor[i];
        var mid = (el.startAngle + el.endAngle) / 2, cs = Math.cos(mid), sn = Math.sin(mid);
        var px = g.cx + g.Z * cs * el.outerRadius;
        var py = g.cy + g.off + g.Z * TILT * sn * el.outerRadius + (sn > 0 ? g.depth * 0.5 : 0);
        var dx = cs >= 0 ? 1 : -1, dy = sn >= 0 ? 1 : -1;
        var qx = px + dx * 16, qy = py + dy * 14, ex = qx + dx * 74;
        x.save();
        x.strokeStyle = col; x.fillStyle = col; x.lineWidth = 1.5; x.lineJoin = 'round';
        x.beginPath(); x.moveTo(px, py); x.lineTo(qx, qy); x.lineTo(ex, qy); x.stroke();
        x.beginPath(); x.arc(px, py, 2.5, 0, Math.PI * 2); x.fill();
        x.textAlign = dx > 0 ? 'right' : 'left';
        x.textBaseline = 'bottom'; x.font = '800 15px ' + fam;
        x.fillText(num(vals[i]), ex, qy - 4);
        x.textBaseline = 'top'; x.font = '600 12px ' + fam;
        x.fillText((vals[i] / tot * 100).toFixed(2).replace('.', ',') + '%', ex, qy + 4);
        x.restore();
      });
    }
  };

  /* Angka di ujung bar horizontal */
  var nilaiBar = { id: 'nilaiBar', afterDatasetsDraw: function (ch) {
    var x = ch.ctx, meta = ch.getDatasetMeta(0);
    x.save(); x.fillStyle = C.ink; x.font = '700 11px ' + Chart.defaults.font.family;
    x.textAlign = 'left'; x.textBaseline = 'middle';
    meta.data.forEach(function (b, i) { x.fillText(num(ch.data.datasets[0].data[i]), b.x + 6, b.y); });
    x.restore();
  } };

  var charts = {};

  /* 1. Jumlah peminjaman (garis + area, dengan garis rata-rata) */
  if ($('chartJumlah')) {
    charts.jumlah = new Chart($('chartJumlah'), {
      type: 'line',
      data: { labels: [], datasets: [
        { label: 'Peminjaman', data: [], borderColor: C.p, borderWidth: 2.5, cubicInterpolationMode: 'monotone', tension: 0, fill: true,
          pointRadius: function (c) { return c.raw > 0 ? 4 : (c.chart.data.labels.length <= 14 ? 2.5 : 0); }, pointHoverRadius: 6, pointBackgroundColor: '#fff', pointBorderColor: C.p, pointBorderWidth: 2,
          backgroundColor: function (c) {
            var a = c.chart.chartArea; if (!a) return 'rgba(58,50,165,.15)';
            var g = c.chart.ctx.createLinearGradient(0, a.top, 0, a.bottom);
            g.addColorStop(0, 'rgba(58,50,165,.28)'); g.addColorStop(1, 'rgba(58,50,165,0)'); return g;
          } },
        { label: 'Rata-rata', data: [], borderColor: C.pl, borderWidth: 1.5, borderDash: [6, 5], pointRadius: 0, pointHoverRadius: 0, fill: false }
      ] },
      options: {
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: legend, tooltip: tooltip },
        scales: { x: { grid: { display: false }, ticks: { maxTicksLimit: 10, maxRotation: 0 } },
                  y: { beginAtZero: true, suggestedMax: 3, grid: grid, border: { display: false }, ticks: { precision: 0 } } }
      },
      plugins: [kosong]
    });
  }

  /* 2. Tepat waktu vs terlambat (pie 3D) */
  if ($('chartPie')) {
    charts.pie = new Chart($('chartPie'), {
      type: 'pie',
      data: { labels: ['Tepat Waktu', 'Terlambat'], datasets: [{ data: [0, 0], backgroundColor: [C.p, C.bad], hoverBackgroundColor: ['#4a41c4', '#cdcaf3'], borderWidth: 0, hoverOffset: 0 }] },
      options: {
        layout: { padding: { top: 34, bottom: 6 } },
        plugins: { legend: legend, tooltip: Object.assign({}, tooltip, { position: 'pie3d', callbacks: { label: function (c) {
          var t = sum(c.dataset.data), p = t ? (c.parsed / t * 100).toFixed(1) : '0.0';
          return ' ' + c.label + ': ' + num(c.parsed) + ' (' + p + '%)'; } } }) }
      },
      plugins: [kosong, pie3d]
    });
  }

  /* 3. Peminjaman per shelter (bar bertumpuk) */
  if ($('chartShelter')) {
    charts.shelter = new Chart($('chartShelter'), {
      type: 'bar',
      data: { labels: [], datasets: [] },
      options: {
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: legend, tooltip: tooltip },
        scales: { x: { stacked: true, grid: { display: false }, ticks: { maxTicksLimit: 10, maxRotation: 0 } },
                  y: { stacked: true, beginAtZero: true, grid: grid, border: { display: false }, ticks: { precision: 0 } } }
      },
      plugins: [kosong]
    });
  }

  /* 4. Unit paling sering dipinjam (bar horizontal) */
  if ($('chartSering')) {
    charts.sering = new Chart($('chartSering'), {
      type: 'bar',
      data: { labels: [], datasets: [{ label: 'Kali dipinjam', data: [], backgroundColor: C.p, hoverBackgroundColor: C.pd, borderRadius: 6, maxBarThickness: 18 }] },
      options: {
        indexAxis: 'y',
        layout: { padding: { right: 28 } },
        plugins: { legend: { display: false }, tooltip: tooltip },
        scales: { x: { beginAtZero: true, grid: grid, border: { display: false }, ticks: { precision: 0, display: false } },
                  y: { grid: { display: false }, ticks: { autoSkip: false } } }
      },
      plugins: [kosong, nilaiBar]
    });
  }

  /* Ganti periode */
  function setPeriode(key) {
    var d = RAW[key]; if (!d) return;
    var total = sum(d.total), n = d.labels.length;
    var rata = n ? total / n : 0;
    var maks = Math.max.apply(null, d.total.concat([0]));
    var iMaks = d.total.indexOf(maks);
    var pt = d.pie.tepat + d.pie.terlambat;
    var persen = pt ? (d.pie.tepat / pt * 100) : 0;
    var per = d.satuan; // 'hari' atau 'bulan'

    // Ringkasan
    if ($('kpiTotal')) { $('kpiTotal').textContent = num(total); $('kpiTotalS').textContent = d.rentang; }
    if ($('kpiRata')) { $('kpiRata').textContent = rata.toLocaleString('id-ID', { maximumFractionDigits: 1 }); $('kpiRataS').textContent = 'peminjaman per ' + per; }
    if ($('kpiTepat')) { $('kpiTepat').textContent = pt ? persen.toFixed(1).replace('.', ',') + '%' : '-'; $('kpiTepatS').textContent = num(pt) + ' peminjaman selesai'; }
    if ($('kpiPuncak')) { $('kpiPuncak').textContent = maks > 0 ? num(maks) : '-'; $('kpiPuncakS').textContent = maks > 0 ? 'pada ' + d.labels[iMaks] : 'belum ada data'; }

    // Teks keterangan
    if ($('subJumlah')) $('subJumlah').textContent = 'Jumlah peminjaman per ' + per + ' selama ' + d.rentang + '.';
    if ($('subPie')) $('subPie').textContent = 'Dari ' + num(pt) + ' peminjaman selesai dalam ' + d.rentang + '.';
    if ($('subShelter')) $('subShelter').textContent = 'Total peminjaman tiap shelter per ' + per + ' (' + d.rentang + ').';
    if ($('subSering')) $('subSering').textContent = 'Jumlah peminjaman tiap unit selama ' + d.rentang + ' (hanya unit yang pernah dipinjam, urut dari unit pertama). Geser ke bawah bila unit banyak.';

    // Grafik
    if (charts.jumlah) {
      var c = charts.jumlah;
      c.data.labels = d.labels;
      c.data.datasets[0].data = d.total;
      c.data.datasets[1].data = d.total.map(function () { return +rata.toFixed(2); });
      c.update();
    }
    if (charts.pie) {
      charts.pie.data.datasets[0].data = [d.pie.tepat, d.pie.terlambat];
      charts.pie.update();
    }
    if (charts.shelter) {
      charts.shelter.data.labels = d.labels;
      charts.shelter.data.datasets = d.shelter.map(function (s, i) {
        return { label: s.label, data: s.data, backgroundColor: SH[i % SH.length], borderRadius: 4, maxBarThickness: 34 };
      });
      charts.shelter.update();
    }
    if (charts.sering) {
      // Tinggi mengikuti jumlah unit; kalau melebihi kartu, area ini bisa di-scroll
      // Hanya unit yang pernah dipinjam (nilai > 0); unit yang belum dipinjam tidak ditampilkan
      var sLabel = [], sNilai = [];
      d.sering.nilai.forEach(function (v, i) { if (v > 0) { sLabel.push(d.sering.label[i]); sNilai.push(v); } });
      var box = $('seringBox'), inner = $('seringInner');
      if (box && inner) inner.style.height = Math.max(sLabel.length * 34 + 16, box.clientHeight) + 'px';
      charts.sering.data.labels = sLabel;
      charts.sering.data.datasets[0].data = sNilai;
      charts.sering.resize();
      charts.sering.update();
    }

    // Tombol aktif
    document.querySelectorAll('.periode button').forEach(function (b) {
      var on = b.getAttribute('data-periode') === key;
      b.classList.toggle('on', on);
      b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
  }

  document.querySelectorAll('.periode button').forEach(function (b) {
    b.addEventListener('click', function () { setPeriode(b.getAttribute('data-periode')); });
  });
  setPeriode(RAW['default'] || 'bulan');
})();