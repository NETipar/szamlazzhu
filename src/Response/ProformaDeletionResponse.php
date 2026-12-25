<?php

declare(strict_types=1);

namespace NETipar\Szamlazzhu\Response;

use NETipar\Szamlazzhu\Exceptions\SzamlazzhuException;
use NETipar\Szamlazzhu\Response\Contracts\ResponseContract;
use SimpleXMLElement;

class ProformaDeletionResponse implements ResponseContract
{
    protected ?string $errorCode = null;

    protected ?string $errorMessage = null;

    protected bool $success = false;

    /** @var array<string, mixed> */
    protected array $headers = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function parseData(array $data): self
    {
        $response = new self;
        $headers = array_change_key_case($data['headers'] ?? [], CASE_LOWER);

        if (empty($headers)) {
            return $response;
        }

        $response->headers = $headers;

        if (array_key_exists('szlahu_error', $headers)) {
            $response->errorMessage = urldecode($headers['szlahu_error']);
        }

        if (array_key_exists('szlahu_error_code', $headers)) {
            $response->errorCode = $headers['szlahu_error_code'];
        }

        if ($response->isError()) {
            return $response;
        }

        $answer = self::parseXml($data['body'] ?? null);
        $done = trim((string) $answer?->sikeres);

        if ($answer !== null && $done === 'false') {
            $response->errorCode = trim((string) $answer->hibakod) ?: null;
            $response->errorMessage = trim((string) $answer->hibauzenet) ?: SzamlazzhuException::AGENT_REQUEST_REFUSED;

            return $response;
        }

        $response->success = $done === 'true' || self::hasAgentHeader($headers);

        return $response;
    }

    /**
     * The body need not be XML: an answer may tell everything in its headers.
     */
    private static function parseXml(mixed $body): ?SimpleXMLElement
    {
        if (! is_string($body)) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml === false ? null : $xml;
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private static function hasAgentHeader(array $headers): bool
    {
        foreach (array_keys($headers) as $name) {
            if (str_starts_with($name, 'szlahu_')) {
                return true;
            }
        }

        return false;
    }

    public function getDocumentNumber(): ?string
    {
        return null;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    /**
     * @return array<string, mixed>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function isSuccess(): bool
    {
        return $this->success && ! $this->isError();
    }

    public function isError(): bool
    {
        return ! empty($this->errorMessage) || ! empty($this->errorCode);
    }
}
