<?php

use Webkul\DAM\Support\AssetIds;

it('parses ids from a list, a comma separated string or a single value', function (mixed $value, array $expected) {
    expect(AssetIds::parse($value))->toBe($expected);
})->with([
    'list'             => [[3, '4', ' 5 '], [3, 4, 5]],
    'string'           => ['3, 4,,5', [3, 4, 5]],
    'single int'       => [7, [7]],
    'duplicates'       => [[1, '1', 1], [1]],
    'empty'            => [null, []],
    'nested dropped'   => [[[1], ['id' => 2], 3], [3]],
    'text dropped'     => [['abc', '1.0E+20', '1.5', '-1', '0', 2], [2]],
    'non-int scalars'  => [[1.0, true, false, 4], [4]],
    'bigint max kept'  => [[(string) PHP_INT_MAX], [PHP_INT_MAX]],
    'overflow dropped' => [['9223372036854775808', '99999999999999999999'], []],
]);

it('reports whether every entry is a valid id', function (mixed $value, bool $expected) {
    expect(AssetIds::isWellFormed($value))->toBe($expected);
})->with([
    'list'           => [[1, '2'], true],
    'string'         => ['1, 2,', true],
    'empty'          => ['', true],
    'blank entries'  => [[null, '', false, 1], true],
    'nested'         => [[[1]], false],
    'object'         => [[['id' => 1]], false],
    'text'           => ['abc', false],
    'mixed'          => [[1, 'x'], false],
    'float'          => [[1e20], false],
    'negative'       => [[-1], false],
    'zero'           => [['0'], false],
]);
