<?php

namespace justinholtweb\redpen\http;

use JsonException;

/**
 * The production HTTP client, on cURL.
 *
 * cURL rather than Guzzle: Craft ships Guzzle, but pinning to its major version is a real constraint on
 * a plugin's install matrix, and this needs one verb and one response shape.
 */
class CurlHttpClient implements HttpClientInterface
{
    public function post(string $url, array|string $body, array $headers = [], int $timeout = 10): array
    {
        $handle = curl_init($url);

        if ($handle === false) {
            throw new HttpException('Could not initialise a request to ' . $url);
        }

        $payload = is_string($body) ? $body : http_build_query($body);

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min($timeout, 10),
            // A backend that redirects is misconfigured; following it could leak an API key to
            // somewhere the admin never named.
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        $response = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);

        curl_close($handle);

        if ($response === false) {
            throw new HttpException($error !== '' ? $error : 'Request failed', $status);
        }

        $response = (string)$response;

        if ($status < 200 || $status >= 300) {
            throw new HttpException(
                sprintf('%s returned HTTP %d', parse_url($url, PHP_URL_HOST) ?: $url, $status),
                $status,
                $response,
            );
        }

        try {
            $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new HttpException('Response was not valid JSON: ' . $e->getMessage(), $status, $response);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
