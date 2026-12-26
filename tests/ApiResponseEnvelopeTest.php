<?php

namespace Tests;

use App\Http\ApiResponseEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class ApiResponseEnvelopeTest extends TestCase
{
    public function testSuccessAndValidationResponsesUseTheSameEnvelope(): void
    {
        $request = Request::create('/api/v1/products');
        $success = ApiResponseEnvelope::wrap(new JsonResponse(['id' => 17], 201), $request);
        $failure = ApiResponseEnvelope::wrap(new JsonResponse([
            'message' => 'The given data was invalid.',
            'errors' => ['name' => ['The name field is required.']],
        ], 422), $request);

        self::assertSame([
            'data' => ['id' => 17],
            'meta' => ['pagination' => null],
            'errors' => null,
        ], $success->getData(true));
        self::assertSame([
            'data' => null,
            'meta' => null,
            'errors' => [
                'status' => 422,
                'code' => 'validation_error',
                'message' => 'The given data was invalid.',
                'details' => ['name' => ['The name field is required.']],
            ],
        ], $failure->getData(true));
        self::assertSame(201, $success->getStatusCode());
        self::assertSame(422, $failure->getStatusCode());
    }

    public function testPaginatorIsNormalizedAndNoContentGetsAnEnvelope(): void
    {
        $request = Request::create('/api/v1/products');
        $paginator = ApiResponseEnvelope::wrap(new JsonResponse([
            'data' => [['id' => 17]],
            'links' => ['first' => '/products?page=1', 'last' => '/products?page=4'],
            'meta' => ['current_page' => 1, 'last_page' => 4, 'per_page' => 50, 'total' => 173],
        ]), $request);
        $noContent = ApiResponseEnvelope::wrap(new Response('', 204), Request::create('/api/v1/auth/logout'));

        self::assertSame([
            'data' => [['id' => 17]],
            'meta' => [
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 4,
                    'per_page' => 50,
                    'total' => 173,
                    'links' => ['first' => '/products?page=1', 'last' => '/products?page=4'],
                ],
            ],
            'errors' => null,
        ], $paginator->getData(true));
        self::assertSame(200, $noContent->getStatusCode());
        self::assertSame([
            'data' => null,
            'meta' => ['pagination' => null],
            'errors' => null,
        ], json_decode((string) $noContent->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testNonJsonAndProviderCallbackResponsesAreLeftUntouched(): void
    {
        $csv = new Response("name,sku\n", 200, ['Content-Type' => 'text/csv']);
        $callback = new JsonResponse(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

        self::assertSame($csv, ApiResponseEnvelope::wrap($csv, Request::create('/api/v1/products/template')));
        self::assertSame($callback, ApiResponseEnvelope::wrap(
            $callback,
            Request::create('/api/v1/payments/mpesa/callback'),
        ));
        self::assertSame("name,sku\n", $csv->getContent());
        self::assertSame(['ResultCode' => 0, 'ResultDesc' => 'Accepted'], $callback->getData(true));
    }
}
