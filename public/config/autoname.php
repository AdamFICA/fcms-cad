<?php
/**
 * Auto project names and commit messages for the CAD Repo generators.
 *
 * The "Project name" field in each generator's Save area is the project slug
 * (lowercase letters, numbers, dash, underscore), matching the existing project
 * folders such as cat40-shipping-bracket and hsk-100-shipping-bracket. The auto
 * value is a slug built from the resolved spec, and the readable auto name is
 * stored as the project title. When the auto slug is already taken, the next
 * free "-2", "-3", ... suffix is used.
 */

function cad_autoname_slugify(string $text): string {
    $text = str_replace(['°', '"', '″', '×', '/'], ['deg', 'in', 'in', 'x', '-'], $text);
    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9_-]+/', '-', $text) ?? '';
    $text = preg_replace('/-{2,}/', '-', $text) ?? '';
    $text = trim($text, '-_');
    $text = substr($text, 0, 63);
    $text = trim($text, '-_');
    return $text === '' ? 'project' : $text;
}

function cad_autoname_taken(string $slug): bool {
    return file_exists(CAD_DESIGNS . '/' . $slug);
}

/** Returns [available slug, true when the base slug was already taken]. */
function cad_autoname_available(string $base): array {
    if (!cad_autoname_taken($base)) {
        return [$base, false];
    }
    for ($n = 2; $n < 1000; $n++) {
        $suffix = '-' . $n;
        $cand = rtrim(substr($base, 0, 63 - strlen($suffix)), '-_') . $suffix;
        if (!cad_autoname_taken($cand)) {
            return [$cand, true];
        }
    }
    return [$base, true];
}

function cad_bit_hex_label(array $s): string {
    $af = (float)$s['hex_af'];
    if (abs($af - 6.35) < 0.011) {
        return '1/4';
    }
    if (abs($af - 7.9375) < 0.011) {
        return '5/16';
    }
    return cad_bit_fmt($af) . ' mm';
}

/** @return array{slug:string,title:string,message:string} */
function cad_bit_autoname(array $s): array {
    $grid = $s['grid_x'] . 'x' . $s['grid_y'];
    $hex = cad_bit_hex_label($s);
    $hexName = str_contains($hex, 'mm') ? $hex . ' Hex' : $hex . ' Hex';
    $ang = cad_bit_fmt((float)$s['angle'], 1);
    $mag = !empty($s['magnetic']);
    $title = 'Bit Holder ' . $grid . ' ' . $hexName . ' ' . $ang . '°' . ($mag ? ' Magnetic' : '');
    $len = cad_bit_fmt((float)$s['bit_length'], 1);
    $parts = [
        $grid . ' grid',
        (str_contains($hex, 'mm') ? $hex : $hex . '"') . ' hex',
        $ang . '° tilt',
        $len . ' mm bits',
        (int)$s['count'] . ' bits (' . (int)$s['cols_used'] . ' × ' . (int)$s['rows_used'] . ')',
    ];
    if ($mag) {
        $parts[] = (int)$s['magnet_count'] . ' magnet' . ((int)$s['magnet_count'] === 1 ? '' : 's');
    } else {
        $parts[] = 'no magnets';
    }
    if (!empty($s['label']) && (string)$s['label_text'] !== '') {
        $parts[] = "label '" . $s['label_text'] . "'";
    }
    return [
        'slug' => cad_autoname_slugify($title),
        'title' => $title,
        'message' => mb_substr('Generate bit holder: ' . implode(', ', $parts), 0, 200),
    ];
}

function cad_bin_layout_short(array $s): array {
    return match ($s['layout']) {
        'none' => ['No Dividers', 'no-dividers'],
        'grid' => [$s['cols'] . 'x' . $s['rows'] . ' Grid', $s['cols'] . 'x' . $s['rows'] . '-grid'],
        'half_v' => ['Half Split Vertical', 'half-split-vertical'],
        'half_h' => ['Half Split Horizontal', 'half-split-horizontal'],
        'quarters' => ['Quarters', 'quarters'],
        'diag' => ['Diagonal Split', 'diagonal-split'],
        'diag_other' => ['Diagonal Split', 'diagonal-split'],
        'custom' => ['Custom Dividers', 'custom-dividers'],
        default => [(string)$s['layout'], cad_autoname_slugify((string)$s['layout'])],
    };
}

/** @return array{slug:string,title:string,message:string} */
function cad_bin_autoname(array $s): array {
    $grid = $s['grid_x'] . 'x' . $s['grid_y'];
    $hu = cad_bin_fmt((float)$s['height_u'], 2);
    [$layTitle, $laySlug] = cad_bin_layout_short($s);
    $title = 'Gridfinity Bin ' . $grid . ' ' . $hu . 'U ' . $layTitle;
    $count = (int)$s['count'];
    $parts = [
        $grid . ' grid',
        $hu . 'U (' . cad_bin_fmt((float)$s['H'], 1) . ' mm)',
        cad_bin_layout_label($s),
        $count . ' compartment' . ($count === 1 ? '' : 's'),
    ];
    $parts[] = (float)$s['fillet'] > 0 ? cad_bin_fmt((float)$s['fillet'], 1) . ' mm bottom fillet' : 'no bottom fillet';
    if (!empty($s['lip'])) {
        $parts[] = 'stacking lip';
    }
    if (($s['magnets'] ?? 'none') !== 'none') {
        $parts[] = (int)$s['magnet_count'] . ' magnet holes';
    }
    $slug = cad_autoname_slugify('Gridfinity Bin ' . $grid . ' ' . $hu . 'U') . '-' . $laySlug;
    if (!empty($s['overhang_enabled']) && !empty($s['overhang'])) {
        $titleParts = [];
        $slugParts = [];
        foreach (['front' => 'f', 'back' => 'b', 'left' => 'l', 'right' => 'r'] as $side => $short) {
            $value = (float)($s['overhang'][$side] ?? 0.0);
            if ($value > 0) {
                $compact = cad_bin_fmt($value);
                $titleParts[] = $short . $compact;
                // Project slugs cannot contain a dot; use p as the decimal separator.
                $slugParts[] = $short . str_replace('.', 'p', $compact);
            }
        }
        if ($titleParts) {
            $suffix = '-oh-' . implode('-', $slugParts);
            $title .= ' -oh-' . implode('-', $titleParts);
            // Keep the overhang suffix even when the slug reaches the 63-character limit.
            $slug = rtrim(substr($slug, 0, 63 - strlen($suffix)), '-_') . $suffix;
        }
    }
    $lift = '';
    if (!empty($s['lift_handle'])) {
        $lift .= '-handle';
    }
    if (!empty($s['lift_notch'])) {
        $lift .= '-notch';
    }
    if ($lift !== '') {
        $title .= $lift;
        $slug = rtrim(substr($slug, 0, 63 - strlen($lift)), '-_') . $lift;
    }
    return [
        'slug' => $slug,
        'title' => $title,
        'message' => mb_substr('Generate Gridfinity bin: ' . implode(', ', $parts), 0, 200),
    ];
}

/** @return array{slug:string,title:string,message:string} */
function cad_bracket_autoname(array $s): array {
    $name = $s['preset'] === 'Custom' ? 'Custom' : cad_bracket_label_for((string)$s['preset']);
    if ($s['preset'] === 'Custom' && trim((string)$s['label_text']) !== '' && !empty($s['label_on'])) {
        $name = 'Custom ' . trim((string)$s['label_text']);
    }
    $title = $name . ' Shipping Bracket';
    $n = (int)$s['count'];
    $parts = [$name];
    if (!empty($s['label_on']) && (string)$s['label_text'] !== '') {
        $parts[] = "label '" . $s['label_text'] . "' " . cad_bracket_fmt((float)$s['label_depth']) . ' mm deep';
    } else {
        $parts[] = 'no label';
    }
    $parts[] = $n . ' ' . ($n === 1 ? 'copy' : 'copies') . ' per plate';
    $parts[] = 'pocket Ø' . cad_bracket_fmt((float)$s['pocket_diameter']) . ' mm';
    $slug = cad_autoname_slugify($title) . ($n > 1 ? '-x' . $n : '');
    return [
        'slug' => $slug,
        'title' => $title,
        'message' => mb_substr('Generate shipping bracket: ' . implode(', ', $parts), 0, 200),
    ];
}

/**
 * Payload for the page and live updates.
 * @return array{slug:string,base_slug:string,title:string,message:string,adjusted:bool,note:string}
 */
function cad_autoname_payload(array $auto): array {
    [$slug, $adjusted] = cad_autoname_available($auto['slug']);
    $note = $adjusted ? $auto['slug'] . ' already exists, so ' . $slug . ' will be used.' : '';
    return [
        'slug' => $slug,
        'base_slug' => $auto['slug'],
        'title' => $auto['title'],
        'message' => $auto['message'],
        'adjusted' => $adjusted,
        'note' => $note,
    ];
}

/**
 * Decide the slug, title and commit message for a save.
 * Blank fields fall back to the auto values (works without JavaScript).
 * A typed slug is slugified, so a readable name also works.
 * @return array{ok:bool,error:string,slug:string,title:string,message:string,auto:bool}
 */
function cad_autoname_for_save(array $auto, array $post): array {
    if (function_exists('cad_gensave_autoname_override')) {
        $rev = cad_gensave_autoname_override($auto, $post);
        if ($rev !== null) {
            return $rev;
        }
    }
    $typed = is_string($post['project_slug'] ?? null) ? trim($post['project_slug']) : '';
    $msg = is_string($post['commit_message'] ?? null) ? trim($post['commit_message']) : '';
    [$autoSlug, ] = cad_autoname_available($auto['slug']);
    $isAuto = false;
    if ($typed === '') {
        $slug = $autoSlug;
        $isAuto = true;
    } else {
        $slug = cad_autoname_slugify($typed);
        if ($slug === $auto['slug'] || $slug === $autoSlug) {
            $isAuto = true;
            if ($slug === $auto['slug']) {
                $slug = $autoSlug;
            }
        }
    }
    if (!cad_slug_ok($slug)) {
        return ['ok' => false, 'error' => 'Project name must contain letters or numbers (lowercase letters, numbers, dash or underscore).', 'slug' => $slug, 'title' => '', 'message' => '', 'auto' => false];
    }
    $title = $auto['title'];
    if (!$isAuto) {
        $title = $typed;
    }
    if ($msg === '') {
        $msg = $auto['message'];
    }
    return ['ok' => true, 'error' => '', 'slug' => $slug, 'title' => $title, 'message' => mb_substr($msg, 0, 200), 'auto' => $isAuto];
}

/** Save-area markup for the project name and commit message fields. */
function cad_autoname_fields(array $payload, array $in, string $commitPlaceholder = ''): string {
    $postedSlug = is_string($in['project_slug'] ?? null) ? trim($in['project_slug']) : '';
    $postedMsg = is_string($in['commit_message'] ?? null) ? trim($in['commit_message']) : '';
    $slugVal = $postedSlug !== '' ? $postedSlug : $payload['slug'];
    $msgVal = $postedMsg !== '' ? $postedMsg : $payload['message'];
    $h = '<div class="save-row autoname-row" data-autoname="' . cad_h(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}') . '">';
    $h .= '<label>Project name<input type="text" name="project_slug" id="project_slug" maxlength="80" value="' . cad_h($slugVal) . '" data-auto="' . ($postedSlug === '' || $postedSlug === $payload['slug'] ? '1' : '0') . '" autocomplete="off">';
    $h .= '<span class="small muted autoname-hint">Auto-filled from the options. <button type="button" class="linklike autoname-reset" data-reset="project_slug" hidden>reset to auto</button></span>';
    $h .= '</label>';
    $h .= '<label>Commit message<input type="text" name="commit_message" id="commit_message" maxlength="200" value="' . cad_h($msgVal) . '" data-auto="' . ($postedMsg === '' || $postedMsg === $payload['message'] ? '1' : '0') . '" autocomplete="off">';
    $h .= '<span class="small muted autoname-hint"><button type="button" class="linklike autoname-reset" data-reset="commit_message" hidden>reset to auto</button></span></label>';
    return $h;
}

/** Shared live auto-name behaviour for generator Save areas. */
function cad_autoname_js(): string {
    return <<<'JS'
<script>
(function () {
  var row = document.querySelector('.autoname-row');
  if (!row) return;
  var form = row.closest('form');
  if (!form) return;
  var nameEl = form.querySelector('[name="project_slug"]');
  var msgEl = form.querySelector('[name="commit_message"]');
  if (!nameEl || !msgEl) return;
  var state = {};
  try { state = JSON.parse(row.getAttribute('data-autoname') || '{}'); } catch (e) { state = {}; }
  var note = document.createElement('p');
  note.className = 'small autoname-collision';
  note.hidden = true;
  row.parentNode.insertBefore(note, row.nextSibling);
  var resets = row.querySelectorAll('.autoname-reset');
  var seq = 0;

  function slugify(text) {
    var t = String(text).replace(/\u00b0/g, 'deg').replace(/["\u2033]/g, 'in').replace(/\u00d7/g, 'x').replace(/\//g, '-');
    t = t.toLowerCase().replace(/[^a-z0-9_-]+/g, '-').replace(/-{2,}/g, '-').replace(/^[-_]+|[-_]+$/g, '');
    return t.substring(0, 63).replace(/^[-_]+|[-_]+$/g, '') || 'project';
  }
  function isAuto(el) { return el.getAttribute('data-auto') !== '0'; }
  function showResets() {
    resets.forEach(function (b) {
      var el = b.getAttribute('data-reset') === 'project_slug' ? nameEl : msgEl;
      b.hidden = isAuto(el);
    });
  }
  function showNote() {
    if (!note) return;
    var raw = nameEl.value.trim();
    var typed = slugify(raw);
    if (!isAuto(nameEl) && raw !== '' && typed !== raw) {
      note.hidden = false;
      note.textContent = 'Will be saved as project ' + typed + '.';
      return;
    }
    if (isAuto(nameEl) && state.note) {
      note.hidden = false;
      note.textContent = state.note;
      return;
    }
    note.hidden = true;
    note.textContent = '';
  }
  function apply(next) {
    if (!next || !next.slug) return;
    state = next;
    if (isAuto(nameEl)) nameEl.value = state.slug;
    if (isAuto(msgEl)) msgEl.value = state.message;
    showResets();
    showNote();
  }
  function markEdited(el) {
    var autoVal = el === nameEl ? state.slug : state.message;
    el.setAttribute('data-auto', el.value === autoVal ? '1' : '0');
    showResets();
    showNote();
  }
  nameEl.addEventListener('input', function () { markEdited(nameEl); });
  msgEl.addEventListener('input', function () { markEdited(msgEl); });
  resets.forEach(function (b) {
    b.addEventListener('click', function () {
      var el = b.getAttribute('data-reset') === 'project_slug' ? nameEl : msgEl;
      el.setAttribute('data-auto', '1');
      el.value = el === nameEl ? state.slug : state.message;
      showResets();
      showNote();
      el.focus();
    });
  });

  var timer = null;
  var inflight = null;
  var lastHash = '';
  var recent = [];
  function paramHash(fd) {
    var parts = [];
    fd.forEach(function (v, k) {
      if (k === 'csrf' || k === 'image' || k === 'project_slug' || k === 'commit_message' || k === 'action') return;
      if (typeof v === 'string') parts.push(k + '=' + v);
    });
    parts.sort();
    return parts.join('&');
  }
  function rateOk() {
    var now = Date.now();
    recent = recent.filter(function (t) { return now - t < 60000; });
    if (recent.length >= 20) return false;
    recent.push(now);
    return true;
  }
  function refresh() {
    var fd = new FormData(form);
    fd.set('action', 'autoname');
    var hash = paramHash(fd);
    if (hash === lastHash) return;
    if (!rateOk()) return;
    lastHash = hash;
    if (inflight) { try { inflight.abort(); } catch (e) {} }
    var ac = typeof AbortController === 'function' ? new AbortController() : null;
    inflight = ac;
    var mine = ++seq;
    var url = form.getAttribute('action') || window.location.pathname;
    var opts = { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' } };
    if (ac) opts.signal = ac.signal;
    fetch(url, opts)
      .then(function (res) { return res.json(); })
      .then(function (out) {
        if (mine !== seq) return;
        inflight = null;
        if (!out || !out.autoname) return;
        apply(out.autoname);
      })
      .catch(function () { if (mine === seq) inflight = null; });
  }
  function schedule(e) {
    if (e && e.isTrusted === false) return;
    if (e && e.target) {
      if (e.target === nameEl || e.target === msgEl) return;
      if (!e.target.name && !(e.target.closest && e.target.closest('[data-preset]'))) return;
    }
    clearTimeout(timer);
    timer = setTimeout(refresh, 500);
  }
  form.addEventListener('input', schedule);
  form.addEventListener('change', schedule);
  form.addEventListener('click', function (e) {
    if (e.target && e.target.closest && e.target.closest('[data-preset]')) schedule(e);
  });
  showResets();
  showNote();
})();
</script>
JS;
}
