<?php

declare(strict_types=1);

namespace kuiper\web\security;

use PHPUnit\Framework\TestCase;

class GenericUserIdentityAuthoritiesTest extends TestCase
{
    public function testStringAuthorityIsTreatedAsSingleElementList(): void
    {
        $identity = new GenericUserIdentity(['username' => 'bob', 'authorities' => 'admin']);

        $this->assertSame(['admin'], $identity->getAuthorities());
    }

    public function testScalarAuthoritiesAreStringified(): void
    {
        $identity = new GenericUserIdentity(['authorities' => ['editor', 2]]);

        $this->assertSame(['editor', '2'], $identity->getAuthorities());
    }

    public function testMissingAuthoritiesYieldsEmptyList(): void
    {
        $this->assertSame([], (new GenericUserIdentity(['username' => 'bob']))->getAuthorities());
    }

    public function testEmptyStringAuthorityIsKept(): void
    {
        // 与 (array) '' === [''] 一致
        $this->assertSame([''], (new GenericUserIdentity(['authorities' => '']))->getAuthorities());
    }
}
