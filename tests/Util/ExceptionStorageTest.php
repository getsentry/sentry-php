<?php

declare(strict_types=1);

namespace Sentry\Tests\Util;

use PHPUnit\Framework\TestCase;
use Sentry\Util\ExceptionStorage;

final class ExceptionStorageTest extends TestCase
{
    public function testTracksExceptionsByObjectIdentity(): void
    {
        $storage = new ExceptionStorage();
        $first = new \RuntimeException('same message');
        $second = new \RuntimeException('same message');

        $this->assertFalse($storage->contains($first));
        $this->assertFalse($storage->contains($second));

        $storage->add($first);

        $this->assertTrue($storage->contains($first));
        $this->assertFalse($storage->contains($second));

        $storage->add($second);

        $this->assertTrue($storage->contains($first));
        $this->assertTrue($storage->contains($second));
    }
}
