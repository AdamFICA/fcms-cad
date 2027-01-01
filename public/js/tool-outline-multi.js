(function () {
  'use strict';
  var form = document.getElementById('tool-outline-form');
  if (!form || !window.ToolOutline) return;
  var TO = window.ToolOutline;
  var PPM = TO.ppm || 4;
  var $ = function (id) { return document.getElementById(id); };
  var modeField = $('to-layout-mode'), layoutField = $('to-layout');
  var csrf = (form.querySelector('[name=csrf]') || {}).value || '';
  var library = [];
  var detected = [];
  var activeDetected = -1;
  var editingLibId = '';
  var picks = [];   // {tool_id, qty, depth, clearance}
  var items = [];   // placed instances
  var grid = { x: 2, y: 3 };
  var selected = -1;
  var uidSeq = 1;

  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function num(id, d) { var v = parseFloat(($(id) || {}).value); return isFinite(v) ? v : d; }
  function isMulti() { return modeField.value === 'multi'; }
  function api(action, fields, method) {
    var url = form.getAttribute('action') || window.location.pathname;
    var opts = { method: method || 'POST', credentials: 'same-origin' };
    if (opts.method === 'POST') {
      var fd = new FormData();
      fd.set('action', action); fd.set('csrf', csrf);
      Object.keys(fields || {}).forEach(function (k) { fd.set(k, fields[k]); });
      opts.body = fd;
    } else {
      url += (url.indexOf('?') >= 0 ? '&' : '?') + 'action=' + encodeURIComponent(action) + (fields && fields.id ? '&id=' + encodeURIComponent(fields.id) : '');
    }
    return fetch(url, opts).then(function (r) { return r.json(); });
  }

  // ------------------------------------------------------------ geometry
  function area(poly) {
    var a = 0;
    for (var i = 0, n = poly.length; i < n; i++) { var p = poly[i], q = poly[(i + 1) % n]; a += p[0] * q[1] - q[0] * p[1]; }
    return a / 2;
  }
  function bbox(pts) {
    var b = [Infinity, Infinity, -Infinity, -Infinity];
    pts.forEach(function (p) { b[0] = Math.min(b[0], p[0]); b[1] = Math.min(b[1], p[1]); b[2] = Math.max(b[2], p[0]); b[3] = Math.max(b[3], p[1]); });
    return b;
  }
  function pointIn(poly, x, y) {
    var inside = false;
    for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
      var xi = poly[i][0], yi = poly[i][1], xj = poly[j][0], yj = poly[j][1];
      if ((yi > y) !== (yj > y) && x < (xj - xi) * (y - yi) / (yj - yi) + xi) inside = !inside;
    }
    return inside;
  }
  function orient(p, q, r) { return (q[0] - p[0]) * (r[1] - p[1]) - (q[1] - p[1]) * (r[0] - p[0]); }
  function segCross(a, b, c, d) {
    var d1 = orient(c, d, a), d2 = orient(c, d, b), d3 = orient(a, b, c), d4 = orient(a, b, d);
    return ((d1 > 1e-9 && d2 < -1e-9) || (d1 < -1e-9 && d2 > 1e-9)) && ((d3 > 1e-9 && d4 < -1e-9) || (d3 < -1e-9 && d4 > 1e-9));
  }
  function segDist(p, a, b) {
    var dx = b[0] - a[0], dy = b[1] - a[1], l2 = dx * dx + dy * dy;
    var t = l2 < 1e-12 ? 0 : Math.max(0, Math.min(1, ((p[0] - a[0]) * dx + (p[1] - a[1]) * dy) / l2));
    return Math.hypot(p[0] - (a[0] + t * dx), p[1] - (a[1] + t * dy));
  }
  function polyDistance(A, B) {
    if (pointIn(B, A[0][0], A[0][1]) || pointIn(A, B[0][0], B[0][1])) return 0;
    var best = Infinity;
    for (var i = 0; i < A.length; i++) {
      var a1 = A[i], a2 = A[(i + 1) % A.length];
      for (var j = 0; j < B.length; j++) {
        var b1 = B[j], b2 = B[(j + 1) % B.length];
        if (segCross(a1, a2, b1, b2)) return 0;
        best = Math.min(best, segDist(a1, b1, b2), segDist(a2, b1, b2), segDist(b1, a1, a2), segDist(b2, a1, a2));
      }
    }
    return best;
  }
  function rrectSd(x, y, hx, hy, r) {
    var qx = Math.abs(x) - (hx - r), qy = Math.abs(y) - (hy - r);
    return Math.hypot(Math.max(qx, 0), Math.max(qy, 0)) + Math.min(Math.max(qx, qy), 0) - r;
  }
  function edgeClearance(poly, W, D) {
    var best = Infinity;
    for (var i = 0; i < poly.length; i++) {
      var a = poly[i], b = poly[(i + 1) % poly.length];
      var len = Math.hypot(b[0] - a[0], b[1] - a[1]), steps = Math.max(1, Math.ceil(len / 0.5));
      for (var k = 0; k <= steps; k++) {
        var t = k / steps;
        best = Math.min(best, -rrectSd(a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t, W / 2, D / 2, 3.75));
      }
    }
    return best;
  }
  function traceOuter(mask, w, h) {
    var start = -1;
    for (var i = 0; i < w * h; i++) if (mask[i]) { start = i; break; }
    if (start < 0) return null;
    var sx = start % w, sy = (start - sx) / w;
    function at(x, y) { return x >= 0 && y >= 0 && x < w && y < h && mask[y * w + x] === 1; }
    function sides(cx, cy, d) {
      if (d === 0) return [[cx, cy - 1], [cx, cy]];
      if (d === 1) return [[cx, cy], [cx - 1, cy]];
      if (d === 2) return [[cx - 1, cy], [cx - 1, cy - 1]];
      return [[cx - 1, cy - 1], [cx, cy - 1]];
    }
    var dirs = [[1, 0], [0, 1], [-1, 0], [0, -1]];
    var cx = sx, cy = sy, dir = 0, out = [], guard = 0;
    do {
      out.push([cx, cy]);
      cx += dirs[dir][0]; cy += dirs[dir][1];
      var order = [(dir + 3) % 4, dir, (dir + 1) % 4, (dir + 2) % 4];
      var next = -1;
      for (var k = 0; k < 4; k++) {
        var sd = sides(cx, cy, order[k]);
        if (at(sd[1][0], sd[1][1]) && !at(sd[0][0], sd[0][1])) { next = order[k]; break; }
      }
      if (next < 0) return null;
      dir = next; guard++;
    } while (!(cx === sx && cy === sy) && guard < 4 * w * h);
    return out.length >= 4 ? out : null;
  }
  function dp(pts, eps) {
    var n = pts.length;
    if (n < 3) return pts.slice();
    var keep = new Uint8Array(n); keep[0] = 1; keep[n - 1] = 1;
    var stack = [[0, n - 1]];
    while (stack.length) {
      var ab = stack.pop(), a = ab[0], b = ab[1];
      var x1 = pts[a][0], y1 = pts[a][1], x2 = pts[b][0], y2 = pts[b][1];
      var dx = x2 - x1, dy = y2 - y1, len = Math.hypot(dx, dy);
      var maxD = 0, idx = -1;
      for (var i = a + 1; i < b; i++) {
        var x = pts[i][0], y = pts[i][1];
        var d = len < 1e-12 ? Math.hypot(x - x1, y - y1) : Math.abs(dy * x - dx * y + x2 * y1 - y2 * x1) / len;
        if (d > maxD) { maxD = d; idx = i; }
      }
      if (idx >= 0 && maxD > eps) { keep[idx] = 1; stack.push([a, idx]); stack.push([idx, b]); }
    }
    var out = [];
    for (i = 0; i < n; i++) if (keep[i]) out.push(pts[i]);
    return out;
  }
  function simplifyClosed(pts, eps) {
    var n = pts.length;
    if (n < 4) return pts.slice();
    var far = 0, fd = -1;
    for (var i = 1; i < n; i++) { var d = Math.hypot(pts[i][0] - pts[0][0], pts[i][1] - pts[0][1]); if (d > fd) { fd = d; far = i; } }
    var a = dp(pts.slice(0, far + 1), eps);
    var b = dp(pts.slice(far).concat([pts[0]]), eps);
    return a.slice(0, -1).concat(b.slice(0, -1));
  }
  /** Pocket polygon (clearance + scoops) for a local shape. Input paper orientation (y down); output y up, relative to the outline bbox centre. */
  function morph(mask, w, h, r, dilate) {
    var tmp = new Uint8Array(w * h), out = new Uint8Array(w * h);
    var x, y, k, v;
    for (y = 0; y < h; y++) {
      for (x = 0; x < w; x++) {
        v = dilate ? 0 : 1;
        for (k = -r; k <= r; k++) {
          var xx = x + k;
          var m = (xx < 0 || xx >= w) ? 0 : mask[y * w + xx];
          if (dilate) { if (m) { v = 1; break; } } else { if (!m) { v = 0; break; } }
        }
        tmp[y * w + x] = v;
      }
    }
    for (y = 0; y < h; y++) {
      for (x = 0; x < w; x++) {
        v = dilate ? 0 : 1;
        for (k = -r; k <= r; k++) {
          var yy = y + k;
          var m2 = (yy < 0 || yy >= h) ? 0 : tmp[yy * w + x];
          if (dilate) { if (m2) { v = 1; break; } } else { if (!m2) { v = 0; break; } }
        }
        out[y * w + x] = v;
      }
    }
    return out;
  }

  function pocketLocal(outlineMm, scoopsMm, clear, fill) {
    var b = bbox(outlineMm), cx = (b[0] + b[2]) / 2, cy = (b[1] + b[3]) / 2;
    var outline = outlineMm.map(function (p) { return [p[0] - cx, -(p[1] - cy)]; });
    var scoops = (scoopsMm || []).map(function (c) { return { x: c.x - cx, y: -(c.y - cy), r: c.r }; });
    var res = 0.25;
    var minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
    outline.concat(scoops.map(function (c) { return [c.x, c.y]; })).forEach(function (p) { minX = Math.min(minX, p[0]); maxX = Math.max(maxX, p[0]); minY = Math.min(minY, p[1]); maxY = Math.max(maxY, p[1]); });
    scoops.forEach(function (c) { minX = Math.min(minX, c.x - c.r); maxX = Math.max(maxX, c.x + c.r); minY = Math.min(minY, c.y - c.r); maxY = Math.max(maxY, c.y + c.r); });
    var pad = clear + 3, ox = minX - pad, oy = minY - pad;
    var w = Math.ceil((maxX - minX + 2 * pad) / res) + 1, h = Math.ceil((maxY - minY + 2 * pad) / res) + 1;
    var mask = new Uint8Array(w * h), n = outline.length;
    for (var py = 0; py < h; py++) {
      var yc = oy + (py + 0.5) * res, xs = [];
      for (var i = 0, j = n - 1; i < n; j = i++) {
        var yi = outline[i][1], yj = outline[j][1];
        if ((yi > yc) !== (yj > yc)) xs.push(outline[i][0] + (yc - yi) * (outline[j][0] - outline[i][0]) / (yj - yi));
      }
      xs.sort(function (a, b) { return a - b; });
      for (var k = 0; k + 1 < xs.length; k += 2) {
        var a = Math.max(0, Math.ceil((xs[k] - ox) / res - 0.5)), bb = Math.min(w - 1, Math.floor((xs[k + 1] - ox) / res - 0.5));
        for (var x = a; x <= bb; x++) mask[py * w + x] = 1;
      }
    }
    if (clear > 0.001) {
      var INF = 1e9, d = new Float64Array(w * h);
      for (i = 0; i < w * h; i++) d[i] = mask[i] ? 0 : INF;
      var A = 5, B = 7, C = 11, y, v;
      for (y = 0; y < h; y++) for (x = 0; x < w; x++) {
        i = y * w + x; v = d[i]; if (!v) continue;
        if (x > 0) v = Math.min(v, d[i - 1] + A);
        if (y > 0) {
          v = Math.min(v, d[i - w] + A);
          if (x > 0) v = Math.min(v, d[i - w - 1] + B);
          if (x < w - 1) v = Math.min(v, d[i - w + 1] + B);
          if (y > 1) { if (x > 1) v = Math.min(v, d[i - 2 * w - 1] + C); if (x < w - 2) v = Math.min(v, d[i - 2 * w + 1] + C); }
        }
        d[i] = v;
      }
      for (y = h - 1; y >= 0; y--) for (x = w - 1; x >= 0; x--) {
        i = y * w + x; v = d[i]; if (!v) continue;
        if (x < w - 1) v = Math.min(v, d[i + 1] + A);
        if (y < h - 1) {
          v = Math.min(v, d[i + w] + A);
          if (x < w - 1) v = Math.min(v, d[i + w + 1] + B);
          if (x > 0) v = Math.min(v, d[i + w - 1] + B);
        }
        if (y < h - 2) { if (x < w - 1) v = Math.min(v, d[i + 2 * w + 1] + C); if (x > 0) v = Math.min(v, d[i + 2 * w - 1] + C); }
        d[i] = v;
      }
      var lim = clear / res * 5 + 0.6;
      for (i = 0; i < w * h; i++) if (d[i] <= lim) mask[i] = 1;
    }
    fill = parseFloat(fill) || 0;
    if (fill > 0.05) {
      var fr = Math.max(1, Math.round((fill / 2) / res));
      mask = morph(mask, w, h, fr, true);
      mask = morph(mask, w, h, fr, false);
    }
    scoops.forEach(function (c) {
      var ccx = (c.x - ox) / res, ccy = (c.y - oy) / res, rr = c.r / res;
      for (var yy = Math.max(0, Math.floor(ccy - rr)); yy <= Math.min(h - 1, Math.ceil(ccy + rr)); yy++) {
        var dy = yy + 0.5 - ccy, dx2 = rr * rr - dy * dy;
        if (dx2 <= 0) continue;
        var dx = Math.sqrt(dx2);
        var a2 = Math.max(0, Math.ceil(ccx - dx - 0.5)), b2 = Math.min(w - 1, Math.floor(ccx + dx - 0.5));
        for (var xx = a2; xx <= b2; xx++) mask[yy * w + xx] = 1;
      }
    });
    var cont = traceOuter(mask, w, h);
    if (!cont) return null;
    var pts = cont.map(function (p) { return [ox + p[0] * res, oy + p[1] * res]; });
    return { pocket: simplifyClosed(pts, 0.25), outline: outline, scoops: scoops };
  }

  /** Place local y-up points: flip (mirror x), rotate CCW, translate. */
  function placePts(pts, it) {
    var r = it.rot * Math.PI / 180, c = Math.cos(r), s = Math.sin(r);
    return pts.map(function (p) {
      var x = it.flip ? -p[0] : p[0], y = p[1];
      return [x * c - y * s + it.x, x * s + y * c + it.y];
    });
  }

  // ------------------------------------------------------------ detected tools
  var detectedBox = $('to-detected-box');
  function runDetect() {
    if (!TO.hasRect()) return;
    detected = TO.components() || [];
    activeDetected = -1;
    renderDetected();
    TO.refresh();
  }
  function renderDetected() {
    if (!detectedBox) return;
    detectedBox.hidden = !(TO.hasPhoto ? TO.hasPhoto() : TO.hasRect());
    var st = $('to-detected-status'), list = $('to-detected');
    if (!detected.length) { st.textContent = 'No separate tool shapes found above the minimum area.'; list.innerHTML = ''; return; }
    st.textContent = detected.length === 1 ? '1 tool shape found.' : detected.length + ' separate tool shapes found. Click one to edit it in the outline editor, then save it to the library.';
    list.innerHTML = detected.map(function (d, i) {
      var b = bbox(d.outline);
      return '<span class="to-det-item"><label class="small"><input type="checkbox" data-sel="' + i + '"' + (d.selected ? ' checked' : '') + '> </label><button type="button" class="btn secondary' + (i === activeDetected ? ' active' : '') + '" data-i="' + i + '">Tool ' + (i + 1) + ' · ' + ((b[2] - b[0]) / PPM).toFixed(0) + ' × ' + ((b[3] - b[1]) / PPM).toFixed(0) + ' mm' + (d.parts > 1 ? ' · merged ' + d.parts : '') + (d.saved ? ' ✓' : '') + '</button></span>';
    }).join('');
    $('to-lib-save-all').hidden = detected.length < 2;
  }
  if ($('to-detected')) $('to-detected').addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-i]');
    if (!b) return;
    var i = parseInt(b.getAttribute('data-i'), 10);
    activeDetected = i;
    editingLibId = '';
    $('to-lib-cancel-edit').hidden = true;
    TO.setDetected(detected[i].outline, detected[i].contour);
    $('to-lib-name').value = detected[i].name || '';
    renderDetected();
  });
  if ($('to-detected')) $('to-detected').addEventListener('change', function (ev) {
    var c = ev.target;
    if (!c || !c.getAttribute || c.getAttribute('data-sel') === null) return;
    var i = parseInt(c.getAttribute('data-sel'), 10);
    if (detected[i]) detected[i].selected = c.checked;
  });
  function selectedDetected() {
    var idx = [];
    detected.forEach(function (d, i) { if (d.selected) idx.push(i); });
    return idx;
  }
  function rasterOutline(mask, w, h, pts) {
    var n = pts.length;
    if (n < 3) return;
    var minY = h, maxY = 0;
    pts.forEach(function (p) { minY = Math.min(minY, p[1]); maxY = Math.max(maxY, p[1]); });
    for (var py = Math.max(0, Math.floor(minY)); py <= Math.min(h - 1, Math.ceil(maxY)); py++) {
      var yc = py + 0.5, xs = [];
      for (var i = 0, j = n - 1; i < n; j = i++) {
        var yi = pts[i][1], yj = pts[j][1];
        if ((yi > yc) !== (yj > yc)) xs.push(pts[i][0] + (yc - yi) * (pts[j][0] - pts[i][0]) / (yj - yi));
      }
      xs.sort(function (a, b) { return a - b; });
      for (var k = 0; k + 1 < xs.length; k += 2) {
        var a = Math.max(0, Math.ceil(xs[k] - 0.5)), b = Math.min(w - 1, Math.floor(xs[k + 1] - 0.5));
        for (var x = a; x <= b; x++) mask[py * w + x] = 1;
      }
    }
  }
  if ($('to-merge-detected')) $('to-merge-detected').addEventListener('click', function () {
    var idx = selectedDetected();
    var st = $('to-detected-status');
    if (idx.length < 2) { st.textContent = 'Select at least two detected tools to merge.'; return; }
    var rc = TO.rectCanvas();
    if (!rc) return;
    var w = rc.width, h = rc.height;
    var mask = new Uint8Array(w * h);
    idx.forEach(function (i) { rasterOutline(mask, w, h, detected[i].outline); });
    var gap = num('to-merge-gap', 3) * PPM;
    if (gap > 0) {
      var rr = Math.max(1, Math.round(gap / 2));
      mask = morph(mask, w, h, rr, true);
      mask = morph(mask, w, h, rr, false);
    }
    var cont = traceOuter(mask, w, h);
    if (!cont) { st.textContent = 'Those tools could not be merged.'; return; }
    var merged = { contour: cont, outline: simplifyClosed(cont, 0.6 * PPM), area: 0, parts: idx.length, selected: false };
    var keep = detected.filter(function (_, i) { return idx.indexOf(i) < 0; });
    keep.push(merged);
    detected = keep;
    activeDetected = detected.length - 1;
    TO.setDetected(merged.outline, merged.contour);
    renderDetected();
  });
  if ($('to-delete-detected')) $('to-delete-detected').addEventListener('click', function () {
    var idx = selectedDetected();
    var st = $('to-detected-status');
    if (!idx.length) { st.textContent = 'Select a detected tool to delete.'; return; }
    detected = detected.filter(function (_, i) { return idx.indexOf(i) < 0; });
    activeDetected = -1;
    renderDetected();
    TO.refresh();
  });
  if ($('to-redetect-tools')) $('to-redetect-tools').addEventListener('click', runDetect);
  ['to-flatten', 'to-redetect'].forEach(function (id) {
    if ($(id)) $(id).addEventListener('click', function () { setTimeout(runDetect, 1500); });
  });
  var fileEl = $('to-file');
  if (fileEl) fileEl.addEventListener('change', function () { setTimeout(runDetect, 2500); });

  function thumbFor(outlineMm, sourceCanvas, scaleFromMm) {
    var c = document.createElement('canvas');
    c.width = 160; c.height = 110;
    var ctx = c.getContext('2d');
    ctx.fillStyle = '#f3f4f6'; ctx.fillRect(0, 0, c.width, c.height);
    var b = bbox(outlineMm);
    var pad = 4;
    var sw = (b[2] - b[0]) + 2 * pad, sh = (b[3] - b[1]) + 2 * pad;
    var k = Math.min(c.width / sw, c.height / sh);
    if (sourceCanvas && scaleFromMm) {
      ctx.drawImage(sourceCanvas, (b[0] - pad) * scaleFromMm, (b[1] - pad) * scaleFromMm, sw * scaleFromMm, sh * scaleFromMm,
        (c.width - sw * k) / 2, (c.height - sh * k) / 2, sw * k, sh * k);
    }
    ctx.save();
    ctx.translate((c.width - sw * k) / 2, (c.height - sh * k) / 2);
    ctx.scale(k, k);
    ctx.translate(-(b[0] - pad), -(b[1] - pad));
    ctx.beginPath();
    outlineMm.forEach(function (p, i) { if (i) ctx.lineTo(p[0], p[1]); else ctx.moveTo(p[0], p[1]); });
    ctx.closePath();
    if (!(sourceCanvas && scaleFromMm)) { ctx.fillStyle = '#374151'; ctx.fill(); }
    ctx.strokeStyle = '#1d4ed8'; ctx.lineWidth = 1.2 / k; ctx.stroke();
    ctx.restore();
    return c.toDataURL('image/jpeg', 0.75);
  }

  // ------------------------------------------------------------ library
  function loadLibrary() {
    return api('library-list', {}, 'GET').then(function (o) {
      library = (o && o.tools) || [];
      renderLibrary();
      renderPicks();
    }).catch(function () { $('to-library').innerHTML = '<p class="small muted">The tool library could not be loaded.</p>'; });
  }
  function renderLibrary() {
    var box = $('to-library');
    if (!library.length) { box.innerHTML = '<p class="small muted">No saved tools yet. Trace a tool and use “Save outline to tool library”.</p>'; return; }
    box.innerHTML = library.map(function (t) {
      var size = t.size ? (t.size[0] + ' × ' + t.size[1] + ' mm') : '';
      return '<div class="to-lib-card" data-id="' + esc(t.id) + '">'
        + (t.thumb ? '<img src="' + esc(t.thumb) + '" alt="">' : '<div class="to-lib-nothumb"></div>')
        + '<div class="to-lib-name">' + esc(t.name) + '</div>'
        + '<div class="small muted">' + esc(size) + ' · ' + t.pocket_depth + ' mm deep · ' + esc(t.visibility) + (t.mine ? '' : ' · ' + esc(t.owner_name)) + '</div>'
        + '<div class="to-tools">'
        + '<button type="button" class="btn secondary" data-act="add">Add to layout</button>'
        + (t.can_edit ? '<button type="button" class="btn secondary" data-act="edit">Edit</button><button type="button" class="btn secondary" data-act="rename">Rename</button><button type="button" class="btn secondary" data-act="delete">Delete</button>' : '')
        + '</div></div>';
    }).join('');
  }
  $('to-library').addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-act]');
    if (!b) return;
    var id = b.closest('.to-lib-card').getAttribute('data-id');
    var t = library.filter(function (x) { return x.id === id; })[0];
    if (!t) return;
    var act = b.getAttribute('data-act');
    if (act === 'add') {
      addPick(t, 1);
      if (!isMulti()) setMode('multi');
    } else if (act === 'edit') {
      editingLibId = t.id;
      activeDetected = -1;
      detected = [];
      renderDetected();
      TO.loadShape(t.outline, t.scoops, '', t.magnets || [], {
        library: true,
        thumb: t.thumb || '',
        thumbSize: Array.isArray(t.size) && t.size.length >= 2 ? t.size : null
      });
      $('to-lib-name').value = t.name;
      $('to-lib-visibility').value = t.visibility;
      $('to-clearance').value = t.clearance;
      if ($('to-fill-gaps')) $('to-fill-gaps').value = t.fill_gaps || 0;
      $('to-pocket_depth').value = t.pocket_depth;
      if ($('to-pocket_top_radius') && t.pocket_top_radius !== null && t.pocket_top_radius !== undefined) $('to-pocket_top_radius').value = t.pocket_top_radius;
      if ($('to-pocket_floor_radius') && t.pocket_floor_radius !== null && t.pocket_floor_radius !== undefined) $('to-pocket_floor_radius').value = t.pocket_floor_radius;
      $('to-lib-cancel-edit').hidden = false;
      $('to-lib-save').textContent = 'Update library tool';
      $('to-lib-save-status').textContent = 'Editing “' + t.name + '”. Adjust the points, then update the library tool.';
      TO.refresh();
      $('to-edit').scrollIntoView({ behavior: 'smooth', block: 'center' });
    } else if (act === 'rename') {
      var name = prompt('New name for “' + t.name + '”', t.name);
      if (name === null || !name.trim()) return;
      api('library-rename', { id: id, name: name.trim() }).then(function (o) { if (!o.ok) alert(o.error); return loadLibrary(); });
    } else if (act === 'delete') {
      if (!confirm('Delete “' + t.name + '” from the tool library?')) return;
      api('library-delete', { id: id }).then(function (o) { if (!o.ok) alert(o.error); return loadLibrary(); });
    }
  });
  $('to-lib-cancel-edit').addEventListener('click', function () {
    editingLibId = '';
    $('to-lib-cancel-edit').hidden = true;
    $('to-lib-save').textContent = 'Save outline to tool library';
    $('to-lib-save-status').textContent = '';
  });
  function saveShape(name, shape, thumb, id) {
    return api('library-save', {
      id: id || '', name: name, outline: JSON.stringify(shape.outline), scoops: JSON.stringify(shape.scoops || []), magnets: JSON.stringify(shape.magnets || []),
      clearance: $('to-clearance').value, fill_gaps: ($('to-fill-gaps') || {}).value || 0, pocket_depth: $('to-pocket_depth').value, pocket_top_radius: ($('to-pocket_top_radius') || {}).value, pocket_floor_radius: ($('to-pocket_floor_radius') || {}).value, visibility: $('to-lib-visibility').value, thumb: thumb || ''
    });
  }
  $('to-lib-save').addEventListener('click', function () {
    var shape = TO.current();
    var st = $('to-lib-save-status');
    if (!shape.outline || shape.outline.length < 3) { st.textContent = 'Trace or load an outline first.'; return; }
    var name = $('to-lib-name').value.trim() || ($('to-tool_name').value || '').trim();
    if (!name) { st.textContent = 'Give the tool a library name.'; return; }
    var rc = TO.rectCanvas();
    var thumb = thumbFor(shape.outline, rc, rc && TO.hasRect() ? PPM : 0);
    // Only keep the photo crop when the editor shows the rectified photo of this shape; library edits keep the old thumbnail.
    st.textContent = 'Saving…';
    saveShape(name, shape, editingLibId ? '' : thumb, editingLibId).then(function (o) {
      if (!o.ok) { st.textContent = o.error || 'Could not save.'; return; }
      st.textContent = 'Saved “' + o.tool.name + '” to the tool library.';
      if (activeDetected >= 0 && detected[activeDetected]) detected[activeDetected].saved = true;
      if (editingLibId && o.tool) {
        var changed = false;
        var updatedMags = cloneMags(o.tool.magnets);
        picks.forEach(function (p) { if (p.tool_id === editingLibId) { p.magnets = cloneMags(updatedMags); changed = true; } });
        items.forEach(function (it) { if (it.tool_id === editingLibId) { it.magnets = cloneMags(updatedMags); changed = true; } });
        if (changed) layoutChanged();
      }
      editingLibId = '';
      $('to-lib-cancel-edit').hidden = true;
      $('to-lib-save').textContent = 'Save outline to tool library';
      renderDetected();
      return loadLibrary();
    });
  });
  $('to-lib-save-all').addEventListener('click', function () {
    var st = $('to-lib-save-status');
    var base = $('to-lib-name').value.trim();
    var rc = TO.rectCanvas();
    var chain = Promise.resolve(), n = 0;
    detected.forEach(function (d, i) {
      chain = chain.then(function () {
        var outline = d.outline.map(function (p) { return [+(p[0] / PPM).toFixed(3), +(p[1] / PPM).toFixed(3)]; });
        var name = (base ? base + ' ' : 'Tool ') + (i + 1);
        return saveShape(name, { outline: outline, scoops: [] }, thumbFor(outline, rc, PPM), '').then(function (o) { if (o.ok) { n++; d.saved = true; d.name = name; } });
      });
    });
    chain.then(function () { st.textContent = 'Saved ' + n + ' detected tools to the library. Rename them there if you like.'; renderDetected(); return loadLibrary(); });
  });

  // ------------------------------------------------------------ picks and layout
  function toolById(id) { return library.filter(function (t) { return t.id === id; })[0]; }
  function cloneMags(arr) { return Array.isArray(arr) ? arr.map(function (m) { return Object.assign({}, m); }) : []; }
  function addPick(t, qty) {
    var p = picks.filter(function (x) { return x.tool_id === t.id; })[0];
    if (p) p.qty += qty; else picks.push({ tool_id: t.id, name: t.name, qty: qty, depth: t.pocket_depth, clearance: t.clearance, fill_gaps: t.fill_gaps || 0, outline: t.outline, scoops: t.scoops, magnets: cloneMags(t.magnets) });
    renderPicks();
  }
  function renderPicks() {
    var tb = $('tm-pick').querySelector('tbody');
    // include snapshot tools not in library
    if (!picks.length) { tb.innerHTML = '<tr><td colspan="5" class="small muted">No tools picked. Use “Add to layout” in the tool library.</td></tr>'; return; }
    tb.innerHTML = picks.map(function (p, i) {
      return '<tr data-i="' + i + '"><td>' + esc(p.name) + (p.tool_id && !toolById(p.tool_id) && library.length ? ' <span class="small muted">(snapshot)</span>' : '') + '</td>'
        + '<td><input type="number" min="0" max="20" step="1" value="' + p.qty + '" data-f="qty"></td>'
        + '<td><input type="number" min="1" max="200" step="any" value="' + p.depth + '" data-f="depth"></td>'
        + '<td><input type="number" min="0" max="10" step="any" value="' + p.clearance + '" data-f="clearance"></td>'
        + '<td><button type="button" class="btn secondary" data-act="drop">Remove</button></td></tr>';
    }).join('');
  }
  $('tm-pick').addEventListener('input', function (ev) {
    var inp = ev.target;
    if (!inp.getAttribute('data-f')) return;
    var i = parseInt(inp.closest('tr').getAttribute('data-i'), 10);
    var f = inp.getAttribute('data-f');
    var v = parseFloat(inp.value);
    if (!isFinite(v)) return;
    picks[i][f] = f === 'qty' ? Math.max(0, Math.round(v)) : v;
    if (f !== 'qty') {
      items.forEach(function (it) { if (it.pick === picks[i]) { it[f] = v; it.shape = null; } });
      layoutChanged();
    }
  });
  $('tm-pick').addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-act=drop]');
    if (!b) return;
    var i = parseInt(b.closest('tr').getAttribute('data-i'), 10);
    var p = picks[i];
    picks.splice(i, 1);
    items = items.filter(function (it) { return it.pick !== p; });
    renderPicks();
    layoutChanged();
  });


  function shapeFor(it) {
    if (!it.shape || it.shapeClear !== it.clearance || it.shapeFill !== (it.fill_gaps || 0)) {
      it.shape = pocketLocal(it.outline, it.scoops, it.clearance, it.fill_gaps || 0);
      it.shapeClear = it.clearance; it.shapeFill = it.fill_gaps || 0;
    }
    return it.shape;
  }
  function placedPocket(it) { return placePts(shapeFor(it).pocket, it); }

  function syncLayoutField() {
    if (!isMulti()) return;
    var out = {
      grid_x: grid.x, grid_y: grid.y, gap: num('tm-gap', 2.5),
      items: items.map(function (it) {
        return { uid: it.uid, tool_id: it.tool_id || '', name: it.name, outline: it.outline, scoops: it.scoops, magnets: it.magnets || [], clearance: it.clearance, fill_gaps: it.fill_gaps || 0, depth: it.depth,
          x: +it.x.toFixed(3), y: +it.y.toFixed(3), rot: +it.rot.toFixed(3), flip: !!it.flip, pinned: !!it.pinned };
      })
    };
    layoutField.value = JSON.stringify(out);
    $('to-grid_x').value = grid.x;
    $('to-grid_y').value = grid.y;
    $('to-grid_mode').value = $('tm-grid-mode').value;
  }

  var previewTimer = null;
  var previewAbort = null;
  var previewSeq = 0;
  var lastPreviewHash = '';
  var previewRecent = [];
  function multiParamHash(fd) {
    var parts = [];
    fd.forEach(function (v, k) {
      if (k === 'csrf' || k === 'image' || k === 'project_slug' || k === 'commit_message' || k === 'action') return;
      if (typeof v === 'string') parts.push(k + '=' + v);
    });
    parts.sort();
    return parts.join('&');
  }
  function multiRateOk() {
    var now = Date.now();
    previewRecent = previewRecent.filter(function (t) { return now - t < 60000; });
    if (previewRecent.length >= 20) return false;
    previewRecent.push(now);
    return true;
  }
  function layoutChanged() {
    if (TO && TO.markRenderStale) TO.markRenderStale();
    checkViolations();
    drawLayout();
    syncLayoutField();
    if (!isMulti()) return;
    clearTimeout(previewTimer);
    previewTimer = setTimeout(serverPreview, 500);
  }
  function serverPreview() {
    if (!isMulti()) return;
    var fd = new FormData(form);
    fd.set('action', 'preview');
    var hash = multiParamHash(fd);
    if (hash === lastPreviewHash) return;
    if (!multiRateOk()) return;
    lastPreviewHash = hash;
    if (previewAbort) { try { previewAbort.abort(); } catch (e) {} }
    var ac = typeof AbortController === 'function' ? new AbortController() : null;
    previewAbort = ac;
    var mine = ++previewSeq;
    var opts = { method: 'POST', body: fd, credentials: 'same-origin' };
    if (ac) opts.signal = ac.signal;
    fetch(form.getAttribute('action') || window.location.pathname, opts)
      .then(function (r) { return r.json(); })
      .then(function (o) {
        if (mine !== previewSeq) return;
        previewAbort = null;
        if (!isMulti()) return;
        if (o.svg) $('to-svg').innerHTML = o.svg;
        if (o.rows) $('to-spec').innerHTML = o.rows;
        var notes = '';
        (o.errors || []).forEach(function (e) { notes += '<p class="flash err">' + esc(e) + '</p>'; });
        (o.warnings || []).forEach(function (e) { notes += '<p class="flash warn">' + esc(e) + '</p>'; });
        $('to-live-notes').innerHTML = notes;
        if (o.autoname) {
          var nameEl = form.querySelector('[name="project_slug"]'), msgEl = form.querySelector('[name="commit_message"]');
          if (nameEl && nameEl.getAttribute('data-auto') === '1' && o.autoname.slug) nameEl.value = o.autoname.slug;
          if (msgEl && msgEl.getAttribute('data-auto') === '1' && o.autoname.message) msgEl.value = o.autoname.message;
        }
      }).catch(function () { if (mine === previewSeq) previewAbort = null; });
  }

  function violations() {
    var gap = num('tm-gap', 2.5), margin = num('to-wall_margin', 3);
    var W = grid.x * 42 - 0.5, D = grid.y * 42 - 0.5;
    var bad = items.map(function () { return false; }), msgs = [];
    var polys = items.map(placedPocket);
    var minGap = Infinity, minEdge = Infinity;
    for (var i = 0; i < items.length; i++) {
      var e = edgeClearance(polys[i], W, D);
      minEdge = Math.min(minEdge, e);
      if (e < margin - 0.05) { bad[i] = true; msgs.push(items[i].name + ' is ' + e.toFixed(1) + ' mm from the bin edge (minimum ' + margin + ' mm).'); }
      for (var j = i + 1; j < items.length; j++) {
        var d = polyDistance(polys[i], polys[j]);
        minGap = Math.min(minGap, d);
        if (d < gap - 0.05) { bad[i] = bad[j] = true; msgs.push(items[i].name + ' and ' + items[j].name + ' are ' + d.toFixed(1) + ' mm apart (minimum ' + gap + ' mm).'); }
      }
    }
    return { bad: bad, msgs: msgs, minGap: minGap, minEdge: minEdge };
  }
  var lastViol = null;
  function shiftPoly(poly, dx, dy) {
    return poly.map(function (p) { return [p[0] + dx, p[1] + dy]; });
  }
  function bestGroupTranslation(polys, W, D, margin) {
    if (!polys.length) return { dx: 0, dy: 0 };
    var minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
    polys.forEach(function (poly) {
      var b = bbox(poly);
      if (b[0] < minX) minX = b[0];
      if (b[1] < minY) minY = b[1];
      if (b[2] > maxX) maxX = b[2];
      if (b[3] > maxY) maxY = b[3];
    });
    var needW = (maxX - minX) + 2 * margin, needD = (maxY - minY) + 2 * margin;
    if (needW > W + 0.1 || needD > D + 0.1) return null;
    function minEdgeAt(dx, dy) {
      var best = Infinity;
      for (var i = 0; i < polys.length; i++) {
        var e = edgeClearance(shiftPoly(polys[i], dx, dy), W, D);
        if (e < best) best = e;
      }
      return best;
    }
    var dx0 = -(minX + maxX) / 2, dy0 = -(minY + maxY) / 2;
    if (minEdgeAt(dx0, dy0) >= margin - 0.05) return { dx: dx0, dy: dy0 };
    var loX = (-W / 2 + margin) - minX, hiX = (W / 2 - margin) - maxX;
    var loY = (-D / 2 + margin) - minY, hiY = (D / 2 - margin) - maxY;
    if (loX > hiX) { var mx = (loX + hiX) / 2; loX = hiX = mx; }
    if (loY > hiY) { var my = (loY + hiY) / 2; loY = hiY = my; }
    var bestShift = null, bestEdge = margin - 0.05;
    for (var ix = 0; ix <= 4; ix++) {
      var dx = loX + (hiX - loX) * (ix / 4);
      for (var iy = 0; iy <= 4; iy++) {
        var dy = loY + (hiY - loY) * (iy / 4);
        var e = minEdgeAt(dx, dy);
        if (e >= bestEdge) { bestEdge = e; bestShift = { dx: dx, dy: dy }; }
      }
    }
    return bestShift;
  }
  function neededFootprint(polys, margin) {
    if (!polys.length) return { g: null, shift: null, needW: 0, needD: 0 };
    var minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
    polys.forEach(function (poly) {
      var b = bbox(poly);
      if (b[0] < minX) minX = b[0];
      if (b[1] < minY) minY = b[1];
      if (b[2] > maxX) maxX = b[2];
      if (b[3] > maxY) maxY = b[3];
    });
    var needW = (maxX - minX) + 2 * margin, needD = (maxY - minY) + 2 * margin;
    var order = footprintOrder();
    for (var i = 0; i < order.length; i++) {
      var g = order[i];
      var sh = bestGroupTranslation(polys, g[0] * 42 - 0.5, g[1] * 42 - 0.5, margin);
      if (sh) return { g: g, shift: sh, needW: needW, needD: needD };
    }
    return { g: null, shift: null, needW: needW, needD: needD };
  }
  function updateFootprintReadout() {
    var el = $('tm-footprint');
    if (!el) return;
    var W = grid.x * 42 - 0.5, D = grid.y * 42 - 0.5;
    var lockLabel = $('tm-grid-mode') && $('tm-grid-mode').value === 'manual' ? 'locked' : 'auto';
    var cur = 'Current grid: ' + grid.x + ' × ' + grid.y + ' (' + W.toFixed(1) + ' × ' + D.toFixed(1) + ' mm, ' + lockLabel + ')';
    if (!items.length) { el.textContent = cur; el.style.color = ''; return; }
    var margin = num('to-wall_margin', 3);
    var nf = neededFootprint(items.map(placedPocket), margin);
    var needTxt = nf.g
      ? ('Footprint needed: ' + nf.g[0] + ' × ' + nf.g[1] + ' (' + nf.needW.toFixed(1) + ' × ' + nf.needD.toFixed(1) + ' mm)')
      : ('Footprint needed: > 6 × 6 (' + nf.needW.toFixed(1) + ' × ' + nf.needD.toFixed(1) + ' mm)');
    el.textContent = cur + ' — ' + needTxt;
    el.style.color = (lastViol && lastViol.msgs.length) ? '#b91c1c' : '';
  }
  function applyManualGrid() {
    var nx = Math.max(1, Math.min(6, Math.round(num('tm-grid-x', grid.x))));
    var ny = Math.max(1, Math.min(6, Math.round(num('tm-grid-y', grid.y))));
    $('tm-grid-x').value = nx;
    $('tm-grid-y').value = ny;
    if (items.length) {
      var margin = num('to-wall_margin', 3);
      var shift = bestGroupTranslation(items.map(placedPocket), nx * 42 - 0.5, ny * 42 - 0.5, margin);
      if (shift && (Math.abs(shift.dx) > 0.01 || Math.abs(shift.dy) > 0.01)) {
        items.forEach(function (it) {
          it.x = +(it.x + shift.dx).toFixed(2);
          it.y = +(it.y + shift.dy).toFixed(2);
        });
      }
    }
    grid = { x: nx, y: ny };
    layoutChanged();
  }
  function fitGridToLayout() {
    if (!items.length) { $('tm-status').textContent = 'No tools placed yet.'; return; }
    var margin = num('to-wall_margin', 3);
    var nf = neededFootprint(items.map(placedPocket), margin);
    if (!nf.g) {
      $('tm-status').textContent = 'Current layout needs ' + nf.needW.toFixed(1) + ' × ' + nf.needD.toFixed(1) + ' mm (with ' + margin + ' mm walls), which exceeds a 6 × 6 grid.';
      $('tm-status').style.color = '#b91c1c';
      updateFootprintReadout();
      return;
    }
    if (nf.shift && (Math.abs(nf.shift.dx) > 0.01 || Math.abs(nf.shift.dy) > 0.01)) {
      items.forEach(function (it) {
        it.x = +(it.x + nf.shift.dx).toFixed(2);
        it.y = +(it.y + nf.shift.dy).toFixed(2);
      });
    }
    grid = { x: nf.g[0], y: nf.g[1] };
    $('tm-grid-x').value = grid.x;
    $('tm-grid-y').value = grid.y;
    layoutChanged();
  }
  function checkViolations() {
    lastViol = items.length ? violations() : null;
    updateFootprintReadout();
    var st = $('tm-status');
    if (!items.length) { st.textContent = 'No tools placed yet.'; return; }
    var areaSum = 0;
    items.forEach(function (it) { areaSum += Math.abs(area(placedPocket(it))); });
    var W = grid.x * 42 - 0.5, D = grid.y * 42 - 0.5;
    var txt = items.length + ' pocket' + (items.length === 1 ? '' : 's') + ' in a ' + grid.x + ' × ' + grid.y + ' grid. Pocket area ' + (100 * areaSum / (W * D)).toFixed(1) + '% of the footprint.';
    if (isFinite(lastViol.minGap)) txt += ' Smallest gap between pockets ' + lastViol.minGap.toFixed(2) + ' mm.';
    if (isFinite(lastViol.minEdge)) txt += ' Smallest wall to the edge ' + lastViol.minEdge.toFixed(2) + ' mm.';
    if (lastViol.msgs.length) txt += ' ' + lastViol.msgs.join(' ');
    st.textContent = txt;
    st.style.color = lastViol.msgs.length ? '#b91c1c' : '';
    updateHeightHint();
  }
  function updateHeightHint() {
    var deepest = 0;
    items.forEach(function (it) { deepest = Math.max(deepest, it.depth); });
    if (!deepest) return;
    var mode = $('to-height_mode').value;
    var H = mode === 'mm' ? num('to-height_mm', 28) : num('to-height_u', 4) * 7;
    var need = deepest + 4.75 + 2;
    if (H < need - 1e-6) {
      var raised = mode === 'mm' ? Math.ceil(need * 2) / 2 : Math.ceil(need / 7 * 2 - 1e-9) / 2 * 7;
      if (mode === 'mm') $('to-height_mm').value = raised; else $('to-height_u').value = +(raised / 7).toFixed(2);
      $('tm-status').textContent += ' Height raised to ' + raised.toFixed(1) + ' mm for the deepest pocket (' + deepest + ' mm).';
    }
  }

  // ------------------------------------------------------------ packer (Web Worker + exact compaction)
  function footprintOrder() {
    var list = [];
    for (var gx = 1; gx <= 6; gx++) for (var gy = 1; gy <= 6; gy++) list.push([gx, gy]);
    list.sort(function (a, b) {
      return (a[0] * a[1] - b[0] * b[1]) ||
        (Math.max(a[0], a[1]) - Math.max(b[0], b[1])) ||
        (Math.abs(a[0] - a[1]) - Math.abs(b[0] - b[1])) ||
        (a[0] - b[0]);
    });
    return list;
  }

  function buildInstances() {
    var list = [];
    picks.forEach(function (p) {
      for (var q = 0; q < p.qty; q++) {
        list.push({ uid: 'u' + (uidSeq++), pick: p, tool_id: p.tool_id, name: p.name, outline: p.outline, scoops: p.scoops || [], magnets: cloneMags(p.magnets), clearance: p.clearance, fill_gaps: p.fill_gaps || 0, depth: p.depth, x: 0, y: 0, rot: 0, flip: false, pinned: false });
      }
    });
    return list;
  }

  function packerWorkerUrl() {
    var scripts = document.getElementsByTagName('script');
    for (var i = 0; i < scripts.length; i++) {
      var s = scripts[i].getAttribute('src') || '';
      if (s.indexOf('tool-outline-packer.js') >= 0) return s;
    }
    for (var j = 0; j < scripts.length; j++) {
      var s2 = scripts[j].getAttribute('src') || '';
      if (s2.indexOf('tool-outline-multi.js') >= 0) return s2.replace('tool-outline-multi.js', 'tool-outline-packer.js');
    }
    return '/js/tool-outline-packer.js';
  }

  var packing = false;
  var packWorker = null;
  function runPack(keepPinned) {
    if (packing) return;
    var pinned = keepPinned ? items.filter(function (it) { return it.pinned; }) : [];
    var pool;
    if (keepPinned) {
      pool = items.filter(function (it) { return !it.pinned; });
      picks.forEach(function (p) {
        var have = items.filter(function (it) { return it.pick === p; }).length;
        for (var q = have; q < p.qty; q++) pool.push({ uid: 'u' + (uidSeq++), pick: p, tool_id: p.tool_id, name: p.name, outline: p.outline, scoops: p.scoops || [], magnets: cloneMags(p.magnets), clearance: p.clearance, fill_gaps: p.fill_gaps || 0, depth: p.depth, x: 0, y: 0, rot: 0, flip: false, pinned: false });
        if (have > p.qty) {
          var extra = have - p.qty;
          pool = pool.filter(function (it) { if (it.pick === p && extra > 0) { extra--; return false; } return true; });
        }
      });
      pool = pool.filter(function (it) { return !it.pick || picks.indexOf(it.pick) >= 0; });
    } else {
      pool = buildInstances();
    }
    if (!pool.length && !pinned.length) { $('tm-status').textContent = 'Pick tools from the library first.'; return; }

    var gap = num('tm-gap', 2.5), margin = num('to-wall_margin', 3), allowMirror = $('tm-mirror').checked;
    var lock = $('tm-grid-mode').value === 'manual';
    var lockGrid = [Math.max(1, Math.min(6, Math.round(num('tm-grid-x', 3)))), Math.max(1, Math.min(6, Math.round(num('tm-grid-y', 4))))];

    packing = true;
    var prog = $('tm-progress'); prog.hidden = false; prog.firstElementChild.style.width = '5%';
    $('tm-status').textContent = lock ? ('Packing into ' + lockGrid[0] + ' × ' + lockGrid[1] + '…') : 'Finding smallest footprint…';
    $('tm-status').style.color = '';

    var req = {
      tools: pool.map(function (it, idx) {
        var sh = shapeFor(it);
        return {
          idx: idx,
          key: (it.tool_id || it.name) + '|' + it.clearance + '|' + (it.fill_gaps || 0) + '|' + (allowMirror ? 'm' : !!it.flip),
          pocket: sh.pocket,
          flip: !!it.flip
        };
      }),
      pinned: pinned.map(function (it, idx) {
        return { idx: idx, x: it.x, y: it.y, rot: it.rot, flip: !!it.flip, placedPoly: placedPocket(it) };
      }),
      gap: gap,
      margin: margin,
      allowMirror: allowMirror,
      lock: lock,
      lockGrid: lockGrid,
      budgetMs: 8000
    };

    function finish(out) {
      packing = false;
      prog.hidden = true;
      if (packWorker) { try { packWorker.terminate(); } catch (e) {} packWorker = null; }
      if (!out || !out.ok || !out.best) {
        var msg = lock
          ? ('The tools do not fit a locked ' + lockGrid[0] + ' × ' + lockGrid[1] + ' grid' + (out && out.suggested ? ('. Smallest size that worked: ' + out.suggested[0] + ' × ' + out.suggested[1]) : '') + '. Unlock the grid or use a larger size.')
          : ('The tools do not fit a 6 × 6 grid' + (out && out.timedOut ? ' (search timed out)' : '') + '.');
        $('tm-status').textContent = msg;
        $('tm-status').style.color = '#b91c1c';
        return;
      }
      grid = { x: out.best.g[0], y: out.best.g[1] };
      $('tm-grid-x').value = grid.x;
      $('tm-grid-y').value = grid.y;
      var next = [];
      out.best.placed.forEach(function (pl) {
        if (pl.pinned) { next.push(pinned[pl.idx]); return; }
        var it = pool[pl.idx];
        it.x = pl.x; it.y = pl.y; it.rot = pl.rot; it.flip = !!pl.flip;
        next.push(it);
      });
      items = next;
      selected = -1;
      layoutChanged();
      updateSel();
    }

    if (typeof Worker === 'function') {
      try {
        packWorker = new Worker(packerWorkerUrl());
        packWorker.onmessage = function (ev) {
          var d = ev.data || {};
          if (d.type === 'progress') {
            prog.firstElementChild.style.width = Math.max(5, Math.min(98, d.pct || 0)) + '%';
            if (d.msg) $('tm-status').textContent = d.msg;
          } else if (d.type === 'done') {
            finish(d.result);
          }
        };
        packWorker.onerror = function () {
          if (packWorker) { try { packWorker.terminate(); } catch (e) {} packWorker = null; }
          if (window.ToolOutlinePacker && window.ToolOutlinePacker.packAll) {
            finish(window.ToolOutlinePacker.packAll(req));
          } else {
            finish(null);
          }
        };
        packWorker.postMessage(req);
        return;
      } catch (e) {}
    }
    setTimeout(function () {
      var out = (window.ToolOutlinePacker && window.ToolOutlinePacker.packAll) ? window.ToolOutlinePacker.packAll(req) : null;
      finish(out);
    }, 0);
  }

  // ------------------------------------------------------------ drawing and manual adjustment
  var canvas = $('tm-canvas');
  var view = { scale: 1, ox: 0, oy: 0 };
  var layZoom = 1, layPanX = 0, layPanY = 0;
  function clampLayoutView(cw, ch, fit) {
    layZoom = Math.max(1, Math.min(12, layZoom));
    var sc = fit * layZoom;
    // keep the bin centre reachable
    var maxPanX = cw * 0.5 * layZoom;
    var maxPanY = ch * 0.5 * layZoom;
    layPanX = Math.max(-maxPanX, Math.min(maxPanX, layPanX));
    layPanY = Math.max(-maxPanY, Math.min(maxPanY, layPanY));
    if (layZoom <= 1.001) { layPanX = 0; layPanY = 0; }
    return sc;
  }
  function drawLayout() {
    if (!canvas) return;
    var W = grid.x * 42 - 0.5, D = grid.y * 42 - 0.5;
    var pad = 12;
    var cw = 800, ch = Math.round(cw * (D + 2 * pad) / (W + 2 * pad));
    canvas.width = cw; canvas.height = ch;
    var fit = cw / (W + 2 * pad);
    var sc = clampLayoutView(cw, ch, fit);
    view = { scale: sc, ox: cw / 2 + layPanX, oy: ch / 2 + layPanY, fit: fit, cw: cw, ch: ch };
    var lab = document.getElementById('tm-zoom-label');
    if (lab) lab.textContent = Math.round(layZoom * 100) + '%';
    var ctx = canvas.getContext('2d');
    ctx.fillStyle = '#f9fafb'; ctx.fillRect(0, 0, cw, ch);
    function X(x) { return view.ox + x * sc; }
    function Y(y) { return view.oy - y * sc; }
    function path(pts) { ctx.beginPath(); pts.forEach(function (p, i) { if (i) ctx.lineTo(X(p[0]), Y(p[1])); else ctx.moveTo(X(p[0]), Y(p[1])); }); ctx.closePath(); }
    var r = 3.75;
    ctx.beginPath();
    ctx.moveTo(X(-W / 2 + r), Y(-D / 2)); ctx.lineTo(X(W / 2 - r), Y(-D / 2)); ctx.arcTo(X(W / 2), Y(-D / 2), X(W / 2), Y(-D / 2 + r), r * sc);
    ctx.lineTo(X(W / 2), Y(D / 2 - r)); ctx.arcTo(X(W / 2), Y(D / 2), X(W / 2 - r), Y(D / 2), r * sc);
    ctx.lineTo(X(-W / 2 + r), Y(D / 2)); ctx.arcTo(X(-W / 2), Y(D / 2), X(-W / 2), Y(D / 2 - r), r * sc);
    ctx.lineTo(X(-W / 2), Y(-D / 2 + r)); ctx.arcTo(X(-W / 2), Y(-D / 2), X(-W / 2 + r), Y(-D / 2), r * sc);
    ctx.closePath();
    ctx.fillStyle = '#e5e7eb'; ctx.fill(); ctx.strokeStyle = '#374151'; ctx.lineWidth = 1.5; ctx.stroke();
    ctx.strokeStyle = '#cbd5e1'; ctx.lineWidth = 1;
    for (var i = 1; i < grid.x; i++) { var gx = -grid.x * 21 + i * 42; ctx.beginPath(); ctx.moveTo(X(gx), Y(-D / 2)); ctx.lineTo(X(gx), Y(D / 2)); ctx.stroke(); }
    for (i = 1; i < grid.y; i++) { var gy = -grid.y * 21 + i * 42; ctx.beginPath(); ctx.moveTo(X(-W / 2), Y(gy)); ctx.lineTo(X(W / 2), Y(gy)); ctx.stroke(); }
    var bad = lastViol ? lastViol.bad : [];
    items.forEach(function (it, idx) {
      var sh = shapeFor(it);
      if (!sh) return;
      var pk = placePts(sh.pocket, it);
      path(pk);
      ctx.fillStyle = bad[idx] ? 'rgba(220,38,38,0.35)' : 'rgba(59,130,246,0.22)'; ctx.fill();
      ctx.strokeStyle = bad[idx] ? '#dc2626' : (it.pinned ? '#7c3aed' : '#1d4ed8');
      ctx.lineWidth = idx === selected ? 3 : 1.5; ctx.stroke();
      path(placePts(sh.outline, it));
      ctx.setLineDash([5, 3]); ctx.strokeStyle = '#111827'; ctx.lineWidth = 1; ctx.stroke(); ctx.setLineDash([]);
      sh.scoops.forEach(function (c) {
        var p = placePts([[c.x, c.y]], it)[0];
        ctx.beginPath(); ctx.arc(X(p[0]), Y(p[1]), c.r * sc, 0, Math.PI * 2);
        ctx.strokeStyle = '#dc2626'; ctx.lineWidth = 1; ctx.stroke();
      });
      (it.magnets || []).forEach(function (m) {
        var lp = [m.x, -m.y];
        var pp = placePts([lp], it)[0];
        var ang = (it.flip ? (m.rot || 0) : -(m.rot || 0)) + it.rot;
        ctx.save();
        ctx.translate(X(pp[0]), Y(pp[1]));
        ctx.rotate(-ang * Math.PI / 180);
        ctx.beginPath();
        if (m.shape === 'disc') ctx.arc(0, 0, (m.d || 6) / 2 * sc, 0, Math.PI * 2);
        else ctx.rect(-(m.l || 10) / 2 * sc, -(m.w || 5) / 2 * sc, (m.l || 10) * sc, (m.w || 5) * sc);
        ctx.fillStyle = 'rgba(245,158,11,0.85)'; ctx.fill();
        ctx.strokeStyle = '#ffffff'; ctx.lineWidth = 2.8; ctx.stroke();
        ctx.strokeStyle = '#7c2d12'; ctx.lineWidth = 1.6; ctx.stroke();
        ctx.restore();
      });
      ctx.fillStyle = '#1f2937'; ctx.font = '12px sans-serif'; ctx.textAlign = 'center';
      ctx.fillText(it.name + (it.pinned ? ' (pinned)' : ''), X(it.x), Y(it.y));
      if (idx === selected) {
        var hnd = handlePos(it);
        ctx.beginPath(); ctx.moveTo(X(it.x), Y(it.y)); ctx.lineTo(X(hnd[0]), Y(hnd[1])); ctx.strokeStyle = '#f59e0b'; ctx.stroke();
        ctx.beginPath(); ctx.arc(X(hnd[0]), Y(hnd[1]), 8, 0, Math.PI * 2); ctx.fillStyle = '#f59e0b'; ctx.fill();
      }
    });
  }
  function handlePos(it) {
    var b = bbox(shapeFor(it).pocket);
    var top = Math.max(Math.abs(b[1]), Math.abs(b[3])) + 10;
    var r = it.rot * Math.PI / 180;
    // handle above the tool in its own frame (local +y), rotated
    return [it.x - Math.sin(r) * top, it.y + Math.cos(r) * top];
  }
  function canvasMm(ev) {
    var rc = canvas.getBoundingClientRect();
    var px = (ev.clientX - rc.left) * canvas.width / rc.width, py = (ev.clientY - rc.top) * canvas.height / rc.height;
    return [(px - view.ox) / view.scale, (view.oy - py) / view.scale];
  }
  var drag = null;
  var layPtrs = {};
  var layGesture = null;
  var layPanning = null;
  var laySpace = false;
  var layHover = false;
  function canvasPx(ev) {
    var rc = canvas.getBoundingClientRect();
    return [(ev.clientX - rc.left) * canvas.width / rc.width, (ev.clientY - rc.top) * canvas.height / rc.height];
  }
  function layTouchCount() {
    return Object.keys(layPtrs).filter(function (k) { return layPtrs[k].touch; }).length;
  }
  function zoomLayoutAt(px, py, next) {
    var mmx = (px - view.ox) / view.scale;
    var mmy = (view.oy - py) / view.scale;
    layZoom = Math.max(1, Math.min(12, next));
    var sc = view.fit * layZoom;
    // ox = cw/2 + pan; px = ox + mmx * sc
    layPanX = px - mmx * sc - view.cw / 2;
    layPanY = py + mmy * sc - view.ch / 2;
    drawLayout();
  }
  canvas.addEventListener('pointerenter', function () { layHover = true; });
  canvas.addEventListener('pointerleave', function () { layHover = false; });
  canvas.addEventListener('wheel', function (ev) {
    ev.preventDefault();
    var c = canvasPx(ev);
    zoomLayoutAt(c[0], c[1], layZoom * Math.exp(-ev.deltaY * 0.0018));
  }, { passive: false });
  canvas.addEventListener('pointerdown', function (ev) {
    layPtrs[ev.pointerId] = { x: ev.clientX, y: ev.clientY, touch: ev.pointerType === 'touch' };
    if (layTouchCount() >= 2) {
      drag = null; layPanning = null;
      var ids = Object.keys(layPtrs).filter(function (k) { return layPtrs[k].touch; });
      var a = layPtrs[ids[0]], b = layPtrs[ids[1]];
      var rc = canvas.getBoundingClientRect();
      var mid = [((a.x + b.x) / 2 - rc.left) * canvas.width / rc.width, ((a.y + b.y) / 2 - rc.top) * canvas.height / rc.height];
      layGesture = { dist: Math.hypot(a.x - b.x, a.y - b.y), zoom: layZoom, mmx: (mid[0] - view.ox) / view.scale, mmy: (view.oy - mid[1]) / view.scale };
      ev.preventDefault();
      return;
    }
    var p = canvasMm(ev);
    var cpx = canvasPx(ev);
    if (ev.button === 1 || laySpace) {
      layPanning = { x: cpx[0], y: cpx[1], px: layPanX, py: layPanY };
      try { canvas.setPointerCapture(ev.pointerId); } catch (e) {} ev.preventDefault();
      return;
    }
    if (selected >= 0 && items[selected]) {
      var h = handlePos(items[selected]);
      if (Math.hypot(h[0] - p[0], h[1] - p[1]) < 10 / view.scale + 2) {
        drag = { kind: 'rot', idx: selected };
        try { canvas.setPointerCapture(ev.pointerId); } catch (e) {}
        return;
      }
    }
    for (var i = items.length - 1; i >= 0; i--) {
      if (pointIn(placedPocket(items[i]), p[0], p[1])) {
        selected = i;
        drag = { kind: 'move', idx: i, dx: items[i].x - p[0], dy: items[i].y - p[1] };
        try { canvas.setPointerCapture(ev.pointerId); } catch (e) {}
        updateSel(); drawLayout();
        return;
      }
    }
    selected = -1; updateSel(); drawLayout();
    if (ev.pointerType !== 'touch') {
      layPanning = { x: cpx[0], y: cpx[1], px: layPanX, py: layPanY };
      try { canvas.setPointerCapture(ev.pointerId); } catch (e) {}
    }
  });
  canvas.addEventListener('pointermove', function (ev) {
    if (layPtrs[ev.pointerId]) { layPtrs[ev.pointerId].x = ev.clientX; layPtrs[ev.pointerId].y = ev.clientY; }
    if (layGesture && layTouchCount() >= 2) {
      var ids = Object.keys(layPtrs).filter(function (k) { return layPtrs[k].touch; });
      var a = layPtrs[ids[0]], b = layPtrs[ids[1]];
      var rc = canvas.getBoundingClientRect();
      var mid = [((a.x + b.x) / 2 - rc.left) * canvas.width / rc.width, ((a.y + b.y) / 2 - rc.top) * canvas.height / rc.height];
      var dist = Math.hypot(a.x - b.x, a.y - b.y);
      layZoom = Math.max(1, Math.min(12, layGesture.zoom * dist / Math.max(1, layGesture.dist)));
      var sc = view.fit * layZoom;
      layPanX = mid[0] - layGesture.mmx * sc - view.cw / 2;
      layPanY = mid[1] + layGesture.mmy * sc - view.ch / 2;
      drawLayout();
      ev.preventDefault();
      return;
    }
    if (layPanning) {
      var c = canvasPx(ev);
      layPanX = layPanning.px + (c[0] - layPanning.x);
      layPanY = layPanning.py + (c[1] - layPanning.y);
      drawLayout();
      return;
    }
    if (!drag) return;
    var p = canvasMm(ev), it = items[drag.idx];
    if (drag.kind === 'move') { it.x = p[0] + drag.dx; it.y = p[1] + drag.dy; }
    else {
      it.rot = +(Math.atan2(-(p[0] - it.x), p[1] - it.y) * 180 / Math.PI).toFixed(1);
    }
    checkViolations(); drawLayout(); updateSel();
  });
  function layPointerEnd(ev) {
    if (ev && layPtrs[ev.pointerId]) delete layPtrs[ev.pointerId];
    if (layTouchCount() < 2) layGesture = null;
    layPanning = null;
    if (drag) { drag = null; layoutChanged(); }
  }
  canvas.addEventListener('pointerup', layPointerEnd);
  canvas.addEventListener('pointercancel', layPointerEnd);

  if (canvas && canvas.parentElement && !document.getElementById('tm-zoom-in')) {
    var bar = document.createElement('div');
    bar.className = 'to-tools to-zoom-bar';
    bar.innerHTML = '<span class="small muted">Layout zoom</span>'
      + '<button type="button" class="btn secondary" id="tm-zoom-out">−</button>'
      + '<button type="button" class="btn secondary" id="tm-zoom-in">+</button>'
      + '<button type="button" class="btn secondary" id="tm-zoom-fit">Fit</button>'
      + '<span class="small" id="tm-zoom-label">100%</span>';
    canvas.parentElement.parentElement.insertBefore(bar, canvas.parentElement);
    document.getElementById('tm-zoom-in').addEventListener('click', function () { zoomLayoutAt(view.cw / 2, view.ch / 2, layZoom * 1.4); });
    document.getElementById('tm-zoom-out').addEventListener('click', function () { zoomLayoutAt(view.cw / 2, view.ch / 2, layZoom / 1.4); });
    document.getElementById('tm-zoom-fit').addEventListener('click', function () { layZoom = 1; layPanX = 0; layPanY = 0; drawLayout(); });
  }
  window.addEventListener('keydown', function (ev) {
    if (!layHover) return;
    var tag = ev.target && ev.target.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
    if (ev.code === 'Space') { laySpace = true; ev.preventDefault(); return; }
    if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
    if (ev.key === '+' || ev.key === '=' || ev.code === 'NumpadAdd') { zoomLayoutAt(view.cw / 2, view.ch / 2, layZoom * 1.4); ev.preventDefault(); }
    else if (ev.key === '-' || ev.key === '_' || ev.code === 'NumpadSubtract') { zoomLayoutAt(view.cw / 2, view.ch / 2, layZoom / 1.4); ev.preventDefault(); }
    else if (ev.key === '0' || ev.code === 'Numpad0') { layZoom = 1; layPanX = 0; layPanY = 0; drawLayout(); ev.preventDefault(); }
  });
  window.addEventListener('keyup', function (ev) { if (ev.code === 'Space') laySpace = false; });

  function updateSel() {
    var it = selected >= 0 ? items[selected] : null;
    $('tm-sel-label').textContent = it ? ('Selected: ' + it.name) : 'No tool selected.';
    if (it) { $('tm-rot').value = it.rot; $('tm-depth').value = it.depth; $('tm-pin').textContent = it.pinned ? 'Unpin' : 'Pin'; }
  }
  function withSel(fn) { if (selected >= 0 && items[selected]) { fn(items[selected]); updateSel(); layoutChanged(); } }
  $('tm-rot-minus').addEventListener('click', function () { withSel(function (it) { it.rot -= 15; }); });
  $('tm-rot-plus').addEventListener('click', function () { withSel(function (it) { it.rot += 15; }); });
  $('tm-rot').addEventListener('change', function () { withSel(function (it) { var v = parseFloat($('tm-rot').value); if (isFinite(v)) it.rot = v; }); });
  $('tm-flip').addEventListener('click', function () { withSel(function (it) { it.flip = !it.flip; }); });
  $('tm-pin').addEventListener('click', function () { withSel(function (it) { it.pinned = !it.pinned; }); });
  $('tm-depth').addEventListener('change', function () { withSel(function (it) { var v = parseFloat($('tm-depth').value); if (isFinite(v)) it.depth = Math.max(1, Math.min(200, v)); }); });
  $('tm-remove').addEventListener('click', function () { withSel(function (it) { items.splice(selected, 1); selected = -1; }); });
  $('tm-pack').addEventListener('click', function () { runPack(false); });
  $('tm-repack').addEventListener('click', function () { runPack(true); });
  if ($('tm-fit-grid')) $('tm-fit-grid').addEventListener('click', fitGridToLayout);
  $('tm-clear').addEventListener('click', function () { items = []; selected = -1; layoutChanged(); });
  ['tm-gap', 'to-wall_margin'].forEach(function (id) { $(id).addEventListener('change', function () { layoutChanged(); }); });
  $('tm-grid-mode').addEventListener('change', function () {
    if ($('tm-grid-mode').value === 'manual') applyManualGrid();
    else layoutChanged();
  });
  $('tm-grid-x').addEventListener('change', function () { if ($('tm-grid-mode').value === 'manual') applyManualGrid(); });
  $('tm-grid-y').addEventListener('change', function () { if ($('tm-grid-mode').value === 'manual') applyManualGrid(); });

  // ------------------------------------------------------------ mode
  function setMode(m) {
    modeField.value = m;
    $('to-mode-single').setAttribute('aria-pressed', m === 'single' ? 'true' : 'false');
    $('to-mode-multi').setAttribute('aria-pressed', m === 'multi' ? 'true' : 'false');
    $('tm-panel').hidden = m !== 'multi';
    if (m === 'multi') {
      if ($('to-grid_mode').value === 'manual') $('tm-grid-mode').value = 'manual';
      layoutChanged();
    } else {
      layoutField.value = layoutField.value; // keep for switching back
      TO.refresh();
    }
  }
  // Pocket fillet radii: refresh the preview through the existing deduped path.
  ['to-pocket_top_radius', 'to-pocket_floor_radius'].forEach(function (id) {
    var el = $(id);
    if (!el) return;
    el.addEventListener('change', function () {
      if (isMulti()) layoutChanged();
      else if (TO.refresh) TO.refresh();
    });
  });
  $('to-mode-single').addEventListener('click', function () { setMode('single'); });
  $('to-mode-multi').addEventListener('click', function () { setMode('multi'); });
  form.addEventListener('submit', function () { if (isMulti()) syncLayoutField(); });

  function restoreLayout() {
    if (!isMulti() || !layoutField.value) return;
    var L;
    try { L = JSON.parse(layoutField.value); } catch (e) { return; }
    if (!L || !Array.isArray(L.items)) return;
    grid = { x: L.grid_x || parseInt($('to-grid_x').value, 10) || 2, y: L.grid_y || parseInt($('to-grid_y').value, 10) || 3 };
    if (L.gap) $('tm-gap').value = L.gap;
    $('tm-grid-mode').value = $('to-grid_mode').value === 'manual' ? 'manual' : 'auto';
    $('tm-grid-x').value = grid.x; $('tm-grid-y').value = grid.y;
    var adoptedTools = [];
    var adoptedCount = 0;
    items = L.items.map(function (r) {
      var libTool = toolById(r.tool_id || '');
      var pick = picks.filter(function (p) { return p.tool_id && p.tool_id === r.tool_id; })[0];
      if (!pick) {
        var pickMags = (libTool && Array.isArray(libTool.magnets) && libTool.magnets.length) ? cloneMags(libTool.magnets) : cloneMags(r.magnets);
        pick = { tool_id: r.tool_id || '', name: r.name, qty: 0, depth: r.depth, clearance: r.clearance, fill_gaps: r.fill_gaps || 0, outline: r.outline, scoops: r.scoops || [], magnets: pickMags };
        picks.push(pick);
      }
      pick.qty++;
      var mags;
      if (Array.isArray(r.magnets) && r.magnets.length) {
        mags = cloneMags(r.magnets);
      } else if (libTool && Array.isArray(libTool.magnets) && libTool.magnets.length) {
        mags = cloneMags(libTool.magnets);
        adoptedCount += mags.length;
        if (adoptedTools.indexOf(r.name) < 0) adoptedTools.push(r.name);
      } else if (pick && Array.isArray(pick.magnets) && pick.magnets.length) {
        mags = cloneMags(pick.magnets);
      } else {
        mags = [];
      }
      return { uid: r.uid || ('u' + (uidSeq++)), pick: pick, tool_id: r.tool_id || '', name: r.name, outline: r.outline, scoops: r.scoops || [], magnets: mags, clearance: r.clearance, fill_gaps: r.fill_gaps || 0, depth: r.depth,
        x: r.x, y: r.y, rot: r.rot, flip: !!r.flip, pinned: !!r.pinned };
    });
    var magNote = $('tm-magnet-note');
    if (magNote) {
      if (adoptedCount > 0) {
        magNote.textContent = 'Adopted ' + adoptedCount + ' magnet' + (adoptedCount === 1 ? '' : 's') + ' from the tool library for ' + adoptedTools.join(', ') + ' (saved layout had none). Save to cut them into the bin.';
        magNote.hidden = false;
      } else {
        magNote.textContent = '';
        magNote.hidden = true;
      }
    }
    $('tm-panel').hidden = false;
    renderPicks();
    layoutChanged();
  }

  window.ToolOutlineMulti = {
    detect: runDetect,
    detected: function () { return detected.map(function (d) { var b = bbox(d.outline); return { area: d.area, w: (b[2] - b[0]) / PPM, h: (b[3] - b[1]) / PPM, points: d.outline.length, outline: d.outline.map(function (p) { return [p[0] / PPM, p[1] / PPM]; }) }; }); },
    state: function () { return { mode: modeField.value, grid: grid, items: items, picks: picks, library: library, violations: lastViol }; },
    pack: function (keep) { runPack(!!keep); },
    fitGrid: fitGridToLayout,
    applyManualGrid: applyManualGrid,
    setMode: setMode,
    addPick: function (id, qty) { var t = toolById(id); if (t) addPick(t, qty || 1); },
    layout: function () { syncLayoutField(); return layoutField.value; }
  };

  var colors = ['#2563eb', '#059669', '#d97706', '#db2777', '#7c3aed', '#0891b2'];
  var prevAfterDraw = window.ToolOutlineAfterDraw;
  window.ToolOutlineAfterDraw = function (ctx, vs) {
    vs = vs || 1;
    if (detected.length >= 2) {
      detected.forEach(function (d, i) {
        if (i === activeDetected) return;
        ctx.beginPath();
        d.outline.forEach(function (p, k) { if (k) ctx.lineTo(p[0], p[1]); else ctx.moveTo(p[0], p[1]); });
        ctx.closePath();
        ctx.strokeStyle = colors[i % colors.length]; ctx.lineWidth = 3 / vs; ctx.stroke();
        var b = bbox(d.outline);
        ctx.fillStyle = colors[i % colors.length]; ctx.font = 'bold ' + (22 / vs) + 'px sans-serif'; ctx.textAlign = 'left';
        ctx.fillText('Tool ' + (i + 1), b[0], Math.max(24, b[1] - 8));
      });
    }
    if (prevAfterDraw) prevAfterDraw(ctx, vs);
  };

  loadLibrary().then(function () { restoreLayout(); if (isMulti()) setMode('multi'); });
  drawLayout();
})();
