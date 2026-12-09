<?php

declare(strict_types=1);

namespace Sentry\Tests\Serializer;

final class SerializerTestReadonlyObject
{
    public function __construct(public readonly string $unit)
    {
    }
}
