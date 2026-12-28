<?php
/**
 * Minimal ZIP reader/writer in pure PHP (zlib). cad-web has no ext-zip and no python3,
 * so .3mf packages are assembled here. Supports stored (0) and deflated (8) entries.
 */

/** @return array<string,string> entry name => contents */
function cad_zip_read(string $path): array {
    $data = file_get_contents($path);
    if ($data === false || strlen($data) < 22) {
        throw new RuntimeException('Could not read ZIP file.');
    }
    $len = strlen($data);
    // Find End Of Central Directory (search backwards, comment up to 65535 bytes).
    $eocd = -1;
    $min = max(0, $len - 22 - 65535);
    for ($i = $len - 22; $i >= $min; $i--) {
        if (substr($data, $i, 4) === "PK\x05\x06") {
            $eocd = $i;
            break;
        }
    }
    if ($eocd < 0) {
        throw new RuntimeException('Not a valid ZIP archive.');
    }
    $e = unpack('vdisk/vcdDisk/vdiskEntries/ventries/VcdSize/VcdOffset/vcommentLen', substr($data, $eocd + 4, 18));
    $count = $e['entries'];
    $off = $e['cdOffset'];
    if ($count === 0xFFFF || $off === 0xFFFFFFFF) {
        throw new RuntimeException('ZIP64 archives are not supported.');
    }
    $out = [];
    for ($n = 0; $n < $count; $n++) {
        if (substr($data, $off, 4) !== "PK\x01\x02") {
            throw new RuntimeException('Corrupt ZIP central directory.');
        }
        $c = unpack('vmade/vver/vflag/vmethod/vmtime/vmdate/Vcrc/Vcsize/Vusize/vnameLen/vextraLen/vcommentLen/vdisk/viattr/Veattr/Vlocal', substr($data, $off + 4, 42));
        $name = substr($data, $off + 46, $c['nameLen']);
        $off += 46 + $c['nameLen'] + $c['extraLen'] + $c['commentLen'];
        if (str_ends_with($name, '/')) {
            continue;
        }
        $lo = $c['local'];
        if (substr($data, $lo, 4) !== "PK\x03\x04") {
            throw new RuntimeException('Corrupt ZIP local header.');
        }
        $l = unpack('vver/vflag/vmethod/vmtime/vmdate/Vcrc/Vcsize/Vusize/vnameLen/vextraLen', substr($data, $lo + 4, 26));
        $start = $lo + 30 + $l['nameLen'] + $l['extraLen'];
        $raw = substr($data, $start, $c['csize']);
        if ($c['method'] === 0) {
            $content = $raw;
        } elseif ($c['method'] === 8) {
            $content = @gzinflate($raw);
            if ($content === false) {
                throw new RuntimeException('Could not inflate ZIP entry ' . $name);
            }
        } else {
            throw new RuntimeException('Unsupported ZIP compression in ' . $name);
        }
        if ($c['usize'] !== strlen($content) || (crc32($content) & 0xFFFFFFFF) !== ($c['crc'] & 0xFFFFFFFF)) {
            throw new RuntimeException('ZIP entry failed its checksum: ' . $name);
        }
        $out[$name] = $content;
    }
    return $out;
}

/**
 * Write a ZIP archive.
 * @param array<string, string|array{file:string}> $entries name => string contents or ['file' => path]
 */
function cad_zip_write(string $path, array $entries): void {
    $fh = fopen($path, 'wb');
    if ($fh === false) {
        throw new RuntimeException('Could not create ZIP file.');
    }
    $central = '';
    $offset = 0;
    $t = getdate();
    $dosTime = (($t['hours'] & 0x1F) << 11) | (($t['minutes'] & 0x3F) << 5) | (intdiv($t['seconds'], 2) & 0x1F);
    $dosDate = ((($t['year'] - 1980) & 0x7F) << 9) | (($t['mon'] & 0x0F) << 5) | ($t['mday'] & 0x1F);
    $count = 0;
    foreach ($entries as $name => $val) {
        if (is_array($val)) {
            $content = file_get_contents($val['file']);
            if ($content === false) {
                fclose($fh);
                throw new RuntimeException('Could not read ' . $val['file']);
            }
        } else {
            $content = (string)$val;
        }
        $crc = crc32($content) & 0xFFFFFFFF;
        $usize = strlen($content);
        $comp = gzdeflate($content, 6);
        $method = 8;
        if ($comp === false || strlen($comp) >= $usize) {
            $comp = $content;
            $method = 0;
        }
        unset($content);
        $csize = strlen($comp);
        $nameLen = strlen($name);
        $local = "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, $method, $dosTime, $dosDate, $crc, $csize, $usize, $nameLen, 0) . $name;
        fwrite($fh, $local);
        // Write payload in chunks.
        $pos = 0;
        while ($pos < $csize) {
            $w = fwrite($fh, substr($comp, $pos, 1 << 20));
            if ($w === false || $w === 0) {
                fclose($fh);
                throw new RuntimeException('Could not write ZIP data.');
            }
            $pos += $w;
        }
        unset($comp);
        $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, $method, $dosTime, $dosDate, $crc, $csize, $usize, $nameLen, 0, 0, 0, 0, 0, $offset) . $name;
        $offset += strlen($local) + $csize;
        $count++;
    }
    fwrite($fh, $central);
    fwrite($fh, "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, strlen($central), $offset, 0));
    fclose($fh);
}
