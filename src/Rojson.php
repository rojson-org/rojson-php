<?php

declare(strict_types=1);

namespace Rojson;

/**
 * Encodes and decodes data in the ROJSON format.
 *
 * When the rojson extension is loaded, it does the conversion. The result is the same.
 */
final class Rojson
{
    /** Format version that this library writes and reads. */
    public const FORMAT = '0.5';
    public const CONTENT_TYPE = 'application/vnd.rojson';

    /** Highest default limits when decoding. Small inputs get lower ones: see "Limits" in the specification. */
    public const MAX_VALUES = 5_000_000;
    public const MAX_BYTES = 1 << 27;

    /**
     * Encodes a value as ROJSON bytes.
     *
     * Accepts what json_encode accepts, plus Bytes, BigInt, GMP and dates. A sequential array becomes a
     * list. Any other array becomes an object. An empty array becomes a list: for an empty object, use
     * new stdClass.
     *
     * @throws RojsonException if a text is not UTF-8 or a type has no representation
     */
    public static function encode(mixed $value, bool $compress = true): string
    {
        return self::isNative() ? \rojson_encode($value, $compress) : Encoder::encode($value, $compress);
    }

    /**
     * Decodes ROJSON bytes back into a value.
     *
     * @param bool $associative true: objects become arrays; false: stdClass, as in json_decode
     * @param list<string>|null $fields only these fields of the outermost object or list of objects
     *
     * @throws RojsonException if the data is invalid or above the limits
     */
    public static function decode(
        string $data,
        bool $associative = false,
        ?array $fields = null,
        ?int $maxValues = null,
        ?int $maxBytes = null,
    ): mixed {
        return self::isNative()
            ? \rojson_decode($data, $associative, $fields, $maxValues, $maxBytes)
            : Decoder::decode($data, $associative, $fields, $maxValues, $maxBytes);
    }

    /**
     * Writes records in blocks, a batch at a time. To add to a file that already has records, open it
     * with "ab" and pass $append = true.
     *
     * @param resource $stream
     * @param iterable<mixed> $records
     */
    public static function writeStream($stream, iterable $records, int $batch = 1000, bool $append = false): void
    {
        if ($batch < 1) {
            throw new \ValueError('batch must be 1 or more');
        }
        if (!$append) {
            self::write($stream, 'ROJS');
        }
        $pending = [];
        foreach ($records as $record) {
            $pending[] = $record;
            if (count($pending) === $batch) {
                self::writeBlock($stream, $pending);
                $pending = [];
            }
        }
        if ($pending) {
            self::writeBlock($stream, $pending);
        }
    }

    /**
     * Reads the records written by writeStream, one by one. Only one block is held in memory.
     *
     * @param resource $stream
     * @param list<string>|null $fields
     * @return \Generator<int, mixed>
     */
    public static function readStream(
        $stream,
        bool $associative = false,
        ?array $fields = null,
        ?int $maxValues = null,
        ?int $maxBytes = null,
    ): \Generator {
        if (self::read($stream, 4) !== 'ROJS') {
            throw new RojsonException('not a ROJSON stream');
        }
        $i = 0;
        while (($c = self::read($stream, 1)) !== '') {
            $size = 0;
            for ($d = 0; ; $d += 7) {
                if ($c === '' || $d > 49) {
                    throw new RojsonException('truncated or invalid stream');
                }
                $size |= (ord($c) & 127) << $d;
                if (ord($c) < 128) {
                    break;
                }
                $c = self::read($stream, 1);
            }
            if ($size > ($maxBytes ?? self::MAX_BYTES)) {
                throw new RojsonException('stream block above the byte limit');
            }
            $b = self::read($stream, $size);
            if (strlen($b) !== $size) {
                throw new RojsonException('truncated stream');
            }
            $records = self::decode($b, $associative, $fields, $maxValues, $maxBytes);
            if (!is_array($records) || !array_is_list($records)) {
                throw new RojsonException('a stream block must be a list');
            }
            foreach ($records as $record) {
                yield $i++ => $record;
            }
        }
    }

    private static function isNative(): bool
    {
        return \defined('ROJSON_FORMAT') && \ROJSON_FORMAT === self::FORMAT;
    }

    private static function writeBlock($stream, array $records): void
    {
        $b = self::encode($records);
        self::write($stream, Encoder::varint(strlen($b)) . $b);
    }

    private static function write($stream, string $s): void
    {
        while ($s !== '') {
            $n = fwrite($stream, $s);
            if (!$n) {
                throw new RojsonException('could not write to the stream');
            }
            $s = substr($s, $n);
        }
    }

    private static function read($stream, int $n): string
    {
        $s = '';
        while (strlen($s) < $n) {
            $chunk = fread($stream, min(65536, $n - strlen($s)));
            if ($chunk === false || $chunk === '') {
                if (feof($stream) || $chunk === false) {
                    break;
                }
                continue;
            }
            $s .= $chunk;
        }
        return $s;
    }
}
