<?php

namespace Tests\Feature\Api;

use Illuminate\Testing\TestResponse;
use LogicException;
use Osteel\OpenApi\Testing\ValidatorBuilder;
use Osteel\OpenApi\Testing\ValidatorInterface;

trait AssertsOpenApiContract
{
    private static ?ValidatorInterface $openApiValidator = null;

    protected function assertMatchesOpenApi(TestResponse $response): void
    {
        $request = $response->baseRequest;

        if ($request === null) {
            throw new LogicException('The test response has no originating request.');
        }

        self::$openApiValidator ??= ValidatorBuilder::fromYamlFile(base_path('docs/openapi.yaml'))
            ->getValidator();

        self::$openApiValidator->validate(
            $response->baseResponse,
            $request->getPathInfo(),
            strtolower($request->getMethod()),
        );
    }
}
