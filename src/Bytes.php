<?php

declare(strict_types=1);

namespace Rojson;

/**
 * Binary content, such as an image. PHP has a single type for text and bytes, so this class tells
 * ROJSON to store bytes. Cast to string, it gives the content.
 */
final class Bytes implements \Stringable, \JsonSerializable
{
    public function __construct(public readonly string $data)
    {
    }

    public function __toString(): string
    {
        return $this->data;
    }

    /** The content in base64, since JSON has no bytes. */
    public function jsonSerialize(): string
    {
        return base64_encode($this->data);
    }
}
