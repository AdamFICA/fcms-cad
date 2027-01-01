(function () {
  'use strict';
  var form = document.getElementById('tool-outline-form');
  if (!form) return;
  var PAPERS = { letter: [215.9, 279.4], a4: [210, 297], tabloid: [279.4, 431.8] };
  var PPM = 4; // rectified pixels per mm

  var $ = function (id) { return document.getElementById(id); };
  var photoCanvas = $('to-photo'), editCanvas = $('to-edit');
  var photoStatus = $('to-photo-status'), editStatus = $('to-edit-status');
  var outlineField = $('to-outline'), scoopsField = $('to-scoops'), cornersField = $('to-corners'), imageField = $('to-image');
  var detailEl = $('to-detail'), detailField = $('to-detail-field');

  var photo = null;          // HTMLImageElement or canvas of the uploaded photo
  var photoScale = 1;        // photoCanvas pixels per photo pixel
  var corners = null;        // 4 points in photo pixels: TL, TR, BR, BL (of the displayed orientation)
  var rect = null;           // {canvas, w, h, pw, ph} rectified image
  var rawContour = null;     // traced contour in rectified px, dense
  var outline = [];          // editable points, rectified px
  var autoOutline = [];      // last automatic trace
  var scoops = [];           // {x, y, r} rectified px, r in px
  var undoStack = [];
  var pocketPx = null;       // preview pocket polygon in rectified px
  var restoredOutlineMm = null;

  function paperSize() {
    var p = PAPERS[$('to-paper').value] || PAPERS.letter;
    return [p[0], p[1]];
  }

  // ------------------------------------------------------------ image helpers
  function grayOf(data) {
    var g = new Uint8Array(data.length / 4);
    for (var i = 0, j = 0; i < data.length; i += 4, j++) {
      g[j] = (data[i] * 299 + data[i + 1] * 587 + data[i + 2] * 114) / 1000;
    }
    return g;
  }
  function otsu(gray, mask) {
    var hist = new Float64Array(256), total = 0;
    for (var i = 0; i < gray.length; i++) {
      if (mask && !mask[i]) continue;
      hist[gray[i]]++; total++;
    }
    if (!total) return 128;
    var sum = 0;
    for (var t = 0; t < 256; t++) sum += t * hist[t];
    var sumB = 0, wB = 0, best = 0, thr = 128;
    for (t = 0; t < 256; t++) {
      wB += hist[t];
      if (!wB) continue;
      var wF = total - wB;
      if (!wF) break;
      sumB += t * hist[t];
      var mB = sumB / wB, mF = (sum - sumB) / wF;
      var between = wB * wF * (mB - mF) * (mB - mF);
      if (between > best) { best = between; thr = t; }
    }
    return thr;
  }
  function morph(mask, w, h, r, dilate) {
    // separable square structuring element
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

  // Largest connected component of mask (4-connected). Returns labels info.
  function largestComponent(mask, w, h) {
    var labels = new Int32Array(w * h);
    var best = null, cur = 0;
    var stack = new Int32Array(w * h);
    for (var i = 0; i < w * h; i++) {
      if (!mask[i] || labels[i]) continue;
      cur++;
      var sp = 0, count = 0, touchesBorder = false;
      stack[sp++] = i; labels[i] = cur;
      var minX = w, minY = h, maxX = 0, maxY = 0;
      while (sp) {
        var p = stack[--sp];
        count++;
        var px = p % w, py = (p - px) / w;
        if (px < minX) minX = px; if (px > maxX) maxX = px;
        if (py < minY) minY = py; if (py > maxY) maxY = py;
        if (px === 0 || py === 0 || px === w - 1 || py === h - 1) touchesBorder = true;
        if (px > 0 && mask[p - 1] && !labels[p - 1]) { labels[p - 1] = cur; stack[sp++] = p - 1; }
        if (px < w - 1 && mask[p + 1] && !labels[p + 1]) { labels[p + 1] = cur; stack[sp++] = p + 1; }
        if (py > 0 && mask[p - w] && !labels[p - w]) { labels[p - w] = cur; stack[sp++] = p - w; }
        if (py < h - 1 && mask[p + w] && !labels[p + w]) { labels[p + w] = cur; stack[sp++] = p + w; }
      }
      if (!best || count > best.count) best = { label: cur, count: count, touchesBorder: touchesBorder, box: [minX, minY, maxX, maxY] };
    }
    return { labels: labels, best: best };
  }

  function detectPaper() {
    if (!photo) return null;
    var maxSide = 700;
    var s = Math.min(1, maxSide / Math.max(photo.width, photo.height));
    var w = Math.max(8, Math.round(photo.width * s)), h = Math.max(8, Math.round(photo.height * s));
    var c = document.createElement('canvas'); c.width = w; c.height = h;
    var ctx = c.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(photo, 0, 0, w, h);
    var gray = grayOf(ctx.getImageData(0, 0, w, h).data);
    var thr = otsu(gray);
    var bright = new Uint8Array(w * h);
    for (var i = 0; i < w * h; i++) bright[i] = gray[i] > thr ? 1 : 0;
    // close small gaps, then open to drop thin bright clutter
    bright = morph(bright, w, h, 2, true);
    bright = morph(bright, w, h, 2, false);
    var comp = largestComponent(bright, w, h);
    if (!comp.best) return null;
    var lab = comp.best.label;
    var tl = null, tr = null, br = null, bl = null;
    var a1 = Infinity, a2 = -Infinity, a3 = -Infinity, a4 = Infinity;
    for (var y = 0; y < h; y++) {
      for (var x = 0; x < w; x++) {
        if (comp.labels[y * w + x] !== lab) continue;
        var sm = x + y, df = x - y;
        if (sm < a1) { a1 = sm; tl = [x, y]; }
        if (sm > a2) { a2 = sm; br = [x, y]; }
        if (df > a3) { a3 = df; tr = [x, y]; }
        if (df < a4) { a4 = df; bl = [x, y]; }
      }
    }
    if (!tl || !tr || !br || !bl) return null;
    var pts = [tl, tr, br, bl].map(function (p) { return [(p[0] + 0.5) / s, (p[1] + 0.5) / s]; });
    var frac = comp.best.count / (w * h);
    return { corners: pts, fraction: frac, touchesBorder: comp.best.touchesBorder };
  }

  // ------------------------------------------------------------ homography
  // Solve H mapping destination (rectified) -> source (photo).
  function homography(dst, src) {
    var A = [], b = [];
    for (var i = 0; i < 4; i++) {
      var x = dst[i][0], y = dst[i][1], u = src[i][0], v = src[i][1];
      A.push([x, y, 1, 0, 0, 0, -u * x, -u * y]); b.push(u);
      A.push([0, 0, 0, x, y, 1, -v * x, -v * y]); b.push(v);
    }
    var n = 8;
    for (var col = 0; col < n; col++) {
      var piv = col;
      for (var r = col + 1; r < n; r++) if (Math.abs(A[r][col]) > Math.abs(A[piv][col])) piv = r;
      if (Math.abs(A[piv][col]) < 1e-12) return null;
      var t = A[col]; A[col] = A[piv]; A[piv] = t;
      var tb = b[col]; b[col] = b[piv]; b[piv] = tb;
      for (r = 0; r < n; r++) {
        if (r === col) continue;
        var f = A[r][col] / A[col][col];
        for (var k = col; k < n; k++) A[r][k] -= f * A[col][k];
        b[r] -= f * b[col];
      }
    }
    var hv = [];
    for (i = 0; i < n; i++) hv.push(b[i] / A[i][i]);
    hv.push(1);
    return hv;
  }

  function dist(a, b) { return Math.hypot(a[0] - b[0], a[1] - b[1]); }

  function flatten() {
    if (!photo || !corners) return false;
    var ps = paperSize();
    // Orientation: compare average horizontal edge length with vertical edge length in the photo.
    var horiz = (dist(corners[0], corners[1]) + dist(corners[3], corners[2])) / 2;
    var vert = (dist(corners[0], corners[3]) + dist(corners[1], corners[2])) / 2;
    var pw = ps[0], ph = ps[1];
    if (horiz > vert) { pw = ps[1]; ph = ps[0]; }
    var w = Math.round(pw * PPM), h = Math.round(ph * PPM);
    var dst = [[0, 0], [w, 0], [w, h], [0, h]];
    var H = homography(dst, corners);
    if (!H) { photoStatus.textContent = 'The paper corners are degenerate. Drag them apart.'; return false; }
    var src = document.createElement('canvas');
    src.width = photo.width; src.height = photo.height;
    var sctx = src.getContext('2d', { willReadFrequently: true });
    sctx.drawImage(photo, 0, 0);
    var sd = sctx.getImageData(0, 0, src.width, src.height).data;
    var sw = src.width, sh = src.height;
    var out = document.createElement('canvas');
    out.width = w; out.height = h;
    var octx = out.getContext('2d');
    var img = octx.createImageData(w, h);
    var od = img.data;
    for (var y = 0; y < h; y++) {
      for (var x = 0; x < w; x++) {
        var X = x + 0.5, Y = y + 0.5;
        var den = H[6] * X + H[7] * Y + 1;
        var u = (H[0] * X + H[1] * Y + H[2]) / den - 0.5;
        var v = (H[3] * X + H[4] * Y + H[5]) / den - 0.5;
        var o = (y * w + x) * 4;
        if (u < 0 || v < 0 || u > sw - 1 || v > sh - 1) { od[o] = od[o + 1] = od[o + 2] = 255; od[o + 3] = 255; continue; }
        var x0 = Math.floor(u), y0 = Math.floor(v), fx = u - x0, fy = v - y0;
        var x1 = Math.min(sw - 1, x0 + 1), y1 = Math.min(sh - 1, y0 + 1);
        for (var ch = 0; ch < 3; ch++) {
          var p00 = sd[(y0 * sw + x0) * 4 + ch], p10 = sd[(y0 * sw + x1) * 4 + ch];
          var p01 = sd[(y1 * sw + x0) * 4 + ch], p11 = sd[(y1 * sw + x1) * 4 + ch];
          od[o + ch] = (p00 * (1 - fx) + p10 * fx) * (1 - fy) + (p01 * (1 - fx) + p11 * fx) * fy;
        }
        od[o + 3] = 255;
      }
    }
    octx.putImageData(img, 0, 0);
    rect = { canvas: out, w: w, h: h, pw: pw, ph: ph, data: od, isPhoto: true };
    return true;
  }

  // ------------------------------------------------------------ tracing
  function traceOuter(mask, w, h) {
    // find first mask pixel
    var start = -1;
    for (var i = 0; i < w * h; i++) if (mask[i]) { start = i; break; }
    if (start < 0) return null;
    var sx = start % w, sy = (start - sx) / w;
    function at(x, y) { return x >= 0 && y >= 0 && x < w && y < h && mask[y * w + x] === 1; }
    // crack following, filled region on the right side of travel direction (y down)
    // direction 0: +x (right). left pixel is above, right pixel is below.
    function sides(cx, cy, d) {
      if (d === 0) return [[cx, cy - 1], [cx, cy]];
      if (d === 1) return [[cx, cy], [cx - 1, cy]];
      if (d === 2) return [[cx - 1, cy], [cx - 1, cy - 1]];
      return [[cx - 1, cy - 1], [cx, cy - 1]];
    }
    var dirs = [[1, 0], [0, 1], [-1, 0], [0, -1]];
    var cx = sx, cy = sy, dir = 0;
    var out = [], guard = 0;
    do {
      out.push([cx, cy]);
      cx += dirs[dir][0]; cy += dirs[dir][1];
      var order = [(dir + 3) % 4, dir, (dir + 1) % 4, (dir + 2) % 4]; // right turn first in y-down? choose below
      var next = -1;
      for (var k = 0; k < 4; k++) {
        var sd = sides(cx, cy, order[k]);
        if (at(sd[1][0], sd[1][1]) && !at(sd[0][0], sd[0][1])) { next = order[k]; break; }
      }
      if (next < 0) return null;
      dir = next;
      guard++;
    } while (!(cx === sx && cy === sy) && guard < 4 * w * h);
    return out.length >= 4 ? out : null;
  }

  function segment() {
    if (!rect) return null;
    var w = rect.w, h = rect.h;
    var gray = grayOf(rect.data);
    var m = Math.round(3 * PPM); // ignore 3 mm near the paper edge
    var inner = new Uint8Array(w * h);
    for (var y = m; y < h - m; y++) for (var x = m; x < w - m; x++) inner[y * w + x] = 1;
    var thr = otsu(gray, inner);
    // Paper brightness: median of bright pixels. Shadows are darker than paper but lighter than the tool.
    var vals = [];
    for (var i = 0; i < w * h; i += 7) if (inner[i] && gray[i] > thr) vals.push(gray[i]);
    vals.sort(function (a, b) { return a - b; });
    var paperLevel = vals.length ? vals[Math.floor(vals.length / 2)] : 230;
    var dark = [];
    for (i = 0; i < w * h; i += 5) if (inner[i] && gray[i] <= thr) dark.push(gray[i]);
    dark.sort(function (a, b) { return a - b; });
    var toolLevel = dark.length ? dark[Math.floor(dark.length / 2)] : 40;
    // Bias the threshold toward the paper so soft shadows drop out, but keep it below paper.
    var t2 = Math.min(thr + 0.15 * (paperLevel - thr), paperLevel - 0.35 * (paperLevel - toolLevel));
    t2 = Math.max(t2, thr - 10);
    var mask = new Uint8Array(w * h);
    for (i = 0; i < w * h; i++) mask[i] = (inner[i] && gray[i] <= t2) ? 1 : 0;
    // open removes thin shadows / specks, close fills highlights inside the tool
    var r = Math.max(1, Math.round(0.6 * PPM));
    mask = morph(mask, w, h, r, false);
    mask = morph(mask, w, h, r, true);
    mask = morph(mask, w, h, r + 1, true);
    mask = morph(mask, w, h, r + 1, false);
    var comp = largestComponent(mask, w, h);
    if (!comp.best || comp.best.count < 20 * PPM * PPM / 4) return { error: 'No tool shape found on the paper. Check the corners, or use a photo with better contrast.' };
    var blob = new Uint8Array(w * h);
    for (i = 0; i < w * h; i++) blob[i] = comp.labels[i] === comp.best.label ? 1 : 0;
    var contour = traceOuter(blob, w, h);
    if (!contour) return { error: 'The tool outline could not be traced.' };
    return { contour: contour, threshold: t2, paper: paperLevel };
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
    for (var i = 1; i < n; i++) {
      var d = Math.hypot(pts[i][0] - pts[0][0], pts[i][1] - pts[0][1]);
      if (d > fd) { fd = d; far = i; }
    }
    var a = dp(pts.slice(0, far + 1), eps);
    var b = dp(pts.slice(far).concat([pts[0]]), eps);
    return a.slice(0, -1).concat(b.slice(0, -1));
  }
  function detailEpsilon() {
    var d = parseInt(detailEl.value, 10) || 0; // 0..100
    // high detail -> small epsilon. 100 -> 0.15 mm, 0 -> 4 mm
    var mm = 4.0 * Math.pow(0.15 / 4.0, d / 100);
    return mm * PPM;
  }
  function autoTrace() {
    if (!rawContour) return;
    var eps = detailEpsilon();
    var pts = simplifyClosed(rawContour, eps);
    // keep within 3..200 points by nudging epsilon
    var tries = 0;
    while (pts.length > 80 && tries++ < 16) { eps *= 1.25; pts = simplifyClosed(rawContour, eps); }
    tries = 0;
    while (pts.length < 8 && eps > 0.2 && tries++ < 12) { eps *= 0.75; pts = simplifyClosed(rawContour, eps); }
    autoOutline = pts.map(function (p) { return [p[0], p[1]]; });
    outline = autoOutline.map(function (p) { return [p[0], p[1]]; });
  }

  // ------------------------------------------------------------ pocket preview (raster dilation)
  function pocketPreview() {
    pocketPx = null;
    if (!rect || outline.length < 3) return;
    var clear = parseFloat($('to-clearance').value) || 0;
    var res = 0.25; // mm
    var step = res * PPM; // px
    var minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
    outline.forEach(function (p) { minX = Math.min(minX, p[0]); maxX = Math.max(maxX, p[0]); minY = Math.min(minY, p[1]); maxY = Math.max(maxY, p[1]); });
    scoops.forEach(function (c) { minX = Math.min(minX, c.x - c.r); maxX = Math.max(maxX, c.x + c.r); minY = Math.min(minY, c.y - c.r); maxY = Math.max(maxY, c.y + c.r); });
    var pad = (clear + 3) * PPM;
    var ox = minX - pad, oy = minY - pad;
    var w = Math.ceil((maxX - minX + 2 * pad) / step) + 1, h = Math.ceil((maxY - minY + 2 * pad) / step) + 1;
    var mask = new Uint8Array(w * h);
    var n = outline.length;
    for (var py = 0; py < h; py++) {
      var yc = oy + (py + 0.5) * step;
      var xs = [];
      for (var i = 0, j = n - 1; i < n; j = i++) {
        var yi = outline[i][1], yj = outline[j][1];
        if ((yi > yc) !== (yj > yc)) xs.push(outline[i][0] + (yc - yi) * (outline[j][0] - outline[i][0]) / (yj - yi));
      }
      xs.sort(function (a, b) { return a - b; });
      for (var k = 0; k + 1 < xs.length; k += 2) {
        var a = Math.max(0, Math.ceil((xs[k] - ox) / step - 0.5)), b = Math.min(w - 1, Math.floor((xs[k + 1] - ox) / step - 0.5));
        for (var x = a; x <= b; x++) mask[py * w + x] = 1;
      }
    }
    if (clear > 0.001) {
      var INF = 1e9;
      var d = new Float64Array(w * h);
      for (i = 0; i < w * h; i++) d[i] = mask[i] ? 0 : INF;
      var A = 5, B = 7, C = 11;
      for (var y = 0; y < h; y++) for (x = 0; x < w; x++) {
        i = y * w + x; var v = d[i]; if (!v) continue;
        if (x > 0) v = Math.min(v, d[i - 1] + A);
        if (y > 0) {
          v = Math.min(v, d[i - w] + A);
          if (x > 0) v = Math.min(v, d[i - w - 1] + B);
          if (x < w - 1) v = Math.min(v, d[i - w + 1] + B);
          if (y > 1) {
            if (x > 1) v = Math.min(v, d[i - 2 * w - 1] + C);
            if (x < w - 2) v = Math.min(v, d[i - 2 * w + 1] + C);
          }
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
        if (y < h - 2) {
          if (x < w - 1) v = Math.min(v, d[i + 2 * w + 1] + C);
          if (x > 0) v = Math.min(v, d[i + 2 * w - 1] + C);
        }
        d[i] = v;
      }
      var lim = clear / res * 5 + 0.6;
      for (i = 0; i < w * h; i++) if (d[i] <= lim) mask[i] = 1;
    }
    var fill = parseFloat(($('to-fill-gaps') || {}).value) || 0;
    if (fill > 0.05) {
      var fr = Math.max(1, Math.round((fill / 2) / res));
      mask = morph(mask, w, h, fr, true);
      mask = morph(mask, w, h, fr, false);
    }
    scoops.forEach(function (c) {
      var cx = (c.x - ox) / step, cy = (c.y - oy) / step, rr = c.r / step;
      for (var yy = Math.max(0, Math.floor(cy - rr)); yy <= Math.min(h - 1, Math.ceil(cy + rr)); yy++) {
        var dy = yy + 0.5 - cy, dx2 = rr * rr - dy * dy;
        if (dx2 <= 0) continue;
        var dx = Math.sqrt(dx2);
        var a = Math.max(0, Math.ceil(cx - dx - 0.5)), b = Math.min(w - 1, Math.floor(cx + dx - 0.5));
        for (var xx = a; xx <= b; xx++) mask[yy * w + xx] = 1;
      }
    });
    var cont = traceOuter(mask, w, h);
    if (!cont) return;
    var pts = cont.map(function (p) { return [ox + p[0] * step, oy + p[1] * step]; });
    pocketPx = simplifyClosed(pts, 0.25 * PPM);
  }

  // ------------------------------------------------------------ drawing
  // ------------------------------------------------------------ zoom and pan
  // A view maps image pixels to CSS pixels: css = (image - origin) * fit * zoom.
  function makeView() {
    return { zoom: 1, ox: 0, oy: 0, cssW: 1, cssH: 1, fit: 1, dpr: 1, imgW: 1, imgH: 1 };
  }
  function viewScale(v) { return v.fit * v.zoom; }
  function sizeView(canvas, v, imgW, imgH) {
    var cssW = canvas.clientWidth || (canvas.parentElement && canvas.parentElement.clientWidth) || 800;
    if (cssW < 40) cssW = 800;
    var cssH = cssW * imgH / imgW;
    canvas.style.width = '100%';
    canvas.style.height = cssH + 'px';
    var dpr = window.devicePixelRatio || 1;
    var bw = Math.max(1, Math.round(cssW * dpr));
    var bh = Math.max(1, Math.round(cssH * dpr));
    if (canvas.width !== bw || canvas.height !== bh) { canvas.width = bw; canvas.height = bh; }
    v.cssW = cssW; v.cssH = cssH; v.dpr = dpr; v.imgW = imgW; v.imgH = imgH;
    v.fit = cssW / imgW;
    clampView(v);
    return v;
  }
  function shapeBoundsPx() {
    var b = [Infinity, Infinity, -Infinity, -Infinity];
    function add(x, y) {
      if (!isFinite(x) || !isFinite(y)) return;
      if (x < b[0]) b[0] = x;
      if (y < b[1]) b[1] = y;
      if (x > b[2]) b[2] = x;
      if (y > b[3]) b[3] = y;
    }
    outline.forEach(function (p) { add(p[0], p[1]); });
    if (pocketPx) pocketPx.forEach(function (p) { add(p[0], p[1]); });
    scoops.forEach(function (c) {
      add(c.x - c.r, c.y - c.r);
      add(c.x + c.r, c.y + c.r);
    });
    var mags = (window.ToolOutlineMagnets && window.ToolOutlineMagnets.list) ? window.ToolOutlineMagnets.list() : [];
    mags.forEach(function (m) {
      var half = (m.shape === 'block' ? Math.hypot(m.l || 0, m.w || 0) / 2 : (m.d || 6) / 2) * PPM;
      var mx = (+m.x || 0) * PPM, my = (+m.y || 0) * PPM;
      add(mx - half, my - half);
      add(mx + half, my + half);
    });
    return b[0] <= b[2] && b[1] <= b[3] ? b : null;
  }
  function viewBounds(v) {
    var b = [0, 0, v.imgW, v.imgH];
    if (v === editView) {
      var sb = shapeBoundsPx();
      if (sb) {
        var pad = 12 * PPM;
        b[0] = Math.min(b[0], sb[0] - pad);
        b[1] = Math.min(b[1], sb[1] - pad);
        b[2] = Math.max(b[2], sb[2] + pad);
        b[3] = Math.max(b[3], sb[3] + pad);
      }
    }
    return b;
  }
  function viewMinZoom(v, b) {
    var spanW = Math.max(1, b[2] - b[0]);
    var spanH = Math.max(1, b[3] - b[1]);
    return Math.min(1, v.imgW / spanW, v.imgH / spanH);
  }
  function clampView(v) {
    var b = viewBounds(v);
    var minZ = viewMinZoom(v, b);
    v.zoom = Math.max(minZ, Math.min(12, v.zoom));
    var vs = viewScale(v);
    var visW = v.cssW / vs, visH = v.cssH / vs;
    var spanW = b[2] - b[0], spanH = b[3] - b[1];
    if (visW >= spanW - 0.01) v.ox = b[0] + (spanW - visW) / 2;
    else v.ox = Math.max(b[0], Math.min(b[2] - visW, v.ox));
    if (visH >= spanH - 0.01) v.oy = b[1] + (spanH - visH) / 2;
    else v.oy = Math.max(b[1], Math.min(b[3] - visH, v.oy));
  }
  function cssPoint(canvas, ev) {
    var r = canvas.getBoundingClientRect();
    return [ev.clientX - r.left, ev.clientY - r.top];
  }
  function viewToImage(v, css) {
    var vs = viewScale(v);
    return [css[0] / vs + v.ox, css[1] / vs + v.oy];
  }
  function viewToCss(v, img) {
    var vs = viewScale(v);
    return [(img[0] - v.ox) * vs, (img[1] - v.oy) * vs];
  }
  function zoomViewAt(v, css, nextZoom) {
    var img = viewToImage(v, css);
    var minZ = viewMinZoom(v, viewBounds(v));
    v.zoom = Math.max(minZ, Math.min(12, nextZoom));
    var vs = viewScale(v);
    v.ox = img[0] - css[0] / vs;
    v.oy = img[1] - css[1] / vs;
    clampView(v);
  }
  function fitViewToBox(v, bx0, by0, bx1, by1) {
    var bw = Math.max(1, bx1 - bx0), bh = Math.max(1, by1 - by0);
    var pad = Math.max(8 * PPM, Math.max(bw, bh) * 0.08);
    var tw = bw + 2 * pad, th = bh + 2 * pad;
    var targetVs = Math.min(v.cssW / tw, v.cssH / th);
    var b = viewBounds(v);
    var minZ = viewMinZoom(v, b);
    v.zoom = Math.max(minZ, Math.min(12, targetVs / (v.fit || 1)));
    var vs = viewScale(v);
    v.ox = (bx0 + bx1) / 2 - (v.cssW / vs) / 2;
    v.oy = (by0 + by1) / 2 - (v.cssH / vs) / 2;
    clampView(v);
  }
  function fitEditToShape() {
    if (!rect) return;
    sizeView(editCanvas, editView, rect.w, rect.h);
    var sb = shapeBoundsPx();
    if (sb) fitViewToBox(editView, sb[0], sb[1], sb[2], sb[3]);
    else { editView.zoom = 1; editView.ox = 0; editView.oy = 0; clampView(editView); }
  }
  function fitView(v) {
    if (v === editView && rect) {
      sizeView(editCanvas, editView, rect.w, rect.h);
      var sb = shapeBoundsPx();
      if (sb && !rect.isPhoto) {
        fitViewToBox(editView, sb[0], sb[1], sb[2], sb[3]);
        return;
      }
      if (sb && (sb[0] < 0 || sb[1] < 0 || sb[2] > rect.w || sb[3] > rect.h)) {
        fitViewToBox(editView, Math.min(0, sb[0]), Math.min(0, sb[1]), Math.max(rect.w, sb[2]), Math.max(rect.h, sb[3]));
        return;
      }
    }
    v.zoom = 1; v.ox = 0; v.oy = 0; clampView(v);
  }
  function panView(v, dxCss, dyCss) {
    var vs = viewScale(v);
    v.ox -= dxCss / vs;
    v.oy -= dyCss / vs;
    clampView(v);
  }
  function applyImageTransform(ctx, v) {
    var vs = viewScale(v);
    ctx.setTransform(v.dpr * vs, 0, 0, v.dpr * vs, -v.ox * vs * v.dpr, -v.oy * vs * v.dpr);
  }
  function applyScreenTransform(ctx, v) {
    ctx.setTransform(v.dpr, 0, 0, v.dpr, 0, 0);
  }
  function zoomLabel(v) { return Math.round(v.zoom * 100) + '%'; }

  function installZoomBar(canvas, id, title) {
    if (!canvas || !canvas.parentElement || document.getElementById(id + '-in')) return;
    var bar = document.createElement('div');
    bar.className = 'to-tools to-zoom-bar';
    bar.innerHTML = '<span class="small muted">' + title + '</span>'
      + '<button type="button" class="btn secondary" id="' + id + '-out" title="Zoom out">−</button>'
      + '<button type="button" class="btn secondary" id="' + id + '-in" title="Zoom in">+</button>'
      + '<button type="button" class="btn secondary" id="' + id + '-fit" title="Fit (0)">Fit</button>'
      + '<span class="small" id="' + id + '-label">100%</span>'
      + '<span class="small muted">Wheel zooms. Drag empty space, middle-drag, or Space+drag to pan. Pinch to zoom.</span>';
    canvas.parentElement.parentElement.insertBefore(bar, canvas.parentElement);
  }

  var spacePan = false;
  var hoverCanvas = null;
  function typingTarget(el) {
    if (!el) return false;
    var t = el.tagName;
    return t === 'INPUT' || t === 'TEXTAREA' || t === 'SELECT' || el.isContentEditable;
  }

  var photoView = makeView();
  var editView = makeView();
  function photoBaseSize() {
    var W = Math.min(1000, photo.width);
    photoScale = W / photo.width;
    return { w: W, h: Math.round(photo.height * photoScale) };
  }
  function drawPhoto() {
    var ctx = photoCanvas.getContext('2d');
    if (!photo) {
      photoCanvas.style.height = '';
      photoCanvas.width = 800; photoCanvas.height = 500;
      ctx.setTransform(1, 0, 0, 1, 0, 0);
      ctx.fillStyle = '#f3f4f6'; ctx.fillRect(0, 0, 800, 500);
      ctx.fillStyle = '#6b7280'; ctx.font = '22px sans-serif'; ctx.textAlign = 'center';
      ctx.fillText('Choose a photo of the tool on paper', 400, 250);
      return;
    }
    var base = photoBaseSize();
    sizeView(photoCanvas, photoView, base.w, base.h);
    applyScreenTransform(ctx, photoView);
    ctx.fillStyle = '#f3f4f6'; ctx.fillRect(0, 0, photoView.cssW, photoView.cssH);
    applyImageTransform(ctx, photoView);
    ctx.drawImage(photo, 0, 0, base.w, base.h);
    var vs = viewScale(photoView);
    if (corners) {
      ctx.strokeStyle = '#22c55e'; ctx.lineWidth = 2 / vs;
      ctx.beginPath();
      corners.forEach(function (p, i) { var x = p[0] * photoScale, y = p[1] * photoScale; if (i) ctx.lineTo(x, y); else ctx.moveTo(x, y); });
      ctx.closePath(); ctx.stroke();
      var names = ['1', '2', '3', '4'];
      applyScreenTransform(ctx, photoView);
      corners.forEach(function (p, i) {
        var c = viewToCss(photoView, [p[0] * photoScale, p[1] * photoScale]);
        ctx.beginPath(); ctx.arc(c[0], c[1], 11, 0, Math.PI * 2);
        ctx.fillStyle = 'rgba(34,197,94,0.35)'; ctx.fill();
        ctx.strokeStyle = '#15803d'; ctx.lineWidth = 2; ctx.stroke();
        ctx.fillStyle = '#052e16'; ctx.font = 'bold 12px sans-serif'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        ctx.fillText(names[i], c[0], c[1]);
      });
    }
    var lab = document.getElementById('to-photo-zoom-label');
    if (lab) lab.textContent = zoomLabel(photoView);
    drawMinimap(ctx, photoView, photo, base.w, base.h);
  }

  function gridStepMm(viewScalePx) {
    var pxPerMm = viewScalePx * PPM;
    if (pxPerMm * 1 >= 16) return 1;
    if (pxPerMm * 5 >= 22) return 5;
    return 10;
  }
  function drawMinimap(ctx, v, src, imgW, imgH) {
    if (!src || v.zoom <= 1.01) return;
    applyScreenTransform(ctx, v);
    var mw = Math.min(120, v.cssW * 0.28);
    var mh = mw * imgH / imgW;
    var x0 = v.cssW - mw - 8, y0 = v.cssH - mh - 8;
    ctx.save();
    ctx.globalAlpha = 0.92;
    ctx.fillStyle = '#fff'; ctx.fillRect(x0 - 2, y0 - 2, mw + 4, mh + 4);
    ctx.drawImage(src, x0, y0, mw, mh);
    var vs = viewScale(v);
    var vx = x0 + (v.ox / imgW) * mw;
    var vy = y0 + (v.oy / imgH) * mh;
    var vw = (v.cssW / vs) / imgW * mw;
    var vh = (v.cssH / vs) / imgH * mh;
    ctx.strokeStyle = '#dc2626'; ctx.lineWidth = 1.5;
    ctx.strokeRect(vx, vy, vw, vh);
    ctx.restore();
  }
  function drawEdit() {
    var ctx = editCanvas.getContext('2d');
    if (!rect) {
      editCanvas.style.height = '';
      editCanvas.width = 800; editCanvas.height = 600;
      ctx.setTransform(1, 0, 0, 1, 0, 0);
      ctx.fillStyle = '#f3f4f6'; ctx.fillRect(0, 0, 800, 600);
      ctx.fillStyle = '#6b7280'; ctx.font = '22px sans-serif'; ctx.textAlign = 'center';
      ctx.fillText('The flattened photo and outline appear here', 400, 300);
      return;
    }
    sizeView(editCanvas, editView, rect.w, rect.h);
    applyScreenTransform(ctx, editView);
    ctx.fillStyle = '#e5e7eb'; ctx.fillRect(0, 0, editView.cssW, editView.cssH);
    applyImageTransform(ctx, editView);
    ctx.drawImage(rect.canvas, 0, 0);
    var vs = viewScale(editView);
    var step = gridStepMm(vs);
    var vb = viewBounds(editView);
    var gx0 = Math.floor(vb[0] / PPM / step) * step, gx1 = Math.ceil(vb[2] / PPM / step) * step;
    var gy0 = Math.floor(vb[1] / PPM / step) * step, gy1 = Math.ceil(vb[3] / PPM / step) * step;
    ctx.lineWidth = 1 / vs;
    for (var mm = gx0; mm <= gx1 + 0.01; mm += step) {
      var major = Math.abs(mm / (step >= 10 ? 50 : (step >= 5 ? 10 : 5)) - Math.round(mm / (step >= 10 ? 50 : (step >= 5 ? 10 : 5)))) < 1e-6;
      ctx.strokeStyle = major ? 'rgba(37,99,235,0.45)' : 'rgba(37,99,235,0.22)';
      ctx.beginPath(); ctx.moveTo(mm * PPM, gy0 * PPM); ctx.lineTo(mm * PPM, gy1 * PPM); ctx.stroke();
    }
    for (mm = gy0; mm <= gy1 + 0.01; mm += step) {
      var majorY = Math.abs(mm / (step >= 10 ? 50 : (step >= 5 ? 10 : 5)) - Math.round(mm / (step >= 10 ? 50 : (step >= 5 ? 10 : 5)))) < 1e-6;
      ctx.strokeStyle = majorY ? 'rgba(37,99,235,0.45)' : 'rgba(37,99,235,0.22)';
      ctx.beginPath(); ctx.moveTo(gx0 * PPM, mm * PPM); ctx.lineTo(gx1 * PPM, mm * PPM); ctx.stroke();
    }
    function poly(pts, close) {
      ctx.beginPath();
      pts.forEach(function (p, i) { if (i) ctx.lineTo(p[0], p[1]); else ctx.moveTo(p[0], p[1]); });
      if (close) ctx.closePath();
    }
    if (pocketPx) {
      poly(pocketPx, true);
      ctx.fillStyle = 'rgba(59,130,246,0.18)'; ctx.fill();
      ctx.strokeStyle = '#1d4ed8'; ctx.lineWidth = 2 / vs; ctx.stroke();
    }
    scoops.forEach(function (c, si) {
      ctx.beginPath(); ctx.arc(c.x, c.y, c.r, 0, Math.PI * 2);
      ctx.strokeStyle = si === selectedScoop ? '#9f1239' : '#dc2626'; ctx.lineWidth = (si === selectedScoop ? 3 : 2) / vs; ctx.stroke();
      ctx.fillStyle = 'rgba(220,38,38,0.12)'; ctx.fill();
    });
    if (outline.length) {
      poly(outline, true);
      ctx.setLineDash([6 / vs, 4 / vs]); ctx.strokeStyle = '#111827'; ctx.lineWidth = 1.5 / vs; ctx.stroke(); ctx.setLineDash([]);
    }
    if (window.ToolOutlineAfterDraw) window.ToolOutlineAfterDraw(ctx, vs);

    // Handles and labels in screen pixels so they stay the same size at any zoom.
    applyScreenTransform(ctx, editView);
    var labelEvery = step >= 10 ? 50 : (step >= 5 ? 10 : 5);
    ctx.fillStyle = 'rgba(30,64,175,0.9)'; ctx.font = '11px sans-serif'; ctx.textAlign = 'left'; ctx.textBaseline = 'alphabetic';
    var lx0 = Math.ceil(gx0 / labelEvery) * labelEvery;
    for (mm = lx0; mm <= gx1 + 0.01; mm += labelEvery) {
      if (Math.abs(mm) < 1e-6 && gx0 === 0) continue;
      var lx = viewToCss(editView, [mm * PPM, 0]);
      if (lx[0] < -20 || lx[0] > editView.cssW + 20) continue;
      ctx.fillText(String(+mm.toFixed(1)), lx[0] + 2, 12);
    }
    var ly0 = Math.ceil(gy0 / labelEvery) * labelEvery;
    for (mm = ly0; mm <= gy1 + 0.01; mm += labelEvery) {
      if (Math.abs(mm) < 1e-6 && gy0 === 0) continue;
      var ly = viewToCss(editView, [0, mm * PPM]);
      if (ly[1] < -10 || ly[1] > editView.cssH + 10) continue;
      ctx.fillText(String(+mm.toFixed(1)), 3, ly[1] - 2);
    }
    ctx.fillText('grid ' + step + ' mm', 4, editView.cssH - 6);
    scoops.forEach(function (c, si) {
      var cc = viewToCss(editView, [c.x, c.y]);
      ctx.beginPath(); ctx.arc(cc[0], cc[1], 4, 0, Math.PI * 2); ctx.fillStyle = '#dc2626'; ctx.fill();
      if (si === selectedScoop) {
        var hc = viewToCss(editView, [c.x + c.r, c.y]);
        ctx.fillStyle = '#fff'; ctx.strokeStyle = '#9f1239'; ctx.lineWidth = 2;
        ctx.fillRect(hc[0] - 6, hc[1] - 6, 12, 12); ctx.strokeRect(hc[0] - 6, hc[1] - 6, 12, 12);
      }
    });
    outline.forEach(function (p) {
      var c = viewToCss(editView, p);
      ctx.beginPath(); ctx.arc(c[0], c[1], 5, 0, Math.PI * 2);
      ctx.fillStyle = '#f59e0b'; ctx.fill(); ctx.strokeStyle = '#78350f'; ctx.lineWidth = 1.5; ctx.stroke();
    });
    var lab = document.getElementById('to-edit-zoom-label');
    if (lab) lab.textContent = zoomLabel(editView);
    drawMinimap(ctx, editView, rect.canvas, rect.w, rect.h);
  }

  // ------------------------------------------------------------ state sync
  function snapshot() {
    undoStack.push(JSON.stringify({ outline: outline, scoops: scoops }));
    if (undoStack.length > 60) undoStack.shift();
  }
  function syncFields() {
    if (rect) {
      outlineField.value = JSON.stringify(outline.map(function (p) { return [+(p[0] / PPM).toFixed(3), +(p[1] / PPM).toFixed(3)]; }));
      scoopsField.value = JSON.stringify(scoops.map(function (c) { return { x: +(c.x / PPM).toFixed(3), y: +(c.y / PPM).toFixed(3), r: +(c.r / PPM).toFixed(3) }; }));
    }
    if (corners) cornersField.value = JSON.stringify(corners.map(function (p) { return [+p[0].toFixed(1), +p[1].toFixed(1)]; }));
    detailField.value = detailEl.value;
  }
  var refreshTimer = null;
  var previewAbort = null;
  var previewSeq = 0;
  var lastPreviewHash = '';
  var previewRecent = [];
  function formParamHash(fd) {
    var parts = [];
    fd.forEach(function (v, k) {
      if (k === 'csrf' || k === 'image' || k === 'project_slug' || k === 'commit_message' || k === 'action') return;
      if (typeof v === 'string') parts.push(k + '=' + v);
    });
    parts.sort();
    return parts.join('&');
  }
  function previewRateOk() {
    var now = Date.now();
    previewRecent = previewRecent.filter(function (t) { return now - t < 60000; });
    if (previewRecent.length >= 20) return false;
    previewRecent.push(now);
    return true;
  }
  function applyAutoname(an) {
    if (!an) return;
    var nameEl = form.querySelector('[name="project_slug"]'), msgEl = form.querySelector('[name="commit_message"]');
    if (!nameEl || !msgEl) return;
    if (nameEl.getAttribute('data-auto') === '1' && an.slug) nameEl.value = an.slug;
    if (msgEl.getAttribute('data-auto') === '1' && an.message) msgEl.value = an.message;
  }
  var renderedPreview = false;
  function markRenderStale() {
    if (!renderedPreview) return;
    var img = $('to-render-img'), st = $('to-render-stale');
    if (img) img.style.opacity = '0.45';
    if (st) st.hidden = false;
  }
  window.addEventListener('cad-bin-preview', function (e) {
    var img = $('to-render-img');
    var st = $('to-render-stale');
    var hint = $('to-render-hint');
    if (!img || !e.detail || !e.detail.preview) return;
    img.hidden = false;
    img.style.opacity = '1';
    img.src = e.detail.preview + (e.detail.preview.indexOf('?') >= 0 ? '&' : '?') + 't=' + Date.now();
    if (st) st.hidden = true;
    if (hint) hint.hidden = true;
    renderedPreview = true;
    var box = $('to-render');
    if (box && typeof box.scrollIntoView === 'function') {
      try { box.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (err) {}
    }
  });
  function changed(serverToo) {
    markRenderStale();
    pocketPreview();
    drawEdit();
    syncFields();
    if (serverToo !== false) {
      clearTimeout(refreshTimer);
      refreshTimer = setTimeout(serverPreview, 500);
    }
    if (outline.length) {
      var bb = bbox(outline);
      editStatus.textContent = outline.length + ' outline points. Traced size ' + ((bb[2] - bb[0]) / PPM).toFixed(1) + ' × ' + ((bb[3] - bb[1]) / PPM).toFixed(1) + ' mm' + (scoops.length ? ', ' + scoops.length + ' finger scoop' + (scoops.length === 1 ? '' : 's') : '') + '.';
    }
  }
  function bbox(pts) {
    var b = [Infinity, Infinity, -Infinity, -Infinity];
    pts.forEach(function (p) { b[0] = Math.min(b[0], p[0]); b[1] = Math.min(b[1], p[1]); b[2] = Math.max(b[2], p[0]); b[3] = Math.max(b[3], p[1]); });
    return b;
  }

  function serverPreview() {
    if (outline.length < 3) return;
    var modeEl = $('to-layout-mode');
    if (modeEl && modeEl.value === 'multi') return;
    var fd = new FormData(form);
    fd.set('action', 'preview');
    var hash = formParamHash(fd);
    if (hash === lastPreviewHash) return;
    if (!previewRateOk()) return;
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
        if (o.svg) $('to-svg').innerHTML = o.svg;
        if (o.rows) $('to-spec').innerHTML = o.rows;
        var notes = '';
        (o.errors || []).forEach(function (e) { notes += '<p class="flash err">' + esc(e) + '</p>'; });
        (o.warnings || []).forEach(function (e) { notes += '<p class="flash warn">' + esc(e) + '</p>'; });
        $('to-live-notes').innerHTML = notes;
        if (o.autoname) applyAutoname(o.autoname);
      }).catch(function () { if (mine === previewSeq) previewAbort = null; });
  }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  function storeImage() {
    if (!rect) return;
    var c = document.createElement('canvas');
    var s = Math.min(1, 2.5 / PPM);
    c.width = Math.round(rect.w * s); c.height = Math.round(rect.h * s);
    c.getContext('2d').drawImage(rect.canvas, 0, 0, c.width, c.height);
    imageField.value = c.toDataURL('image/jpeg', 0.72);
  }

  // ------------------------------------------------------------ events: photo
  function canvasPoint(canvas, ev) {
    var r = canvas.getBoundingClientRect();
    return [(ev.clientX - r.left) * canvas.width / r.width, (ev.clientY - r.top) * canvas.height / r.height];
  }
  $('to-file').addEventListener('change', function (e) {
    var f = e.target.files && e.target.files[0];
    if (!f) return;
    var url = URL.createObjectURL(f);
    var img = new Image();
    img.onload = function () {
      photo = img;
      var det = detectPaper();
      corners = det ? det.corners : [[img.width * 0.1, img.height * 0.1], [img.width * 0.9, img.height * 0.1], [img.width * 0.9, img.height * 0.9], [img.width * 0.1, img.height * 0.9]];
      drawPhoto();
      photoStatus.textContent = det ? 'Paper corners detected (' + Math.round(det.fraction * 100) + '% of the photo). Drag any corner that is off, then click Flatten and trace.' : 'Could not detect the paper. Drag the four handles onto the paper corners.';
      URL.revokeObjectURL(url);
    };
    img.onerror = function () { photoStatus.textContent = 'That file could not be opened as an image. If it is an iPhone HEIC photo, export it as JPEG.'; };
    img.src = url;
  });
  $('to-redetect').addEventListener('click', function () {
    if (!photo) { photoStatus.textContent = 'Choose a photo first.'; return; }
    var det = detectPaper();
    if (det) { corners = det.corners; photoStatus.textContent = 'Paper corners detected again.'; }
    else photoStatus.textContent = 'Could not detect the paper. Drag the handles onto the corners.';
    drawPhoto();
  });
  var dragCorner = -1;
  var photoPtrs = {};
  var photoGesture = null;
  var photoPan = null;
  function photoImagePoint(ev) {
    return viewToImage(photoView, cssPoint(photoCanvas, ev));
  }
  function photoTouchCount() {
    return Object.keys(photoPtrs).filter(function (k) { return photoPtrs[k].touch; }).length;
  }
  photoCanvas.addEventListener('pointerdown', function (ev) {
    if (!photo) return;
    photoPtrs[ev.pointerId] = { x: ev.clientX, y: ev.clientY, touch: ev.pointerType === 'touch' };
    if (photoTouchCount() >= 2) {
      dragCorner = -1; photoPan = null;
      var ids = Object.keys(photoPtrs).filter(function (k) { return photoPtrs[k].touch; });
      var a = photoPtrs[ids[0]], b = photoPtrs[ids[1]];
      var rectb = photoCanvas.getBoundingClientRect();
      photoGesture = { dist: Math.hypot(a.x - b.x, a.y - b.y), zoom: photoView.zoom, mid: [(a.x + b.x) / 2 - rectb.left, (a.y + b.y) / 2 - rectb.top] };
      photoGesture.img = viewToImage(photoView, photoGesture.mid);
      ev.preventDefault();
      return;
    }
    var css = cssPoint(photoCanvas, ev);
    var p = viewToImage(photoView, css);
    var best = -1, bd = 18 / viewScale(photoView);
    if (corners) corners.forEach(function (c, i) { var d = Math.hypot(c[0] * photoScale - p[0], c[1] * photoScale - p[1]); if (d < bd) { bd = d; best = i; } });
    var wantPan = ev.button === 1 || spacePan || (best < 0 && ev.pointerType !== 'touch');
    if (wantPan) {
      photoPan = { x: css[0], y: css[1], ox: photoView.ox, oy: photoView.oy };
      try { photoCanvas.setPointerCapture(ev.pointerId); } catch (e) {} ev.preventDefault();
      return;
    }
    if (best >= 0 && ev.button !== 1) { dragCorner = best; try { photoCanvas.setPointerCapture(ev.pointerId); } catch (e) {} ev.preventDefault(); }
  });
  photoCanvas.addEventListener('pointermove', function (ev) {
    if (photoPtrs[ev.pointerId]) { photoPtrs[ev.pointerId].x = ev.clientX; photoPtrs[ev.pointerId].y = ev.clientY; }
    if (photoGesture && photoTouchCount() >= 2) {
      var ids = Object.keys(photoPtrs).filter(function (k) { return photoPtrs[k].touch; });
      var a = photoPtrs[ids[0]], b = photoPtrs[ids[1]];
      var rectb = photoCanvas.getBoundingClientRect();
      var mid = [(a.x + b.x) / 2 - rectb.left, (a.y + b.y) / 2 - rectb.top];
      var dist = Math.hypot(a.x - b.x, a.y - b.y);
      photoView.zoom = Math.max(1, Math.min(12, photoGesture.zoom * (dist / Math.max(1, photoGesture.dist))));
      var vs = viewScale(photoView);
      photoView.ox = photoGesture.img[0] - mid[0] / vs;
      photoView.oy = photoGesture.img[1] - mid[1] / vs;
      clampView(photoView);
      drawPhoto();
      ev.preventDefault();
      return;
    }
    if (photoPan) {
      var css = cssPoint(photoCanvas, ev);
      var vs2 = viewScale(photoView);
      photoView.ox = photoPan.ox - (css[0] - photoPan.x) / vs2;
      photoView.oy = photoPan.oy - (css[1] - photoPan.y) / vs2;
      clampView(photoView);
      drawPhoto();
      return;
    }
    if (dragCorner < 0) return;
    var p = photoImagePoint(ev);
    corners[dragCorner] = [Math.max(0, Math.min(photo.width, p[0] / photoScale)), Math.max(0, Math.min(photo.height, p[1] / photoScale))];
    drawPhoto();
  });
  function photoPointerEnd(ev) {
    if (ev && photoPtrs[ev.pointerId]) delete photoPtrs[ev.pointerId];
    if (photoTouchCount() < 2) photoGesture = null;
    if (photoPan) photoPan = null;
    if (dragCorner >= 0) { dragCorner = -1; syncFields(); }
  }
  photoCanvas.addEventListener('pointerup', photoPointerEnd);
  photoCanvas.addEventListener('pointercancel', photoPointerEnd);
  photoCanvas.addEventListener('wheel', function (ev) {
    if (!photo) return;
    ev.preventDefault();
    var css = cssPoint(photoCanvas, ev);
    zoomViewAt(photoView, css, photoView.zoom * Math.exp(-ev.deltaY * 0.0018));
    drawPhoto();
  }, { passive: false });

  function runTrace(keepScoops) {
    if (!photo) { photoStatus.textContent = 'Choose a photo first.'; return; }
    photoStatus.textContent = 'Flattening…';
    setTimeout(function () {
      if (!flatten()) return;
      var seg = segment();
      if (!seg || seg.error) { photoStatus.textContent = (seg && seg.error) || 'Tracing failed.'; rect = rect; drawEdit(); return; }
      rawContour = seg.contour;
      undoStack = [];
      if (!keepScoops) scoops = [];
      autoTrace();
      storeImage();
      photoStatus.textContent = 'Flattened to ' + rect.pw.toFixed(1) + ' × ' + rect.ph.toFixed(1) + ' mm at ' + PPM + ' px/mm and traced the tool.';
      changed();
      fitView(editView);
      drawEdit();
    }, 20);
  }
  $('to-flatten').addEventListener('click', function () { runTrace(false); });
  $('to-paper').addEventListener('change', function () { if (photo) runTrace(true); });

  detailEl.addEventListener('change', function () {
    if (!rawContour) return;
    snapshot();
    autoTrace();
    changed();
  });
  $('to-reset').addEventListener('click', function () {
    if (!autoOutline.length) return;
    snapshot();
    outline = autoOutline.map(function (p) { return [p[0], p[1]]; });
    changed();
  });
  $('to-undo').addEventListener('click', function () {
    if (!undoStack.length) return;
    var s = JSON.parse(undoStack.pop());
    outline = s.outline; scoops = s.scoops;
    changed();
  });

  // scoops
  var selectedScoop = -1;
  function scoopDiameterMm() {
    var v = parseFloat(($('to-scoop-diameter') || {}).value);
    if (!isFinite(v)) v = 16;
    return Math.max(4, Math.min(60, v));
  }
  function scoopRadiusPx() { return scoopDiameterMm() / 2 * PPM; }
  $('to-scoop-add').addEventListener('click', function () {
    if (!rect || outline.length < 3) return;
    snapshot();
    var b = bbox(outline);
    scoops.push({ x: (b[0] + b[2]) / 2, y: b[3], r: scoopRadiusPx() });
    changed();
  });
  $('to-scoop-auto').addEventListener('click', function () {
    if (!rect || outline.length < 3) return;
    snapshot();
    // widest point: scan horizontal and vertical chords, pick the longest chord, put scoops on both ends? one at the widest side.
    var b = bbox(outline);
    var best = null;
    function chords(horizontal) {
      var lo = horizontal ? b[1] : b[0], hi = horizontal ? b[3] : b[2];
      for (var t = lo; t <= hi; t += PPM) {
        var xs = [];
        var n = outline.length;
        for (var i = 0, j = n - 1; i < n; j = i++) {
          var a = outline[i], c = outline[j];
          var ai = horizontal ? a[1] : a[0], ci = horizontal ? c[1] : c[0];
          if ((ai > t) !== (ci > t)) {
            var f = (t - ai) / (ci - ai);
            xs.push(horizontal ? a[0] + f * (c[0] - a[0]) : a[1] + f * (c[1] - a[1]));
          }
        }
        xs.sort(function (p, q) { return p - q; });
        for (var k = 0; k + 1 < xs.length; k += 2) {
          var wdt = xs[k + 1] - xs[k];
          if (!best || wdt > best.w) best = { w: wdt, horizontal: horizontal, t: t, a: xs[k], b: xs[k + 1] };
        }
      }
    }
    chords(true); chords(false);
    if (best) {
      var r = scoopRadiusPx();
      if (best.horizontal) scoops.push({ x: best.b, y: best.t, r: r });
      else scoops.push({ x: best.t, y: best.b, r: r });
    }
    changed();
  });
  $('to-scoop-clear').addEventListener('click', function () {
    if (!scoops.length) return;
    snapshot(); scoops = []; changed();
  });

  // editor pointer
  var drag = null;
  var editPtrs = {};
  var editGesture = null;
  var editPan = null;
  function editImagePoint(ev) { return viewToImage(editView, cssPoint(editCanvas, ev)); }
  function editTouchCount() {
    return Object.keys(editPtrs).filter(function (k) { return editPtrs[k].touch; }).length;
  }
  function hitPoint(p) {
    var best = -1, bd = 12 / viewScale(editView);
    outline.forEach(function (q, i) { var d = Math.hypot(q[0] - p[0], q[1] - p[1]); if (d < bd) { bd = d; best = i; } });
    return best;
  }
  function hitScoop(p) {
    var vs = viewScale(editView);
    for (var i = scoops.length - 1; i >= 0; i--) {
      var c = scoops[i];
      var d = Math.hypot(c.x - p[0], c.y - p[1]);
      if (d < 12 / vs || Math.abs(d - c.r) < 6 / vs) return i;
    }
    return -1;
  }
  function nearestEdge(p) {
    var best = -1, bd = 10 / viewScale(editView), bp = null;
    var n = outline.length;
    for (var i = 0; i < n; i++) {
      var a = outline[i], b = outline[(i + 1) % n];
      var dx = b[0] - a[0], dy = b[1] - a[1];
      var L = dx * dx + dy * dy;
      var t = L ? Math.max(0, Math.min(1, ((p[0] - a[0]) * dx + (p[1] - a[1]) * dy) / L)) : 0;
      var q = [a[0] + t * dx, a[1] + t * dy];
      var d = Math.hypot(q[0] - p[0], q[1] - p[1]);
      if (d < bd) { bd = d; best = i; bp = q; }
    }
    return best < 0 ? null : { index: best, point: bp };
  }
  editCanvas.addEventListener('contextmenu', function (ev) {
    ev.preventDefault();
    if (!rect) return;
    var p = editImagePoint(ev);
    var i = hitPoint(p);
    if (i >= 0 && outline.length > 3) { snapshot(); outline.splice(i, 1); changed(); return; }
    var s = hitScoop(p);
    if (s >= 0) { snapshot(); scoops.splice(s, 1); changed(); }
  });
  editCanvas.addEventListener('pointerdown', function (ev) {
    if (!rect || ev.button === 2) return;
    editPtrs[ev.pointerId] = { x: ev.clientX, y: ev.clientY, touch: ev.pointerType === 'touch' };
    if (editTouchCount() >= 2) {
      drag = null; editPan = null;
      var ids = Object.keys(editPtrs).filter(function (k) { return editPtrs[k].touch; });
      var a = editPtrs[ids[0]], b = editPtrs[ids[1]];
      var rb = editCanvas.getBoundingClientRect();
      var mid = [(a.x + b.x) / 2 - rb.left, (a.y + b.y) / 2 - rb.top];
      editGesture = { dist: Math.hypot(a.x - b.x, a.y - b.y), zoom: editView.zoom, img: viewToImage(editView, mid) };
      ev.preventDefault();
      return;
    }
    var p = editImagePoint(ev);
    var i = hitPoint(p);
    if (i >= 0 && ev.altKey) {
      if (outline.length > 3) { snapshot(); outline.splice(i, 1); changed(); }
      ev.preventDefault();
      return;
    }
    var css = cssPoint(editCanvas, ev);
    if (ev.button === 1 || spacePan) {
      editPan = { x: css[0], y: css[1], ox: editView.ox, oy: editView.oy };
      try { editCanvas.setPointerCapture(ev.pointerId); } catch (e) {} ev.preventDefault();
      return;
    }
    if (i >= 0) { snapshot(); drag = { type: 'pt', i: i }; try { editCanvas.setPointerCapture(ev.pointerId); } catch (e) {} ev.preventDefault(); return; }
    var s = hitScoop(p);
    if (s >= 0) {
      snapshot();
      selectedScoop = s;
      var c = scoops[s];
      var d = Math.hypot(c.x - p[0], c.y - p[1]);
      var hc = viewToCss(editView, [c.x + c.r, c.y]);
      var onHandle = Math.hypot(css[0] - hc[0], css[1] - hc[1]) < 12;
      var vs = viewScale(editView);
      drag = { type: (onHandle || (Math.abs(d - c.r) < 6 / vs && d > 12 / vs)) ? 'scoop-r' : 'scoop', i: s };
      if ($('to-scoop-diameter')) $('to-scoop-diameter').value = (c.r / PPM * 2).toFixed(1);
      drawEdit();
      try { editCanvas.setPointerCapture(ev.pointerId); } catch (e) {} ev.preventDefault();
      return;
    }
    if (selectedScoop >= 0) { selectedScoop = -1; drawEdit(); }
    if (ev.pointerType !== 'touch') {
      editPan = { x: css[0], y: css[1], ox: editView.ox, oy: editView.oy };
      try { editCanvas.setPointerCapture(ev.pointerId); } catch (e) {} ev.preventDefault();
    }
  });
  editCanvas.addEventListener('pointermove', function (ev) {
    if (editPtrs[ev.pointerId]) { editPtrs[ev.pointerId].x = ev.clientX; editPtrs[ev.pointerId].y = ev.clientY; }
    if (editGesture && editTouchCount() >= 2) {
      var ids = Object.keys(editPtrs).filter(function (k) { return editPtrs[k].touch; });
      var a = editPtrs[ids[0]], b = editPtrs[ids[1]];
      var rb = editCanvas.getBoundingClientRect();
      var mid = [(a.x + b.x) / 2 - rb.left, (a.y + b.y) / 2 - rb.top];
      var dist = Math.hypot(a.x - b.x, a.y - b.y);
      var minEz = viewMinZoom(editView, viewBounds(editView));
      editView.zoom = Math.max(minEz, Math.min(12, editGesture.zoom * (dist / Math.max(1, editGesture.dist))));
      var vs = viewScale(editView);
      editView.ox = editGesture.img[0] - mid[0] / vs;
      editView.oy = editGesture.img[1] - mid[1] / vs;
      clampView(editView);
      drawEdit();
      ev.preventDefault();
      return;
    }
    if (editPan) {
      var css = cssPoint(editCanvas, ev);
      var vs2 = viewScale(editView);
      editView.ox = editPan.ox - (css[0] - editPan.x) / vs2;
      editView.oy = editPan.oy - (css[1] - editPan.y) / vs2;
      clampView(editView);
      drawEdit();
      return;
    }
    if (!drag) return;
    var p = editImagePoint(ev);
    if (drag.type === 'pt') outline[drag.i] = p;
    else if (drag.type === 'scoop') { scoops[drag.i].x = p[0]; scoops[drag.i].y = p[1]; }
    else if (drag.type === 'scoop-r') { var c = scoops[drag.i]; c.r = Math.max(2 * PPM, Math.min(30 * PPM, Math.hypot(c.x - p[0], c.y - p[1]))); if ($('to-scoop-diameter')) $('to-scoop-diameter').value = (c.r / PPM * 2).toFixed(1); }
    pocketPreview(); drawEdit();
  });
  function editPointerEnd(ev) {
    if (ev && editPtrs[ev.pointerId]) delete editPtrs[ev.pointerId];
    if (editTouchCount() < 2) editGesture = null;
    if (editPan) editPan = null;
    if (drag) { drag = null; changed(); }
  }
  editCanvas.addEventListener('pointerup', editPointerEnd);
  editCanvas.addEventListener('pointercancel', editPointerEnd);
  editCanvas.addEventListener('wheel', function (ev) {
    if (!rect) return;
    ev.preventDefault();
    zoomViewAt(editView, cssPoint(editCanvas, ev), editView.zoom * Math.exp(-ev.deltaY * 0.0018));
    drawEdit();
  }, { passive: false });
  editCanvas.addEventListener('dblclick', function (ev) {
    if (!rect || outline.length < 2) return;
    var p = editImagePoint(ev);
    if (hitPoint(p) >= 0) return;
    var e = nearestEdge(p);
    if (!e) return;
    snapshot();
    outline.splice(e.index + 1, 0, e.point);
    changed();
    ev.preventDefault();
  });

  ['to-clearance', 'to-fill-gaps'].forEach(function (id) { if ($(id)) $(id).addEventListener('input', function () { pocketPreview(); drawEdit(); }); });
  if ($('to-scoop-diameter')) $('to-scoop-diameter').addEventListener('input', function () {
    if (selectedScoop < 0 || !scoops[selectedScoop]) return;
    scoops[selectedScoop].r = scoopRadiusPx();
    changed();
  });
  function nonGeomField(t) {
    var n = t && t.name;
    return n === 'project_slug' || n === 'commit_message' || n === 'visibility' || n === 'print_preset' || n === 'print_material' || n === 'nozzle' || n === 'brim' || n === 'fuzzy_skin';
  }
  form.addEventListener('input', function (ev) {
    if (ev.target && (ev.target.id === 'to-detail' || nonGeomField(ev.target))) return;
    markRenderStale();
  });
  form.addEventListener('change', function (ev) {
    if (ev.target && (ev.target.id === 'to-detail' || nonGeomField(ev.target))) return;
    markRenderStale();
  });
  form.addEventListener('submit', function () { syncFields(); });

  // ------------------------------------------------------------ restore
  function blankRect(pw, ph, img) {
    var c = document.createElement('canvas');
    c.width = Math.round(pw * PPM); c.height = Math.round(ph * PPM);
    var ctx = c.getContext('2d', { willReadFrequently: true });
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
    if (img) ctx.drawImage(img, 0, 0, c.width, c.height);
    rect = { canvas: c, w: c.width, h: c.height, pw: pw, ph: ph, data: ctx.getImageData(0, 0, c.width, c.height).data, isPhoto: !!img };
  }
  function restore() {
    var pts = null;
    try { pts = JSON.parse(outlineField.value || 'null'); } catch (e) { pts = null; }
    if (!Array.isArray(pts) || pts.length < 3) { drawPhoto(); drawEdit(); return; }
    var sc = [];
    try { sc = JSON.parse(scoopsField.value || '[]'); } catch (e) { sc = []; }
    var ps = paperSize();
    var maxX = 0, maxY = 0;
    pts.forEach(function (p) { maxX = Math.max(maxX, p[0]); maxY = Math.max(maxY, p[1]); });
    (Array.isArray(sc) ? sc : []).forEach(function (c) { maxX = Math.max(maxX, (c.x || 0) + (c.r || 0)); maxY = Math.max(maxY, (c.y || 0) + (c.r || 0)); });
    var landscape = maxX > ps[0] || (imageField.value && false);
    var pw = ps[0], ph = ps[1];
    function finish(img) {
      if (img) {
        if (img.width > img.height && ps[0] < ps[1]) { pw = ps[1]; ph = ps[0]; }
      } else {
        if (landscape) { pw = ps[1]; ph = ps[0]; }
        pw = Math.max(pw, Math.ceil(maxX + 15));
        ph = Math.max(ph, Math.ceil(maxY + 15));
      }
      blankRect(pw, ph, img);
      outline = pts.map(function (p) { return [p[0] * PPM, p[1] * PPM]; });
      autoOutline = outline.map(function (p) { return [p[0], p[1]]; });
      scoops = (Array.isArray(sc) ? sc : []).map(function (c) { return { x: c.x * PPM, y: c.y * PPM, r: c.r * PPM }; });
      drawPhoto();
      changed();
      fitView(editView);
      drawEdit();
      editStatus.textContent = outline.length + ' outline points restored from the saved project.' + (img ? '' : ' The flattened photo was not stored.');
    }
    if (imageField.value) {
      var im = new Image();
      im.onload = function () { finish(im); };
      im.onerror = function () { finish(null); };
      im.src = imageField.value;
    } else finish(null);
  }

  // Hooks for the multi-tool script (tool-outline-multi.js).
  function numInput(id, d) {
    var el = $(id);
    if (!el) return d;
    var v = parseFloat(el.value);
    return isFinite(v) ? v : d;
  }

  // Separable grayscale max (dilate) / min (erode) with edge replication.
  function grayMorph(src, w, h, r, dilate) {
    if (r < 1) return src;
    var tmp = new Float32Array(w * h), out = new Float32Array(w * h);
    var x, y, k, xx, yy, v, m;
    for (y = 0; y < h; y++) {
      for (x = 0; x < w; x++) {
        v = src[y * w + x];
        for (k = -r; k <= r; k++) {
          xx = x + k; if (xx < 0) xx = 0; else if (xx >= w) xx = w - 1;
          m = src[y * w + xx];
          if (dilate ? m > v : m < v) v = m;
        }
        tmp[y * w + x] = v;
      }
    }
    for (y = 0; y < h; y++) {
      for (x = 0; x < w; x++) {
        v = tmp[y * w + x];
        for (k = -r; k <= r; k++) {
          yy = y + k; if (yy < 0) yy = 0; else if (yy >= h) yy = h - 1;
          m = tmp[yy * w + x];
          if (dilate ? m > v : m < v) v = m;
        }
        out[y * w + x] = v;
      }
    }
    return out;
  }

  /** Paper brightness estimate: grayscale closing on a downsampled image, scaled back up.
   *  Dark tools smaller than the kernel are filled with nearby paper; slow shading stays. */
  function backgroundEstimate(gray, w, h, radiusMm) {
    var f = 4;
    var sw = Math.ceil(w / f), sh = Math.ceil(h / f);
    var small = new Float32Array(sw * sh);
    for (var y = 0; y < sh; y++) {
      for (var x = 0; x < sw; x++) {
        var sum = 0, n = 0;
        for (var yy = y * f; yy < Math.min(h, (y + 1) * f); yy++) {
          for (var xx = x * f; xx < Math.min(w, (x + 1) * f); xx++) { sum += gray[yy * w + xx]; n++; }
        }
        small[y * sw + x] = sum / Math.max(1, n);
      }
    }
    var r = Math.max(2, Math.round(radiusMm * PPM / f));
    var closed = grayMorph(grayMorph(small, sw, sh, r, true), sw, sh, r, false);
    var out = new Float32Array(w * h);
    for (y = 0; y < h; y++) {
      var fy = Math.min(sh - 1, Math.max(0, (y + 0.5) / f - 0.5));
      var y0 = Math.floor(fy), y1 = Math.min(sh - 1, y0 + 1), ty = fy - y0;
      for (x = 0; x < w; x++) {
        var fx = Math.min(sw - 1, Math.max(0, (x + 0.5) / f - 0.5));
        var x0 = Math.floor(fx), x1 = Math.min(sw - 1, x0 + 1), tx = fx - x0;
        var a = closed[y0 * sw + x0] * (1 - tx) + closed[y0 * sw + x1] * tx;
        var b = closed[y1 * sw + x0] * (1 - tx) + closed[y1 * sw + x1] * tx;
        out[y * w + x] = a * (1 - ty) + b * ty;
      }
    }
    return out;
  }

  function labelComponents(mask, w, h) {
    var labels = new Int32Array(w * h), cur = 0, comps = [];
    var stack = new Int32Array(w * h);
    for (var i = 0; i < w * h; i++) {
      if (!mask[i] || labels[i]) continue;
      cur++;
      var sp = 0, count = 0, sx = 0, sy = 0;
      var minX = w, minY = h, maxX = 0, maxY = 0, touch = false;
      stack[sp++] = i; labels[i] = cur;
      while (sp) {
        var p = stack[--sp];
        count++;
        var px = p % w, py = (p - px) / w;
        sx += px; sy += py;
        if (px < minX) minX = px; if (px > maxX) maxX = px;
        if (py < minY) minY = py; if (py > maxY) maxY = py;
        if (px === 0 || py === 0 || px === w - 1 || py === h - 1) touch = true;
        if (px > 0 && mask[p - 1] && !labels[p - 1]) { labels[p - 1] = cur; stack[sp++] = p - 1; }
        if (px < w - 1 && mask[p + 1] && !labels[p + 1]) { labels[p + 1] = cur; stack[sp++] = p + 1; }
        if (py > 0 && mask[p - w] && !labels[p - w]) { labels[p - w] = cur; stack[sp++] = p - w; }
        if (py < h - 1 && mask[p + w] && !labels[p + w]) { labels[p + w] = cur; stack[sp++] = p + w; }
      }
      comps.push({ label: cur, count: count, cx: sx / count, cy: sy / count, box: [minX, minY, maxX, maxY], touch: touch });
    }
    return { labels: labels, comps: comps };
  }

  function boxGap(a, b) {
    var dx = Math.max(0, Math.max(a[0] - b[2], b[0] - a[2]));
    var dy = Math.max(0, Math.max(a[1] - b[3], b[1] - a[3]));
    return Math.hypot(dx, dy);
  }

  function simplifyContour(cont) {
    var eps = detailEpsilon();
    var pts = simplifyClosed(cont, eps), tries = 0;
    while (pts.length > 80 && tries++ < 16) { eps *= 1.25; pts = simplifyClosed(cont, eps); }
    tries = 0;
    while (pts.length < 8 && eps > 0.2 && tries++ < 12) { eps *= 0.75; pts = simplifyClosed(cont, eps); }
    return pts;
  }

  function components() {
    if (!rect) return null;
    var w = rect.w, h = rect.h;
    var gray = grayOf(rect.data);
    var bg = backgroundEstimate(gray, w, h, 28);
    var norm = new Uint8Array(w * h);
    for (var i = 0; i < w * h; i++) {
      var v = gray[i] / Math.max(8, bg[i]) * 255;
      norm[i] = v > 255 ? 255 : Math.round(v);
    }
    // Tools are clearly darker than the normalised paper (about 255). Shading stays near 255.
    var thr = 0.72 * 255;
    var mask = new Uint8Array(w * h);
    for (i = 0; i < w * h; i++) mask[i] = norm[i] < thr ? 1 : 0;
    // Light close joins thin broken features; small open removes specks.
    var rc = Math.max(1, Math.round(0.35 * PPM));
    mask = morph(mask, w, h, rc, true);
    mask = morph(mask, w, h, rc, false);
    var ro = Math.max(1, Math.round(0.25 * PPM));
    mask = morph(mask, w, h, ro, false);
    mask = morph(mask, w, h, ro, true);

    var lab = labelComponents(mask, w, h);
    var labels = lab.labels;
    var minArea = numInput('to-min-area', 40);
    var minPx = minArea * PPM * PPM;
    var smallPx = Math.max(4, minArea * 0.15) * PPM * PPM;
    var margin = numInput('to-edge-margin', 4) * PPM;
    var mergeGap = numInput('to-merge-gap', 3) * PPM;

    var kept = [];
    lab.comps.forEach(function (c) {
      var b = c.box;
      var edgeDist = Math.min(b[0], b[1], w - 1 - b[2], h - 1 - b[3]);
      var bw = b[2] - b[0] + 1, bh = b[3] - b[1] + 1;
      var thin = Math.min(bw, bh) <= 3 * PPM;
      if (c.touch) return;
      if (edgeDist <= margin && (c.count < minPx * 4 || thin)) return;
      if (edgeDist <= margin && thin) return;
      if (c.count < smallPx) return;
      c.area = c.count / (PPM * PPM);
      kept.push(c);
    });

    // Union-find groups: merge when bounding boxes are closer than the merge gap,
    // then confirm with a dilated overlap so distant diagonal boxes do not join.
    var parent = kept.map(function (_, i) { return i; });
    function find(i) { while (parent[i] !== i) { parent[i] = parent[parent[i]]; i = parent[i]; } return i; }
    function unite(a, b) { a = find(a); b = find(b); if (a !== b) parent[b] = a; }

    function dilatedTouches(a, b, gap) {
      var pad = Math.ceil(gap) + 2;
      var x0 = Math.max(0, Math.min(a.box[0], b.box[0]) - pad);
      var y0 = Math.max(0, Math.min(a.box[1], b.box[1]) - pad);
      var x1 = Math.min(w - 1, Math.max(a.box[2], b.box[2]) + pad);
      var y1 = Math.min(h - 1, Math.max(a.box[3], b.box[3]) + pad);
      var ww = x1 - x0 + 1, hh = y1 - y0 + 1;
      var ma = new Uint8Array(ww * hh), mb = new Uint8Array(ww * hh);
      for (var y = y0; y <= y1; y++) {
        for (var x = x0; x <= x1; x++) {
          var L = labels[y * w + x];
          if (L === a.label) ma[(y - y0) * ww + (x - x0)] = 1;
          else if (L === b.label) mb[(y - y0) * ww + (x - x0)] = 1;
        }
      }
      var rr = Math.max(1, Math.round(gap / 2));
      ma = morph(ma, ww, hh, rr, true);
      for (var k = 0; k < ww * hh; k++) if (ma[k] && mb[k]) return true;
      mb = morph(mb, ww, hh, rr, true);
      for (k = 0; k < ww * hh; k++) if (mb[k] && ma[k]) return true;
      return false;
    }

    for (var i1 = 0; i1 < kept.length; i1++) {
      for (var j1 = i1 + 1; j1 < kept.length; j1++) {
        if (mergeGap <= 0) continue;
        if (boxGap(kept[i1].box, kept[j1].box) > mergeGap) continue;
        if (dilatedTouches(kept[i1], kept[j1], mergeGap)) unite(i1, j1);
      }
    }

    var groups = {};
    kept.forEach(function (c, i) {
      var g = find(i);
      if (!groups[g]) groups[g] = [];
      groups[g].push(c);
    });
    var out = [];
    Object.keys(groups).forEach(function (g) {
      var members = groups[g];
      var big = members.some(function (c) { return c.count >= minPx; });
      if (!big) return;
      var blob = new Uint8Array(w * h);
      var set = {};
      members.forEach(function (c) { set[c.label] = true; });
      var count = 0;
      for (var k = 0; k < w * h; k++) if (set[labels[k]]) { blob[k] = 1; count++; }
      if (members.length > 1 && mergeGap > 0) {
        var rr = Math.max(1, Math.round(mergeGap / 2));
        blob = morph(blob, w, h, rr, true);
        blob = morph(blob, w, h, rr, false);
      }
      var cont = traceOuter(blob, w, h);
      if (!cont) return;
      out.push({ contour: cont, outline: simplifyContour(cont), area: count / (PPM * PPM), parts: members.length });
    });
    out.sort(function (a, b) { return b.area - a.area; });
    return out;
  }


  installZoomBar(photoCanvas, 'to-photo-zoom', 'Photo zoom');
  installZoomBar(editCanvas, 'to-edit-zoom', 'Outline zoom');
  function bindZoomButtons(prefix, view, redraw) {
    var zin = $(prefix + '-in'), zout = $(prefix + '-out'), fit = $(prefix + '-fit');
    function centerZoom(factor) {
      zoomViewAt(view, [view.cssW / 2, view.cssH / 2], view.zoom * factor);
      redraw();
    }
    if (zin) zin.addEventListener('click', function () { centerZoom(1.4); });
    if (zout) zout.addEventListener('click', function () { centerZoom(1 / 1.4); });
    if (fit) fit.addEventListener('click', function () { fitView(view); redraw(); });
  }
  bindZoomButtons('to-photo-zoom', photoView, drawPhoto);
  bindZoomButtons('to-edit-zoom', editView, drawEdit);
  [photoCanvas, editCanvas].forEach(function (c) {
    c.addEventListener('pointerenter', function () { hoverCanvas = c; });
    c.addEventListener('pointerleave', function () { if (hoverCanvas === c) hoverCanvas = null; });
  });
  window.addEventListener('keydown', function (ev) {
    if (ev.code === 'Space' && !typingTarget(ev.target) && hoverCanvas) {
      spacePan = true;
      ev.preventDefault();
      return;
    }
    if (typingTarget(ev.target) || ev.ctrlKey || ev.metaKey || ev.altKey) return;
    var target = hoverCanvas || (document.activeElement && document.activeElement.closest && document.activeElement.closest('.to-canvas-wrap') ? null : null);
    if (!hoverCanvas) return;
    var view = hoverCanvas === photoCanvas ? photoView : (hoverCanvas === editCanvas ? editView : null);
    var redraw = hoverCanvas === photoCanvas ? drawPhoto : drawEdit;
    if (!view) return;
    if (ev.key === '+' || ev.key === '=' || ev.code === 'NumpadAdd') {
      zoomViewAt(view, [view.cssW / 2, view.cssH / 2], view.zoom * 1.4); redraw(); ev.preventDefault();
    } else if (ev.key === '-' || ev.key === '_' || ev.code === 'NumpadSubtract') {
      zoomViewAt(view, [view.cssW / 2, view.cssH / 2], view.zoom / 1.4); redraw(); ev.preventDefault();
    } else if (ev.key === '0' || ev.code === 'Numpad0') {
      fitView(view); redraw(); ev.preventDefault();
    }
  });
  window.addEventListener('keyup', function (ev) { if (ev.code === 'Space') spacePan = false; });
  window.addEventListener('resize', function () { drawPhoto(); drawEdit(); });

  window.ToolOutline = {
    state: function () { return { outline: outline, scoops: scoops, corners: corners, rect: rect ? { pw: rect.pw, ph: rect.ph } : null, raw: rawContour ? rawContour.length : 0, pocket: pocketPx }; },
    ppm: PPM,
    view: function () { return { edit: { zoom: editView.zoom, ox: editView.ox, oy: editView.oy, scale: viewScale(editView) }, photo: { zoom: photoView.zoom } }; },
    components: components,
    hasRect: function () { return !!rect; },
    hasPhoto: function () { return !!(rect && rect.isPhoto); },
    rectCanvas: function () { return rect ? rect.canvas : null; },
    fitShape: function () { fitEditToShape(); drawEdit(); },
    /** Current editor shape in mm (paper orientation). */
    current: function () {
      return {
        outline: outline.map(function (p) { return [+(p[0] / PPM).toFixed(3), +(p[1] / PPM).toFixed(3)]; }),
        scoops: scoops.map(function (c) { return { x: +(c.x / PPM).toFixed(3), y: +(c.y / PPM).toFixed(3), r: +(c.r / PPM).toFixed(3) }; }),
        fill_gaps: parseFloat(($('to-fill-gaps') || {}).value) || 0
      };
    },
    /** Load a shape (mm) into the point editor. Returns {tx, ty} translation applied in mm. */
    loadShape: function (pts, sc, label, mags, opts) {
      if (!pts || pts.length < 3) return { tx: 0, ty: 0 };
      opts = opts || {};
      var ob = [Infinity, Infinity, -Infinity, -Infinity];
      var cb = [Infinity, Infinity, -Infinity, -Infinity];
      function addBox(b, x, y) {
        if (!isFinite(x) || !isFinite(y)) return;
        if (x < b[0]) b[0] = x;
        if (y < b[1]) b[1] = y;
        if (x > b[2]) b[2] = x;
        if (y > b[3]) b[3] = y;
      }
      pts.forEach(function (p) { addBox(ob, p[0], p[1]); addBox(cb, p[0], p[1]); });
      (sc || []).forEach(function (c) {
        var r = +c.r || 0;
        addBox(cb, (+c.x || 0) - r, (+c.y || 0) - r);
        addBox(cb, (+c.x || 0) + r, (+c.y || 0) + r);
      });
      (Array.isArray(mags) ? mags : []).forEach(function (m) {
        var h = m.shape === 'block' ? Math.hypot(+m.l || 0, +m.w || 0) / 2 : (+m.d || 6) / 2;
        addBox(cb, (+m.x || 0) - h, (+m.y || 0) - h);
        addBox(cb, (+m.x || 0) + h, (+m.y || 0) + h);
      });
      var tx = 0, ty = 0;
      var needsMap = !!opts.library || !rect || cb[0] < 0 || cb[1] < 0 || cb[2] > rect.pw || cb[3] > rect.ph;
      if (needsMap) {
        var margin = 20;
        var bw = Math.max(1, cb[2] - cb[0]), bh = Math.max(1, cb[3] - cb[1]);
        var needW = bw + 2 * margin, needH = bh + 2 * margin;
        var pw = Math.ceil(Math.max(needW, needH * 0.75, 80));
        var ph = Math.ceil(Math.max(needH, 60));
        tx = Math.round(pw / 2 - (cb[0] + cb[2]) / 2);
        ty = Math.round(ph / 2 - (cb[1] + cb[3]) / 2);
        blankRect(pw, ph, null);
        if (opts.thumb && typeof opts.thumb === 'string' && opts.thumb.indexOf('data:image/') === 0) {
          var targetRect = rect;
          var im = new Image();
          im.onload = function () {
            if (rect !== targetRect) return;
            var pad = 4;
            var ow = (opts.thumbSize && opts.thumbSize[0] > 0) ? opts.thumbSize[0] : Math.max(1, ob[2] - ob[0]);
            var oh = (opts.thumbSize && opts.thumbSize[1] > 0) ? opts.thumbSize[1] : Math.max(1, ob[3] - ob[1]);
            var sw = ow + 2 * pad, sh = oh + 2 * pad;
            var k = Math.min(im.width / sw, im.height / sh);
            var sx = (im.width - sw * k) / 2, sy = (im.height - sh * k) / 2;
            var ocx = (ob[0] + ob[2]) / 2 + tx, ocy = (ob[1] + ob[3]) / 2 + ty;
            var dx = (ocx - sw / 2) * PPM, dy = (ocy - sh / 2) * PPM;
            var rctx = targetRect.canvas.getContext('2d');
            rctx.drawImage(im, sx, sy, sw * k, sh * k, dx, dy, sw * PPM, sh * PPM);
            drawEdit();
          };
          im.src = opts.thumb;
        }
      }
      snapshot();
      rawContour = null;
      outline = pts.map(function (p) { return [(p[0] + tx) * PPM, (p[1] + ty) * PPM]; });
      autoOutline = outline.map(function (p) { return [p[0], p[1]]; });
      scoops = (sc || []).map(function (c) { return { x: ((+c.x || 0) + tx) * PPM, y: ((+c.y || 0) + ty) * PPM, r: (+c.r || 0) * PPM }; });
      undoStack = [];
      changed();
      fitEditToShape();
      drawEdit();
      if (label) editStatus.textContent = label + ' ' + editStatus.textContent;
      return { tx: tx, ty: ty };
    },
    setDetected: function (pts, cont) {
      rawContour = cont || null;
      outline = pts.map(function (p) { return [p[0], p[1]]; });
      autoOutline = outline.map(function (p) { return [p[0], p[1]]; });
      scoops = [];
      undoStack = [];
      changed();
    },
    refresh: function () { changed(); },
    markRenderStale: markRenderStale,

    loadPhotoUrl: function (url) {
      return new Promise(function (resolve, reject) {
        var img = new Image();
        img.onload = function () {
          photo = img;
          var det = detectPaper();
          corners = det ? det.corners : null;
          drawPhoto();
          resolve(det);
        };
        img.onerror = reject;
        img.src = url;
      });
    },
    trace: function () { runTrace(false); },
    detect: detectPaper
  };
  drawPhoto();
  restore();
})();
