<?php

declare(strict_types=1);

if (!function_exists('rojson_encode')) {
    /** Encodes a value as ROJSON bytes. Same as Rojson\Rojson::encode. */
    function rojson_encode(mixed $value, bool $compress = true): string
    {
        return \Rojson\Rojson::encode($value, $compress);
    }

    /**
     * Decodes ROJSON bytes back into a value. Same as Rojson\Rojson::decode.
     *
     * @param list<string>|null $fields only these fields of the outermost object or list of objects
     */
    function rojson_decode(
        string $data,
        bool $associative = false,
        ?array $fields = null,
        ?int $maxValues = null,
        ?int $maxBytes = null,
    ): mixed {
        return \Rojson\Rojson::decode($data, $associative, $fields, $maxValues, $maxBytes);
    }
}
