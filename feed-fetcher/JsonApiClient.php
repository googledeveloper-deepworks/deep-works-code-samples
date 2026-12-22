<?php
declare(strict_types=1);

/**
 * Small JSON client for REST APIs such as marketplace or carrier services.
 *
 * - sends a bearer token from the caller (never hard-coded)
 * - retries on timeouts, connection errors, 429 and 5xx, with backoff
 * - respects Retry-After when the server sends it
 * - does not retry other 4xx errors, because trying again won't fix them
 * - checks the response is JSON and has the fields the caller expects
 */

final class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly int $attempts = 0,
    ) {
        parent::__construct($message);
    }
}

/** Result of one HTTP call. */
final class HttpResponse
{
    /** @param array<string,string> $headers lower-cased header names */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
    ) {
    }
}

interface HttpTransport
{
    /** @param array<string,string> $headers */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse;
}

/** Default transport using curl. */
final class CurlTransport implements HttpTransport
{
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
    {
        $ch = curl_init($url);
        $responseHeaders = [];
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $result = curl_exec($ch);
        if ($result === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new ApiException('Connection failed: ' . $error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return new HttpResponse($status, (string) $result, $responseHeaders);
    }
}

final class JsonApiClient
{
    private int $attemptsMade = 0;

    /**
     * @param int[] $backoffMs wait before retry 1, 2, 3...
     * @param callable(int):void|null $sleep milliseconds sleeper, replaced in tests
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $token,
        private readonly HttpTransport $transport = new CurlTransport(),
        private readonly int $timeoutSeconds = 15,
        private readonly array $backoffMs = [500, 1500, 4000],
        private $sleep = null,
    ) {
    }

    public function attemptsMade(): int
    {
        return $this->attemptsMade;
    }

    /**
     * GET a JSON object and check that the listed fields are present.
     *
     * @param string[] $requiredFields
     * @return array<string,mixed>
     */
    public function getJson(string $path, array $requiredFields = []): array
    {
        return $this->requestJson('GET', $path, null, $requiredFields);
    }

    /**
     * @param array<string,mixed>|null $payload
     * @param string[] $requiredFields
     * @return array<string,mixed>
     */
    public function requestJson(string $method, string $path, ?array $payload = null, array $requiredFields = []): array
    {
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $this->token,
        ];
        $body = null;
        if ($payload !== null) {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
            $headers['Content-Type'] = 'application/json';
        }

        $maxAttempts = count($this->backoffMs) + 1;
        $this->attemptsMade = 0;
        $lastError = 'No attempt made';
        $lastStatus = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $this->attemptsMade = $attempt;
            $retryAfterMs = null;
            try {
                $response = $this->transport->send($method, $url, $headers, $body, $this->timeoutSeconds);
            } catch (ApiException $e) {
                $lastError = $e->getMessage();
                $this->waitBeforeRetry($attempt, null);
                continue;
            }

            $status = $response->status;
            if ($status >= 200 && $status < 300) {
                return $this->decodeAndCheck($response->body, $requiredFields, $status, $attempt);
            }

            $lastStatus = $status;
            $lastError = "HTTP $status";
            if (!$this->isRetryable($status)) {
                throw new ApiException("Request failed with HTTP $status", $status, $attempt);
            }
            if (isset($response->headers['retry-after']) && ctype_digit($response->headers['retry-after'])) {
                // Cap the wait so one slow upstream can't hang a cron job for minutes.
                $retryAfterMs = min(30_000, ((int) $response->headers['retry-after']) * 1000);
            }
            $this->waitBeforeRetry($attempt, $retryAfterMs);
        }

        throw new ApiException("Gave up after $maxAttempts attempts: $lastError", $lastStatus, $maxAttempts);
    }

    private function isRetryable(int $status): bool
    {
        return $status === 429 || $status === 408 || $status >= 500;
    }

    private function waitBeforeRetry(int $attempt, ?int $retryAfterMs): void
    {
        if ($attempt > count($this->backoffMs)) {
            return;
        }
        $ms = $retryAfterMs ?? $this->backoffMs[$attempt - 1];
        if ($this->sleep !== null) {
            ($this->sleep)($ms);
        } else {
            usleep($ms * 1000);
        }
    }

    /**
     * @param string[] $requiredFields
     * @return array<string,mixed>
     */
    private function decodeAndCheck(string $body, array $requiredFields, int $status, int $attempt): array
    {
        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiException('Response was not valid JSON', $status, $attempt);
        }
        if (!is_array($data)) {
            throw new ApiException('Response JSON was not an object or list', $status, $attempt);
        }
        foreach ($requiredFields as $field) {
            if (!array_key_exists($field, $data)) {
                throw new ApiException("Response is missing field: $field", $status, $attempt);
            }
        }
        return $data;
    }
}
