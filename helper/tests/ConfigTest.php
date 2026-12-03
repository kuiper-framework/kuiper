<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\helper;

use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    public static function configArray()
    {
        return [
            'int' => 1,
            'array' => [1, 2, [3, 4]],
            'map' => [
                'k1' => 'v1',
                'k2' => 'v2',
            ],
            'map2' => [
                'k1' => ['v1'],
            ],
            'array2' => [
                ['k1' => 'v1'],
            ],
        ];
    }
    public static function createConfig(): Config
    {
        return Config::create(self::configArray());
    }

    public function testToArray(): void
    {
        $this->assertEquals($this->configArray(), $this->createConfig()->toArray());
    }

    public function testArrayAccess(): void
    {
        $array = $this->createConfig();
        foreach ([
                     'int' => 1,
                     'array[0]' => 1,
                     'array[1]' => 2,
                     'array[2][0]' => 3,
                     'array[2][1]' => 4,
                     'map.k1' => 'v1',
                     'map.k2' => 'v2',
                     'map2.k1[0]' => 'v1',
                     'array2[0].k1' => 'v1',
                 ] as $key => $val) {
            $this->assertSame($val, $array->get($key), $key.' not equal');
        }
        $this->assertEquals([
            'k1' => 'v1',
            'k2' => 'v2',
        ], $array['map']->toArray());
    }

    public function testName(): void
    {
        $array = $this->createConfig();
        $this->assertEquals('v1', $array->get('array2[0].k1'));
    }

    public function testWhenMergeNotArrayKeyThenReplaceOriginal(): void
    {
        $p = Config::create(['app' => ['foo' => '']]);
        $p->merge(['app' => ['foo' => ['one' => 1]], 'one' => 1]);
        $this->assertEquals($p->toArray(), ['app' => ['foo' => ['one' => 1]], 'one' => 1]);
    }

    public function testWhenMergeArrayKeyThenReplaceOriginal(): void
    {
        $p = Config::create(['app' => ['foo' => '']]);
        $p->merge(['app' => ['foo' => 'one']]);
        $this->assertEquals($p->toArray(), ['app' => ['foo' => 'one']]);
    }

    public function testWhenMergeIndexBasedArrayAndNotArrayThenReplace(): void
    {
        $p = Config::create(['app' => ['foo' => '']]);
        $p->merge(['app' => ['foo' => ['one']]]);
        $this->assertEquals($p->toArray(), ['app' => ['foo' => ['one']]]);
    }

    public function testWhenMergeIndexBasedArrayAndExistThenAppend(): void
    {
        $p = Config::create(['app' => ['foo' => ['one']]]);
        $p->merge(['app' => ['foo' => ['two']]]);
        $this->assertEquals($p->toArray(), ['app' => ['foo' => ['one', 'two']]]);
    }

    public function testWhenMergeIndexBasedArrayAndNoAppendThenReplaceExist(): void
    {
        $p = Config::create(['app' => ['foo' => ['one', 'two']]]);
        $p->replace(['app' => ['foo' => ['three']]]);
        $this->assertEquals($p->toArray(), ['app' => ['foo' => ['three']]]);
    }

    public function testWhenGetKeyIsArrayThenReturnArray(): void
    {
        $p = Config::create(['app' => ['foo' => ['one', 'two']]]);
        $this->assertEquals($p->get('app'), ['foo' => ['one', 'two']]);
    }

    public function testmergeWhenAbsent(): void
    {
        $p = Config::create(['app' => ['foo' => ['one', 'two']]]);
        $p->mergeWhenAbsent([
            'app' => [
                'foo' => 'foo_value',
                'bar' => 'bar_value',
            ], ]);
        $this->assertEquals($p->get('app'), ['foo' => ['one', 'two'], 'bar' => 'bar_value']);
    }

    public function testmergeWhenAbsentExistArray(): void
    {
        $p = Config::create(['app' => ['foo' => ['one', 'two']]]);
        $p->mergeWhenAbsent([
            'app' => [
                'foo' => ['foo_value'],
            ], ]);
        $this->assertEquals($p->get('app'), ['foo' => ['one', 'two']]);
    }

    public function testSetExistKey(): void
    {
        $p = Config::create(['app' => ['foo' => ['one', 'two']]]);
        $p->set('app.foo', 'foo_value');
        $this->assertEquals($p->get('app'), ['foo' => 'foo_value']);
    }

    public function testSetNotExistKey(): void
    {
        $p = Config::create(['app' => ['foo' => ['one', 'two']]]);
        $p->set('app.bar', 'bar_value');
        $this->assertEquals($p->get('app'), ['foo' => ['one', 'two'], 'bar' => 'bar_value']);
    }

    public function testSetNotArrayKey(): void
    {
        $p = Config::create(['app' => ['foo' => ['one', 'two']]]);
        $p->set('app.foo[0].bar', 'bar_value');
        $this->assertEquals($p->get('app'), ['foo' => [['bar' => 'bar_value'], 'two']]);
    }

    public function testMergeIndexBasedArray(): void
    {
        $p = Config::create([
            'middleware' => [
                'a',
            ],
        ]);
        $p->merge([
            'middleware' => [
                'b',
            ],
        ]);
        $this->assertEquals(['a', 'b'], $p->get('middleware'));
    }

    public function testMergeAssocArray(): void
    {
        $properties = Config::create([
            'middleware' => [
                'a',
            ],
        ]);
        $properties->merge([
            'middleware' => [
                -1 => 'c',
                100 => 'b',
            ],
        ]);
        $middleware = $properties->get('middleware');
        // var_export($middleware);
        $this->assertEquals(['a', 'c', 'b'], array_values($middleware));
        ksort($middleware);
        $this->assertEquals(['c', 'a', 'b'], array_values($middleware));
    }

    public function testMergeMixedArray(): void
    {
        $properties = Config::create([
            'middleware' => [
                'a',
            ],
        ]);
        $properties->merge([
            'middleware' => [
                'd',
                -1 => 'c',
                100 => 'b',
                'e',
            ],
        ]);
        $middleware = $properties->get('middleware');
        // var_export($middleware);
        $this->assertEquals([
            0 => 'd',
            -1 => 'c',
            100 => 'b',
            101 => 'e',
        ], $middleware);
        $this->assertEquals(['d', 'c', 'b', 'e'], array_values($middleware));
        ksort($middleware);
        $this->assertEquals(['c', 'd', 'b', 'e'], array_values($middleware));
    }

    public function testMergeToAssocArray(): void
    {
        $properties = Config::create([
            'middleware' => [
                0 => 'd',
                -1 => 'c',
                100 => 'b',
            ],
        ]);
        $properties->merge([
            'middleware' => [
                101 => 'e',
            ],
        ]);
        $middleware = $properties->get('middleware');
        // var_export($middleware);
        $this->assertEquals([
            0 => 'd',
            -1 => 'c',
            100 => 'b',
            101 => 'e',
        ], $middleware);
    }

    public function testReplacePlaceholder(): void
    {
        $properties = Config::create([
            'base_path' => '/path',
            'view_path' => '{base_path}/views',
            'tmpl_path' => '{view_path}/a.html',
            'handler' => [
                [
                    'constructor' => [
                        'stream' => '{base_path}/access.log',
                    ],
                ],
            ],
        ]);
        $properties->replacePlaceholder();
        $this->assertEquals([
            'base_path' => '/path',
            'view_path' => '/path/views',
            'tmpl_path' => '/path/views/a.html',
            'handler' => [
                [
                    'constructor' => [
                        'stream' => '/path/access.log',
                    ],
                ],
            ],
        ], $properties->toArray());
    }

    public function testReplacePlaceholderWithPredicate(): void
    {
        $properties = Config::create([
            'application' => [
                'base_path' => '{ENV.APP_PATH}',
            ],
            'ENV' => [
                'BASE_MODULE' => 'function () { eval }',
                'APP_PATH' => '/path',
            ],
        ]);
        // $properties->replacePlaceholder();
        $properties->replacePlaceholder(function (string $key) {
            return !str_starts_with($key, 'ENV.');
        });
        $this->assertEquals([
            'application' => [
                'base_path' => '/path',
            ],
            'ENV' => [
                'BASE_MODULE' => 'function () { eval }',
                'APP_PATH' => '/path',
            ],
        ], $properties->toArray());
    }

    public function testReplacePlaceholderThrowsOnSelfReference(): void
    {
        // 原实现是 do-while 循环直到不再匹配占位符，自引用时替换结果永远
        // 等于输入，进程在启动期静默挂死。现在应快速抛异常
        $properties = Config::create(['url' => '{url}']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unresolvable placeholder in config entry 'url'");
        $properties->replacePlaceholder();
    }

    public function testReplacePlaceholderThrowsOnCircularReference(): void
    {
        // 互相引用时替换值在两个占位符之间来回切换，同样曾经无限循环
        $properties = Config::create(['a' => '{b}', 'b' => '{a}']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Circular placeholder reference in config entry 'a'");
        $properties->replacePlaceholder();
    }

    public function testModifyInplace(): void
    {
        $properties = Config::create([
            'application' => [
                'redis' => [
                    'host' => 'localhost',
                ],
            ],
        ]);
        $properties->application->redis->merge([
            'host' => '127.0.0.1',
        ]);
        $this->assertEquals('127.0.0.1', $properties->get('application.redis.host'));
    }

    public function testWith(): void
    {
        $properties = Config::create([
            'application' => [
                'redis' => [
                    'host' => 'localhost',
                ],
            ],
        ]);
        $properties->with('application.redis', function ($value) {
            $value->merge([
                'host' => '127.0.0.1',
            ]);
        });
        $this->assertEquals('127.0.0.1', $properties->get('application.redis.host'));
    }

    public function testArrayValueAppend(): void
    {
        $properties = Config::create([
            'application' => [
                'web' => [
                    'middleware' => [
                        'foo',
                    ],
                ],
            ],
        ]);
        $properties->with('application.web.middleware', function (Config $value) {
            $value->append('bar');
        });
        $this->assertEquals(['foo', 'bar'], $properties->get('application.web.middleware'));
    }

    public function testAppendToThrowsExceptionForNonArrayValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Cannot append to non-array config entry 'app.name'");

        $properties = Config::create([
            'app' => [
                'name' => 'test',
            ],
        ]);
        $properties->appendTo('app.name', 'value');
    }

    public function testAppendToCreatesArrayIfKeyNotExists(): void
    {
        $properties = Config::create(['app' => []]);
        $properties->appendTo('app.name', 'value');
        $this->assertEquals(['value'], $properties->get('app.name'));
    }

    public function testAppendToAppendsToExistingArray(): void
    {
        $properties = Config::create([
            'middleware' => ['foo', 'bar'],
        ]);
        $properties->appendTo('middleware', 'baz');
        $this->assertEquals(['foo', 'bar', 'baz'], $properties->get('middleware'));
    }

    public function testIsIndexBasedArrayWithEmptyArray(): void
    {
        $config = Config::create(['items' => []]);
        $this->assertEquals([], $config->get('items'));
    }

    public function testIsIndexBasedArrayWithSequentialArray(): void
    {
        $config = Config::create(['items' => ['a', 'b', 'c']]);
        $this->assertEquals(['a', 'b', 'c'], $config->get('items'));
    }

    public function testIsIndexBasedArrayWithAssociativeArray(): void
    {
        $config = Config::create(['items' => ['key' => 'value']]);
        $this->assertEquals(['key' => 'value'], $config->get('items'));
    }

    public function testIsIndexBasedArrayWithSparseArray(): void
    {
        $config = Config::create(['items' => [0 => 'a', 2 => 'c']]);
        $this->assertEquals([0 => 'a', 2 => 'c'], $config->get('items'));
    }

    // Magic methods 测试
    public function testMagicGet(): void
    {
        $config = Config::create(['name' => 'value']);
        $this->assertEquals('value', $config->name);
        $this->assertNull($config->nonexistent);
    }

    public function testMagicIsset(): void
    {
        $config = Config::create(['name' => 'value']);
        $this->assertTrue(isset($config->name));
        $this->assertFalse(isset($config->nonexistent));
    }

    public function testMagicSetThrowsException(): void
    {
        // 原断言固化了不够明确的错误消息；现在消息指向正确用法 set()
        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Use Config::set() instead of property assignment');

        $config = Config::create([]);
        $config->newProp = 'value';
    }

    // with() 方法测试
    public function testWithCallsCallbackWithValue(): void
    {
        $config = Config::create(['app' => ['name' => 'test']]);
        $called = false;
        $config->with('app', function ($value) use (&$called) {
            $called = true;
            $this->assertInstanceOf(Config::class, $value);
        });
        $this->assertTrue($called);
    }

    // 类型获取方法测试
    public function testGetInt(): void
    {
        $config = Config::create(['port' => '8080']);
        $this->assertSame(8080, $config->getInt('port'));
        $this->assertSame(0, $config->getInt('nonexistent'));
        $this->assertSame(3000, $config->getInt('nonexistent', 3000));
    }

    public function testGetFloat(): void
    {
        $config = Config::create(['rate' => '3.14']);
        $this->assertSame(3.14, $config->getFloat('rate'));
        $this->assertSame(0.0, $config->getFloat('nonexistent'));
        $this->assertSame(2.5, $config->getFloat('nonexistent', 2.5));
    }

    public function testGetBool(): void
    {
        $config = Config::create(['enabled' => '1']);
        $this->assertTrue($config->getBool('enabled'));
        $this->assertFalse($config->getBool('nonexistent'));
        $this->assertTrue($config->getBool('nonexistent', true));
    }

    public function testGetString(): void
    {
        $config = Config::create(['name' => 'value']);
        $this->assertSame('value', $config->getString('name'));
        $this->assertSame('', $config->getString('nonexistent'));
        $this->assertSame('default', $config->getString('nonexistent', 'default'));
    }

    public function testGetNumber(): void
    {
        $config = Config::create(['pi' => '3.14']);
        $this->assertSame(3.14, $config->getNumber('pi'));
        $this->assertSame(0.0, $config->getNumber('nonexistent'));
    }

    // has() 方法测试
    public function testHasWithExistingKey(): void
    {
        $config = Config::create(['name' => 'value']);
        $this->assertTrue($config->has('name'));
    }

    public function testHasWithNonExistentKey(): void
    {
        $config = Config::create(['name' => 'value']);
        $this->assertFalse($config->has('nonexistent'));
    }

    public function testHasWithNestedKey(): void
    {
        $config = Config::create(['app' => ['name' => 'test']]);
        $this->assertTrue($config->has('app.name'));
        $this->assertFalse($config->has('app.nonexistent'));
    }

    // toArray() 方法测试
    public function testToArrayWithNestedStructure(): void
    {
        $config = Config::create([
            'app' => [
                'name' => 'test',
                'config' => ['debug' => true],
            ],
        ]);

        $expected = [
            'app' => [
                'name' => 'test',
                'config' => ['debug' => true],
            ],
        ];

        $this->assertEquals($expected, $config->toArray());
    }

    // replace() 方法测试
    public function testReplaceWithSimpleValues(): void
    {
        $config = Config::create(['a' => 1, 'b' => 2]);
        $config->replace(['a' => 10, 'c' => 3]);
        $this->assertEquals(['a' => 10, 'b' => 2, 'c' => 3], $config->toArray());
    }

    public function testReplaceWithNestedArray(): void
    {
        $config = Config::create(['app' => ['name' => 'old']]);
        $config->replace(['app' => ['name' => 'new', 'version' => '1.0']]);
        $this->assertEquals(['app' => ['name' => 'new', 'version' => '1.0']], $config->toArray());
    }

    public function testReplaceRemovesKeyWhenValueIsNull(): void
    {
        $config = Config::create(['a' => 1, 'b' => 2]);
        $config->replace(['a' => null, 'c' => 3]);
        $this->assertEquals(['b' => 2, 'c' => 3], $config->toArray());
    }

    // mergeWhenAbsent() 方法测试
    public function testMergeWhenAbsentWithNewKeys(): void
    {
        $config = Config::create(['app' => ['name' => 'test']]);
        $config->mergeWhenAbsent(['app' => ['version' => '1.0']]);
        $this->assertEquals(['app' => ['name' => 'test', 'version' => '1.0']], $config->toArray());
    }

    public function testMergeWhenAbsentDoesNotOverwriteExisting(): void
    {
        $config = Config::create(['app' => ['name' => 'original']]);
        $config->mergeWhenAbsent(['app' => ['name' => 'new']]);
        $this->assertEquals(['app' => ['name' => 'original']], $config->toArray());
    }

    public function testMergeWhenAbsentWithNonArrayValue(): void
    {
        $config = Config::create(['app' => 'value']);
        $config->mergeWhenAbsent(['app' => ['new' => 'value']]);
        $this->assertEquals(['app' => 'value'], $config->toArray());
    }

    // set() 方法测试
    public function testSetWithNewKey(): void
    {
        $config = Config::create([]);
        $config->set('name', 'value');
        $this->assertEquals('value', $config->get('name'));
    }

    public function testSetWithNestedKey(): void
    {
        $config = Config::create([]);
        $config->set('app.name', 'value');
        $this->assertEquals('value', $config->get('app.name'));
    }

    public function testSetOverwritesExistingValue(): void
    {
        $config = Config::create(['name' => 'old']);
        $config->set('name', 'new');
        $this->assertEquals('new', $config->get('name'));
    }

    // get() 方法边界条件测试
    public function testGetReturnsDefaultForNonExistentKey(): void
    {
        $config = Config::create([]);
        $this->assertNull($config->get('nonexistent'));
        $this->assertEquals('default', $config->get('nonexistent', 'default'));
    }

    public function testGetReturnsArrayWhenValueIsConfig(): void
    {
        $config = Config::create(['app' => ['name' => 'test']]);
        $result = $config->get('app');
        $this->assertIsArray($result);
        $this->assertEquals(['name' => 'test'], $result);
    }

    // parseKey() 方法测试（通过实际使用）
    public function testParseKeyWithDotNotation(): void
    {
        $config = Config::create(['app' => ['name' => 'test']]);
        $this->assertEquals('test', $config->get('app.name'));
    }

    public function testParseKeyWithBracketNotation(): void
    {
        $config = Config::create(['items' => ['a', 'b', 'c']]);
        $this->assertEquals('a', $config->get('items[0]'));
        $this->assertEquals('c', $config->get('items[2]'));
    }

    public function testParseKeyWithMixedNotation(): void
    {
        $config = Config::create(['items' => [['nested' => 'value']]]);
        $this->assertEquals('value', $config->get('items[0].nested'));
    }

    // createItem() 方法测试（通过 create() 验证）
    public function testCreateItemConvertsNestedArrays(): void
    {
        $config = Config::create(['app' => ['config' => ['debug' => true]]]);
        $this->assertInstanceOf(Config::class, $config['app']);
        $this->assertInstanceOf(Config::class, $config['app']['config']);
        $this->assertTrue($config['app']['config']->get('debug'));
    }

    // 边界条件测试
    public function testGetWithEmptyKey(): void
    {
        $config = Config::create(['' => 'empty_key_value']);
        $this->assertEquals('empty_key_value', $config->get(''));
    }

    public function testHasWithEmptyKey(): void
    {
        $config = Config::create(['' => 'value']);
        $this->assertTrue($config->has(''));
    }

    public function testReplaceWithEmptyArray(): void
    {
        $config = Config::create(['a' => 1, 'b' => 2]);
        $config->replace([]);
        // replace 只替换传入的键,空数组不会删除现有内容
        $this->assertEquals(['a' => 1, 'b' => 2], $config->toArray());
    }

    public function testMergeWithEmptyArray(): void
    {
        $config = Config::create(['a' => 1]);
        $config->merge([]);
        $this->assertEquals(['a' => 1], $config->toArray());
    }

    public function testMergeWhenAbsentWithEmptyArray(): void
    {
        $config = Config::create(['a' => 1]);
        $config->mergeWhenAbsent([]);
        $this->assertEquals(['a' => 1], $config->toArray());
    }
}
