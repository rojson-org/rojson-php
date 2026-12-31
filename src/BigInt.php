<?php

declare(strict_types=1);

namespace Rojson;

/** An integer that does not fit PHP's int, with all its digits. Works with gmp_init() and bcmath. */
final class BigInt implements \Stringable
{
    public function __construct(public readonly string $value)
    {
        if (!preg_match('/^(?:0|-?[1-9][0-9]*)\z/', $value) || strlen($value) > Format::MAX_DIGITS) {
            throw new RojsonException('invalid big integer');
        }
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
