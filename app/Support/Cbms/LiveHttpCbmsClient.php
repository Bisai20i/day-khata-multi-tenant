<?php

namespace App\Support\Cbms;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Real IRD CBMS client: POST {base}/api/bill and {base}/api/billreturn.
 *
 * The caller has already merged username, password and seller_pan into the
 * payload. The body is written by CbmsPayloadBuilder::toJson() so amounts stay
 * exact bare JSON numbers (never routed through a float).
 *
 * Every outcome is a CbmsResult, nothing throws out of send()/sendReturn():
 *  - transport trouble (connection, timeout, DNS, TLS), HTTP 5xx, 429 and 408
 *    => Unreachable (the only retryable outcome; this client never retries).
 *  - a body that is a bare integer (200, '200', ' 200 ', "200", 200) => mapped
 *    by CbmsResult::fromCode(), whatever the HTTP status.
 *  - anything else (HTML, empty, floats, text) => Failed.
 *
 * The username and password are never placed in a result, an exception message
 * or a log line, and the request body is never logged.
 */
class LiveHttpCbmsClient implements CbmsClientContract
{
    private const BILL_PATH = '/api/bill';

    private const BILL_RETURN_PATH = '/api/billreturn';

    private const REDACTED = '[redacted]';

    /**
     * @param  array<string, mixed>  $payload
     */
    public function send(array $payload, CbmsCredentials $credentials): CbmsResult
    {
        return $this->post(self::BILL_PATH, CbmsResult::DOCUMENT_BILL, $payload, $credentials);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sendReturn(array $payload, CbmsCredentials $credentials): CbmsResult
    {
        return $this->post(self::BILL_RETURN_PATH, CbmsResult::DOCUMENT_BILL_RETURN, $payload, $credentials);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function post(string $path, string $documentType, array $payload, CbmsCredentials $credentials): CbmsResult
    {
        $base = rtrim(trim((string) ($credentials->baseUrl ?? config('services.cbms.base_url'))), '/');

        if ($base === '') {
            return CbmsResult::failed('CBMS base URL is not configured.');
        }

        // The username and password travel in the request body.
        if (! str_starts_with(strtolower($base), 'https://')) {
            return CbmsResult::failed('CBMS base URL must use https.');
        }

        try {
            $json = CbmsPayloadBuilder::toJson($payload, $documentType);
        } catch (Throwable $e) {
            return CbmsResult::failed($this->sanitise('Could not encode the CBMS payload: '.$e->getMessage(), $payload, $credentials));
        }

        $timeout = max(1, (int) config('services.cbms.timeout', 30));

        try {
            $response = Http::withBody($json, 'application/json')
                ->acceptJson()
                ->timeout($timeout)
                ->connectTimeout(min($timeout, 10))
                ->withoutRedirecting()
                ->post($base.$path);
        } catch (Throwable $e) {
            return CbmsResult::unreachable($this->sanitise($e->getMessage(), $payload, $credentials));
        }

        return $this->interpret($response, $documentType, $payload, $credentials);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function interpret(Response $response, string $documentType, array $payload, CbmsCredentials $credentials): CbmsResult
    {
        $status = $response->status();
        $body = $this->sanitise($response->body(), $payload, $credentials);

        if ($status >= 500 || $status === 429 || $status === 408) {
            return CbmsResult::unreachable($body !== '' ? $body : 'CBMS answered HTTP '.$status.'.', $status);
        }

        $code = $this->parseCode($response->body());

        if ($code === null) {
            return CbmsResult::failed($body, $status);
        }

        return CbmsResult::fromCode($code, $documentType, $body, $status);
    }

    /**
     * IRD answers with a bare integer. Accept it plain, padded with
     * whitespace, as a JSON integer or as a JSON string holding digits;
     * everything else (floats, objects, text, empty) is unreadable.
     */
    private function parseCode(string $rawBody): ?int
    {
        $body = trim(preg_replace('/^\xEF\xBB\xBF/', '', $rawBody) ?? $rawBody);

        if ($body === '') {
            return null;
        }

        if (preg_match('/^\d{1,4}$/', $body) === 1) {
            return (int) $body;
        }

        $decoded = json_decode($body, true);

        if (is_int($decoded)) {
            return $decoded >= 0 && $decoded <= 9999 ? $decoded : null;
        }

        if (is_string($decoded)) {
            $decoded = trim($decoded);

            if (preg_match('/^\d{1,4}$/', $decoded) === 1) {
                return (int) $decoded;
            }
        }

        return null;
    }

    /**
     * Strip the login secrets from any text headed for a CbmsResult. Covers the
     * password and username held by the credentials and the copies merged into
     * the payload.
     *
     * @param  array<string, mixed>  $payload
     */
    private function sanitise(string $text, array $payload, CbmsCredentials $credentials): string
    {
        $secrets = [$credentials->password(), $credentials->username];

        foreach (['password', 'username'] as $key) {
            if (isset($payload[$key]) && is_string($payload[$key])) {
                $secrets[] = $payload[$key];
            }
        }

        $variants = [];

        foreach (array_unique(array_filter($secrets, static fn (string $s): bool => $s !== '')) as $secret) {
            $variants[] = $secret;
            $variants[] = rawurlencode($secret);
            $variants[] = urlencode($secret);
            $variants[] = substr(json_encode($secret, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '""', 1, -1);
        }

        $variants = array_values(array_unique(array_filter($variants, static fn (string $s): bool => $s !== '')));

        // Longest first so a secret that contains another is removed whole.
        usort($variants, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $variants === [] ? $text : str_replace($variants, self::REDACTED, $text);
    }
}
