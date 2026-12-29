<?php
/**
 * Hardware Bill of Materials helpers (designs/<slug>/project.json "bom" array).
 * Each item: qty (int >= 1), name, optional spec, usage, part_number, and
 * links: [ { "label": "McMaster-Carr", "url": "https://..." }, ... ].
 */

const CAD_BOM_MAX_ROWS = 60;
const CAD_BOM_MCMASTER = 'McMaster-Carr';
const CAD_BOM_AMAZON = 'Amazon';

/** True only for absolute http:// or https:// URLs with a host. */
function cad_bom_url_ok(string $url): bool {
    if ($url === '' || strlen($url) > 1000 || preg_match('/[\s<>"\'\\\\]/', $url)) {
        return false;
    }
    if (!preg_match('#^https?://#i', $url)) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        return false;
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    return ($scheme === 'http' || $scheme === 'https') && filter_var($url, FILTER_VALIDATE_URL) !== false;
}

/** McMaster-Carr product page for a part number, or '' if the P/N has unexpected characters. */
function cad_bom_mcmaster_pn_url(string $pn): string {
    $pn = trim($pn);
    if ($pn === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$/', $pn)) {
        return '';
    }
    return 'https://www.mcmaster.com/' . rawurlencode($pn) . '/';
}

function cad_bom_is_label(string $label, string $want): bool {
    $norm = fn(string $s) => strtolower(preg_replace('/[^a-z0-9]+/i', '', $s) ?? '');
    return $norm($label) === $norm($want);
}

/**
 * Normalized BOM items for display. Drops malformed rows and unsafe links.
 *
 * @return list<array{qty:int,name:string,spec:string,usage:string,part_number:string,links:list<array{label:string,url:string}>}>
 */
function cad_project_bom(array $meta): array {
    $raw = $meta['bom'] ?? null;
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $row) {
        if (!is_array($row)) {
            continue;
        }
        $str = fn(string $k) => isset($row[$k]) && is_scalar($row[$k]) ? trim((string)$row[$k]) : '';
        $name = $str('name');
        if ($name === '') {
            continue;
        }
        $qty = isset($row['qty']) && is_numeric($row['qty']) ? (int)$row['qty'] : 1;
        $links = [];
        if (isset($row['links']) && is_array($row['links'])) {
            foreach ($row['links'] as $ln) {
                if (!is_array($ln) || !isset($ln['url']) || !is_scalar($ln['url'])) {
                    continue;
                }
                $url = trim((string)$ln['url']);
                if (!cad_bom_url_ok($url)) {
                    continue;
                }
                $label = isset($ln['label']) && is_scalar($ln['label']) ? trim((string)$ln['label']) : '';
                $links[] = ['label' => $label !== '' ? mb_substr($label, 0, 40) : (string)parse_url($url, PHP_URL_HOST), 'url' => $url];
            }
        }
        $item = [
            'qty' => max(1, $qty),
            'name' => $name,
            'spec' => $str('spec'),
            'usage' => $str('usage'),
            'part_number' => $str('part_number'),
            'links' => $links,
        ];
        foreach (['created_at', 'updated_at'] as $timeKey) {
            if ($str($timeKey) !== '') {
                $item[$timeKey] = $str($timeKey);
            }
        }
        $out[] = $item;
    }
    return $out;
}

/** First link URL in a BOM row whose label matches, else ''. */
function cad_bom_link_url(array $item, string $label): string {
    foreach ($item['links'] ?? [] as $ln) {
        if (cad_bom_is_label((string)($ln['label'] ?? ''), $label)) {
            return (string)$ln['url'];
        }
    }
    return '';
}

/**
 * Build BOM rows from the editor POST arrays (bom_qty[], bom_name[], ...).
 * Completely blank rows are skipped. Returns [rows, errors].
 *
 * @return array{0: list<array<string,mixed>>, 1: list<string>}
 */
function cad_bom_from_post(array $post, array $previous): array {
    $col = function (string $k) use ($post): array {
        $v = $post[$k] ?? [];
        return is_array($v) ? array_values($v) : [];
    };
    $qty = $col('bom_qty');
    $name = $col('bom_name');
    $spec = $col('bom_spec');
    $usage = $col('bom_usage');
    $pn = $col('bom_part_number');
    $mc = $col('bom_mcmaster');
    $amz = $col('bom_amazon');
    $get = fn(array $a, int $i) => isset($a[$i]) && is_string($a[$i]) ? trim($a[$i]) : '';

    $n = max(count($qty), count($name), count($spec), count($usage), count($pn), count($mc), count($amz));
    $rows = [];
    $errors = [];
    $prevByName = [];
    foreach ($previous as $p) {
        $prevByName[mb_strtolower($p['name'])][] = $p;
    }
    for ($i = 0; $i < $n; $i++) {
        $r = [
            'qty' => $get($qty, $i),
            'name' => mb_substr($get($name, $i), 0, 160),
            'spec' => mb_substr($get($spec, $i), 0, 200),
            'usage' => mb_substr($get($usage, $i), 0, 300),
            'part_number' => mb_substr($get($pn, $i), 0, 80),
            'mc' => $get($mc, $i),
            'amz' => $get($amz, $i),
        ];
        if ($r['name'] === '' && $r['spec'] === '' && $r['usage'] === '' && $r['part_number'] === '' && $r['mc'] === '' && $r['amz'] === '' && ($r['qty'] === '' || $r['qty'] === '1')) {
            continue;
        }
        $label = 'Row ' . ($i + 1);
        if ($r['name'] === '') {
            $errors[] = $label . ': enter a part name.';
            continue;
        }
        $q = 1;
        if ($r['qty'] !== '') {
            if (!preg_match('/^\d{1,5}$/', $r['qty']) || (int)$r['qty'] < 1) {
                $errors[] = $label . ' (' . $r['name'] . '): quantity must be a whole number of 1 or more.';
                continue;
            }
            $q = (int)$r['qty'];
        }
        if ($r['mc'] === '' && $r['part_number'] !== '') {
            $r['mc'] = cad_bom_mcmaster_pn_url($r['part_number']);
        }
        $bad = false;
        foreach (['mc' => CAD_BOM_MCMASTER, 'amz' => CAD_BOM_AMAZON] as $k => $vendor) {
            if ($r[$k] !== '' && !cad_bom_url_ok($r[$k])) {
                $errors[] = $label . ' (' . $r['name'] . '): the ' . $vendor . ' link must be a full http:// or https:// URL.';
                $bad = true;
            }
        }
        if ($bad) {
            continue;
        }
        $links = [];
        if ($r['mc'] !== '') {
            $links[] = ['label' => CAD_BOM_MCMASTER, 'url' => $r['mc']];
        }
        if ($r['amz'] !== '') {
            $links[] = ['label' => CAD_BOM_AMAZON, 'url' => $r['amz']];
        }
        // Keep links to other suppliers that were added by hand in project.json.
        $key = mb_strtolower($r['name']);
        if (!empty($prevByName[$key])) {
            $prev = array_shift($prevByName[$key]);
            foreach ($prev['links'] as $ln) {
                if (!cad_bom_is_label($ln['label'], CAD_BOM_MCMASTER) && !cad_bom_is_label($ln['label'], CAD_BOM_AMAZON)) {
                    $links[] = $ln;
                }
            }
        }
        $item = ['qty' => $q, 'name' => $r['name']];
        if ($r['spec'] !== '') {
            $item['spec'] = $r['spec'];
        }
        if ($r['usage'] !== '') {
            $item['usage'] = $r['usage'];
        }
        if ($r['part_number'] !== '') {
            $item['part_number'] = $r['part_number'];
        }
        $item['links'] = $links;
        $rows[] = $item;
    }
    if (count($rows) > CAD_BOM_MAX_ROWS) {
        $errors[] = 'A BOM can have at most ' . CAD_BOM_MAX_ROWS . ' rows.';
    }
    return [$rows, $errors];
}

/**
 * Save the BOM into project.json, keeping every other field as stored.
 * An empty list removes the "bom" key so hardware-free projects stay clean.
 */
function cad_project_bom_write(string $slug, array $rows): bool {
    $dir = CAD_DESIGNS . '/' . $slug;
    if (!is_dir($dir)) {
        return false;
    }
    $path = $dir . '/project.json';
    $doc = [];
    if (is_file($path)) {
        $decoded = json_decode((string)file_get_contents($path), true);
        if (!is_array($decoded)) {
            return false;
        }
        $doc = $decoded;
    }
    if ($rows) {
        $doc['bom'] = array_values($rows);
    } else {
        unset($doc['bom']);
    }
    $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    // Match the 2-space indentation the project generator scripts write.
    $json = preg_replace_callback('/^(?: {4})+/m', fn(array $m) => str_repeat(' ', intdiv(strlen($m[0]), 2)), $json) ?? $json;
    return file_put_contents($path, $json . "\n", LOCK_EX) !== false;
}

/** Bill of Materials (Hardware) card. Caller renders it only when $bom is not empty. */
function cad_bom_section(string $slug, array $bom): string {
    $h = '<section class="panel" id="bom"><div class="panel-head bom-head"><h2>Bill of Materials <span class="muted">(Hardware)</span></h2>';
    $h .= '<button type="button" class="secondary small" data-open-bom>Edit BOM</button></div>';
    $h .= '<p class="muted small bom-intro">Hardware that is not printed. Links open the supplier in a new tab.</p>';
    $h .= '<div class="bom-scroll"><table class="bom-table"><thead><tr><th class="bom-qty">Qty</th><th>Part / Spec</th><th>Where Used</th><th>Buy / Links</th></tr></thead><tbody>';
    foreach ($bom as $item) {
        $h .= '<tr><td class="bom-qty" data-label="Qty"><strong>' . cad_h((string)$item['qty']) . '&times;</strong></td>';
        $h .= '<td data-label="Part / Spec"><div class="bom-name">' . cad_h($item['name']) . '</div>';
        if ($item['spec'] !== '') {
            $h .= '<div class="muted small">' . cad_h($item['spec']) . '</div>';
        }
        foreach (['created_at' => 'Added', 'updated_at' => 'Updated'] as $timeKey => $timeLabel) {
            if (!empty($item[$timeKey])) {
                $h .= '<div class="muted small">' . $timeLabel . ' ' . cad_time($item[$timeKey]) . '</div>';
            }
        }
        $h .= '</td>';
        $h .= '<td data-label="Where Used">' . ($item['usage'] !== '' ? cad_h($item['usage']) : '<span class="muted">&mdash;</span>') . '</td>';
        $h .= '<td data-label="Buy / Links" class="bom-links">';
        if ($item['part_number'] !== '') {
            $h .= '<span class="badge part" title="Part number">' . cad_h($item['part_number']) . '</span> ';
        }
        foreach ($item['links'] as $ln) {
            $h .= '<a class="link-pill" href="' . cad_h($ln['url']) . '" target="_blank" rel="noopener noreferrer">' . cad_h($ln['label']) . ' &#8599;</a> ';
        }
        if ($item['part_number'] === '' && !$item['links']) {
            $h .= '<span class="muted">&mdash;</span>';
        }
        $h .= '</td></tr>';
    }
    $h .= '</tbody></table></div></section>';
    return $h;
}

function cad_bom_editor_row(array $item, bool $template = false): string {
    $v = fn(string $k) => cad_h((string)($item[$k] ?? ''));
    $h = '<div class="bom-edit-row"' . ($template ? ' data-bom-template hidden' : '') . '>';
    $h .= '<label class="bom-f-qty">Qty <input type="number" name="bom_qty[]" min="1" step="1" value="' . ($template ? '1' : cad_h((string)($item['qty'] ?? 1))) . '"></label>';
    $h .= '<label class="bom-f-name">Name <input name="bom_name[]" maxlength="160" value="' . $v('name') . '" placeholder="M3 &times; 30 mm Socket Head Cap Screw"></label>';
    $h .= '<label class="bom-f-spec">Spec <input name="bom_spec[]" maxlength="200" value="' . $v('spec') . '" placeholder="18-8 Stainless Steel (DIN 912)"></label>';
    $h .= '<label class="bom-f-usage">Where used <input name="bom_usage[]" maxlength="300" value="' . $v('usage') . '" placeholder="Rear hinge pins"></label>';
    $h .= '<label class="bom-f-pn">Part # <input name="bom_part_number[]" maxlength="80" value="' . $v('part_number') . '" placeholder="optional"></label>';
    $h .= '<label class="bom-f-mc">McMaster-Carr URL <input type="url" name="bom_mcmaster[]" maxlength="1000" value="' . cad_h(cad_bom_link_url($item, CAD_BOM_MCMASTER)) . '" placeholder="https://www.mcmaster.com/..."></label>';
    $h .= '<label class="bom-f-amz">Amazon URL <input type="url" name="bom_amazon[]" maxlength="1000" value="' . cad_h(cad_bom_link_url($item, CAD_BOM_AMAZON)) . '" placeholder="https://www.amazon.com/..."></label>';
    $h .= '<div class="bom-f-del"><button type="button" class="danger small" data-bom-remove>Remove</button></div>';
    $other = [];
    foreach ($item['links'] ?? [] as $ln) {
        if (!cad_bom_is_label($ln['label'], CAD_BOM_MCMASTER) && !cad_bom_is_label($ln['label'], CAD_BOM_AMAZON)) {
            $other[] = $ln['label'];
        }
    }
    if ($other) {
        $h .= '<p class="muted small bom-other">Also linked: ' . cad_h(implode(', ', $other)) . ' (kept when you save)</p>';
    }
    $h .= '</div>';
    return $h;
}

/** BOM editor dialog. Always rendered on the project page so "+ Add Hardware BOM" works when empty. */
function cad_bom_dialog(string $slug, array $bom, string $csrf): string {
    $h = '<dialog class="modal bom-modal" id="dlg-bom" aria-labelledby="dlg-bom-title">';
    $h .= '<form method="post" action="' . cad_h(cad_url('/project/' . rawurlencode($slug) . '/bom')) . '" class="modal-form" id="form-bom">';
    $h .= '<div class="modal-head"><h2 id="dlg-bom-title">' . ($bom ? 'Edit Bill of Materials' : 'Add Hardware BOM') . '</h2><button type="button" class="modal-close" data-close-bom aria-label="Close">&times;</button></div>';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h($csrf) . '">';
    $h .= '<p class="muted small">One row per hardware item. Leave the McMaster-Carr URL blank and enter a McMaster part number to link <code>mcmaster.com/&lt;part #&gt;</code> automatically. Links must start with http:// or https://. Remove every row and save to clear the BOM.</p>';
    $h .= '<div id="bom-rows">';
    foreach ($bom as $item) {
        $h .= cad_bom_editor_row($item);
    }
    if (!$bom) {
        $h .= cad_bom_editor_row([]);
    }
    $h .= '</div>';
    $h .= '<template id="bom-row-template">' . cad_bom_editor_row([], true) . '</template>';
    $h .= '<div><button type="button" class="quiet-btn small" id="bom-add-row">+ Add row</button></div>';
    $h .= '<div class="modal-actions"><button type="submit">Save BOM</button><button type="button" class="quiet-btn" data-close-bom>Cancel</button></div>';
    $h .= '</form></dialog>';
    $h .= '<script>' . cad_bom_dialog_js() . '</script>';
    return $h;
}

function cad_bom_dialog_js(): string {
    return <<<'JS'
(function () {
  var dlg = document.getElementById('dlg-bom');
  if (!dlg) return;
  var supportsDialog = typeof dlg.showModal === 'function';
  function open() {
    if (supportsDialog) { dlg.showModal(); } else { dlg.setAttribute('open', ''); dlg.classList.add('fallback'); }
    var first = dlg.querySelector('input[name="bom_name[]"]');
    if (first) first.focus();
  }
  function close() {
    if (supportsDialog) { dlg.close(); } else { dlg.removeAttribute('open'); dlg.classList.remove('fallback'); }
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-open-bom]'), function (b) {
    b.addEventListener('click', open);
  });
  Array.prototype.forEach.call(dlg.querySelectorAll('[data-close-bom]'), function (b) {
    b.addEventListener('click', close);
  });
  dlg.addEventListener('click', function (e) { if (e.target === dlg) close(); });
  var rows = document.getElementById('bom-rows');
  var tpl = document.getElementById('bom-row-template');
  var add = document.getElementById('bom-add-row');
  if (add && rows && tpl) {
    add.addEventListener('click', function () {
      var frag = tpl.content.cloneNode(true);
      var row = frag.querySelector('.bom-edit-row');
      if (row) { row.removeAttribute('hidden'); row.removeAttribute('data-bom-template'); }
      rows.appendChild(frag);
      var inputs = rows.querySelectorAll('.bom-edit-row:last-child input[name="bom_name[]"]');
      if (inputs.length) inputs[0].focus();
    });
  }
  if (rows) {
    rows.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-bom-remove]') : null;
      if (!btn) return;
      var row = btn.closest('.bom-edit-row');
      if (row) row.remove();
    });
  }
})();
JS;
}

// ---------------------------------------------------------------------------
// File-based Bill of Materials: designs/<slug>/bom.json (preferred) or BOM.md.
// Generic for any project. bom.json: { "items": [ { qty, part|name, spec, used_for|usage,
// group, part_number, links: [ {vendor, url, pack, price, note} ] | [ {label, url} ] | [ "https://..." ], pack_price } ], notes: [] }
// or a plain list of items. BOM.md: the first Markdown pipe table, columns matched by header.
// ---------------------------------------------------------------------------

const CAD_BOM_FILE_JSON = 'bom.json';
const CAD_BOM_FILE_MD = 'BOM.md';
const CAD_BOM_FILE_MAX_BYTES = 512000;

/** Find the BOM file name in a list of project-relative paths (case-insensitive). Returns [name, kind] or null. */
function cad_bom_file_pick(array $names): ?array {
    $json = null;
    $md = null;
    foreach ($names as $n) {
        if (!is_string($n) || str_contains($n, '/')) {
            continue;
        }
        if (strcasecmp($n, CAD_BOM_FILE_JSON) === 0 && $json === null) {
            $json = $n;
        } elseif (strcasecmp($n, CAD_BOM_FILE_MD) === 0 && $md === null) {
            $md = $n;
        }
    }
    if ($json !== null) {
        return [$json, 'json'];
    }
    if ($md !== null) {
        return [$md, 'md'];
    }
    return null;
}

/** Normalize one BOM item from bom.json. */
function cad_bom_file_item(array $row): ?array {
    $str = function (array $keys) use ($row): string {
        foreach ($keys as $k) {
            if (isset($row[$k]) && is_scalar($row[$k]) && trim((string)$row[$k]) !== '') {
                return trim((string)$row[$k]);
            }
        }
        return '';
    };
    $part = $str(['part', 'name', 'item']);
    if ($part === '') {
        return null;
    }
    $links = [];
    if (isset($row['links']) && is_array($row['links'])) {
        foreach ($row['links'] as $ln) {
            $detail = [];
            if (is_string($ln)) {
                $url = trim($ln);
                $label = '';
            } elseif (is_array($ln) && isset($ln['url']) && is_scalar($ln['url'])) {
                $url = trim((string)$ln['url']);
                $lf = fn(string $k) => isset($ln[$k]) && is_scalar($ln[$k]) ? trim((string)$ln[$k]) : '';
                $label = $lf('label') !== '' ? $lf('label') : $lf('vendor');
                foreach (['pack', 'price', 'note'] as $lk) {
                    if ($lf($lk) !== '') {
                        $detail[$lk] = $lf($lk);
                    }
                }
            } else {
                continue;
            }
            if (!cad_bom_url_ok($url)) {
                continue;
            }
            $links[] = ['label' => $label !== '' ? mb_substr($label, 0, 40) : (string)parse_url($url, PHP_URL_HOST), 'url' => $url] + $detail;
        }
    }
    foreach (['mcmaster' => CAD_BOM_MCMASTER, 'amazon' => CAD_BOM_AMAZON] as $k => $vendor) {
        if (isset($row[$k]) && is_string($row[$k]) && cad_bom_url_ok(trim($row[$k]))) {
            $links[] = ['label' => $vendor, 'url' => trim($row[$k])];
        }
    }
    $qty = $str(['qty', 'quantity']);
    return [
        'qty' => $qty !== '' ? $qty : '1',
        'part' => $part,
        'spec' => $str(['spec', 'specification']),
        'used_for' => $str(['used_for', 'usage', 'use', 'where_used']),
        'group' => $str(['group', 'category']),
        'part_number' => $str(['part_number', 'pn']),
        'links' => $links,
        'pack_price' => $str(['pack_price', 'pack', 'price', 'purchase']),
        'link_note' => $str(['link_note']),
    ];
}

/** Parse bom.json text. Returns ['items'=>..., 'notes'=>..., 'basis'=>..., 'checked'=>...] or null. */
function cad_bom_parse_json(string $text): ?array {
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }
    $doc = json_decode($text, true);
    if (!is_array($doc)) {
        return null;
    }
    $rows = array_is_list($doc) ? $doc : ($doc['items'] ?? null);
    if (!is_array($rows)) {
        return null;
    }
    $items = [];
    foreach ($rows as $row) {
        if (is_array($row) && ($it = cad_bom_file_item($row)) !== null) {
            $items[] = $it;
        }
        if (count($items) >= 300) {
            break;
        }
    }
    $notes = [];
    if (!array_is_list($doc) && isset($doc['notes']) && is_array($doc['notes'])) {
        foreach ($doc['notes'] as $n) {
            if (is_scalar($n) && trim((string)$n) !== '') {
                $notes[] = trim((string)$n);
            }
        }
    }
    $meta = fn(string $k) => !array_is_list($doc) && isset($doc[$k]) && is_scalar($doc[$k]) ? trim((string)$doc[$k]) : '';
    return ['items' => $items, 'notes' => $notes, 'basis' => $meta('basis'), 'checked' => $meta('checked'), 'revision' => $meta('revision')];
}

/** Split a Markdown table row into cells. */
function cad_bom_md_cells(string $line): array {
    $line = trim($line);
    $line = preg_replace('/^\|/', '', $line) ?? $line;
    $line = preg_replace('/\|$/', '', $line) ?? $line;
    $cells = preg_split('/(?<!\\\\)\|/', $line) ?: [];
    return array_map(fn($c) => trim(str_replace('\\|', '|', $c)), $cells);
}

/** Plain text of a Markdown cell, plus any links in it. */
function cad_bom_md_cell(string $cell): array {
    $links = [];
    if (preg_match_all('/\[([^\]]*)\]\(([^)\s]+)\)/', $cell, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $url = trim($m[2]);
            if (cad_bom_url_ok($url)) {
                $label = trim($m[1]);
                $links[] = ['label' => $label !== '' ? mb_substr($label, 0, 40) : (string)parse_url($url, PHP_URL_HOST), 'url' => $url];
            }
        }
    }
    if (preg_match_all('#(?<![(\[])https?://[^\s<>)\]]+#', $cell, $mm2)) {
        foreach ($mm2[0] as $url) {
            $url = rtrim($url, '.,;');
            if (cad_bom_url_ok($url) && !in_array($url, array_column($links, 'url'), true)) {
                $links[] = ['label' => (string)parse_url($url, PHP_URL_HOST), 'url' => $url];
            }
        }
    }
    $text = preg_replace('/\[([^\]]*)\]\(([^)\s]+)\)/', '$1', $cell) ?? $cell;
    $text = trim(str_replace(['**', '__', chr(96)], '', $text));
    return [$text, $links];
}

/** Parse the first Markdown pipe table in BOM.md. */
function cad_bom_parse_md(string $text): ?array {
    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
    $header = null;
    $items = [];
    $notes = [];
    $inNotes = false;
    $tableDone = false;
    for ($i = 0; $i < count($lines); $i++) {
        $line = $lines[$i];
        if ($header === null && !$tableDone && str_contains($line, '|') && isset($lines[$i + 1]) && preg_match('/^\s*\|?\s*:?-{2,}/', $lines[$i + 1])) {
            $header = array_map(fn($c) => strtolower(cad_bom_md_cell($c)[0]), cad_bom_md_cells($line));
            $i++;
            continue;
        }
        if ($header !== null) {
            if (trim($line) === '' || !str_contains($line, '|')) {
                $header = null;
                $tableDone = true;
            } else {
                $cells = cad_bom_md_cells($line);
                $row = ['qty' => '', 'part' => '', 'spec' => '', 'used_for' => '', 'group' => '', 'part_number' => '', 'links' => [], 'pack_price' => '', 'link_note' => ''];
                foreach ($header as $j => $h) {
                    [$t, $ls] = cad_bom_md_cell($cells[$j] ?? '');
                    if (preg_match('/qty|quantity/', $h)) {
                        $row['qty'] = $t;
                    } elseif (preg_match('/links?\s*(&|and|\/|\+)\s*(pack|price)/', $h)) {
                        $row['links'] = array_merge($row['links'], $ls);
                    } elseif (preg_match('/link|buy|supplier|^amazon|^mc-?master|^vendor/', $h) && !preg_match('/pack|price/', $h)) {
                        $row['links'] = array_merge($row['links'], $ls);
                        if (!$ls && $t !== '' && !preg_match('/^(—|-|n\/a)$/iu', $t)) {
                            $row['link_note'] = $t;
                        }
                    } elseif (preg_match('/pack|price/', $h)) {
                        $row['pack_price'] = trim((string)preg_replace('/\s*<br\s*\/?>\s*/i', '; ', $t));
                        $row['_md_prices'] = $t;
                        $row['links'] = array_merge($row['links'], $ls);
                    } elseif (preg_match('/spec/', $h)) {
                        $row['spec'] = $t;
                    } elseif (preg_match('/used|usage|where/', $h)) {
                        $row['used_for'] = $t;
                    } elseif (preg_match('/part\s*(#|no|number)|p\/n/', $h)) {
                        $row['part_number'] = $t;
                    } elseif (preg_match('/group|category/', $h)) {
                        $row['group'] = $t;
                    } elseif (preg_match('/part|name|item|description/', $h) && $row['part'] === '') {
                        $row['part'] = $t;
                    }
                }
                if ($row['part'] !== '') {
                    if (isset($row['_md_prices'])) {
                        $segments = preg_split('/<br\s*\/?>/i', $row['_md_prices']) ?: [];
                        unset($row['_md_prices']);
                        foreach ($segments as $seg) {
                            if (preg_match('/^\s*([^:]{1,40}):\s*(.+?)\s*$/', $seg, $sm)) {
                                foreach ($row['links'] as $li => $link) {
                                    if (strcasecmp($link['label'], trim($sm[1])) === 0 && !isset($link['pack'])) {
                                        $val = $sm[2];
                                        if (preg_match('/^(.*?),(?:\s*)(\$[0-9][0-9.,]*)(?:\s*\((.*)\))?$/', $val, $vm)) {
                                            $row['links'][$li]['pack'] = trim($vm[1]);
                                            $row['links'][$li]['price'] = $vm[2];
                                            if (!empty($vm[3])) {
                                                $row['links'][$li]['note'] = trim($vm[3]);
                                            }
                                        }
                                        break;
                                    }
                                }
                            }
                        }
                    }
                    if ($row['qty'] === '') {
                        $row['qty'] = '1';
                    }
                    $items[] = $row;
                }
                continue;
            }
        }
        if (preg_match('/^##\s+notes/i', trim($line))) {
            $inNotes = true;
            continue;
        }
        if ($inNotes && preg_match('/^#/', trim($line))) {
            $inNotes = false;
        }
        if ($inNotes && preg_match('/^\s*[-*]\s+(.*)$/', $line, $m)) {
            [$t] = cad_bom_md_cell($m[1]);
            if ($t !== '') {
                $notes[] = $t;
            }
        }
    }
    if (!$items) {
        return null;
    }
    return ['items' => $items, 'notes' => $notes, 'basis' => '', 'checked' => '', 'revision' => ''];
}

/** Current BOM file of a project, or null. */
function cad_project_bom_file(string $slug): ?array {
    $dir = cad_slug_ok($slug) ? cad_under(CAD_DESIGNS, $slug) : null;
    if ($dir === null || !is_dir($dir)) {
        return null;
    }
    $pick = cad_bom_file_pick(array_map('basename', glob($dir . '/*') ?: []));
    if ($pick === null) {
        return null;
    }
    [$name, $kind] = $pick;
    $path = $dir . '/' . $name;
    if (!is_file($path) || filesize($path) > CAD_BOM_FILE_MAX_BYTES) {
        return null;
    }
    $text = (string)file_get_contents($path);
    $bom = $kind === 'json' ? cad_bom_parse_json($text) : cad_bom_parse_md($text);
    if (($bom === null || !$bom['items']) && $kind === 'json') {
        // Unreadable bom.json: fall back to BOM.md when the project has one.
        foreach (glob($dir . '/*') ?: [] as $p) {
            if (strcasecmp(basename($p), CAD_BOM_FILE_MD) === 0 && is_file($p) && filesize($p) <= CAD_BOM_FILE_MAX_BYTES) {
                $bom = cad_bom_parse_md((string)file_get_contents($p));
                $name = basename($p);
                break;
            }
        }
    }
    if ($bom === null || !$bom['items']) {
        return null;
    }
    $bom['file'] = $name;
    return $bom;
}

/** BOM file as saved at a revision commit, or null when the revision had none. */
function cad_revision_bom_file(string $slug, string $commit, array $tree): ?array {
    if ($commit === '') {
        return null;
    }
    $pick = cad_bom_file_pick(array_keys($tree));
    if ($pick === null) {
        return null;
    }
    [$name, $kind] = $pick;
    if (($tree[$name] ?? 0) > CAD_BOM_FILE_MAX_BYTES) {
        return null;
    }
    $text = cad_rev_read($slug, $commit, $name);
    if ($text === null) {
        return null;
    }
    $bom = $kind === 'json' ? cad_bom_parse_json($text) : cad_bom_parse_md($text);
    if (($bom === null || !$bom['items']) && $kind === 'json') {
        foreach (array_keys($tree) as $n) {
            if (!str_contains($n, '/') && strcasecmp($n, CAD_BOM_FILE_MD) === 0) {
                $md = cad_rev_read($slug, $commit, $n);
                $bom = $md !== null ? cad_bom_parse_md($md) : null;
                $name = $n;
                break;
            }
        }
    }
    if ($bom === null || !$bom['items']) {
        return null;
    }
    $bom['file'] = $name;
    return $bom;
}

/** Bill of Materials section from a BOM file. $downloadUrl links the source file. */
function cad_bom_file_section(array $bom, string $downloadUrl = '', string $context = ''): string {
    $h = '<section class="panel" id="bom-file"><div class="panel-head bom-head"><h2>Bill of Materials</h2>';
    if ($downloadUrl !== '') {
        $h .= '<a class="secondary small" href="' . cad_h($downloadUrl) . '">' . cad_h($bom['file']) . '</a>';
    }
    $h .= '</div>';
    $intro = [];
    if (($bom['basis'] ?? '') !== '') {
        $intro[] = $bom['basis'];
    }
    if ($context !== '') {
        $intro[] = $context;
    }
    $intro[] = 'Links open the supplier in a new tab';
    $h .= '<p class="muted small bom-intro">' . cad_h(implode('. ', array_map(fn($s) => rtrim($s, '.'), $intro))) . '.</p>';
    $h .= '<div class="bom-scroll"><table class="bom-table bom-file-table"><thead><tr><th class="bom-qty">Qty</th><th>Part / Spec</th><th>Where Used</th><th>Buy / Links</th><th>Pack / Price</th></tr></thead><tbody>';
    $group = null;
    foreach ($bom['items'] as $item) {
        if ($item['group'] !== '' && $item['group'] !== $group) {
            $group = $item['group'];
            $h .= '<tr class="bom-group"><td colspan="5">' . cad_h($group) . '</td></tr>';
        }
        $h .= '<tr><td class="bom-qty" data-label="Qty"><strong>' . cad_h($item['qty']) . '</strong></td>';
        $h .= '<td data-label="Part / Spec"><div class="bom-name">' . cad_h($item['part']) . '</div>';
        if ($item['spec'] !== '') {
            $h .= '<div class="muted small">' . cad_h($item['spec']) . '</div>';
        }
        $h .= '</td>';
        $h .= '<td data-label="Where Used">' . ($item['used_for'] !== '' ? cad_h($item['used_for']) : '<span class="muted">&mdash;</span>') . '</td>';
        $h .= '<td data-label="Buy / Links" class="bom-links">';
        if ($item['part_number'] !== '') {
            $h .= '<span class="badge part" title="Part number">' . cad_h($item['part_number']) . '</span> ';
        }
        foreach ($item['links'] as $ln) {
            $h .= '<a class="link-pill" href="' . cad_h($ln['url']) . '" target="_blank" rel="noopener noreferrer">' . cad_h($ln['label']) . ' &#8599;</a> ';
        }
        if (!$item['links']) {
            $h .= $item['link_note'] !== '' ? '<span class="muted">' . cad_h($item['link_note']) . '</span>' : ($item['part_number'] === '' ? '<span class="muted">&mdash;</span>' : '');
        }
        $h .= '</td>';
        $h .= '<td data-label="Pack / Price">';
        $offers = array_filter($item['links'], fn($ln) => !empty($ln['pack']) || !empty($ln['price']) || !empty($ln['note']));
        if ($offers) {
            foreach ($offers as $ln) {
                $vals = array_filter([$ln['pack'] ?? '', $ln['price'] ?? ''], fn($v) => $v !== '');
                $h .= '<div><strong>' . cad_h($ln['label']) . ':</strong> ' . cad_h(implode(', ', $vals));
                if (!empty($ln['note'])) {
                    $h .= '<div class="muted small">' . cad_h($ln['note']) . '</div>';
                }
                $h .= '</div>';
            }
        } else {
            $h .= $item['pack_price'] !== '' ? cad_h($item['pack_price']) : '<span class="muted">&mdash;</span>';
        }
        $h .= '</td></tr>';
    }
    $h .= '</tbody></table></div>';
    if (!empty($bom['notes'])) {
        $h .= '<details class="bom-notes"><summary>Notes</summary><ul>';
        foreach ($bom['notes'] as $n) {
            $h .= '<li>' . cad_h($n) . '</li>';
        }
        $h .= '</ul></details>';
    }
    $h .= '</section>';
    return $h;
}
