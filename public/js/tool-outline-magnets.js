(function () {
  'use strict';
  var TO = window.ToolOutline;
  if (!TO) return;
  var PPM = TO.ppm || 4;
  var $ = function (id) { return document.getElementById(id); };
  var canvas = $('to-edit');
  var field = $('to-magnets');
  if (!canvas || !field) return;
  var PRESETS = {
    'd6x2': { shape: 'disc', d: 6, t: 2 },
    'd6x3': { shape: 'disc', d: 6, t: 3 },
    'd8x2': { shape: 'disc', d: 8, t: 2 },
    'd8x3': { shape: 'disc', d: 8, t: 3 },
    'd10x2': { shape: 'disc', d: 10, t: 2 },
    'd10x3': { shape: 'disc', d: 10, t: 3 },
    'd12x3': { shape: 'disc', d: 12, t: 3 },
    'd14in': { shape: 'disc', d: 6.35, t: 3.175 },
    'd38in': { shape: 'disc', d: 9.525, t: 3.175 },
    'd12in': { shape: 'disc', d: 12.7, t: 3.175 },
    'b10x5x2': { shape: 'block', l: 10, w: 5, t: 2 },
    'b20x10x2': { shape: 'block', l: 20, w: 10, t: 2 },
    'b20x10x3': { shape: 'block', l: 20, w: 10, t: 3 },
    'b25x10x3': { shape: 'block', l: 25, w: 10, t: 3 },
    'b12in': { shape: 'block', l: 12.7, w: 6.35, t: 3.175 },
    'custom-disc': { shape: 'disc', custom: true },
    'custom-block': { shape: 'block', custom: true }
  };
  var magnets = []; // paper mm
  var active = false;
  var selected = -1;
  var drag = null;

  function num(id, d) { var el = $(id); var v = el ? parseFloat(el.value) : NaN; return isFinite(v) ? v : d; }
  function specOf(preset) {
    var p = PRESETS[preset] || PRESETS.d6x2;
    if (preset === 'custom-disc') return { shape: 'disc', d: num('to-magnet-custom-d', 6), t: num('to-magnet-custom-t', 2) };
    if (preset === 'custom-block') return { shape: 'block', l: num('to-magnet-custom-l', 10), w: num('to-magnet-custom-w', 5), t: num('to-magnet-custom-t', 2) };
    return p;
  }
  function presetLabel(preset) {
    var sel = $('to-magnet-preset');
    if (sel) {
      for (var i = 0; i < sel.options.length; i++) {
        if (sel.options[i].value === preset) return sel.options[i].text;
      }
    }
    var sp = specOf(preset);
    if (sp.shape === 'disc') return 'Disc ' + sp.d + '×' + sp.t + ' mm';
    return 'Block ' + sp.l + '×' + sp.w + '×' + sp.t + ' mm';
  }
  function setStatus(msg, warn) {
    var el = $('to-magnet-status');
    if (!el) return;
    el.textContent = msg || '';
    el.className = 'small to-magnet-status' + (warn ? ' warn' : '');
  }
  function updateCount() {
    var el = $('to-magnet-count');
    if (el) el.textContent = 'Magnets: ' + magnets.length;
  }
  function pointInPoly(poly, x, y) {
    if (!Array.isArray(poly) || poly.length < 3) return false;
    var inside = false;
    for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
      var xi = poly[i][0], yi = poly[i][1], xj = poly[j][0], yj = poly[j][1];
      if (((yi > y) !== (yj > y)) && (x < (xj - xi) * (y - yi) / ((yj - yi) || 1e-12) + xi)) inside = !inside;
    }
    return inside;
  }
  function dims(m) {
    if (m.shape === 'disc') return { hx: m.d / 2, hy: m.d / 2 };
    return { hx: m.l / 2, hy: m.w / 2 };
  }
  function sync() {
    field.value = JSON.stringify(magnets.map(function (m) {
      return { x: +m.x.toFixed(3), y: +m.y.toFixed(3), rot: +((m.rot || 0).toFixed(2)), preset: m.preset, shape: m.shape, d: m.d || 0, l: m.l || 0, w: m.w || 0, t: m.t };
    }));
    updateCount();
  }
  function redraw() { sync(); if (TO.refresh) TO.refresh(); drawLayoutMagnets(); }
  function imagePoint(ev) {
    var r = canvas.getBoundingClientRect();
    var v = TO.view().edit;
    var css = [ev.clientX - r.left, ev.clientY - r.top];
    return [css[0] / v.scale + v.ox, css[1] / v.scale + v.oy];
  }
  function hit(p) {
    var x = p[0] / PPM, y = p[1] / PPM;
    for (var i = magnets.length - 1; i >= 0; i--) {
      var m = magnets[i];
      var a = -(m.rot || 0) * Math.PI / 180;
      var dx = x - m.x, dy = y - m.y;
      var lx = dx * Math.cos(a) - dy * Math.sin(a);
      var ly = dx * Math.sin(a) + dy * Math.cos(a);
      var d = dims(m);
      if (m.shape === 'disc') { if (Math.hypot(lx, ly) <= d.hx + 0.6) return i; }
      else if (Math.abs(lx) <= d.hx + 0.6 && Math.abs(ly) <= d.hy + 0.6) return i;
    }
    return -1;
  }
  function drawMagnet(ctx, m, vs, sel, idx) {
    vs = vs || 1;
    var cx = m.x * PPM, cy = m.y * PPM;
    ctx.save();
    ctx.translate(cx, cy);
    ctx.rotate((m.rot || 0) * Math.PI / 180);
    ctx.beginPath();
    if (m.shape === 'disc') ctx.arc(0, 0, m.d / 2 * PPM, 0, Math.PI * 2);
    else ctx.rect(-m.l / 2 * PPM, -m.w / 2 * PPM, m.l * PPM, m.w * PPM);
    // High-contrast white outer halo so magnets stand out on both dark tool photos and light backgrounds.
    ctx.strokeStyle = '#ffffff';
    ctx.lineWidth = (sel ? 5.2 : 3.8) / vs;
    ctx.stroke();
    ctx.fillStyle = sel ? 'rgba(234,88,12,0.90)' : 'rgba(245,158,11,0.85)';
    ctx.fill();
    ctx.strokeStyle = sel ? '#431407' : '#7c2d12';
    ctx.lineWidth = (sel ? 2.4 : 1.8) / vs;
    ctx.stroke();
    if (m.shape !== 'disc') {
      ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(m.l / 2 * PPM, 0);
      ctx.strokeStyle = '#431407'; ctx.lineWidth = 1.4 / vs; ctx.stroke();
    }
    ctx.restore();
    // Upright compact label ("M1", "M2", ...) centered on the magnet.
    if (typeof idx === 'number') {
      var label = 'M' + (idx + 1);
      var fontPx = 11 / vs;
      ctx.save();
      ctx.font = 'bold ' + fontPx + 'px sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.lineWidth = 3 / vs;
      ctx.strokeStyle = 'rgba(255,255,255,0.95)';
      ctx.strokeText(label, cx, cy);
      ctx.fillStyle = '#111827';
      ctx.fillText(label, cx, cy);
      ctx.restore();
    }
  }
  var prevDraw = window.ToolOutlineAfterDraw;
  window.ToolOutlineAfterDraw = function (ctx, vs) {
    if (prevDraw) prevDraw(ctx, vs);
    magnets.forEach(function (m, i) { drawMagnet(ctx, m, vs, i === selected, i); });
  };

  function setActive(on) {
    active = on;
    var b = $('to-magnet-tool');
    if (b) {
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.textContent = on ? 'Magnet: ON' : 'Magnet';
    }
    canvas.style.cursor = on ? 'crosshair' : '';
    if (on) {
      var preset = ($('to-magnet-preset') || {}).value || 'd6x2';
      setStatus('Magnet placement ON (' + presetLabel(preset) + '). Click inside the pocket to drop a magnet.', false);
    } else {
      setStatus('Magnet placement OFF. Magnets: ' + magnets.length + '.', false);
    }
  }
  if ($('to-magnet-tool')) $('to-magnet-tool').addEventListener('click', function () { setActive(!active); });
  function customVis() {
    var p = ($('to-magnet-preset') || {}).value || 'd6x2';
    var disc = p === 'custom-disc', block = p === 'custom-block';
    if ($('to-magnet-custom-d-wrap')) $('to-magnet-custom-d-wrap').hidden = !disc;
    if ($('to-magnet-custom-l-wrap')) $('to-magnet-custom-l-wrap').hidden = !block;
    if ($('to-magnet-custom-w-wrap')) $('to-magnet-custom-w-wrap').hidden = !block;
    if ($('to-magnet-custom-t-wrap')) $('to-magnet-custom-t-wrap').hidden = !(disc || block);
  }
  if ($('to-magnet-preset')) $('to-magnet-preset').addEventListener('change', function () {
    customVis();
    var p = $('to-magnet-preset').value || 'd6x2';
    if (active) setStatus('Magnet placement ON (' + presetLabel(p) + '). Click inside the pocket to drop a magnet.', false);
    else setStatus('Selected ' + presetLabel(p) + '. Click "Magnet" to drop magnets on the outline.', false);
  });
  ['to-magnet-custom-d', 'to-magnet-custom-l', 'to-magnet-custom-w', 'to-magnet-custom-t'].forEach(function (id) {
    if (!$(id)) return;
    $(id).addEventListener('input', function () {
      if (selected < 0 || !magnets[selected]) return;
      var m = magnets[selected];
      if (m.preset !== 'custom-disc' && m.preset !== 'custom-block') return;
      var sp = specOf(m.preset);
      m.d = sp.d || 0; m.l = sp.l || sp.d || 0; m.w = sp.w || sp.d || 0; m.t = sp.t;
      redraw();
    });
  });
  customVis();
  if ($('to-magnet-apply')) $('to-magnet-apply').addEventListener('click', function () {
    if (selected < 0 || !magnets[selected]) {
      setStatus('Select a placed magnet first to change its type.', true);
      return;
    }
    var p = ($('to-magnet-preset') || {}).value || 'd6x2';
    var sp = specOf(p);
    magnets[selected].preset = p;
    magnets[selected].shape = sp.shape;
    magnets[selected].d = sp.d || 0; magnets[selected].l = sp.l || sp.d || 0; magnets[selected].w = sp.w || sp.d || 0; magnets[selected].t = sp.t;
    setStatus('Updated magnet M' + (selected + 1) + ' to ' + presetLabel(p) + '.', false);
    redraw();
  });
  if ($('to-magnet-rotate')) $('to-magnet-rotate').addEventListener('click', function () {
    if (selected < 0 || !magnets[selected]) {
      setStatus('Select a placed block magnet first to rotate it.', true);
      return;
    }
    if (magnets[selected].shape !== 'block') {
      setStatus('Magnet M' + (selected + 1) + ' is a round disc and does not need rotation.', false);
      return;
    }
    magnets[selected].rot = ((magnets[selected].rot || 0) + 15) % 360;
    setStatus('Rotated magnet M' + (selected + 1) + ' to ' + magnets[selected].rot + '°.', false);
    redraw();
  });
  function removeSelected() {
    if (selected < 0) {
      setStatus('Select a placed magnet first to delete it.', true);
      return;
    }
    var numRemoved = selected + 1;
    magnets.splice(selected, 1);
    selected = -1;
    setStatus('Deleted magnet M' + numRemoved + '. Magnets remaining: ' + magnets.length + '.', false);
    redraw();
  }
  if ($('to-magnet-delete')) $('to-magnet-delete').addEventListener('click', removeSelected);

  canvas.addEventListener('pointerdown', function (ev) {
    if (!TO.hasRect()) {
      if (active && ev.button === 0) {
        setStatus('Cannot place a magnet yet: upload/rectify a photo or open a library tool first.', true);
        ev.preventDefault(); ev.stopImmediatePropagation();
      }
      return;
    }
    var p = imagePoint(ev);
    var i = hit(p);
    if (ev.button === 2 || ev.altKey) {
      if (i >= 0) {
        magnets.splice(i, 1);
        if (selected === i) selected = -1;
        else if (selected > i) selected--;
        setStatus('Deleted magnet M' + (i + 1) + '. Magnets remaining: ' + magnets.length + '.', false);
        redraw();
        ev.preventDefault(); ev.stopImmediatePropagation();
      }
      return;
    }
    if (ev.button !== 0) return;
    if (i >= 0) {
      selected = i;
      drag = { i: i, dx: p[0] / PPM - magnets[i].x, dy: p[1] / PPM - magnets[i].y };
      try { canvas.setPointerCapture(ev.pointerId); } catch (e) {}
      setStatus('Selected magnet M' + (i + 1) + ' (' + presetLabel(magnets[i].preset) + ') — drag to move, right-click or Alt-click to delete.', false);
      redraw();
      ev.preventDefault(); ev.stopImmediatePropagation();
      return;
    }
    if (!active) { if (selected >= 0) { selected = -1; redraw(); } return; }
    var st = TO.state ? TO.state() : {};
    var outline = st.outline || [];
    if (outline.length < 3) {
      setStatus('Cannot place a magnet yet: trace or load a tool outline first.', true);
      ev.preventDefault(); ev.stopImmediatePropagation();
      return;
    }
    var preset = ($('to-magnet-preset') || {}).value || 'd6x2';
    var sp = specOf(preset);
    var mx = p[0] / PPM, my = p[1] / PPM;
    magnets.push({ x: mx, y: my, rot: 0, preset: preset, shape: sp.shape, d: sp.d || 0, l: sp.l || sp.d || 0, w: sp.w || sp.d || 0, t: sp.t });
    selected = magnets.length - 1;
    var checkPoly = (st.pocket && st.pocket.length >= 3) ? st.pocket : outline;
    var inside = pointInPoly(checkPoly, p[0], p[1]);
    if (inside) {
      setStatus('Placed magnet M' + magnets.length + ' (' + presetLabel(preset) + ') at (' + mx.toFixed(1) + ', ' + my.toFixed(1) + ') mm.', false);
    } else {
      setStatus('Placed magnet M' + magnets.length + ' (' + presetLabel(preset) + ') outside the pocket — drag it inside the blue pocket.', true);
    }
    redraw();
    ev.preventDefault(); ev.stopImmediatePropagation();
  }, true);
  canvas.addEventListener('pointermove', function (ev) {
    if (!drag) return;
    var p = imagePoint(ev);
    magnets[drag.i].x = p[0] / PPM - drag.dx;
    magnets[drag.i].y = p[1] / PPM - drag.dy;
    redraw();
    ev.preventDefault(); ev.stopImmediatePropagation();
  }, true);
  function endDrag(ev) {
    if (!drag) return;
    var idx = drag.i;
    drag = null;
    var m = magnets[idx];
    if (m) {
      var st = TO.state ? TO.state() : {};
      var checkPoly = (st.pocket && st.pocket.length >= 3) ? st.pocket : (st.outline || []);
      var inside = checkPoly.length < 3 || pointInPoly(checkPoly, m.x * PPM, m.y * PPM);
      if (inside) setStatus('Moved magnet M' + (idx + 1) + ' to (' + m.x.toFixed(1) + ', ' + m.y.toFixed(1) + ') mm.', false);
      else setStatus('Moved magnet M' + (idx + 1) + ' outside the pocket — drag it inside the blue pocket.', true);
    }
    sync();
    if (ev) ev.stopImmediatePropagation();
  }
  canvas.addEventListener('pointerup', endDrag, true);
  canvas.addEventListener('contextmenu', function (ev) {
    var i = hit(imagePoint(ev));
    if (i >= 0) { ev.preventDefault(); ev.stopImmediatePropagation(); }
  }, true);

  function loadList(list) {
    magnets = (Array.isArray(list) ? list : []).map(function (m) {
      var preset = PRESETS[m.preset] ? m.preset : (m.shape === 'block' ? 'custom-block' : 'custom-disc');
      var sp = PRESETS[preset];
      var shape = sp.shape;
      return { x: +m.x || 0, y: +m.y || 0, rot: +m.rot || 0, preset: preset, shape: shape, d: +(m.d || sp.d || 0), l: +(m.l || sp.l || m.d || 0), w: +(m.w || sp.w || m.d || 0), t: +(m.t || sp.t || 2) };
    });
    selected = -1;
    sync();
  }
  function restore() {
    var list = [];
    try { list = JSON.parse(field.value || '[]'); } catch (e) { list = []; }
    loadList(list);
  }
  restore();
  setTimeout(function () {
    if (TO.refresh) TO.refresh();
    if (magnets.length && TO.hasRect && TO.hasRect() && TO.hasPhoto && !TO.hasPhoto() && TO.fitShape) TO.fitShape();
  }, 0);

  TO.magnets = function () { return magnets.map(function (m) { return { x: +m.x.toFixed(3), y: +m.y.toFixed(3), rot: m.rot || 0, preset: m.preset, shape: m.shape, d: m.d || 0, l: m.l || 0, w: m.w || 0, t: m.t }; }); };
  TO.setMagnets = function (list) { loadList(list || []); redraw(); };
  var origLoad = TO.loadShape;
  TO.loadShape = function (pts, sc, label, mags, opts) {
    var shift = origLoad(pts, sc, label, mags, opts) || { tx: 0, ty: 0 };
    var shifted = (Array.isArray(mags) ? mags : []).map(function (m) {
      return Object.assign({}, m, { x: (+m.x || 0) + shift.tx, y: (+m.y || 0) + shift.ty });
    });
    loadList(shifted);
    if (TO.fitShape) TO.fitShape();
    redraw();
    return shift;
  };
  var origCurrent = TO.current;
  TO.current = function () {
    var c = origCurrent();
    c.magnets = TO.magnets();
    return c;
  };

  function drawLayoutMagnets() {
    // Multi-tool layout redraw is triggered by its own canvas; hook below.
    if (window.ToolOutlineMulti && window.ToolOutlineMulti.redraw) window.ToolOutlineMulti.redraw();
  }
  window.ToolOutlineMagnets = { draw: drawMagnet, list: function () { return magnets; }, presets: PRESETS };
})();

(function () {
  var mode = document.getElementById('to-magnet-mode');
  var clr = document.getElementById('to-magnet-clearance');
  if (!mode || !clr) return;
  var defaults = { press: 0.10, glue: 0.25, hidden: 0.25 };
  var prev = mode.value;
  mode.addEventListener('change', function () {
    var cur = parseFloat(clr.value);
    var wasDefault = isFinite(cur) && Math.abs(cur - defaults[prev]) < 0.001;
    if (wasDefault) clr.value = defaults[mode.value].toFixed(2);
    prev = mode.value;
  });
})();
