<?php declare(strict_types=1);

namespace Radebatz\OpenApi\JsonSchema\Tests\Fixtures;

use OpenApi\Spec as OA;

#[OA\Info(title: 'Generics', version: '1.0')]
class GenericsController
{
    #[OA\Operation\Get(path: '/generics')]
    #[OA\Response(response: 200, description: 'Envelopes', content: new OA\MediaType\Json(schema: new OA\Schema(ref: Generics::class)))]
    public function generics(): void
    {
    }

    #[OA\Operation\Get(path: '/listing')]
    #[OA\Response(response: 200, description: 'A page and an envelope', content: new OA\MediaType\Json(schema: new OA\Schema(ref: Listing::class)))]
    public function listing(): void
    {
    }
}
