# ROJSON for PHP

ROJSON stores and transports data in `.rojson` files. Each field name is written once, and you can open only the fields you need. Requires PHP 8.1 or later with `zlib`.

```sh
composer require rojson/rojson
```

```php
$bytes = rojson_encode([['id' => 1, 'name' => 'Kelly'], ['id' => 2, 'name' => 'Lucas']]);

rojson_decode($bytes);                         // stdClass
rojson_decode($bytes, true);                   // arrays
rojson_decode($bytes, true, fields: ['id']);   // only the id field
```

- Bytes, such as images: `new Rojson\Bytes($content)`. Plain strings must be UTF-8.
- Record by record: `Rojson\Rojson::writeStream` and `Rojson\Rojson::readStream`.
- Errors: `Rojson\RojsonException`.

If the [extension](https://github.com/rojson-org/rojson/tree/main/packages/php-ext) is loaded, the library uses it to go faster. Your code stays the same.

Tests: `php tests/run.php`, from the folder [packages/php](https://github.com/rojson-org/rojson/tree/main/packages/php) of the main repository.

## License

[MIT](LICENSE)
