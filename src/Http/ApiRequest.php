<?php

declare(strict_types=1);

namespace NETipar\Szamlazzhu\Http;

use Exception;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use NETipar\Szamlazzhu\Exceptions\ConnectionException;
use NETipar\Szamlazzhu\Exceptions\SzamlazzhuException;
use NETipar\Szamlazzhu\Exceptions\XmlBuildException;
use NETipar\Szamlazzhu\Session\SessionManager;
use NETipar\Szamlazzhu\Support\HasLogging;
use NETipar\Szamlazzhu\Support\XmlBuilder;
use NETipar\Szamlazzhu\Support\XmlValidator;
use Throwable;

class ApiRequest
{
    use HasLogging;

    private string $apiUrl;

    private string $apiKey;

    private int $timeout;

    private int $connectTimeout;

    private ?string $certificationPath;

    private ?string $logChannelConfig;

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $customHeaders
     */
    public function __construct(
        array $config,
        private readonly XmlBuilder $xmlBuilder,
        private readonly XmlValidator $xmlValidator,
        private readonly SessionManager $sessionManager,
        private readonly array $customHeaders = [],
    ) {
        $this->apiUrl = $config['api_url'] ?? 'https://www.szamlazz.hu/szamla/';
        $this->apiKey = $config['api_key'] ?? '';
        $this->timeout = (int) ($config['timeout'] ?? 30);
        $this->connectTimeout = (int) ($config['connect_timeout'] ?? 0);
        $this->certificationPath = $config['certification_path'] ?? null;
        $this->logChannelConfig = $config['log_channel'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $xmlData
     * @param  array<int, string>  $attachments
     * @return array{headers: array<string, string>, body: string}
     */
    public function send(string $type, array $xmlData, array $attachments = []): array
    {
        $schemaMapping = XmlBuilder::getSchemaMapping();

        if (! isset($schemaMapping[$type])) {
            throw new SzamlazzhuException(SzamlazzhuException::REQUEST_TYPE_NOT_EXISTS.": {$type}");
        }

        $mapping = $schemaMapping[$type];
        $xmlName = $mapping['schema'];
        $fileName = $mapping['fileName'];
        $xsdDir = $mapping['xsdDir'];

        $xmlNs = XmlBuilder::getXmlNs($xmlName);
        $schemaLocation = XmlBuilder::getSchemaLocation($xmlName, $xsdDir);
        $xmlContent = $this->xmlBuilder->buildXml($xmlName, $xmlData, $xmlNs, $schemaLocation);

        $this->validateXml($xmlContent);
        $this->log('XML request built successfully.');

        $response = $this->sendRequest($fileName, $xmlContent, $attachments);
        $this->log('API request completed.');

        $headers = $this->parseResponseHeaders($response);
        $headers['schema-type'] = $this->getSchemaType($xmlName);

        $this->handleSessionCookie($response);

        return [
            'headers' => $headers,
            'body' => $response->body(),
        ];
    }

    protected function logChannel(): ?string
    {
        return $this->logChannelConfig;
    }

    private function validateXml(string $xmlContent): void
    {
        $errors = $this->xmlValidator->checkValidXml($xmlContent);

        if (! empty($errors)) {
            $error = $errors[0];

            throw new XmlBuildException(
                SzamlazzhuException::XML_NOT_VALID." a {$error->line}. sorban: {$error->message}.",
            );
        }
    }

    /**
     * @param  array<int, string>  $attachments
     */
    private function sendRequest(string $fileName, string $xmlContent, array $attachments = []): Response
    {
        $sessionId = $this->storedSessionId();

        $pendingRequest = Http::timeout($this->timeout)
            ->withHeaders($this->buildHeaders());

        if ($this->connectTimeout > 0) {
            $pendingRequest = $pendingRequest->connectTimeout($this->connectTimeout);
        }

        if ($this->certificationPath !== null && file_exists($this->certificationPath)) {
            $pendingRequest = $pendingRequest->withOptions([
                'verify' => $this->certificationPath,
            ]);
        }

        if ($sessionId !== null) {
            $pendingRequest = $pendingRequest->withCookies(
                ['JSESSIONID' => $sessionId],
                parse_url($this->apiUrl, PHP_URL_HOST) ?: 'www.szamlazz.hu',
            );
        }

        $pendingRequest = $pendingRequest->attach(
            $fileName,
            $xmlContent,
            $fileName.'.xml',
        );

        foreach ($attachments as $index => $attachmentPath) {
            if (! file_exists($attachmentPath)) {
                $this->log("Attachment not found: {$attachmentPath}", 'warning');

                continue;
            }

            $contents = file_get_contents($attachmentPath);

            if ($contents === false) {
                $this->log("Attachment could not be read: {$attachmentPath}", 'warning');

                continue;
            }

            $attachName = 'attachfile'.($index + 1);
            $pendingRequest = $pendingRequest->attach(
                $attachName,
                $contents,
                basename($attachmentPath),
            );
        }

        try {
            $response = $pendingRequest->post($this->apiUrl);
        } catch (Exception $e) {
            throw new ConnectionException(
                SzamlazzhuException::CONNECTION_ERROR.' - '.$e->getMessage(),
                0,
                $e,
            );
        }

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        return array_merge([
            'charset' => 'UTF-8',
            'PHP' => PHP_VERSION,
            'API' => '2.0',
        ], $this->customHeaders);
    }

    /**
     * @return array<string, string>
     */
    private function parseResponseHeaders(Response $response): array
    {
        $headers = [];

        foreach ($response->headers() as $key => $values) {
            $headers[strtolower($key)] = is_array($values) ? implode(', ', $values) : $values;
        }

        $headers['http_code'] = 'HTTP/1.1 '.$response->status();

        return $headers;
    }

    private function handleSessionCookie(Response $response): void
    {
        $cookies = $response->cookies();
        $sessionId = null;

        foreach ($cookies as $cookie) {
            if ($cookie->getName() === 'JSESSIONID') {
                $sessionId = $cookie->getValue();

                break;
            }
        }

        if ($sessionId === null) {
            return;
        }

        try {
            $this->sessionManager->setSessionId($this->apiKeyHash(), $sessionId);
        } catch (Throwable $exception) {
            // The document exists at szamlazz.hu by now: failing here would lose its number. The
            // message of a failed query quotes the values, so the session ID is taken out of it.
            $reason = str_replace($sessionId, '***', $exception->getMessage());
            $this->warn("The szamlazz.hu session could not be stored: {$reason}");

            return;
        }

        $this->log('Session ID updated.');
    }

    /**
     * Without the stored session szamlazz.hu only starts a new one, so a failure to read it does
     * not stop the request.
     */
    private function storedSessionId(): ?string
    {
        try {
            return $this->sessionManager->getSessionId($this->apiKeyHash());
        } catch (Throwable $exception) {
            $this->warn("The szamlazz.hu session could not be read: {$exception->getMessage()}");

            return null;
        }
    }

    /**
     * Writes to the default log channel of the application when the package has none, because the
     * failure would show nowhere else. A log that cannot be written does not fail the request.
     */
    private function warn(string $message): void
    {
        try {
            Log::channel($this->logChannel())->warning("[Szamlazzhu] {$message}");
        } catch (Throwable) {
        }
    }

    private function apiKeyHash(): string
    {
        return hash('sha256', $this->apiKey);
    }

    private function getSchemaType(string $xmlName): string
    {
        return match ($xmlName) {
            XmlBuilder::XML_SCHEMA_CREATE_INVOICE,
            XmlBuilder::XML_SCHEMA_CREATE_REVERSE_INVOICE,
            XmlBuilder::XML_SCHEMA_PAY_INVOICE,
            XmlBuilder::XML_SCHEMA_REQUEST_INVOICE_XML,
            XmlBuilder::XML_SCHEMA_REQUEST_INVOICE_PDF => 'invoice',
            XmlBuilder::XML_SCHEMA_DELETE_PROFORMA => 'proforma',
            XmlBuilder::XML_SCHEMA_CREATE_RECEIPT,
            XmlBuilder::XML_SCHEMA_CREATE_REVERSE_RECEIPT,
            XmlBuilder::XML_SCHEMA_SEND_RECEIPT,
            XmlBuilder::XML_SCHEMA_GET_RECEIPT => 'receipt',
            XmlBuilder::XML_SCHEMA_TAXPAYER => 'taxpayer',
            default => 'invoice',
        };
    }
}
