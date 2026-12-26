<?php

namespace App\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ApiResponseEnvelope
{
    public static function wrap(Response $response, Request $request): Response
    {
        if (! $request->is('api/v1/*') || self::isProviderCallback($request)) {
            return $response;
        }

        $status = $response->getStatusCode();
        $contentType = $response->headers->get('Content-Type', '');
        if ($status !== 204 && ! str_contains(strtolower($contentType), 'application/json')) {
            return $response;
        }

        $payload = self::payload($response);
        if (self::isEnvelope($payload)) {
            if ($status === 204) {
                $response->setStatusCode(200);
                $response->setContent(json_encode($payload, JSON_THROW_ON_ERROR));
            }

            return $response;
        }

        $success = $status >= 200 && $status < 400;
        $data = null;
        $meta = ['pagination' => null];
        $errors = null;

        if ($success) {
            [$data, $meta] = self::successPayload($payload);
        } else {
            $errors = [
                'status' => $status,
                'code' => self::errorCode($status),
                'message' => is_array($payload) && is_string($payload['message'] ?? null)
                    ? $payload['message']
                    : Response::$statusTexts[$status] ?? 'Request failed.',
                'details' => is_array($payload) ? ($payload['errors'] ?? null) : null,
            ];
        }

        $envelope = [
            'data' => $data,
            'meta' => $success ? $meta : null,
            'errors' => $errors,
        ];

        if ($status === 204) {
            $status = 200;
        }

        if ($response instanceof JsonResponse) {
            $response->setStatusCode($status);
            $response->setData($envelope);

            return $response;
        }

        $wrapped = new JsonResponse($envelope, $status);
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            if (in_array(strtolower($name), ['content-type', 'content-length', 'transfer-encoding'], true)) {
                continue;
            }
            foreach ($values as $value) {
                $wrapped->headers->set($name, $value, false);
            }
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $wrapped->headers->setCookie($cookie);
        }

        return $wrapped;
    }

    private static function payload(Response $response): mixed
    {
        if ($response->getStatusCode() === 204 || $response->getContent() === '') {
            return null;
        }

        try {
            return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    private static function isEnvelope(mixed $payload): bool
    {
        return is_array($payload)
            && array_key_exists('data', $payload)
            && array_key_exists('meta', $payload)
            && array_key_exists('errors', $payload);
    }

    private static function successPayload(mixed $payload): array
    {
        if (is_array($payload)
            && array_key_exists('data', $payload)
            && array_key_exists('current_page', $payload)
            && array_key_exists('per_page', $payload)
            && array_key_exists('path', $payload)) {
            $pagination = $payload;
            unset($pagination['data']);

            return [$payload['data'], ['pagination' => $pagination]];
        }

        if (is_array($payload)
            && array_key_exists('data', $payload)
            && array_key_exists('meta', $payload)
            && array_key_exists('links', $payload)
            && is_array($payload['meta'])) {
            return [
                $payload['data'],
                ['pagination' => $payload['meta'] + ['links' => $payload['links'] ?? null]],
            ];
        }

        return [$payload, ['pagination' => null]];
    }

    private static function errorCode(int $status): string
    {
        return match ($status) {
            400 => 'bad_request',
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            409 => 'conflict',
            422 => 'validation_error',
            429 => 'rate_limited',
            default => $status >= 500 ? 'server_error' : 'request_failed',
        };
    }

    private static function isProviderCallback(Request $request): bool
    {
        return $request->is('api/v1/billing/mpesa/callback')
            || $request->is('api/v1/payments/mpesa/callback');
    }
}
