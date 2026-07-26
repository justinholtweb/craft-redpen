<?php

declare(strict_types=1);

namespace justinholtweb\redpen\tests\Support;

use justinholtweb\redpen\http\HttpClientInterface;
use justinholtweb\redpen\http\HttpException;
use RuntimeException;

/**
 * A scripted HTTP transport.
 *
 * Responses are queued up front and handed out in order; every request is recorded so tests can assert
 * on the URL, the headers and the exact body that would have gone to LanguageTool or a model provider.
 */
final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array<string, mixed>|HttpException> */
    private array $queue = [];

    /** @var list<array{url: string, body: array<string, mixed>|string, headers: array<string, string>, timeout: int}> */
    public array $requests = [];

    /** @var array<string, mixed>|null Returned once the queue runs dry. */
    private ?array $fallback = null;

    /**
     * @param array<string, mixed> $body
     */
    public function queueJson(array $body): self
    {
        $this->queue[] = $body;

        return $this;
    }

    /**
     * Queues a failure, so error handling can be exercised without a real network.
     */
    public function queueFailure(string $message, int $status = 500): self
    {
        $this->queue[] = new HttpException($message, $status);

        return $this;
    }

    /**
     * @param array<string, mixed> $body
     */
    public function alwaysJson(array $body): self
    {
        $this->fallback = $body;

        return $this;
    }

    public function post(string $url, array|string $body, array $headers = [], int $timeout = 10): array
    {
        $this->requests[] = [
            'url' => $url,
            'body' => $body,
            'headers' => $headers,
            'timeout' => $timeout,
        ];

        $next = array_shift($this->queue);

        if ($next instanceof HttpException) {
            throw $next;
        }

        if ($next !== null) {
            return $next;
        }

        if ($this->fallback !== null) {
            return $this->fallback;
        }

        // Left loud on purpose: an unexpected extra request should fail the test rather than quietly
        // return nothing and look like "the backend found no issues".
        throw new RuntimeException("FakeHttpClient received an unexpected request to {$url}.");
    }

    public function requestCount(): int
    {
        return count($this->requests);
    }

    /**
     * @return array{url: string, body: array<string, mixed>|string, headers: array<string, string>, timeout: int}
     */
    public function request(int $index = 0): array
    {
        if (!isset($this->requests[$index])) {
            throw new RuntimeException("No request was made at index {$index}.");
        }

        return $this->requests[$index];
    }

    /**
     * The decoded JSON body of the nth request.
     *
     * @return array<string, mixed>
     */
    public function jsonBody(int $index = 0): array
    {
        $body = $this->request($index)['body'];
        $decoded = is_string($body) ? json_decode($body, true) : $body;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The form fields of the nth request.
     *
     * @return array<string, mixed>
     */
    public function formBody(int $index = 0): array
    {
        $body = $this->request($index)['body'];

        return is_array($body) ? $body : [];
    }
}
