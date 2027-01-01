(function (root) {
  'use strict';

  // ------------------------------------------------------------ geometry helpers
  function area(poly) {
    var a = 0;
    for (var i = 0, n = poly.length; i < n; i++) {
      var p = poly[i], q = poly[(i + 1) % n];
      a += p[0] * q[1] - q[0] * p[1];
    }
    return a / 2;
  }

  function bbox(pts) {
    var x0 = Infinity, y0 = Infinity, x1 = -Infinity, y1 = -Infinity;
    for (var i = 0; i < pts.length; i++) {
      var p = pts[i];
      if (p[0] < x0) x0 = p[0];
      if (p[1] < y0) y0 = p[1];
      if (p[0] > x1) x1 = p[0];
      if (p[1] > y1) y1 = p[1];
    }
    return [x0, y0, x1, y1];
  }

  function pointIn(poly, x, y) {
    var inside = false;
    for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
      var xi = poly[i][0], yi = poly[i][1], xj = poly[j][0], yj = poly[j][1];
      if ((yi > y) !== (yj > y) && x < (xj - xi) * (y - yi) / (yj - yi) + xi) inside = !inside;
    }
    return inside;
  }

  function segCross(ax, ay, bx, by, cx, cy, dx, dy) {
    var d1 = (dx - cx) * (ay - cy) - (dy - cy) * (ax - cx);
    var d2 = (dx - cx) * (by - cy) - (dy - cy) * (bx - cx);
    if (!((d1 > 1e-9 && d2 < -1e-9) || (d1 < -1e-9 && d2 > 1e-9))) return false;
    var d3 = (bx - ax) * (cy - ay) - (by - ay) * (cx - ax);
    var d4 = (bx - ax) * (dy - ay) - (by - ay) * (dx - ax);
    return (d3 > 1e-9 && d4 < -1e-9) || (d3 < -1e-9 && d4 > 1e-9);
  }

  function segDistSq(px, py, ax, ay, bx, by) {
    var dx = bx - ax, dy = by - ay, l2 = dx * dx + dy * dy;
    var t = l2 < 1e-12 ? 0 : ((px - ax) * dx + (py - ay) * dy) / l2;
    if (t < 0) t = 0; else if (t > 1) t = 1;
    var ex = px - (ax + t * dx), ey = py - (ay + t * dy);
    return ex * ex + ey * ey;
  }

  function polysTooClose(A, bbA, B, bbB, minGap) {
    if (bbA[2] + minGap <= bbB[0] || bbB[2] + minGap <= bbA[0] ||
        bbA[3] + minGap <= bbB[1] || bbB[3] + minGap <= bbA[1]) return false;
    if (pointIn(B, A[0][0], A[0][1]) || pointIn(A, B[0][0], B[0][1])) return true;
    var g2 = minGap * minGap;
    var nA = A.length, nB = B.length;
    for (var i = 0; i < nA; i++) {
      var a1 = A[i], a2 = A[(i + 1) % nA];
      var ax1 = a1[0], ay1 = a1[1], ax2 = a2[0], ay2 = a2[1];
      var aminx = ax1 < ax2 ? ax1 : ax2, amaxx = ax1 > ax2 ? ax1 : ax2;
      var aminy = ay1 < ay2 ? ay1 : ay2, amaxy = ay1 > ay2 ? ay1 : ay2;
      if (amaxx + minGap <= bbB[0] || bbB[2] + minGap <= aminx ||
          amaxy + minGap <= bbB[1] || bbB[3] + minGap <= aminy) continue;
      for (var j = 0; j < nB; j++) {
        var b1 = B[j], b2 = B[(j + 1) % nB];
        var bx1 = b1[0], by1 = b1[1], bx2 = b2[0], by2 = b2[1];
        var bminx = bx1 < bx2 ? bx1 : bx2, bmaxx = bx1 > bx2 ? bx1 : bx2;
        if (amaxx + minGap <= bminx || bmaxx + minGap <= aminx) continue;
        var bminy = by1 < by2 ? by1 : by2, bmaxy = by1 > by2 ? by1 : by2;
        if (amaxy + minGap <= bminy || bmaxy + minGap <= aminy) continue;
        if (segCross(ax1, ay1, ax2, ay2, bx1, by1, bx2, by2)) return true;
        if (segDistSq(ax1, ay1, bx1, by1, bx2, by2) < g2) return true;
        if (segDistSq(ax2, ay2, bx1, by1, bx2, by2) < g2) return true;
        if (segDistSq(bx1, by1, ax1, ay1, ax2, ay2) < g2) return true;
        if (segDistSq(bx2, by2, ax1, ay1, ax2, ay2) < g2) return true;
      }
    }
    return false;
  }

  function rrectSd(x, y, hx, hy, r) {
    var qx = Math.abs(x) - (hx - r), qy = Math.abs(y) - (hy - r);
    return Math.hypot(qx > 0 ? qx : 0, qy > 0 ? qy : 0) + Math.min(qx > qy ? qx : qy, 0) - r;
  }

  function edgeClearance(poly, W, D) {
    var hx = W / 2, hy = D / 2, best = Infinity;
    for (var i = 0, n = poly.length; i < n; i++) {
      var a = poly[i], b = poly[(i + 1) % n];
      var dx = b[0] - a[0], dy = b[1] - a[1];
      var len = Math.hypot(dx, dy), steps = Math.max(1, Math.ceil(len / 0.5));
      for (var k = 0; k <= steps; k++) {
        var t = k / steps;
        var sd = -rrectSd(a[0] + dx * t, a[1] + dy * t, hx, hy, 3.75);
        if (sd < best) best = sd;
      }
    }
    return best;
  }

  function fitsInBin(poly, bb, W, D, minEdge) {
    var hx = W / 2, hy = D / 2;
    if (bb[0] < -hx + minEdge || bb[2] > hx - minEdge ||
        bb[1] < -hy + minEdge || bb[3] > hy - minEdge) return false;
    var cx = hx - 3.75 - minEdge, cy = hy - 3.75 - minEdge;
    if (bb[0] >= -cx && bb[2] <= cx) return true;
    if (bb[1] >= -cy && bb[3] <= cy) return true;
    for (var i = 0, n = poly.length; i < n; i++) {
      var a = poly[i];
      if (Math.abs(a[0]) > cx && Math.abs(a[1]) > cy) {
        if (-rrectSd(a[0], a[1], hx, hy, 3.75) < minEdge) return false;
      }
      var b = poly[(i + 1) % n];
      if ((Math.abs(a[0]) > cx || Math.abs(b[0]) > cx) && (Math.abs(a[1]) > cy || Math.abs(b[1]) > cy)) {
        var dx = b[0] - a[0], dy = b[1] - a[1];
        var len = Math.hypot(dx, dy), steps = Math.max(1, Math.ceil(len / 0.5));
        for (var k = 1; k < steps; k++) {
          var t = k / steps;
          if (-rrectSd(a[0] + dx * t, a[1] + dy * t, hx, hy, 3.75) < minEdge) return false;
        }
      }
    }
    return true;
  }

  function transformPoly(poly, x, y, rotDeg, flip) {
    var rad = rotDeg * Math.PI / 180, c = Math.cos(rad), s = Math.sin(rad);
    var out = new Array(poly.length);
    for (var i = 0; i < poly.length; i++) {
      var px = flip ? -poly[i][0] : poly[i][0];
      var py = poly[i][1];
      out[i] = [px * c - py * s + x, px * s + py * c + y];
    }
    return out;
  }

  function translatePoly(poly, dx, dy) {
    var out = new Array(poly.length);
    for (var i = 0; i < poly.length; i++) out[i] = [poly[i][0] + dx, poly[i][1] + dy];
    return out;
  }

  function translateBbox(bb, dx, dy) {
    return [bb[0] + dx, bb[1] + dy, bb[2] + dx, bb[3] + dy];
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
    for (var j = 0; j < n; j++) if (keep[j]) out.push(pts[j]);
    return out;
  }

  function simplifyClosed(pts, eps) {
    var n = pts.length;
    if (n < 5) return pts.slice();
    var far = 0, fd = -1;
    for (var i = 1; i < n; i++) {
      var d = Math.hypot(pts[i][0] - pts[0][0], pts[i][1] - pts[0][1]);
      if (d > fd) { fd = d; far = i; }
    }
    var a = dp(pts.slice(0, far + 1), eps);
    var b = dp(pts.slice(far).concat([pts[0]]), eps);
    return a.slice(0, -1).concat(b.slice(0, -1));
  }

  // ------------------------------------------------------------ bitset raster (1 mm resolution, exact half-wall offset)
  var RRES = 1.0;

  function rasterizePoly(poly, inflateR) {
    var b = bbox(poly);
    var pad = Math.max(0, inflateR) + RRES;
    var minX = Math.floor((b[0] - pad) / RRES) * RRES;
    var minY = Math.floor((b[1] - pad) / RRES) * RRES;
    var w = Math.ceil((b[2] + pad - minX) / RRES) + 1;
    var h = Math.ceil((b[3] + pad - minY) / RRES) + 1;
    var mask = new Uint8Array(w * h);
    var n = poly.length;
    for (var py = 0; py < h; py++) {
      var yc = minY + (py + 0.5) * RRES, xs = [];
      for (var i = 0, j = n - 1; i < n; j = i++) {
        var yi = poly[i][1], yj = poly[j][1];
        if ((yi > yc) !== (yj > yc)) xs.push(poly[i][0] + (yc - yi) * (poly[j][0] - poly[i][0]) / (yj - yi));
      }
      xs.sort(function (a, c) { return a - c; });
      for (var k = 0; k + 1 < xs.length; k += 2) {
        var x0 = Math.max(0, Math.floor((xs[k] - minX) / RRES));
        var x1 = Math.min(w - 1, Math.floor((xs[k + 1] - minX) / RRES));
        for (var xx = x0; xx <= x1; xx++) mask[py * w + xx] = 1;
      }
    }
    if (inflateR > 0.25) {
      var R = Math.floor(inflateR / RRES);
      var r2 = inflateR * inflateR;
      var offs = [];
      for (var dy = -R; dy <= R; dy++) {
        for (var dx = -R; dx <= R; dx++) {
          if ((dx * RRES) * (dx * RRES) + (dy * RRES) * (dy * RRES) <= r2) offs.push(dx, dy);
        }
      }
      var out = new Uint8Array(w * h);
      for (var y = 0; y < h; y++) {
        var row = y * w;
        for (var x = 0; x < w; x++) {
          if (!mask[row + x]) continue;
          for (var oi = 0; oi < offs.length; oi += 2) {
            var nx = x + offs[oi], ny = y + offs[oi + 1];
            if (nx >= 0 && nx < w && ny >= 0 && ny < h) out[ny * w + nx] = 1;
          }
        }
      }
      mask = out;
    }
    var tx0 = w, ty0 = h, tx1 = -1, ty1 = -1;
    for (var y2 = 0; y2 < h; y2++) {
      for (var x2 = 0; x2 < w; x2++) {
        if (mask[y2 * w + x2]) {
          if (x2 < tx0) tx0 = x2;
          if (x2 > tx1) tx1 = x2;
          if (y2 < ty0) ty0 = y2;
          if (y2 > ty1) ty1 = y2;
        }
      }
    }
    if (tx1 < tx0) return { ox: 0, oy: 0, w: 0, h: 0, wordsPerRow: 0, rows: new Uint32Array(0) };
    var tw = tx1 - tx0 + 1, th = ty1 - ty0 + 1;
    var wpr = Math.ceil(tw / 32);
    var rows = new Uint32Array(th * wpr);
    for (var ry = 0; ry < th; ry++) {
      var srcRow = (ty0 + ry) * w + tx0;
      var dstRow = ry * wpr;
      for (var rx = 0; rx < tw; rx++) {
        if (mask[srcRow + rx]) rows[dstRow + (rx >> 5)] |= (1 << (rx & 31));
      }
    }
    return {
      ox: Math.round(minX / RRES) + tx0,
      oy: Math.round(minY / RRES) + ty0,
      w: tw,
      h: th,
      wordsPerRow: wpr,
      rows: rows
    };
  }

  function makeBoard(W, D, margin) {
    var gw = Math.ceil(W / RRES);
    var gh = Math.ceil(D / RRES);
    var wpr = Math.ceil(gw / 32);
    var occ = new Uint32Array(gh * wpr);
    var hx = W / 2, hy = D / 2;
    var mBoard = Math.max(0, margin - 0.5);
    for (var y = 0; y < gh; y++) {
      var cy = -hy + (y + 0.5) * RRES;
      var row = y * wpr;
      for (var x = 0; x < gw; x++) {
        var cx = -hx + (x + 0.5) * RRES;
        if (-rrectSd(cx, cy, hx, hy, 3.75) < mBoard) {
          occ[row + (x >> 5)] |= (1 << (x & 31));
        }
      }
    }
    return { W: W, D: D, gw: gw, gh: gh, wpr: wpr, occ: occ };
  }

  function boardOverlaps(B, M, px, py) {
    if (px < 0 || py < 0 || px + M.w > B.gw || py + M.h > B.gh) return true;
    var wordOff = px >> 5;
    var bitShift = px & 31;
    var invShift = 32 - bitShift;
    var bwpr = B.wpr, mwpr = M.wordsPerRow;
    var bocc = B.occ, mrows = M.rows;
    if (bitShift === 0) {
      for (var y = 0; y < M.h; y++) {
        var br = (py + y) * bwpr + wordOff;
        var mr = y * mwpr;
        for (var w = 0; w < mwpr; w++) {
          if (bocc[br + w] & mrows[mr + w]) return true;
        }
      }
    } else {
      for (var y2 = 0; y2 < M.h; y2++) {
        var br2 = (py + y2) * bwpr + wordOff;
        var mr2 = y2 * mwpr;
        for (var w2 = 0; w2 < mwpr; w2++) {
          var v = mrows[mr2 + w2];
          if (v) {
            if (bocc[br2 + w2] & (v << bitShift)) return true;
            if (br2 + w2 + 1 < (py + y2 + 1) * bwpr && (bocc[br2 + w2 + 1] & (v >>> invShift))) return true;
          }
        }
      }
    }
    return false;
  }

  function boardStamp(B, M, px, py) {
    var wordOff = px >> 5;
    var bitShift = px & 31;
    var invShift = 32 - bitShift;
    var bwpr = B.wpr, mwpr = M.wordsPerRow;
    var bocc = B.occ, mrows = M.rows;
    for (var y = 0; y < M.h; y++) {
      var by = py + y;
      if (by < 0 || by >= B.gh) continue;
      var br = by * bwpr;
      var mr = y * mwpr;
      for (var w = 0; w < mwpr; w++) {
        var v = mrows[mr + w];
        if (!v) continue;
        var bw = wordOff + w;
        if (bitShift === 0) {
          if (bw >= 0 && bw < bwpr) bocc[br + bw] |= v;
        } else {
          if (bw >= 0 && bw < bwpr) bocc[br + bw] |= (v << bitShift);
          if (bw + 1 >= 0 && bw + 1 < bwpr) bocc[br + bw + 1] |= (v >>> invShift);
        }
      }
    }
  }

  // ------------------------------------------------------------ exact placement & compaction
  function isValidExact(poly, bb, placed, W, D, gap, margin) {
    if (!fitsInBin(poly, bb, W, D, margin)) return false;
    for (var i = 0; i < placed.length; i++) {
      if (polysTooClose(poly, bb, placed[i].poly, placed[i].bb, gap)) return false;
    }
    return true;
  }

  function slideDir(poly, bb, placed, W, D, gap, margin, ux, uy, maxStep) {
    var lo = 0, hi = 0.25;
    while (hi < maxStep) {
      var pTest = translatePoly(poly, ux * hi, uy * hi);
      var bTest = translateBbox(bb, ux * hi, uy * hi);
      if (isValidExact(pTest, bTest, placed, W, D, gap, margin)) {
        lo = hi;
        hi = Math.min(maxStep, hi * 2);
        if (lo >= maxStep - 1e-6) break;
      } else {
        break;
      }
    }
    if (lo === 0) {
      var pMin = translatePoly(poly, ux * 0.1, uy * 0.1);
      var bMin = translateBbox(bb, ux * 0.1, uy * 0.1);
      if (!isValidExact(pMin, bMin, placed, W, D, gap, margin)) return 0;
      lo = 0.1;
    }
    for (var iter = 0; iter < 6; iter++) {
      var mid = (lo + hi) * 0.5;
      if (mid - lo < 0.08) break;
      var pm = translatePoly(poly, ux * mid, uy * mid);
      var bm = translateBbox(bb, ux * mid, uy * mid);
      if (isValidExact(pm, bm, placed, W, D, gap, margin)) lo = mid;
      else hi = mid;
    }
    return lo;
  }

  function compactItem(item, placed, W, D, gap, margin, dirs) {
    var x = item.x, y = item.y, poly = item.poly, bb = item.bb;
    for (var pass = 0; pass < 2; pass++) {
      var moved = 0;
      for (var d = 0; d < dirs.length; d++) {
        var ux = dirs[d][0], uy = dirs[d][1];
        var dist = slideDir(poly, bb, placed, W, D, gap, margin, ux, uy, 40);
        if (dist > 0.08) {
          x += ux * dist; y += uy * dist;
          poly = translatePoly(poly, ux * dist, uy * dist);
          bb = translateBbox(bb, ux * dist, uy * dist);
          moved += dist;
        }
      }
      if (moved < 0.15) break;
    }
    item.x = x; item.y = y; item.poly = poly; item.bb = bb;
    return item;
  }

  function nudgeIntoValid(basePoly, baseBb, x0, y0, placed, W, D, gap, margin) {
    var offsets = [
      [0, 0],
      [0.5, 0], [-0.5, 0], [0, 0.5], [0, -0.5],
      [0.5, 0.5], [-0.5, 0.5], [0.5, -0.5], [-0.5, -0.5],
      [1, 0], [-1, 0], [0, 1], [0, -1],
      [1, 1], [-1, 1], [1, -1], [-1, -1]
    ];
    for (var i = 0; i < offsets.length; i++) {
      var x = x0 + offsets[i][0], y = y0 + offsets[i][1];
      var poly = translatePoly(basePoly, x, y);
      var bb = translateBbox(baseBb, x, y);
      if (isValidExact(poly, bb, placed, W, D, gap, margin)) {
        return { x: x, y: y, poly: poly, bb: bb };
      }
    }
    return null;
  }

  // ------------------------------------------------------------ variant cache & fine-angle discovery
  function makeVariantAt(tool, rot, flip, gap) {
    var sim = tool._sim || (tool._sim = simplifyClosed(tool.pocket, 0.15));
    var poly = transformPoly(sim, 0, 0, rot, flip);
    var bb = bbox(poly);
    var exact = transformPoly(tool.pocket, 0, 0, rot, flip);
    var exactBb = bbox(exact);
    var halfGap = Math.max(0, gap * 0.5 - 0.35);
    return {
      rot: rot,
      flip: flip,
      poly: poly,
      bb: bb,
      exact: exact,
      exactBb: exactBb,
      w: exactBb[2] - exactBb[0],
      h: exactBb[3] - exactBb[1],
      mask: rasterizePoly(poly, halfGap)
    };
  }

  function buildVariants(tool, gap, allowMirror, stepDeg) {
    var list = [];
    var flips = allowMirror ? [false, true] : [!!tool.flip];
    for (var fi = 0; fi < flips.length; fi++) {
      for (var r = 0; r < 360; r += stepDeg) {
        list.push(makeVariantAt(tool, r, flips[fi], gap));
      }
    }
    return list;
  }

  // Fast 1-degree sweep to check if a single tool can possibly fit inside usableW x usableD
  function toolCanFitBox(tool, usableW, usableD) {
    var sim = tool._sim || (tool._sim = simplifyClosed(tool.pocket, 0.15));
    var angles = [];
    for (var r = 0; r < 180; r += 2) {
      var p = transformPoly(sim, 0, 0, r, false);
      var b = bbox(p);
      var w = b[2] - b[0], h = b[3] - b[1];
      if (w <= usableW + 0.25 && h <= usableD + 0.25) angles.push(r);
    }
    return angles;
  }

  // ------------------------------------------------------------ pack one attempt
  function packAttempt(W, D, order, variantMap, extraVariantsMap, pinned, gap, margin, strategy, refineAngles, pickRand, deadline) {
    var B = makeBoard(W, D, margin);
    var hx = W / 2, hy = D / 2;
    var placed = [];
    var exactGap = gap - 0.02;
    var exactMargin = margin - 0.02;

    for (var pi = 0; pi < pinned.length; pi++) {
      var pt = pinned[pi];
      var pPoly = pt.placedPoly;
      var pBb = bbox(pPoly);
      placed.push({ pinned: true, idx: pt.idx, x: pt.x, y: pt.y, rot: pt.rot, flip: pt.flip, poly: pPoly, bb: pBb });
      var pMask = rasterizePoly(pPoly, Math.max(0, gap * 0.5));
      boardStamp(B, pMask, Math.round(hx / RRES) + pMask.ox, Math.round(hy / RRES) + pMask.oy);
    }

    var compactDirs = strategy === 1
      ? [[-1, 0], [0, -1], [-0.7071, -0.7071]]
      : (strategy === 3
        ? [[0, -1], [1, 0], [0.7071, -0.7071]]
        : (strategy === 4
          ? [[0, 1], [-1, 0], [-0.7071, 0.7071]]
          : [[0, -1], [-1, 0], [-0.7071, -0.7071]]));

    var usableW = W - 2 * exactMargin;
    var usableD = D - 2 * exactMargin;

    var curMinX = Infinity, curMinY = Infinity, curMaxX = -Infinity, curMaxY = -Infinity;
    for (var k = 0; k < placed.length; k++) {
      var pb = placed[k].bb;
      if (pb[0] < curMinX) curMinX = pb[0];
      if (pb[1] < curMinY) curMinY = pb[1];
      if (pb[2] > curMaxX) curMaxX = pb[2];
      if (pb[3] > curMaxY) curMaxY = pb[3];
    }

    var rng = (pickRand || 1) | 0;
    function nextRand() {
      rng = (Math.imul(rng, 1664525) + 1013904223) | 0;
      return (rng >>> 0) / 4294967296;
    }

    for (var n = 0; n < order.length; n++) {
      if (Date.now() > deadline) return null;
      var tool = order[n];
      var baseVs = variantMap[tool.key];
      var extraVs = extraVariantsMap[tool.key] || [];
      var vs = extraVs.length ? baseVs.concat(extraVs) : baseVs;
      var cands = [];

      function tryVariant(v) {
        if (v.w > usableW + 0.05 || v.h > usableD + 0.05) return;
        var M = v.mask;
        var maxPx = B.gw - M.w, maxPy = B.gh - M.h;
        if (maxPx < 0 || maxPy < 0) return;

        var step = 2;
        var found = null;
        if (strategy === 1) {
          for (var px = 0; px <= maxPx && !found; px += step) {
            for (var py = 0; py <= maxPy; py += step) {
              if (!boardOverlaps(B, M, px, py)) { found = [px, py]; break; }
            }
          }
        } else if (strategy === 3) {
          for (var py3 = 0; py3 <= maxPy && !found; py3 += step) {
            for (var px3 = maxPx; px3 >= 0; px3 -= step) {
              if (!boardOverlaps(B, M, px3, py3)) { found = [px3, py3]; break; }
            }
          }
        } else if (strategy === 4) {
          for (var py4 = maxPy; py4 >= 0 && !found; py4 -= step) {
            for (var px4 = 0; px4 <= maxPx; px4 += step) {
              if (!boardOverlaps(B, M, px4, py4)) { found = [px4, py4]; break; }
            }
          }
        } else {
          for (var py2 = 0; py2 <= maxPy && !found; py2 += step) {
            for (var px2 = 0; px2 <= maxPx; px2 += step) {
              if (!boardOverlaps(B, M, px2, py2)) { found = [px2, py2]; break; }
            }
          }
        }
        if (!found) {
          for (var pyf = 0; pyf <= maxPy && !found; pyf++) {
            for (var pxf = 0; pxf <= maxPx; pxf++) {
              if (!boardOverlaps(B, M, pxf, pyf)) { found = [pxf, pyf]; break; }
            }
          }
        }
        if (!found) return;

        var cx = -hx + (found[0] - M.ox) * RRES;
        var cy = -hy + (found[1] - M.oy) * RRES;
        var valid = nudgeIntoValid(v.poly, v.bb, cx, cy, placed, W, D, exactGap, exactMargin);
        if (!valid) return;

        compactItem(valid, placed, W, D, exactGap, exactMargin, compactDirs);

        var b = valid.bb;
        var nMinX = Math.min(curMinX, b[0]), nMinY = Math.min(curMinY, b[1]);
        var nMaxX = Math.max(curMaxX, b[2]), nMaxY = Math.max(curMaxY, b[3]);
        var score;
        if (strategy === 1) {
          score = b[2] * 1000 + b[3] * 10 + (nMaxX - nMinX) * (nMaxY - nMinY) * 0.001;
        } else if (strategy === 2) {
          score = (nMaxX - nMinX) * (nMaxY - nMinY) + (b[3] + hy) * 5;
        } else if (strategy === 3) {
          score = b[3] * 1000 + (hx - b[0]) * 10;
        } else if (strategy === 4) {
          score = (hy - b[1]) * 1000 + b[2] * 10;
        } else {
          score = b[3] * 1000 + b[2] * 10 + (nMaxX - nMinX) * (nMaxY - nMinY) * 0.001;
        }
        cands.push({ score: score, v: v, x: valid.x, y: valid.y, poly: valid.poly, bb: valid.bb });
      }

      for (var vi = 0; vi < vs.length; vi++) {
        if (Date.now() > deadline) return null;
        tryVariant(vs[vi]);
      }

      if (cands.length) {
        cands.sort(function (a, b) { return a.score - b.score; });
      }

      if (refineAngles && cands.length) {
        var top0 = cands[0];
        var deltas = [-5, 5, -2, 2];
        for (var di = 0; di < deltas.length; di++) {
          if (Date.now() > deadline) return null;
          var rv = makeVariantAt(tool, (top0.v.rot + deltas[di] + 360) % 360, top0.v.flip, gap);
          tryVariant(rv);
        }
        cands.sort(function (a, b) { return a.score - b.score; });
      }

      if (!cands.length) return null;

      // On randomized restarts, occasionally pick 2nd or 3rd best orientation for diversity
      var pickIdx = 0;
      if (pickRand && cands.length > 1 && n < 3) {
        var r = nextRand();
        if (r < 0.35) pickIdx = Math.min(cands.length - 1, 1 + Math.floor(nextRand() * Math.min(4, cands.length - 1)));
      }
      var best = cands[pickIdx];

      var exactPoly = translatePoly(best.v.exact, best.x, best.y);
      var exactBb = translateBbox(best.v.exactBb, best.x, best.y);
      if (!isValidExact(exactPoly, exactBb, placed, W, D, exactGap, exactMargin)) {
        var fix = nudgeIntoValid(best.v.exact, best.v.exactBb, best.x, best.y, placed, W, D, exactGap, exactMargin);
        if (!fix) return null;
        best.x = fix.x; best.y = fix.y; exactPoly = fix.poly; exactBb = fix.bb;
      }

      placed.push({
        pinned: false,
        idx: tool.idx,
        x: best.x,
        y: best.y,
        rot: best.v.rot,
        flip: best.v.flip,
        poly: exactPoly,
        bb: exactBb
      });

      if (exactBb[0] < curMinX) curMinX = exactBb[0];
      if (exactBb[1] < curMinY) curMinY = exactBb[1];
      if (exactBb[2] > curMaxX) curMaxX = exactBb[2];
      if (exactBb[3] > curMaxY) curMaxY = exactBb[3];

      var stampMask = rasterizePoly(exactPoly, Math.max(0, gap * 0.5));
      boardStamp(B, stampMask, Math.round(hx / RRES) + stampMask.ox, Math.round(hy / RRES) + stampMask.oy);
    }

    for (var pass = 0; pass < 2; pass++) {
      for (var ci = 0; ci < placed.length; ci++) {
        if (placed[ci].pinned) continue;
        var others = [];
        for (var oj = 0; oj < placed.length; oj++) if (oj !== ci) others.push(placed[oj]);
        compactItem(placed[ci], others, W, D, exactGap, exactMargin, [[-1, 0], [0, -1], [-0.7071, -0.7071]]);
      }
    }

    if (pinned.length === 0 && placed.length > 0) {
      var gx0 = Infinity, gy0 = Infinity, gx1 = -Infinity, gy1 = -Infinity;
      for (var gi = 0; gi < placed.length; gi++) {
        var gb = placed[gi].bb;
        if (gb[0] < gx0) gx0 = gb[0];
        if (gb[1] < gy0) gy0 = gb[1];
        if (gb[2] > gx1) gx1 = gb[2];
        if (gb[3] > gy1) gy1 = gb[3];
      }
      var sdx = -0.5 * (gx0 + gx1), sdy = -0.5 * (gy0 + gy1);
      var allOk = true;
      for (var si = 0; si < placed.length; si++) {
        var sp = translatePoly(placed[si].poly, sdx, sdy);
        var sb = translateBbox(placed[si].bb, sdx, sdy);
        if (!fitsInBin(sp, sb, W, D, exactMargin)) { allOk = false; break; }
      }
      if (allOk) {
        for (var si2 = 0; si2 < placed.length; si2++) {
          placed[si2].x += sdx; placed[si2].y += sdy;
        }
      }
    }

    return placed.map(function (p) {
      return { idx: p.idx, pinned: p.pinned, x: +p.x.toFixed(2), y: +p.y.toFixed(2), rot: p.rot, flip: p.flip };
    });
  }

  function shuffle(arr, seed) {
    var a = arr.slice(), s = seed | 0;
    for (var i = a.length - 1; i > 0; i--) {
      s = (Math.imul(s, 1103515245) + 12345) & 0x7fffffff;
      var j = s % (i + 1);
      var t = a[i]; a[i] = a[j]; a[j] = t;
    }
    return a;
  }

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

  function packAll(req, onProgress) {
    var tools = req.tools || [];
    var pinned = req.pinned || [];
    var gap = req.gap || 2.5;
    var margin = req.margin || 3.0;
    var allowMirror = !!req.allowMirror;
    var lock = !!req.lock;
    var lockGrid = req.lockGrid || [3, 4];
    var budgetMs = req.budgetMs || 8000;
    var t0 = Date.now();
    var deadline = t0 + budgetMs;

    var totalArea = 0;
    for (var i = 0; i < tools.length; i++) {
      tools[i].area = Math.abs(area(tools[i].pocket));
      tools[i].allowMirror = allowMirror;
      var b = bbox(tools[i].pocket);
      tools[i].maxDim = Math.max(b[2] - b[0], b[3] - b[1]);
      tools[i].minDim = Math.min(b[2] - b[0], b[3] - b[1]);
      totalArea += tools[i].area;
    }
    for (var p = 0; p < pinned.length; p++) {
      totalArea += Math.abs(area(pinned[p].placedPoly));
    }

    var variantMap = {};
    for (var ti = 0; ti < tools.length; ti++) {
      if (!variantMap[tools[ti].key]) {
        variantMap[tools[ti].key] = buildVariants(tools[ti], gap, allowMirror, 15);
      }
    }

    var byArea = tools.slice().sort(function (a, b) { return b.area - a.area; });
    var byMax = tools.slice().sort(function (a, b) { return b.maxDim - a.maxDim; });
    var byMin = tools.slice().sort(function (a, b) { return b.minDim - a.minDim; });
    var baseOrders = [byArea, byMax, byMin];

    var allGrids = footprintOrder();
    var candidates = lock ? [lockGrid] : allGrids;

    // Check plausibility and collect fine angles when a tool barely fits a grid
    function analyzeGrid(gx, gy) {
      var W = gx * 42 - 0.5, D = gy * 42 - 0.5;
      var usableW = W - 2 * margin, usableD = D - 2 * margin;
      if (usableW <= 0 || usableD <= 0) return null;
      if (totalArea > usableW * usableD * 0.94) return null;
      for (var pi = 0; pi < pinned.length; pi++) {
        var pb = bbox(pinned[pi].placedPoly);
        if (!fitsInBin(pinned[pi].placedPoly, pb, W, D, margin - 0.05)) return null;
      }
      var extraMap = {};
      var seenKeys = {};
      for (var ti2 = 0; ti2 < tools.length; ti2++) {
        var t = tools[ti2];
        if (seenKeys[t.key]) continue;
        seenKeys[t.key] = true;
        var vs = variantMap[t.key];
        var fit15 = 0;
        for (var vi = 0; vi < vs.length; vi++) {
          if (vs[vi].w <= usableW + 0.1 && vs[vi].h <= usableD + 0.1) fit15++;
        }
        if (fit15 < 4) {
          var fine = toolCanFitBox(t, usableW, usableD);
          if (!fine.length) return null; // mathematically cannot fit in any orientation!
          var extras = [];
          var flips = allowMirror ? [false, true] : [!!t.flip];
          // Sample up to 8 fine angles (+180 deg)
          var step = Math.max(1, Math.floor(fine.length / 4));
          for (var fi = 0; fi < fine.length; fi += step) {
            var r = fine[fi];
            for (var fl = 0; fl < flips.length; fl++) {
              extras.push(makeVariantAt(t, r, flips[fl], gap));
              extras.push(makeVariantAt(t, (r + 180) % 360, flips[fl], gap));
            }
          }
          extraMap[t.key] = extras;
        }
      }
      return { gx: gx, gy: gy, W: W, D: D, extraMap: extraMap };
    }

    function tryGridFast(info, gridDeadline) {
      var strategies = [0, 1, 2, 3];
      for (var oi = 0; oi < baseOrders.length; oi++) {
        for (var si = 0; si < strategies.length; si++) {
          if (Date.now() > gridDeadline) return null;
          var res = packAttempt(info.W, info.D, baseOrders[oi], variantMap, info.extraMap, pinned, gap, margin, strategies[si], false, 0, gridDeadline);
          if (res) return res;
        }
      }
      return null;
    }

    function tryGridDeep(info, gridDeadline) {
      var strategies = [0, 1, 2, 3, 4];
      for (var oi = 0; oi < baseOrders.length; oi++) {
        for (var si = 0; si < 2; si++) {
          if (Date.now() > gridDeadline) return null;
          var res = packAttempt(info.W, info.D, baseOrders[oi], variantMap, info.extraMap, pinned, gap, margin, strategies[si], true, 0, gridDeadline);
          if (res) return res;
        }
      }
      var seed = 1337;
      while (Date.now() < gridDeadline) {
        seed = (Math.imul(seed, 1664525) + 1013904223) | 0;
        var ord = shuffle(byArea, seed);
        var strat = Math.abs(seed) % 5;
        var res2 = packAttempt(info.W, info.D, ord, variantMap, info.extraMap, pinned, gap, margin, strat, (Math.abs(seed) % 3) === 0, seed, gridDeadline);
        if (res2) return res2;
      }
      return null;
    }

    var plausible = [];
    for (var ci = 0; ci < candidates.length; ci++) {
      var info = analyzeGrid(candidates[ci][0], candidates[ci][1]);
      if (info) plausible.push(info);
    }

    var best = null;
    if (lock) {
      if (plausible.length) {
        if (onProgress) onProgress(15, 'Packing ' + lockGrid[0] + ' × ' + lockGrid[1] + '…');
        var rFast = tryGridFast(plausible[0], Math.min(deadline, Date.now() + 1500));
        if (rFast) best = { g: lockGrid, placed: rFast };
        else {
          if (onProgress) onProgress(40, 'Searching ' + lockGrid[0] + ' × ' + lockGrid[1] + ' deeply…');
          var rDeep = tryGridDeep(plausible[0], deadline);
          if (rDeep) best = { g: lockGrid, placed: rDeep };
        }
      }
    } else {
      // Phase 1: fast deterministic pass smallest-area-first to get a working solution quickly
      var bestIdx = -1;
      for (var fi2 = 0; fi2 < plausible.length; fi2++) {
        if (Date.now() > deadline) break;
        var g = plausible[fi2];
        if (onProgress) onProgress(Math.min(50, Math.round(50 * (fi2 + 1) / Math.max(1, plausible.length))), 'Checking ' + g.gx + ' × ' + g.gy + '…');
        var rf = tryGridFast(g, Math.min(deadline, Date.now() + 500));
        if (rf) {
          best = { g: [g.gx, g.gy], placed: rf };
          bestIdx = fi2;
          break;
        }
      }
      // Phase 2: try to beat best on strictly smaller-area plausible grids using remaining budget
      var limitIdx = bestIdx >= 0 ? bestIdx : plausible.length;
      var smaller = [];
      for (var si2 = 0; si2 < limitIdx; si2++) {
        if (!best || plausible[si2].gx * plausible[si2].gy < best.g[0] * best.g[1]) smaller.push(plausible[si2]);
      }
      for (var sj = 0; sj < smaller.length; sj++) {
        if (Date.now() > deadline) break;
        var sg = smaller[sj];
        if (onProgress) onProgress(50 + Math.min(45, Math.round(45 * (sj + 1) / Math.max(1, smaller.length))), 'Trying tighter ' + sg.gx + ' × ' + sg.gy + '…');
        var rem = deadline - Date.now();
        var slice = Math.min(rem, Math.max(900, Math.floor(rem / (smaller.length - sj))));
        var rd = tryGridDeep(sg, Date.now() + slice);
        if (rd) {
          best = { g: [sg.gx, sg.gy], placed: rd };
          break;
        }
      }
    }

    var suggested = null;
    if (!best && lock) {
      var sugDeadline = Date.now() + 1800;
      for (var si3 = 0; si3 < allGrids.length; si3++) {
        if (Date.now() > sugDeadline) break;
        var g3 = allGrids[si3];
        if (g3[0] === lockGrid[0] && g3[1] === lockGrid[1]) continue;
        if (g3[0] * g3[1] < lockGrid[0] * lockGrid[1]) continue;
        var info3 = analyzeGrid(g3[0], g3[1]);
        if (!info3) continue;
        var sres = tryGridFast(info3, Math.min(sugDeadline, Date.now() + 450));
        if (sres) { suggested = g3; break; }
      }
    }

    return {
      ok: !!best,
      best: best,
      suggested: suggested,
      elapsedMs: Date.now() - t0,
      timedOut: !best && Date.now() >= deadline
    };
  }

  if (typeof self !== 'undefined' && typeof self.postMessage === 'function' && typeof window === 'undefined') {
    self.onmessage = function (ev) {
      var req = ev.data || {};
      var out = packAll(req, function (pct, msg) {
        self.postMessage({ type: 'progress', pct: pct, msg: msg });
      });
      self.postMessage({ type: 'done', result: out });
    };
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { packAll: packAll, fitsInBin: fitsInBin, polysTooClose: polysTooClose, edgeClearance: edgeClearance };
  } else if (root) {
    root.ToolOutlinePacker = { packAll: packAll, fitsInBin: fitsInBin, polysTooClose: polysTooClose, edgeClearance: edgeClearance };
  }
})(typeof self !== 'undefined' ? self : this);
