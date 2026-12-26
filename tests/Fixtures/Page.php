<?php declare(strict_types=1);

namespace Radebatz\OpenApi\JsonSchema\Tests\Fixtures;

use OpenApi\Spec as OA;

/**
 * @template T
 */
#[OA\Schema]
class Page
{
    /** @var list<T> */
    #[OA\Property]
    public array $items = [];

    #[OA\Property]
    public int $total = 0;
}
