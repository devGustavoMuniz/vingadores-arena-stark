<?php

namespace App\Http\Middleware;

use App\Shared\Observability\CorrelationId;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reaproveita o X-Correlation-Id que vier do gateway (nginx) ou gera um novo,
 * coloca no contexto de TODO log da request e devolve no response.
 */
class AssignCorrelationId
{
    public function __construct(private readonly CorrelationId $correlationId) {}

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->header(CorrelationId::HEADER);
        $id = preg_match('/^[\w-]{8,64}$/', $incoming) ? $incoming : null;

        $id = $id ? $this->correlationId->set($id) : $this->correlationId->get();

        $response = $next($request);
        $response->headers->set(CorrelationId::HEADER, $id);

        return $response;
    }
}
