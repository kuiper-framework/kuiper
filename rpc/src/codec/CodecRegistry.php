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

namespace kuiper\rpc\codec;

use kuiper\rpc\exception\CodecNotFoundException;

class CodecRegistry
{
    /**
     * @param (RequestCodecInterface&ResponseCodecInterface)[] $codecs
     */
    public function __construct(
        private array $codecs = [],
    ) {
    }

    public function register(RequestCodecInterface&ResponseCodecInterface $codec): self
    {
        $this->codecs[] = $codec;

        return $this;
    }

    /**
     * @throws CodecNotFoundException
     */
    public function getCodec(string $protocol, string $serialization): RequestCodecInterface&ResponseCodecInterface
    {
        return $this->find($protocol, $serialization) ?? throw new CodecNotFoundException($protocol, $serialization);
    }

    public function getRequestCodec(string $protocol, string $serialization): ?RequestCodecInterface
    {
        return $this->find($protocol, $serialization);
    }

    public function getResponseCodec(string $protocol, string $serialization): ?ResponseCodecInterface
    {
        return $this->find($protocol, $serialization);
    }

    /**
     * @return (RequestCodecInterface&ResponseCodecInterface)|null
     */
    private function find(string $protocol, string $serialization): (RequestCodecInterface&ResponseCodecInterface)|null
    {
        foreach ($this->codecs as $codec) {
            if ($codec->supports($protocol, $serialization)) {
                return $codec;
            }
        }

        return null;
    }
}
