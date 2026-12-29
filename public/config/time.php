<?php
/**
 * Display-only time formatting. Stored project metadata, Git data and logs are unchanged.
 */

function cad_parse_time(mixed $value): ?DateTimeImmutable {
    $utc = new DateTimeZone('UTC');
    if (is_int($value) || is_float($value)) {
        if (!is_finite((float)$value) || $value <= 0) {
            return null;
        }
        return (new DateTimeImmutable('@' . (int)floor((float)$value)))->setTimezone($utc);
    }
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}(?::?\d{2})?)?)?$/i', $value)) {
        return null;
    }
    try {
        // A timestamp without an offset is stored UTC. Explicit offsets are preserved by DateTime.
        return (new DateTimeImmutable($value, $utc))->setTimezone($utc);
    } catch (Throwable $e) {
        return null;
    }
}

function cad_time(mixed $value): string {
    $date = cad_parse_time($value);
    if ($date === null) {
        return is_scalar($value) ? cad_h((string)$value) : '';
    }
    $iso = $date->format('Y-m-d\TH:i:s\Z');
    $local = $date->setTimezone(new DateTimeZone('America/New_York'));
    return '<time datetime="' . cad_h($iso) . '">' . cad_h($local->format('M j, Y g:i A T')) . '</time>';
}

/** Created value: exact stored timestamp, or the first Git commit when only a date was stored. */
function cad_created_time(string $created, ?array $times): string {
    if ($created === '') {
        return !empty($times['created']) ? cad_time($times['created']) : '';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $created)) {
        if (!empty($times['created'])) {
            $first = cad_parse_time($times['created']);
            if ($first !== null && $first->format('Y-m-d') === $created) {
                return cad_time($times['created']);
            }
        }
        // A calendar date with no time: keep the calendar day instead of inventing an hour.
        $date = cad_parse_time($created);
        if ($date !== null) {
            return '<time datetime="' . cad_h($created) . '">' . cad_h($date->format('M j, Y')) . '</time>';
        }
    }
    return cad_time($created);
}

/**
 * First and latest visible commit times for every project, from one Git call per request.
 * @return array<string,array{created:string,updated:string}>
 */
function cad_project_commit_times(): array {
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }
    $cache = [];
    foreach (cad_log('', PHP_INT_MAX) as $row) {
        foreach ($row['projects'] as $slug) {
            if (!isset($cache[$slug])) {
                $cache[$slug] = ['created' => (string)$row['date'], 'updated' => (string)$row['date']];
            } else {
                $cache[$slug]['created'] = (string)$row['date'];
            }
        }
    }
    return $cache;
}

function cad_time_js(): string {
    return <<<'JS'
<script>
(function () {
  function formatLocal(iso) {
    var d = new Date(iso);
    if (isNaN(d.getTime())) return null;
    var parts = {};
    try {
      new Intl.DateTimeFormat('en-US', {
        year: 'numeric', month: 'short', day: 'numeric',
        hour: 'numeric', minute: '2-digit', hour12: true, timeZoneName: 'short'
      }).formatToParts(d).forEach(function (p) { parts[p.type] = p.value; });
      return parts.month + ' ' + parts.day + ', ' + parts.year + ' ' + parts.hour + ':' + parts.minute + ' ' + parts.dayPeriod + ' ' + parts.timeZoneName;
    } catch (e) {
      return d.toLocaleString(undefined, {year:'numeric', month:'short', day:'numeric', hour:'numeric', minute:'2-digit', timeZoneName:'short'});
    }
  }
  function localize(el) {
    var iso = el.getAttribute('datetime') || '';
    if (!/^\d{4}-\d{2}-\d{2}T/.test(iso)) return;
    var text = formatLocal(iso);
    if (text !== null) el.textContent = text;
  }
  window.cadLocalizeTimes = function (root) {
    (root || document).querySelectorAll('time[datetime]').forEach(localize);
  };
  window.cadTimeElement = function (iso) {
    var el = document.createElement('time');
    el.setAttribute('datetime', iso);
    el.textContent = iso;
    localize(el);
    return el;
  };
  window.cadLocalizeTimes(document);
  window.addEventListener('pageshow', function () { window.cadLocalizeTimes(document); });
})();
</script>
JS;
}
