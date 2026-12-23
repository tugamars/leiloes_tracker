<?php

namespace App\Read;

use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ProblemResponse
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(function (\Throwable $error, Request $request): ?JsonResponse {
            if (! $request->is('v1', 'v1/*')) {
                return null;
            }

            if ($error instanceof ValidationException) {
                return self::make(400, 'Os dados enviados são inválidos.', ['errors' => $error->errors()]);
            }

            if ($error instanceof HttpExceptionInterface) {
                return self::make($error->getStatusCode(), headers: $error->getHeaders());
            }

            return self::make(500);
        });
    }

    private static function make(int $status, ?string $detail = null, array $extras = [], array $headers = []): JsonResponse
    {
        $title = match ($status) {
            400 => 'Pedido inválido',
            401 => 'Autenticação necessária',
            403 => 'Acesso recusado',
            404 => 'Recurso indisponível',
            405 => 'Método indisponível',
            429 => 'Limite de pedidos atingido',
            500 => 'Erro interno',
            default => Response::$statusTexts[$status] ?? 'Erro',
        };

        return response()->json([
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $detail ?? $title,
            ...$extras,
        ], $status, [...$headers, 'Content-Type' => 'application/problem+json']);
    }
}
