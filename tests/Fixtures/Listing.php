<?php declare(strict_types=1);

namespace Radebatz\OpenApi\JsonSchema\Tests\Fixtures;

class Listing
{
    /** @var Page<Customer> */
    public Page $customers;

    /** @var Envelope<Customer> */
    public Envelope $latest;
}
