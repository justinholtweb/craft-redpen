<?php

namespace justinholtweb\redpen\http;

/**
 * The seam every network backend goes through.
 *
 * Exists so the LanguageTool and LLM checkers can be tested by injecting a fake — without it, testing
 * either one means standing up a server, and in practice that means not testing them.
 */
interface HttpClientInterface
{
    /**
     * Sends a POST request and returns the decoded JSON body.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>|string $body Form fields, or a pre-encoded string body.
     * @return array<string, mixed>
     * @throws HttpException on transport failure or a non-2xx response.
     */
    public function post(string $url, array|string $body, array $headers = [], int $timeout = 10): array;
}
