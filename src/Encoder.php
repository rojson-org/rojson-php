<?php

declare(strict_types=1);

namespace Rojson;

use Rojson\Format as F;

/** @internal */
final class Encoder
{
    private const DATE_PATTERN = '/^\d{4}-\d\d-\d\d(?:([T ])(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{3}|\.\d{6})?(Z|[+-]\d\d:\d\d)?)?\z/';
    private const UUID_PATTERN = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/';
    private const DAYS_IN_MONTH = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    private const SCALAR_TYPES = ['integer' => F::INT, 'double' => F::FLOAT, 'string' => F::TEXT];
    private const SIZE_THRESHOLD = 64, RECORD_SIZE_THRESHOLD = 1024;
    private const MIN_ZERO_TERMINATED = 48, MIN_AVERAGE_LENGTH = 6;
    private const MAX_SINGLE_BLOCK = 65536, MIN_COMPRESSIBLE = 48;

    private bool $singleBlock = false;

    public static function encode(mixed $value, bool $compress): string
    {
        $e = new self();
        if ($compress) {
            $remaining = self::MAX_SINGLE_BLOCK;
            $e->measure($value, 0, $remaining);
            $e->singleBlock = $remaining >= 0;
        }
        $body = $e->column([$value], 0);
        $b = "ROJ\x05" . $body;
        if ($compress && strlen($body) >= self::MIN_COMPRESSIBLE && !self::alreadyCompressed($body)) {
            $z = "ROJ\x85" . self::varint(strlen($body)) . gzdeflate($body, strlen($body) > 1 << 20 ? 3 : 6);
            if (strlen($z) < strlen($b)) {
                $b = $z;
            }
        }
        return $b . pack('V', crc32($b));
    }

    private function measure(mixed $x, int $depth, int &$remaining): void
    {
        if (is_object($x) && !$x instanceof \stdClass) {
            $x = $this->normalize($x);
        }
        if (is_string($x)) {
            $remaining -= strlen($x);
        } elseif ($x instanceof Bytes) {
            $remaining -= strlen($x->data);
        } else {
            $remaining--;
            if ((is_array($x) || $x instanceof \stdClass) && $depth <= F::MAX_DEPTH) {
                foreach ($x as $y) {
                    $this->measure($y, $depth + 1, $remaining);
                    if ($remaining < 0) {
                        return;
                    }
                }
            }
        }
    }

    private static function alreadyCompressed(string $b): bool
    {
        if (strlen($b) < 65536) {
            return false;
        }
        $incompressible = static fn (int $start, int $length): bool =>
            strlen(gzdeflate(substr($b, $start, $length))) >= 0.99 * $length;
        for ($i = 0; $i < 5; $i++) {
            if (!$incompressible(intdiv(strlen($b) - 8192, 4) * $i, 8192)) {
                return false;
            }
        }
        return $incompressible(strlen($b) - 32768 >> 1, 32768);
    }

    public static function varint(int $n): string
    {
        $s = '';
        while ($n & ~127) {
            $s .= chr($n & 127 | 128);
            $n = $n >> 7 & 0x01ffffffffffffff;
        }
        return $s . chr($n);
    }

    private static function zigzag(int $n): string
    {
        return self::varint($n << 1 ^ $n >> 63);
    }

    private static function withLength(string $s): string
    {
        return self::varint(strlen($s)) . $s;
    }

    private static function lowBytes(array $v): string
    {
        if (count($v) <= 4096) {
            return pack('C*', ...$v);
        }
        $s = '';
        foreach (array_chunk($v, 4096) as $chunk) {
            $s .= pack('C*', ...$chunk);
        }
        return $s;
    }

    private static function bytePlanes(array $v, int $k): string
    {
        $s = self::lowBytes($v);
        for ($j = 1; $j < $k; $j++) {
            foreach ($v as &$x) {
                $x >>= 8;
            }
            unset($x);
            $s .= self::lowBytes($v);
        }
        return $s;
    }

    private static function uints(array $v): string
    {
        if (count($v) < 2) {
            return $v ? self::varint($v[0]) : '';
        }
        $hi = max($v);
        return match (true) {
            min($v) < 0 || $hi > 0xffffffff => "\x40" . self::bytePlanes($v, 8),
            $hi === 0 => "\0",
            $hi < 2 => "\1" . F::packBits(self::lowBytes($v), 1),
            $hi < 4 => "\2" . F::packBits(self::lowBytes($v), 2),
            $hi < 16 => "\4" . F::packBits(self::lowBytes($v), 4),
            $hi < 256 => "\x08" . self::lowBytes($v),
            $hi < 65536 => "\x10" . self::bytePlanes($v, 2),
            default => "\x20" . self::bytePlanes($v, 4),
        };
    }

    private static function ints(array $v): string
    {
        if (count($v) < 2) {
            return $v ? self::zigzag($v[0]) : '';
        }
        $lo = min($v);
        $range = max($v) - $lo;
        $v0 = $previous = $v[0];
        $base = $d = [];
        $fits = true;
        if (is_int($range) && $range < 1 << 62) {
            foreach ($v as $x) {
                $base[] = $x - $lo;
                $d[] = $x - $previous;
                $previous = $x;
            }
            array_shift($d);
            $dlo = min($d);
            if ($dlo) {
                foreach ($d as $i => $x) {
                    $d[$i] = $x - $dlo;
                }
            }
        } else {
            foreach ($v as $i => $x) {
                $base[] = F::subtract($x, $lo);
                if ($i) {
                    $d[] = $x - $previous;
                    $fits = $fits && is_int($x - $previous);
                }
                $previous = $x;
            }
            if ($fits) {
                $dlo = min($d);
                $d = array_map(static fn (int $x): int => F::subtract($x, $dlo), $d);
            }
        }
        $b = "\0" . self::zigzag($lo) . self::uints($base);
        if (!$fits) {
            return $b;
        }
        $delta = "\1" . self::zigzag($v0) . self::zigzag($dlo) . self::uints($d);
        return strlen($delta) < strlen($b) ? $delta : $b;
    }

    private function texts(array $v): string
    {
        $n = count($v);
        $joined = implode("\0", $v);
        if (!F::isUtf8($joined)) {
            throw new RojsonException('text is not valid UTF-8. To store bytes, use new Rojson\Bytes($content)');
        }
        $total = strlen($joined) - $n + 1;
        if ($this->singleBlock && $n > 1 && $total + $n >= self::MIN_ZERO_TERMINATED
            && $total >= self::MIN_AVERAGE_LENGTH * $n && substr_count($joined, "\0") === $n - 1) {
            return chr(F::ZERO_TERMINATED) . $joined . "\0";
        }
        return self::blobs($v);
    }

    private static function blobs(array $v): string
    {
        return self::uints(array_map('strlen', $v)) . implode('', $v);
    }

    private static function decimal(array $v): ?string
    {
        $e = 0;
        $m = 1.0;
        $n = count($v);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $x = $v[$i];
            $y = floor($x * $m + 0.5);
            if (!($y <= F::MAX_SAFE_INTEGER && $y >= -F::MAX_SAFE_INTEGER)) {
                return null;
            }
            if ($y / $m !== $x) {
                if (++$e > F::MAX_SCALE) {
                    return null;
                }
                $m *= 10;
                $out = [];
                $i = -1;
                continue;
            }
            if ($x === 0.0 && fdiv(1.0, $x) < 0) {
                return null;
            }
            $out[] = (int) $y;
        }
        return chr($e) . self::ints($out);
    }

    private static function daysSinceEpoch(string $s): ?int
    {
        $year = (int) substr($s, 0, 4);
        $month = (int) substr($s, 5, 2);
        $day = (int) substr($s, 8, 2);
        if ($year < 1 || $month < 1 || $month > 12 || $day < 1) {
            return null;
        }
        $isLeap = $year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0);
        if ($day > self::DAYS_IN_MONTH[$month - 1] + ($month === 2 && $isLeap ? 1 : 0)) {
            return null;
        }
        $y = $month < 3 ? $year - 1 : $year;
        return 365 * $y + intdiv($y, 4) - intdiv($y, 100) + intdiv($y, 400)
            + intdiv(153 * ($month + ($month > 2 ? -3 : 9)) + 2, 5) + $day - 1 - 719468;
    }

    private static function dates(array $v): ?string
    {
        if (!preg_match(self::DATE_PATTERN, $v[0], $m) || count(preg_grep(self::DATE_PATTERN, $v)) !== count($v)) {
            return null;
        }
        $n = count($v);
        $separator = $m[1] ?? '';
        $suffix = $m[3] ?? '';
        $days = $out = [];
        if ($separator === '') {
            foreach ($v as $s) {
                $d = $days[$s] ??= self::daysSinceEpoch($s);
                if ($d === null || strlen($s) !== 10) {
                    return null;
                }
                $out[] = $d;
            }
            return "\0\0" . self::ints($out);
        }
        $wholeLength = 19 + strlen($suffix);
        $digits = 0;
        $omitsZero = false;
        foreach ($v as $s) {
            $extra = strlen($s) - $wholeLength - 1;
            if ($extra === -1) {
                $omitsZero = true;
            } elseif (($extra !== 3 && $extra !== 6) || ($digits && $extra !== $digits)) {
                return null;
            } else {
                $digits = $extra;
            }
        }
        $omitsZero = $omitsZero && $digits;
        $scale = 10 ** $digits;
        foreach ($v as $s) {
            $hasFraction = strlen($s) !== $wholeLength;
            if ($s[10] !== $separator || !str_ends_with($s, $suffix)) {
                return null;
            }
            $day = substr($s, 0, 10);
            $d = $days[$day] ??= self::daysSinceEpoch($day);
            $fraction = $hasFraction ? (int) substr($s, 20, $digits) : 0;
            if ($d === null || ($omitsZero && $hasFraction && $fraction === 0)) {
                return null;
            }
            $seconds = 86400 * $d + 3600 * (int) substr($s, 11, 2) + 60 * (int) substr($s, 14, 2)
                + (int) substr($s, 17, 2);
            $out[] = $seconds * $scale + $fraction;
        }
        $layout = 1 + intdiv($digits, 3) + ($separator === ' ' ? 4 : 0) + ($omitsZero ? 8 : 0);
        return chr($layout) . self::withLength($suffix) . self::ints($out);
    }

    private function plain(array $v, int $kind): array
    {
        switch ($kind) {
            case F::INT:
                if (array_filter($v, 'is_object')) {
                    return [F::BIG_INT, $this->texts(array_map('strval', $v))];
                }
                return [F::INT, self::ints($v)];
            case F::FLOAT:
                $d = self::decimal($v);
                if ($d !== null) {
                    return [F::DECIMAL, $d];
                }
                $bits = '';
                foreach (array_chunk($v, 4096) as $chunk) {
                    $bits .= pack('e*', ...$chunk);
                }
                return [F::FLOAT, self::bytePlanes(array_values(unpack('P*', $bits)), 8)];
            case F::BYTES:
                return [F::BYTES, self::blobs(array_map(static fn (Bytes $x): string => $x->data, $v))];
        }
        if (strlen($v[0]) === 36 && count(preg_grep(self::UUID_PATTERN, $v)) === count($v)) {
            return [F::UUID, hex2bin(str_replace('-', '', implode('', $v)))];
        }
        $d = self::dates($v);
        return $d !== null ? [F::DATE, $d] : [F::TEXT, $this->texts($v)];
    }

    private function scalar(array $v, int $kind): array
    {
        [$type, $payload] = $this->plain($v, $kind);
        $n = count($v);
        if ($n < 2 || strlen($payload) <= $n || $kind === F::BYTES) {
            return [$type, $payload];
        }
        $keys = $kind === F::FLOAT ? array_map(static fn (float $x): string => pack('e', $x) . '.', $v)
            : ($kind === F::INT && $type === F::BIG_INT ? array_map('strval', $v) : $v);
        if ($n > 1024 && count(array_flip(array_slice($keys, 0, 1024))) === 1024) {
            return [$type, $payload];
        }
        $positions = $distinct = $indices = [];
        $max = intdiv($n, 2);
        foreach ($keys as $i => $k) {
            if (!isset($positions[$k])) {
                if (count($distinct) >= $max) {
                    return [$type, $payload];
                }
                $positions[$k] = count($distinct);
                $distinct[] = $v[$i];
            }
            $indices[] = $positions[$k];
        }
        [$distinctType, $distinctPayload] = $this->plain($distinct, $kind);
        $dictionary = self::varint(count($distinct)) . chr($distinctType) . $distinctPayload . self::uints($indices);
        return strlen($dictionary) < strlen($payload) ? [F::DICTIONARY, $dictionary] : [$type, $payload];
    }

    private function normalize(mixed $x): mixed
    {
        for ($i = 0; is_object($x) && !$x instanceof \stdClass && !$x instanceof Bytes && !$x instanceof BigInt; $i++) {
            if ($i > F::MAX_DEPTH) {
                throw new RojsonException('endless jsonSerialize() in ' . get_debug_type($x));
            }
            if ($x instanceof \JsonSerializable) {
                $x = $x->jsonSerialize();
            } elseif ($x instanceof \DateTimeInterface) {
                $us = $x->format('u');
                $fraction = $us === '000000' ? '' : (str_ends_with($us, '000') ? '.v' : '.u');
                $x = $x->format('Y-m-d\TH:i:s' . $fraction) . ($x->getOffset() === 0 ? 'Z' : $x->format('P'));
            } elseif ($x instanceof \BackedEnum) {
                $x = $x->value;
            } elseif ($x instanceof \GMP) {
                $s = gmp_strval($x);
                $x = (string) (int) $s === $s ? (int) $s : new BigInt($s);
            } elseif ($x instanceof \Closure || $x instanceof \Generator || $x instanceof \UnitEnum) {
                throw new RojsonException('unsupported type: ' . get_debug_type($x));
            } elseif ($x instanceof \Traversable && !$x instanceof \SimpleXMLElement) {
                $x = iterator_to_array($x);
            } else {
                $x = (object) get_object_vars($x);
            }
        }
        if (is_resource($x)) {
            throw new RojsonException('unsupported type: resource');
        }
        return $x;
    }

    private static function kind(mixed $x): int
    {
        return match (true) {
            is_string($x) => F::TEXT,
            is_int($x) => F::INT,
            is_array($x) => array_is_list($x) ? F::LIST : F::OBJECT,
            is_float($x) => F::FLOAT,
            is_bool($x) => F::BOOL,
            $x instanceof Bytes => F::BYTES,
            $x instanceof BigInt => F::INT,
            default => F::OBJECT,
        };
    }

    private function column(array $v, int $depth): string
    {
        if ($depth > F::MAX_DEPTH) {
            throw new RojsonException('more than ' . F::MAX_DEPTH . ' levels');
        }
        $types = array_count_values(array_map('gettype', $v));
        $nullCount = $types['NULL'] ?? 0;
        unset($types['NULL']);
        if (count($types) === 1 && isset(self::SCALAR_TYPES[$type = array_key_first($types)])) {
            $bitmap = '';
            if ($nullCount) {
                $bits = array_map(static fn (mixed $x): string => $x === null ? "\1" : "\0", $v);
                $bitmap = F::packBits(implode('', $bits), 1);
                $v = array_values(array_filter($v, static fn (mixed $x): bool => $x !== null));
            }
            [$code, $payload] = $this->scalar($v, self::SCALAR_TYPES[$type]);
            return chr($nullCount ? $code | F::HAS_NULLS : $code) . $bitmap . $payload;
        }
        $kinds = [];
        $nulls = 0;
        foreach ($v as $i => $x) {
            if (is_object($x) || is_resource($x)) {
                $v[$i] = $x = $this->normalize($x);
            }
            if ($x === null) {
                $nulls++;
            } else {
                $kinds[] = self::kind($x);
            }
        }
        if (!$kinds) {
            return "\0";
        }
        $bitmap = '';
        if ($nulls) {
            $bits = '';
            $present = [];
            foreach ($v as $x) {
                if ($x === null) {
                    $bits .= "\1";
                } else {
                    $bits .= "\0";
                    $present[] = $x;
                }
            }
            $bitmap = F::packBits($bits, 1);
            $v = $present;
        }
        [$type, $payload] = $this->payload($v, $kinds, $depth);
        return chr($nulls ? $type | F::HAS_NULLS : $type) . $bitmap . $payload;
    }

    private function payload(array $v, array $kinds, int $depth): array
    {
        $order = array_flip(array_keys(array_flip($kinds)));
        if (count($order) > 1) {
            $parts = array_fill(0, count($order), []);
            $indices = [];
            foreach ($v as $i => $x) {
                $parts[$indices[] = $order[$kinds[$i]]][] = $x;
            }
            $s = self::varint(count($order)) . self::uints($indices);
            foreach ($parts as $part) {
                $s .= $this->column($part, $depth + 1);
            }
            return [F::MIXED, $s];
        }
        switch ($kinds[0]) {
            case F::BOOL:
                $bits = '';
                foreach ($v as $x) {
                    $bits .= $x ? "\1" : "\0";
                }
                return [F::BOOL, F::packBits($bits, 1)];
            case F::LIST:
                $items = count($v) === 1 ? $v[0] : array_merge(...$v);
                return [F::LIST, self::uints(array_map('count', $v)) . $this->column($items, $depth + 1)];
            case F::OBJECT:
                return $this->objects($v, $depth);
        }
        return $this->scalar($v, $kinds[0]);
    }

    private function objects(array $v, int $depth): array
    {
        $n = count($v);
        $union = [];
        $total = 0;
        foreach ($v as $i => $o) {
            if (!is_array($o)) {
                $v[$i] = $o = (array) $o;
            }
            $total += count($o);
            $union += $o;
        }
        $names = array_keys($union);
        unset($union);
        $hasControl = strcspn(implode('', $names), F::CONTROL_CHARACTERS) < strlen(implode('', $names));
        if (($n === 1 && $hasControl) || $this->prefersMap($v, count($names), $total)) {
            $keys = $values = [];
            foreach ($v as $o) {
                foreach ($o as $k => $x) {
                    $keys[] = (string) $k;
                    $values[] = $x;
                }
            }
            [$type, $payload] = $this->scalar($keys, F::TEXT);
            $counts = self::uints(array_map('count', $v));
            return [F::MAP, $counts . chr($type) . $payload . $this->column($values, $depth + 1)];
        }
        if (!F::isUtf8(implode("\0", $names))) {
            throw new RojsonException('field name is not valid UTF-8');
        }
        if ($n === 1) {
            return [F::OBJECT, $this->record($v[0], $depth)];
        }
        if ($n <= 16 && $total && count($names) * $n >= 2 * $total && !$hasControl) {
            return [F::RECORDS, implode('', array_map(fn (array $o): string => $this->record($o, $depth), $v))];
        }
        $s = self::varint(count($names));
        foreach ($names as $name) {
            $values = array_column($v, $name);
            $column = $this->column($values, $depth + 1);
            if (count($values) < $n) {
                $bits = '';
                foreach ($v as $o) {
                    $bits .= array_key_exists($name, $o) ? "\0" : "\1";
                }
                $column = chr(ord($column[0]) | F::HAS_ABSENT) . F::packBits($bits, 1) . substr($column, 1);
            }
            if (!$this->singleBlock && strlen($column) > self::SIZE_THRESHOLD) {
                $column = chr(ord($column[0]) | F::HAS_LENGTH) . self::withLength(substr($column, 1));
            }
            $s .= self::withLength((string) $name) . $column;
        }
        return [F::OBJECT, $s];
    }

    private function prefersMap(array $v, int $k, int $total): bool
    {
        if ($k <= 32) {
            return false;
        }
        if ($k * count($v) > 8 * $total) {
            return true;
        }
        if ($total >= 4 * $k) {
            return false;
        }
        $kinds = [];
        foreach ($k > 1024 ? [] : $v as $o) {
            foreach ($o as $x) {
                $x = $this->normalize($x);
                if ($x !== null) {
                    $kinds[self::kind($x)] = true;
                }
            }
        }
        return count($kinds) < 2;
    }

    private function record(array $o, int $depth): string
    {
        $s = '';
        foreach ($o as $name => $x) {
            $s .= $name;
            if (is_int($x)) {
                $s .= "\1" . self::zigzag($x);
                continue;
            }
            $column = $this->column([$x], $depth + 1);
            if ($column[0] === "\4") {
                $t = (string) $this->normalize($x);
                if (($this->singleBlock || strlen($t) < self::RECORD_SIZE_THRESHOLD) && !str_contains($t, "\0")) {
                    $s .= "\4" . $t . "\0";
                    continue;
                }
            }
            if ($column[0] === "\4" || (!$this->singleBlock && strlen($column) > self::RECORD_SIZE_THRESHOLD)) {
                $column = chr(ord($column[0]) | F::RECORD_LENGTH) . self::withLength(substr($column, 1));
            }
            $s .= $column;
        }
        return $s . chr(F::RECORD_END);
    }
}
