<?php

declare(strict_types=1);

namespace Rojson;

/** @internal */
final class Format
{
    public const NULL = 0, INT = 1, FLOAT = 2, DECIMAL = 3, TEXT = 4, DICTIONARY = 5, BOOL = 6, LIST = 7,
        OBJECT = 8, MIXED = 9, BIG_INT = 10, DATE = 11, UUID = 12, MAP = 13, BYTES = 14, RECORDS = 15;
    public const VERSION = 5, COMPRESSED = 0x80;
    public const HAS_NULLS = 0x10, HAS_ABSENT = 0x20, HAS_LENGTH = 0x40;
    public const RECORD_BLOCK = 0x0f, RECORD_LENGTH = 0x10, RECORD_END = 0x1f;
    public const ZERO_TERMINATED = 3;
    public const MAX_DEPTH = 128, MAX_DIGITS = 4300, MAX_SCALE = 9;
    public const MAX_SAFE_INTEGER = (1 << 53) - 1;
    public const UNITS_PER_DAY = [1, 86400, 86400_000, 86400_000_000];
    public const CONTROL_CHARACTERS = "\0\1\2\3\4\5\6\7\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";

    private static array $unpacked = [];
    private static array $packed = [];

    public static function unpackedBytes(int $w): array
    {
        if (!isset(self::$unpacked[$w])) {
            $t = [];
            for ($b = 0; $b < 256; $b++) {
                $s = '';
                for ($i = 0; $i < 8; $i += $w) {
                    $s .= chr($b >> $i & (1 << $w) - 1);
                }
                $t[] = $s;
            }
            self::$unpacked[$w] = $t;
        }
        return self::$unpacked[$w];
    }

    public static function packBits(string $s, int $w): string
    {
        if (!isset(self::$packed[$w])) {
            foreach (self::unpackedBytes($w) as $b => $key) {
                self::$packed[$w]["$key."] = chr($b);
            }
        }
        $t = self::$packed[$w];
        $p = intdiv(8, $w);
        $out = '';
        foreach (str_split(str_pad($s, intdiv(strlen($s) + $p - 1, $p) * $p, "\0"), $p) as $group) {
            $out .= $t["$group."];
        }
        return $out;
    }

    public static function add(int $a, int $b): int
    {
        $r = $a + $b;
        if (is_int($r)) {
            return $r;
        }
        $low = ($a & 0xffffffff) + ($b & 0xffffffff);
        return (($a >> 32) + ($b >> 32) + ($low >> 32) & 0xffffffff) << 32 | $low & 0xffffffff;
    }

    public static function subtract(int $a, int $b): int
    {
        $r = $a - $b;
        return is_int($r) ? $r : self::add(self::add($a, ~$b), 1);
    }

    public static function isUtf8(string $s): bool
    {
        return function_exists('mb_check_encoding') ? mb_check_encoding($s, 'UTF-8') : preg_match('//u', $s) === 1;
    }
}
