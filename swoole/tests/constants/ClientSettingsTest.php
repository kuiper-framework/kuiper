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

namespace kuiper\swoole\constants;

use kuiper\swoole\constants\ClientSettings;
use PHPUnit\Framework\TestCase;

/**
 * ClientSettings：合法设置名的判定与类型映射.
 */
class ClientSettingsTest extends TestCase
{
    public function testKnownSettingsAreRecognized(): void
    {
        $this->assertTrue(ClientSettings::has(ClientSettings::OPEN_LENGTH_CHECK));
        $this->assertTrue(ClientSettings::has(ClientSettings::OPEN_EOF_CHECK));
        $this->assertTrue(ClientSettings::has(ClientSettings::PACKAGE_LENGTH_TYPE));
        $this->assertTrue(ClientSettings::has(ClientSettings::PACKAGE_LENGTH_OFFSET));
        $this->assertTrue(ClientSettings::has(ClientSettings::PACKAGE_BODY_OFFSET));
        $this->assertTrue(ClientSettings::has(ClientSettings::PACKAGE_MAX_LENGTH));
        $this->assertTrue(ClientSettings::has(ClientSettings::PACKAGE_EOF));
        $this->assertTrue(ClientSettings::has(ClientSettings::CONNECT_TIMEOUT));
        $this->assertTrue(ClientSettings::has(ClientSettings::RECV_TIMEOUT));
    }

    public function testUnknownSettingsAreRejected(): void
    {
        $this->assertFalse(ClientSettings::has('unknown_setting'));
        $this->assertFalse(ClientSettings::has(''));
    }

    public function testTypeIsResolvedForKnownSettings(): void
    {
        $this->assertSame('bool', ClientSettings::type(ClientSettings::OPEN_LENGTH_CHECK));
        $this->assertSame('bool', ClientSettings::type(ClientSettings::OPEN_EOF_CHECK));
        $this->assertSame('string', ClientSettings::type(ClientSettings::PACKAGE_LENGTH_TYPE));
        $this->assertSame('int', ClientSettings::type(ClientSettings::PACKAGE_LENGTH_OFFSET));
        $this->assertSame('int', ClientSettings::type(ClientSettings::PACKAGE_BODY_OFFSET));
        $this->assertSame('int', ClientSettings::type(ClientSettings::PACKAGE_MAX_LENGTH));
        $this->assertSame('string', ClientSettings::type(ClientSettings::PACKAGE_EOF));
        $this->assertSame('float', ClientSettings::type(ClientSettings::CONNECT_TIMEOUT));
        $this->assertSame('float', ClientSettings::type(ClientSettings::RECV_TIMEOUT));
    }

    public function testTypeThrowsForUnknownSetting(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown ClientSettings: nope');

        ClientSettings::type('nope');
    }

    public function testConstantValuesMatchTheirNames(): void
    {
        $this->assertSame('open_length_check', ClientSettings::OPEN_LENGTH_CHECK);
        $this->assertSame('open_eof_check', ClientSettings::OPEN_EOF_CHECK);
        $this->assertSame('package_length_type', ClientSettings::PACKAGE_LENGTH_TYPE);
        $this->assertSame('package_length_offset', ClientSettings::PACKAGE_LENGTH_OFFSET);
        $this->assertSame('package_body_offset', ClientSettings::PACKAGE_BODY_OFFSET);
        $this->assertSame('package_max_length', ClientSettings::PACKAGE_MAX_LENGTH);
        $this->assertSame('package_eof', ClientSettings::PACKAGE_EOF);
        $this->assertSame('connect_timeout', ClientSettings::CONNECT_TIMEOUT);
        $this->assertSame('recv_timeout', ClientSettings::RECV_TIMEOUT);
    }
}
