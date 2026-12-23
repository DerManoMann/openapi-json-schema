<?php declare(strict_types=1);

namespace Radebatz\OpenApi\JsonSchema\Tests\Fixtures;

class Shaped
{
    /** @var Envelope<array{exception: Customer}> */
    public Envelope $shaped;
}
