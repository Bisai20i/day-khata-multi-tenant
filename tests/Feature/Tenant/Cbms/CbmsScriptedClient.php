<?php

namespace Tests\Feature\Tenant\Cbms;

use App\Support\Cbms\CbmsClientContract;
use App\Support\Cbms\CbmsCredentials;
use App\Support\Cbms\CbmsResult;
use Closure;

/**
 * Test double for the IRD CBMS API: answers from a script and records every
 * wire payload it was handed. Never touches the network.
 *
 * Script entries, consumed one per call (an empty script answers 200):
 *  - an int: CbmsResult::fromCode($code, <document type>);
 *  - 'unreachable': a transport failure (CbmsResult::unreachable());
 *  - a Closure(array $payload, string $documentType): CbmsResult, for answers
 *    that must do something mid-send (e.g. lose the claim).
 */
final class CbmsScriptedClient implements CbmsClientContract
{
    /**
     * @var list<array{endpoint: string, payload: array<string, mixed>}>
     */
    public array $calls = [];

    /**
     * @var list<int|string|Closure>
     */
    private array $script;

    public function __construct(int|string|Closure ...$script)
    {
        $this->script = array_values($script);
    }

    /**
     * Bind this instance as the container's CBMS client so every
     * CbmsSendService resolved afterwards talks to it.
     */
    public function bind(): self
    {
        app()->instance(CbmsClientContract::class, $this);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function send(array $payload, CbmsCredentials $credentials): CbmsResult
    {
        return $this->answer(CbmsResult::DOCUMENT_BILL, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sendReturn(array $payload, CbmsCredentials $credentials): CbmsResult
    {
        return $this->answer(CbmsResult::DOCUMENT_BILL_RETURN, $payload);
    }

    /**
     * @return list<string>
     */
    public function endpoints(): array
    {
        return array_map(fn (array $call): string => $call['endpoint'], $this->calls);
    }

    /**
     * @return array<string, mixed>
     */
    public function lastPayload(): array
    {
        return $this->calls[array_key_last($this->calls)]['payload'] ?? [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function answer(string $documentType, array $payload): CbmsResult
    {
        $this->calls[] = ['endpoint' => $documentType, 'payload' => $payload];

        $next = array_shift($this->script) ?? 200;

        if ($next instanceof Closure) {
            return $next($payload, $documentType);
        }

        if ($next === 'unreachable') {
            return CbmsResult::unreachable('Connection timed out');
        }

        return CbmsResult::fromCode((int) $next, $documentType);
    }
}
