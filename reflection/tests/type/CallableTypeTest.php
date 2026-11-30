<?php
declare(strict_types=1);
namespace kuiper\reflection\type;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\CallableType;
use PHPUnit\Framework\TestCase;
class CallableTypeTest extends TestCase
{
    public function testGetName(): void { $this->assertEquals('callable', (new CallableType())->getName()); }
    public function testParseTypeString(): void { $this->assertInstanceOf(CallableType::class, ReflectionType::parse('callable')); }
    public function testValidateClosure(): void { $this->assertTrue((new CallableType())->isValid(fn() => '')); }
    public function testValidateFunctionName(): void { $this->assertTrue((new CallableType())->isValid('strlen')); }
    public function testValidateInvalidArrayCallable(): void { $this->assertFalse((new CallableType())->isValid(['stdClass', 'method'])); }
    public function testValidateObjectWithInvoke(): void { $obj = new class { public function __invoke() {} }; $this->assertTrue((new CallableType())->isValid($obj)); }
    public function testValidateInvalidValue(): void { $this->assertFalse((new CallableType())->isValid('not a function')); }
    public function testEquals(): void { $this->assertTrue((new CallableType())->equals(new CallableType())); }
}
