<?php

declare(strict_types=1);

namespace Rojson;

use Rojson\Format as F;

/** @internal */
final class Decoder
{
    private const TEXT_TYPES = [F::TEXT => 1, F::DICTIONARY => 1, F::DATE => 1, F::UUID => 1];
    private const SCALAR_TYPES = [F::INT => 1, F::FLOAT => 1, F::DECIMAL => 1, F::TEXT => 1, F::BIG_INT => 1,
        F::DATE => 1, F::UUID => 1, F::BYTES => 1];
    private const DATE_LAYOUTS = [0 => 1, 1 => 1, 2 => 1, 3 => 1, 5 => 1, 6 => 1, 7 => 1, 10 => 1, 11 => 1, 14 => 1,
        15 => 1];

    private bool $compressed = false;

    private function __construct(
        private string $b,
        private \stdClass $quota,
        private bool $associative,
        private int $p,
        private int $end,
    ) {
    }

    public static function decode(string $b, bool $associative, ?array $fields, ?int $maxValues, ?int $maxBytes): mixed
    {
        if (!str_starts_with($b, 'ROJ')) {
            throw new RojsonException('not a ROJSON document');
        }
        $version = ord($b[3] ?? "\0");
        if ($version === 0x53) {
            throw new RojsonException('this is a stream: use Rojson::readStream');
        }
        if (($version & ~F::COMPRESSED) !== F::VERSION) {
            throw new RojsonException('unsupported format version');
        }
        if (strlen($b) < 9 || crc32(substr($b, 0, -4)) !== unpack('V', $b, strlen($b) - 4)[1]) {
            throw new RojsonException('checksum mismatch: truncated or corrupted data');
        }
        $n = strlen($b);
        $quota = (object) [
            'values' => $maxValues ?? min(Rojson::MAX_VALUES, 262_144 + 8 * $n),
            'bytes' => $maxBytes ?? min(Rojson::MAX_BYTES, (1 << 24) + 64 * $n),
        ];
        $r = new self($b, $quota, $associative, 4, $n - 4);
        if ($version & F::COMPRESSED) {
            $r->inflate();
        }
        $v = $r->column(1, 0, $fields === null ? null : array_fill_keys($fields, true));
        $r->expectEnd();
        return $v[0];
    }

    private function spendName(string $name, int $uses): void
    {
        $size = strlen($name);
        if ($size <= 64) {
            return;
        }
        if ($size * $uses > $this->quota->bytes) {
            throw new RojsonException('field names above the byte limit');
        }
        $this->quota->bytes -= $size * $uses;
    }

    private function spend(int|float $n): void
    {
        if ($n > $this->quota->values) {
            throw new RojsonException('too many values: above the limit');
        }
        $this->quota->values -= $n;
    }

    private function take(int|float $n): string
    {
        if ($n > $this->end - $this->p) {
            throw new RojsonException('truncated data');
        }
        $s = substr($this->b, $this->p, $n);
        $this->p += $n;
        return $s;
    }

    private function byte(): int
    {
        if ($this->p >= $this->end) {
            throw new RojsonException('truncated data');
        }
        return ord($this->b[$this->p++]);
    }

    private function varint(): int
    {
        $n = 0;
        for ($d = 0; $d < 70; $d += 7) {
            $b = $this->byte();
            if ($d === 63 && $b > 1) {
                break;
            }
            $n |= ($b & 127) << $d;
            if ($b < 128) {
                return $n;
            }
        }
        throw new RojsonException('varint above 64 bits');
    }

    private function size(): int
    {
        $n = $this->varint();
        if ($n < 0) {
            throw new RojsonException('length above the limit');
        }
        return $n;
    }

    private function zigzag(): int
    {
        $n = $this->varint();
        return $n >> 1 & PHP_INT_MAX ^ -($n & 1);
    }

    private function validText(string $s): string
    {
        if (!F::isUtf8($s)) {
            throw new RojsonException('invalid UTF-8');
        }
        return $s;
    }

    private function uints(int $n): array
    {
        if ($n < 2) {
            return $n ? [$this->varint()] : [];
        }
        $w = $this->byte();
        switch ($w) {
            case 0:
                return array_fill(0, $n, 0);
            case 1:
            case 2:
            case 4:
                return array_values(unpack('C*', $this->bits($n, $w)));
            case 8:
                return array_values(unpack('C*', $this->take($n)));
            case 16:
            case 32:
            case 64:
                return $this->fromPlanes($n, $w >> 3);
        }
        throw new RojsonException("invalid width: $w");
    }

    private function bits(int $n, int $w): string
    {
        $t = F::unpackedBytes($w);
        $s = '';
        foreach (unpack('C*', $this->take(intdiv($n * $w + 7, 8))) as $b) {
            $s .= $t[$b];
        }
        return substr($s, 0, $n);
    }

    private function fromPlanes(int $n, int $k): array
    {
        $d = $this->take($n > $this->end ? $this->end + 1 : $n * $k);
        $a = unpack("C$n", $d);
        $b = unpack("C$n", $d, $n);
        $out = [];
        if ($k === 2) {
            foreach ($a as $i => $x) {
                $out[] = $x | $b[$i] << 8;
            }
            return $out;
        }
        $c = unpack("C$n", $d, 2 * $n);
        $e = unpack("C$n", $d, 3 * $n);
        foreach ($a as $i => $x) {
            $out[] = $x | $b[$i] << 8 | $c[$i] << 16 | $e[$i] << 24;
        }
        if ($k === 8) {
            $a = unpack("C$n", $d, 4 * $n);
            $b = unpack("C$n", $d, 5 * $n);
            $c = unpack("C$n", $d, 6 * $n);
            $e = unpack("C$n", $d, 7 * $n);
            foreach ($a as $i => $x) {
                $out[$i - 1] |= $x << 32 | $b[$i] << 40 | $c[$i] << 48 | $e[$i] << 56;
            }
        }
        return $out;
    }

    private function bitmap(int $n): array
    {
        if (!$n) {
            return ['', 0];
        }
        $s = $this->bits($n, 1);
        return [$s, substr_count($s, "\1")];
    }

    private function ints(int $n): array
    {
        if ($n < 2) {
            return $n ? [$this->zigzag()] : [];
        }
        $mode = $this->byte();
        if ($mode > 1) {
            throw new RojsonException("invalid integer mode: $mode");
        }
        $v = $mode ? $this->zigzag() : 0;
        $lo = $this->zigzag();
        $u = $this->uints($n - $mode);
        $out = [];
        $maxStep = min($u) < 0 ? INF : max($u) + abs((float) $lo);
        if ($maxStep * ($mode ? $n : 1) + abs((float) $v) < 1 << 62) {
            if (!$mode) {
                if ($lo === 0) {
                    return $u;
                }
                foreach ($u as $x) {
                    $out[] = $x + $lo;
                }
                return $out;
            }
            $out[] = $v;
            foreach ($u as $x) {
                $out[] = $v += $x + $lo;
            }
            return $out;
        }
        if ($mode) {
            $out[] = $v;
        }
        foreach ($u as $x) {
            $approximate = (float) $v + $lo + ($x < 0 ? $x + 2.0 ** 64 : $x);
            $r = F::add(F::add($v, $lo), $x);
            if (abs($approximate - $r) > 2.0 ** 62) {
                throw new RojsonException('integer out of range');
            }
            $out[] = $r;
            if ($mode) {
                $v = $r;
            }
        }
        return $out;
    }

    private function texts(int $n): array
    {
        if ($n > 1 && $this->p < $this->end && $this->b[$this->p] === "\3") {
            $parts = explode("\0", substr($this->b, $this->p + 1, $this->end - $this->p - 1), $n + 1);
            if (count($parts) !== $n + 1) {
                throw new RojsonException('truncated data');
            }
            $rest = array_pop($parts);
            $this->p = $this->end - strlen($rest);
        } else {
            $parts = $this->blobs($n);
        }
        $this->validText(implode("\0", $parts));
        return $parts;
    }

    private function blobs(int $n): array
    {
        $sizes = $this->uints($n);
        if ($sizes && min($sizes) < 0) {
            throw new RojsonException('truncated data');
        }
        $p = $this->p;
        $sum = array_sum($sizes);
        if ($sum > $this->end - $p) {
            throw new RojsonException('truncated data');
        }
        $b = $this->b;
        $out = [];
        foreach ($sizes as $t) {
            $out[] = substr($b, $p, $t);
            $p += $t;
        }
        $this->p = $p;
        return $out;
    }

    private function dates(int $n): array
    {
        $layout = $this->byte();
        $suffix = $this->take($this->size());
        if (!isset(self::DATE_LAYOUTS[$layout]) || !preg_match('/^(?:Z|[+-]\d\d:\d\d)?\z/', $suffix)) {
            throw new RojsonException('invalid date layout');
        }
        if ($layout === 0 && $suffix !== '') {
            throw new RojsonException('date without time cannot have an offset');
        }
        $type = $layout & 3;
        $perDay = F::UNITS_PER_DAY[$type];
        $v = $this->ints($n);
        if ($v && (min($v) < -719162 * $perDay || max($v) >= 2932897 * $perDay)) {
            throw new RojsonException('date out of range');
        }
        $days = $out = [];
        if ($type === 0) {
            foreach ($v as $x) {
                $out[] = $days[$x] ??= gmdate('Y-m-d', $x * 86400);
            }
            return $out;
        }
        $separator = $layout & 4 ? ' ' : 'T';
        $digits = 3 * ($type - 1);
        $scale = 10 ** $digits;
        $times = [];
        foreach ($v as $x) {
            $f = $x % $scale;
            if ($f < 0) {
                $f += $scale;
            }
            $x = intdiv($x - $f, $scale);
            $s = $x % 86400;
            if ($s < 0) {
                $s += 86400;
            }
            $d = intdiv($x - $s, 86400);
            $out[] = ($days[$d] ??= gmdate('Y-m-d', $d * 86400) . $separator)
                . ($times[$s] ??= gmdate('H:i:s', $s))
                . ($digits && ($f || !($layout & 8)) ? '.' . str_pad((string) $f, $digits, '0', STR_PAD_LEFT) : '')
                . $suffix;
        }
        return $out;
    }

    private function inflate(): void
    {
        $size = $this->size();
        if ($size > $this->quota->bytes) {
            throw new RojsonException('opened data above the byte limit');
        }
        $this->quota->bytes -= $size;
        $z = inflate_init(ZLIB_ENCODING_RAW);
        $out = '';
        for ($p = $this->p; $p < $this->end; $p += 65536) {
            $chunk = @inflate_add($z, substr($this->b, $p, min(65536, $this->end - $p)), ZLIB_SYNC_FLUSH);
            if ($chunk === false || strlen($out) + strlen($chunk) > $size) {
                throw new RojsonException('invalid compressed block');
            }
            $out .= $chunk;
            if (inflate_get_status($z) === ZLIB_STREAM_END) {
                break;
            }
        }
        if (strlen($out) !== $size || inflate_get_status($z) !== ZLIB_STREAM_END
            || inflate_get_read_len($z) !== $this->end - $this->p) {
            throw new RojsonException('invalid compressed block');
        }
        $this->b = $out;
        $this->p = 0;
        $this->end = $size;
        $this->compressed = true;
    }

    private function expectEnd(): void
    {
        if ($this->p !== $this->end) {
            throw new RojsonException('trailing bytes');
        }
    }

    private function column(int $n, int $depth, ?array $fields = null, ?int $type = null): array
    {
        if ($depth > F::MAX_DEPTH) {
            throw new RojsonException('more than ' . F::MAX_DEPTH . ' levels');
        }
        $this->spend($n);
        $type ??= $this->byte();
        if (!($type & F::HAS_NULLS)) {
            return $this->payload($type, $n, $depth, $fields);
        }
        [$nulls, $sum] = $this->bitmap($n);
        $v = $this->payload($type & ~F::HAS_NULLS, $n - $sum, $depth, $fields);
        $out = [];
        $k = 0;
        for ($i = 0; $i < $n; $i++) {
            $out[] = $nulls[$i] === "\1" ? null : $v[$k++];
        }
        return $out;
    }

    private function payload(int $type, int $n, int $depth, ?array $fields): array
    {
        switch ($type) {
            case F::NULL:
                return $n ? array_fill(0, $n, null) : [];
            case F::INT:
                return $this->ints($n);
            case F::FLOAT:
                if (!$n) {
                    return [];
                }
                $bits = $n === 1 ? array_values(unpack('P', $this->take(8))) : $this->fromPlanes($n, 8);
                $s = '';
                foreach (array_chunk($bits, 4096) as $chunk) {
                    $s .= pack('P*', ...$chunk);
                }
                return array_values(unpack('e*', $s));
            case F::DECIMAL:
                $e = $this->byte();
                if ($e > F::MAX_SCALE) {
                    throw new RojsonException("invalid scale: $e");
                }
                $m = 10.0 ** $e;
                $v = $this->ints($n);
                if ($v && (max($v) > F::MAX_SAFE_INTEGER || min($v) < -F::MAX_SAFE_INTEGER)) {
                    throw new RojsonException('integer out of range');
                }
                $out = [];
                foreach ($v as $x) {
                    $out[] = $x / $m;
                }
                return $out;
            case F::TEXT:
                return $this->texts($n);
            case F::DICTIONARY:
                $q = $this->size();
                if ($q > $n) {
                    throw new RojsonException('dictionary larger than its column');
                }
                $this->spend($q);
                $type = $this->byte();
                if (!isset(self::SCALAR_TYPES[$type])) {
                    throw new RojsonException('dictionary of non-scalar values');
                }
                $distinct = $this->payload($type, $q, $depth, null);
                $indices = $this->uints($n);
                if ($n && (min($indices) < 0 || max($indices) >= $q)) {
                    throw new RojsonException('index out of range');
                }
                $out = [];
                foreach ($indices as $i) {
                    $out[] = $distinct[$i];
                }
                return $out;
            case F::BOOL:
                [$bits] = $this->bitmap($n);
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = $bits[$i] === "\1";
                }
                return $out;
            case F::LIST:
                $sizes = $this->sizes($n, $total);
                $v = $this->column($total, $depth + 1, $fields);
                $out = [];
                $p = 0;
                foreach ($sizes as $t) {
                    $out[] = array_slice($v, $p, $t);
                    $p += $t;
                }
                return $out;
            case F::OBJECT:
                return $this->objects($n, $depth, $fields);
            case F::MIXED:
                return $this->mixedColumn($n, $depth, $fields);
            case F::BIG_INT:
                $out = [];
                foreach ($this->texts($n) as $s) {
                    $out[] = (string) (int) $s === $s ? (int) $s : new BigInt($s);
                }
                return $out;
            case F::DATE:
                return $this->dates($n);
            case F::UUID:
                $out = [];
                if ($n > $this->end) {
                    throw new RojsonException('truncated data');
                }
                foreach ($n ? str_split(bin2hex($this->take(16 * $n)), 32) : [] as $h) {
                    $out[] = substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-'
                        . substr($h, 16, 4) . '-' . substr($h, 20);
                }
                return $out;
            case F::MAP:
                return $this->maps($n, $depth, $fields);
            case F::BYTES:
                return array_map(static fn (string $s): Bytes => new Bytes($s), $this->blobs($n));
            case F::RECORDS:
                if ($n > 1) {
                    $out = [];
                    for ($i = 0; $i < $n; $i++) {
                        $out[] = $this->objects(1, $depth, $fields)[0];
                    }
                    return $out;
                }
        }
        throw new RojsonException("unknown type: $type");
    }

    private function sizes(int $n, ?int &$total): array
    {
        $sizes = $this->uints($n);
        $sum = array_sum($sizes);
        if ($sizes && (min($sizes) < 0 || $sum > $this->quota->values)) {
            throw new RojsonException('too many values: above the limit');
        }
        $total = $sum;
        return $sizes;
    }

    private function finishObjects(array $v): array
    {
        if (!$this->associative) {
            foreach ($v as $i => $o) {
                foreach ($o as $name => $_) {
                    if ($name !== '' && ((string) $name)[0] === "\0") {
                        throw new RojsonException(
                            'field name starts with a null character: decode with associative: true',
                        );
                    }
                }
                $v[$i] = (object) $o;
            }
        }
        return $v;
    }

    private function objects(int $n, int $depth, ?array $fields): array
    {
        $seen = [];
        $out = $n ? array_fill(0, $n, []) : [];
        $q = $n === 1 ? -1 : $this->size();
        $this->spend(max($q, 0));
        for (; $q !== 0; $q--) {
            if ($n === 1) {
                $start = $this->p;
                $this->p += strcspn($this->b, F::CONTROL_CHARACTERS, $start);
                $name = $this->validText(substr($this->b, $start, $this->p - $start));
                $type = $this->byte();
                if ($type === F::RECORD_END) {
                    if ($name !== '') {
                        throw new RojsonException('field name without a value');
                    }
                    break;
                }
                if ($type === F::RECORD_BLOCK) {
                    $type = $this->byte();
                    if ($type >= F::RECORD_BLOCK) {
                        throw new RojsonException("unknown type: $type");
                    }
                    $type |= F::HAS_LENGTH | F::COMPRESSED;
                } elseif ($type & F::RECORD_LENGTH) {
                    $type = $type & ~F::RECORD_LENGTH | F::HAS_LENGTH;
                }
            } else {
                $name = $this->validText($this->take($this->size()));
                $type = $this->byte();
            }
            if (isset($seen[$name])) {
                throw new RojsonException("repeated field: $name");
            }
            $seen[$name] = true;
            if ($n > 1) {
                $this->spendName((string) $name, $n);
            }
            $wanted = $fields === null || isset($fields[$name]);
            if ($type & F::HAS_LENGTH) {
                $size = $this->size();
                if ($size > $this->end - $this->p) {
                    throw new RojsonException('truncated data');
                }
                $start = $this->p;
                $this->p += $size;
                if (!$wanted) {
                    continue;
                }
                $r = new self($this->b, $this->quota, $this->associative, $start, $this->p);
                $r->compressed = $this->compressed;
                if ($type & F::COMPRESSED) {
                    if ($this->compressed) {
                        throw new RojsonException('nested compressed block');
                    }
                    $r->inflate();
                }
                $r->field($out, $name, $type, $n, $depth, true);
                $r->expectEnd();
            } elseif ($type & F::COMPRESSED) {
                throw new RojsonException('compressed block without a size');
            } elseif ($n === 1 && $type === F::TEXT) {
                $this->spend(1);
                $end = strpos($this->b, "\0", $this->p);
                if ($end === false || $end >= $this->end) {
                    throw new RojsonException('truncated data');
                }
                $s = $this->validText(substr($this->b, $this->p, $end - $this->p));
                $this->p = $end + 1;
                if ($wanted) {
                    $out[0][$name] = $s;
                }
            } else {
                $this->field($out, $name, $type, $n, $depth, $wanted);
            }
        }
        return $this->finishObjects($out);
    }

    private function field(array &$out, string $name, int $type, int $n, int $depth, bool $wanted): void
    {
        $plainType = $type & ~(F::HAS_ABSENT | F::HAS_LENGTH | F::COMPRESSED);
        if (!($type & F::HAS_ABSENT)) {
            $v = $this->column($n, $depth + 1, null, $plainType);
            if ($wanted) {
                foreach ($v as $i => $x) {
                    $out[$i][$name] = $x;
                }
            }
            return;
        }
        $this->spend(intdiv($n + 7, 8));
        [$absent, $sum] = $this->bitmap($n);
        $v = $this->column($n - $sum, $depth + 1, null, $plainType);
        if (!$wanted) {
            return;
        }
        $k = 0;
        for ($i = 0; $i < $n; $i++) {
            if ($absent[$i] === "\0") {
                $out[$i][$name] = $v[$k++];
            }
        }
    }

    private function maps(int $n, int $depth, ?array $fields): array
    {
        $sizes = $this->sizes($n, $total);
        $this->spend($total);
        $type = $this->byte();
        if (!isset(self::TEXT_TYPES[$type])) {
            throw new RojsonException('field name must be text');
        }
        $names = $this->payload($type, $total, $depth, null);
        foreach ($type === F::DICTIONARY ? $names : [] as $name) {
            if (!is_string($name)) {
                throw new RojsonException('field name must be text');
            }
        }
        foreach ($names as $name) {
            $this->spendName($name, 1);
        }
        $values = $this->column($total, $depth + 1);
        $out = [];
        $p = 0;
        foreach ($sizes as $t) {
            $o = [];
            for ($end = $p + $t; $p < $end; $p++) {
                $o[$names[$p]] = $values[$p];
            }
            if (count($o) !== $t) {
                throw new RojsonException('repeated field');
            }
            $out[] = $fields === null ? $o : array_intersect_key($o, $fields);
        }
        return $this->finishObjects($out);
    }

    private function mixedColumn(int $n, int $depth, ?array $fields): array
    {
        $q = $this->size();
        if ($q > $n) {
            throw new RojsonException('too many types in a mixed column');
        }
        $tags = $this->uints($n);
        if ($n && (min($tags) < 0 || max($tags) >= $q)) {
            throw new RojsonException('index out of range');
        }
        $counts = array_count_values($tags);
        $parts = $positions = [];
        for ($i = 0; $i < $q; $i++) {
            $parts[] = $this->column($counts[$i] ?? 0, $depth + 1, $fields);
            $positions[] = 0;
        }
        $out = [];
        foreach ($tags as $t) {
            $out[] = $parts[$t][$positions[$t]++];
        }
        return $out;
    }
}
