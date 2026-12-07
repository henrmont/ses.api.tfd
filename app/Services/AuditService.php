<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AuditService
{
    private const LOG_PREFIX = 'Audit';

    /**
     * Registra um evento de auditoria com IP, autor e contexto da requisição.
     */
    public function log(
        string $action,
        array $context = [],
        ?Request $request = null,
        string $level = 'info'
    ): void {
        $req = $request ?? request();
        $actor = auth()->user();

        $payload = array_merge([
            'actor_id'    => auth()->id(),
            'actor_email' => $actor?->email,
            'ip'          => $req?->ip(),
            'ips'         => $req?->ips() ?? [],
            'user_agent'  => $req?->userAgent(),
            'method'      => $req?->method(),
            'url'         => $req?->fullUrl(),
        ], $context);

        $message = self::LOG_PREFIX . " [{$action}]";

        match ($level) {
            'warning' => Log::warning($message, $payload),
            'error'   => Log::error($message, $payload),
            'debug'   => Log::debug($message, $payload),
            default   => Log::info($message, $payload),
        };
    }
}