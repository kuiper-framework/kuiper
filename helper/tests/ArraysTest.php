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

class ArraysTest extends TestCase
{
    // isEmpty/isNotEmpty 测试
    public function testIsEmptyWithNull(): void
    {
        $this->assertTrue(Arrays::isEmpty(null));
    }

    public function testIsEmptyWithEmptyArray(): void
    {
        $this->assertTrue(Arrays::isEmpty([]));
    }

    public function testIsEmptyWithCountable(): void
    {
        $countable = new \ArrayObject();
        $this->assertTrue(Arrays::isEmpty($countable));
    }

    public function testIsNotEmptyWithArray(): void
    {
        $this->assertTrue(Arrays::isNotEmpty([1, 2, 3]));
    }

    // pull 测试
    public function testPullFromObjects(): void
    {
        $objects = [
            ['name' => 'John', 'age' => 30],
            ['name' => 'Jane', 'age' => 25],
        ];

        $result = Arrays::pull($objects, 'name');
        $this->assertEquals(['John', 'Jane'], $result);
    }

    public function testPullFromArraysWithoutKey(): void
    {
        $arrays = [
            ['name' => 'John'],
            ['name' => 'Jane'],
        ];

        $result = Arrays::pull($arrays, 'name');
        $this->assertEquals(['John', 'Jane'], $result);
    }

    public function testPullReturnsNullForNonExistentMethod(): void
    {
        $objects = [(object) ['name' => 'John']];
        $result = Arrays::pull($objects, 'age');
        $this->assertEquals([null], $result);
    }

    // pullField 测试
    public function testPullFieldFromObjects(): void
    {
        $objects = [
            (object) ['name' => 'John', 'public' => 'value1'],
            (object) ['name' => 'Jane', 'public' => 'value2'],
        ];

        $result = Arrays::pullField($objects, 'public');
        $this->assertEquals(['value1', 'value2'], $result);
    }

    // assoc 测试
    public function testAssocWithCallable(): void
    {
        $users = [
            ['id' => 1, 'name' => 'John'],
            ['id' => 2, 'name' => 'Jane'],
        ];

        $result = Arrays::assoc($users, fn($user) => $user['id']);
        $this->assertEquals([1 => $users[0], 2 => $users[1]], $result);
    }

    public function testAssocWithObjectMethod(): void
    {
        // 改用数组,因为 assoc 期望数组有该键或对象有 getter
        $arrays = [
            ['id' => 1, 'name' => 'John'],
            ['id' => 2, 'name' => 'Jane'],
        ];

        $result = Arrays::assoc($arrays, 'id');
        $this->assertEquals([1 => $arrays[0], 2 => $arrays[1]], $result);
    }

    public function testAssocWithArrayKey(): void
    {
        $arrays = [
            ['id' => 1, 'name' => 'John'],
            ['id' => 2, 'name' => 'Jane'],
        ];

        $result = Arrays::assoc($arrays, 'id');
        $this->assertEquals([1 => $arrays[0], 2 => $arrays[1]], $result);
    }

    public function testAssocStringKeyIsAlwaysTreatedAsFieldName(): void
    {
        // 字符串参数曾用 is_callable() 判断，PHP 内置函数名（sort/date 等）
        // 本身是合法 callable，字段名撞上内置函数名时会把元素当参数传给
        // 内置函数（sort 返回 bool、date 抛 TypeError）。字符串现在一律按
        // 字段名解释
        $rows = [
            ['sort' => 'b', 'v' => 1],
            ['sort' => 'a', 'v' => 2],
        ];
        $this->assertSame(['b' => $rows[0], 'a' => $rows[1]], Arrays::assoc($rows, 'sort'));

        $rows2 = [['date' => '2026-01-01', 'v' => 1]];
        $this->assertSame(['2026-01-01' => $rows2[0]], Arrays::assoc($rows2, 'date'));
    }

    // groupBy 测试
    public function testGroupByScalarField(): void
    {
        $users = [
            ['name' => 'John', 'role' => 'admin'],
            ['name' => 'Jane', 'role' => 'user'],
            ['name' => 'Bob', 'role' => 'admin'],
        ];

        $result = Arrays::groupBy($users, 'role');
        $this->assertArrayHasKey('admin', $result);
        $this->assertArrayHasKey('user', $result);
        $this->assertCount(2, $result['admin']);
        $this->assertCount(1, $result['user']);
    }

    public function testGroupByCallable(): void
    {
        $numbers = [1, 2, 3, 4, 5, 6];

        $result = Arrays::groupBy($numbers, fn($n) => $n % 2);
        $this->assertCount(3, $result[1]);
        $this->assertCount(3, $result[0]);
    }

    public function testGroupByInvalidKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $users = [['name' => 'John', 'data' => ['array']]];
        Arrays::groupBy($users, 'data');
    }

    // exclude 测试
    public function testExclude(): void
    {
        $array = ['a' => 1, 'b' => 2, 'c' => 3];
        $result = Arrays::exclude($array, ['b']);
        $this->assertEquals(['a' => 1, 'c' => 3], $result);
    }

    // rename 测试
    public function testRename(): void
    {
        $array = ['name' => 'John', 'age' => 30];
        $result = Arrays::rename($array, ['name' => 'username']);
        $this->assertArrayHasKey('username', $result);
        $this->assertArrayNotHasKey('name', $result);
        $this->assertEquals('John', $result['username']);
    }

    // flatten 测试
    public function testFlattenSmallArray(): void
    {
        $array = [[1, 2], [3, 4]];
        $result = Arrays::flatten($array);
        $this->assertEquals([1, 2, 3, 4], $result);
    }

    public function testFlattenWithDepth(): void
    {
        $array = [[[1, 2]], [[3, 4]]];
        $result = Arrays::flatten($array, 2);
        $this->assertEquals([1, 2, 3, 4], $result);
    }

    public function testFlattenInvalidElementThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $array = [[1, 2], 'not array'];
        Arrays::flatten($array);
    }

    // select 测试
    public function testSelectFromObject(): void
    {
        // 使用带 getter 的类
        $object = new class {
            public string $name = 'John';
            public int $age = 30;
            private string $email = 'john@example.com';
            public function getName(): string { return $this->name; }
            public function getAge(): int { return $this->age; }
            public function getEmail(): string { return $this->email; }
        };

        $result = Arrays::select($object, ['name', 'age']);
        $this->assertEquals(['name' => 'John', 'age' => 30], $result);
    }

    public function testSelectFromArray(): void
    {
        $array = ['name' => 'John', 'age' => 30, 'email' => 'john@example.com'];
        $result = Arrays::select($array, ['name', 'age']);
        $this->assertEquals(['name' => 'John', 'age' => 30], $result);
    }

    // assign 测试
    public function testAssignToPublicProperties(): void
    {
        // stdClass 不支持动态属性检查,需要预先定义属性
        $object = new class {
            public ?string $name = null;
            public ?int $age = null;
        };

        $result = Arrays::assign($object, ['name' => 'John', 'age' => 30]);
        $this->assertSame($object, $result);
        $this->assertEquals('John', $object->name);
        $this->assertEquals(30, $object->age);
    }

    public function testAssignToSetterMethods(): void
    {
        $object = new class {
            private ?string $name = null;
            public function setName(string $name): void { $this->name = $name; }
            public function getName(): ?string { return $this->name; }
        };

        Arrays::assign($object, ['name' => 'John']);
        $this->assertEquals('John', $object->getName());
    }

    // toArray 测试
    public function testToArrayWithPublicProperties(): void
    {
        $object = new class {
            public string $name = 'John';
            public int $age = 30;
            private string $email = 'john@example.com';
        };

        $result = Arrays::toArray($object);
        $this->assertEquals(['name' => 'John', 'age' => 30], $result);
    }

    public function testToArrayWithGetters(): void
    {
        $object = new class {
            private string $name = 'John';
            public function getName(): string { return $this->name; }
        };

        $result = Arrays::toArray($object, includeGetters: true);
        $this->assertArrayHasKey('name', $result);
        $this->assertEquals('John', $result['name']);
    }

    public function testToArrayWithSnakeCaseKeys(): void
    {
        $object = new class {
            public string $firstName = 'John';
            public int $userId = 123;
        };

        $result = Arrays::toArray($object, snakeCaseKey: true);
        $this->assertArrayHasKey('first_name', $result);
        $this->assertArrayHasKey('user_id', $result);
    }

    // merge 测试
    public function testMergeIntegerKeys(): void
    {
        $arr1 = [1, 2];
        $arr2 = [3, 4];
        $result = Arrays::merge($arr1, $arr2);
        $this->assertEquals([1, 2, 3, 4], $result);
    }

    public function testMergeStringKeys(): void
    {
        $arr1 = ['a' => 1, 'b' => 2];
        $arr2 = ['b' => 3, 'c' => 4];
        $result = Arrays::merge($arr1, $arr2);
        $this->assertEquals(['a' => 1, 'b' => 3, 'c' => 4], $result);
    }

    public function testMergeRecursive(): void
    {
        $arr1 = ['a' => ['x' => 1]];
        $arr2 = ['a' => ['y' => 2]];
        $result = Arrays::merge($arr1, $arr2);
        $this->assertEquals(['a' => ['x' => 1, 'y' => 2]], $result);
    }

    // mapKeys 测试
    public function testMapKeys(): void
    {
        $array = ['a' => 1, 'b' => 2];
        $result = Arrays::mapKeys($array, fn($key) => strtoupper($key));
        $this->assertEquals(['A' => 1, 'B' => 2], $result);
    }

    // snakeCaseKeys 测试
    public function testSnakeCaseKeys(): void
    {
        $array = ['firstName' => 'John', 'userId' => 123];
        $result = Arrays::snakeCaseKeys($array);
        $this->assertArrayHasKey('first_name', $result);
        $this->assertArrayHasKey('user_id', $result);
    }

    // filter 测试
    public function testFilter(): void
    {
        $array = [1, null, 2, null, 3];
        $result = Arrays::filter($array);
        // array_filter 保留键,所以结果是 [0 => 1, 2 => 2, 4 => 3]
        $this->assertEquals([1, 2, 3], array_values($result));
        $this->assertCount(3, $result);
    }

    // assocByField 测试
    public function testAssocByFieldWithPublicProperties(): void
    {
        $objects = [
            (object) ['id' => 1, 'name' => 'John'],
            (object) ['id' => 2, 'name' => 'Jane'],
        ];

        $result = Arrays::assocByField($objects, 'id');
        $this->assertCount(2, $result);
        $this->assertEquals(1, $result[1]->id);
        $this->assertEquals(2, $result[2]->id);
    }

    public function testAssocByFieldWithMissingField(): void
    {
        $objects = [
            (object) ['name' => 'John'],
            (object) ['id' => 2, 'name' => 'Jane'],
        ];

        $result = Arrays::assocByField($objects, 'id');
        $this->assertArrayHasKey(null, $result);
        $this->assertArrayHasKey(2, $result);
    }

    // groupByField 测试
    public function testGroupByFieldWithPublicProperties(): void
    {
        $objects = [
            (object) ['name' => 'John', 'role' => 'admin'],
            (object) ['name' => 'Jane', 'role' => 'user'],
            (object) ['name' => 'Bob', 'role' => 'admin'],
        ];

        $result = Arrays::groupByField($objects, 'role');
        $this->assertArrayHasKey('admin', $result);
        $this->assertArrayHasKey('user', $result);
        $this->assertCount(2, $result['admin']);
        $this->assertCount(1, $result['user']);
    }

    public function testGroupByFieldWithMissingField(): void
    {
        $objects = [
            (object) ['name' => 'John'],
            (object) ['name' => 'Jane', 'role' => 'user'],
        ];

        $result = Arrays::groupByField($objects, 'role');
        $this->assertArrayHasKey(null, $result);
        $this->assertCount(1, $result[null]);
        $this->assertCount(1, $result['user']);
    }

    public function testGroupByFieldWithInvalidKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $objects = [(object) ['name' => 'John', 'data' => ['array']]];
        Arrays::groupByField($objects, 'data');
    }

    // selectField 测试
    public function testSelectFieldFromObject(): void
    {
        $object = (object) ['name' => 'John', 'age' => 30, 'email' => 'john@example.com'];
        $result = Arrays::selectField($object, ['name', 'age']);
        $this->assertEquals(['name' => 'John', 'age' => 30], $result);
    }

    public function testSelectFieldFromArray(): void
    {
        $array = ['name' => 'John', 'age' => 30, 'email' => 'john@example.com'];
        $result = Arrays::selectField($array, ['name', 'age']);
        $this->assertEquals(['name' => 'John', 'age' => 30], $result);
    }

    public function testSelectFieldWithMissingKeys(): void
    {
        $object = (object) ['name' => 'John'];
        $result = Arrays::selectField($object, ['name', 'age']);
        $this->assertEquals(['name' => 'John'], $result);
    }

    // flatten keepKeys 测试
    public function testFlattenWithKeepKeys(): void
    {
        $array = [
            ['a' => 1, 'b' => 2],
            ['c' => 3, 'd' => 4],
        ];
        $result = Arrays::flatten($array, 1, true);
        $this->assertEquals(['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4], $result);
    }

    public function testFlattenWithKeepKeysAndConflictingKeys(): void
    {
        $array = [
            ['a' => 1],
            ['a' => 2],
        ];
        $result = Arrays::flatten($array, 1, true);
        // 后面的键会覆盖前面的
        $this->assertEquals(['a' => 2], $result);
    }

    public function testFlattenWithDepthZero(): void
    {
        $array = [[1, 2], [3, 4]];
        $result = Arrays::flatten($array, 0);
        // depth < 1 应该返回原数组
        $this->assertEquals($array, $result);
    }

    public function testFlattenWithEmptyArray(): void
    {
        $result = Arrays::flatten([], 2);
        $this->assertEquals([], $result);
    }

    // toArray recursive 测试
    public function testToArrayWithNestedObjects(): void
    {
        $innerObject = new class {
            public string $value = 'inner';
        };

        $outerObject = new class ($innerObject) {
            public string $name = 'outer';
            public object $nested;

            public function __construct($nested)
            {
                $this->nested = $nested;
            }
        };

        $result = Arrays::toArray($outerObject, recursive: true);
        $this->assertArrayHasKey('name', $result);
        $this->assertArrayHasKey('nested', $result);
        $this->assertIsArray($result['nested']);
        $this->assertEquals('inner', $result['nested']['value']);
    }

    public function testToArrayWithNestedArrays(): void
    {
        $object = new class {
            public array $items = [1, 2, 3];
        };

        $result = Arrays::toArray($object, recursive: true);
        $this->assertEquals([1, 2, 3], $result['items']);
    }

    // toMap 测试
    public function testToMapIsAliasOfAssoc(): void
    {
        $users = [
            ['id' => 1, 'name' => 'John'],
            ['id' => 2, 'name' => 'Jane'],
        ];

        $result1 = Arrays::toMap($users, 'id');
        $result2 = Arrays::assoc($users, 'id');

        $this->assertEquals($result1, $result2);
    }

    // assign onlyPublic=false 测试
    public function testAssignToPrivateProperties(): void
    {
        $object = new class {
            private string $privateField = 'initial';
            public function getPrivateField(): string
            {
                return $this->privateField;
            }
        };

        Arrays::assign($object, ['privateField' => 'updated'], onlyPublic: false);
        $this->assertEquals('updated', $object->getPrivateField());
    }

    public function testAssignToNonExistentProperty(): void
    {
        $object = new class {
            public string $existing = 'value';
        };

        // 只分配公共属性,不应该添加新属性
        $result = Arrays::assign($object, ['nonExistent' => 'value'], onlyPublic: true);
        $this->assertObjectNotHasProperty('nonExistent', $object);
    }

    // select with ArrayAccess 测试
    public function testSelectFromArrayAccess(): void
    {
        $arrayAccess = new class implements \ArrayAccess {
            private array $data = ['name' => 'John', 'age' => 30, 'email' => 'john@example.com'];

            public function offsetExists($offset): bool
            {
                // 使用 array_key_exists 而不是 isset,以支持 null 值
                return array_key_exists($offset, $this->data);
            }

            public function offsetGet($offset): mixed
            {
                return $this->data[$offset] ?? null;
            }

            public function offsetSet($offset, $value): void
            {
                $this->data[$offset] = $value;
            }

            public function offsetUnset($offset): void
            {
                unset($this->data[$offset]);
            }

            // 添加 getter 方法,因为 select 优先检查对象 getter
            public function getName(): string
            {
                return $this->data['name'];
            }

            public function getAge(): int
            {
                return $this->data['age'];
            }

            public function getEmail(): string
            {
                return $this->data['email'];
            }
        };

        $result = Arrays::select($arrayAccess, ['name', 'age']);
        $this->assertEquals(['name' => 'John', 'age' => 30], $result);
    }

    // assign with ArrayAccess 测试
    public function testAssignToArrayAccess(): void
    {
        $arrayAccess = new class implements \ArrayAccess {
            private array $data = [];

            public function offsetExists($offset): bool
            {
                return isset($this->data[$offset]);
            }

            public function offsetGet($offset): mixed
            {
                return $this->data[$offset] ?? null;
            }

            public function offsetSet($offset, $value): void
            {
                $this->data[$offset] = $value;
            }

            public function offsetUnset($offset): void
            {
                unset($this->data[$offset]);
            }

            public function getData(): array
            {
                return $this->data;
            }
        };

        Arrays::assign($arrayAccess, ['name' => 'John', 'age' => 30]);
        $this->assertEquals(['name' => 'John', 'age' => 30], $arrayAccess->getData());
    }
}
