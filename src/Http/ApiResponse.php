<?php

declare(strict_types=1);

namespace NETipar\Szamlazzhu\Http;

use Exception;
use Illuminate\Support\Facades\Storage;
use JsonException;
use NETipar\Szamlazzhu\Enums\ResponseType;
use NETipar\Szamlazzhu\Enums\SchemaType;
use NETipar\Szamlazzhu\Exceptions\ResponseException;
use NETipar\Szamlazzhu\Exceptions\SzamlazzhuException;
use NETipar\Szamlazzhu\Response\Contracts\ResponseContract;
use NETipar\Szamlazzhu\Response\InvoiceResponse;
use NETipar\Szamlazzhu\Response\ProformaDeletionResponse;
use NETipar\Szamlazzhu\Response\ReceiptResponse;
use NETipar\Szamlazzhu\Response\TaxPayerResponse;
use NETipar\Szamlazzhu\Support\HasLogging;
use NETipar\Szamlazzhu\Support\SimpleXmlExtended;
use SensitiveParameter;
use SimpleXMLElement;
use Throwable;

class ApiResponse
{
    use HasLogging;

    private ?string $documentNumber = null;

    private ?string $pdfFile = null;

    private ?string $errorMsg = null;

    private ?int $errorCode = null;

    private ?SimpleXMLElement $xmlData = null;

    private ?string $content = null;

    private ?ResponseContract $responseObj = null;

    private SchemaType $schemaType;

    private ResponseType $responseType;

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param  array{headers?: array<string, string>, body?: string}  $rawResponse
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $rawResponse,
        ResponseType $responseType,
        #[SensitiveParameter] array $config = [],
    ) {
        $this->schemaType = SchemaType::tryFrom($rawResponse['headers']['schema-type'] ?? 'invoice') ?? SchemaType::Invoice;
        $this->responseType = $responseType;
        $this->config = $config;
    }

    public function handleResponse(): self
    {
        if (empty($this->rawResponse)) {
            throw new ResponseException(SzamlazzhuException::AGENT_RESPONSE_IS_EMPTY);
        }

        $headers = $this->rawHeaders();

        if (empty($headers)) {
            throw new ResponseException(SzamlazzhuException::AGENT_RESPONSE_NO_HEADER);
        }

        $headers = array_change_key_case($headers, CASE_LOWER);

        if (isset($headers['szlahu_down']) && $headers['szlahu_down'] !== '') {
            throw new ResponseException(SzamlazzhuException::SYSTEM_DOWN, 500);
        }

        if ($this->rawBody() === '') {
            throw new ResponseException(SzamlazzhuException::AGENT_RESPONSE_NO_CONTENT);
        }

        if ($this->isXmlResponse()) {
            $this->buildResponseXmlData();
        } else {
            $this->buildResponseTextData();
        }

        $this->buildResponseObjData();

        if ($this->config['save_response_xml'] ?? false) {
            $this->saveResponseXml();
        }

        $this->checkFields();

        if ($this->hasInvoiceNotificationSendError()) {
            $this->log(SzamlazzhuException::INVOICE_NOTIFICATION_SEND_FAILED);
        }

        if ($this->isFailed()) {
            $agentErrorCode = $this->responseObj?->getErrorCode();

            throw new ResponseException(
                SzamlazzhuException::AGENT_ERROR.": [{$agentErrorCode}], {$this->errorMsg}",
                is_numeric($agentErrorCode) ? (int) $agentErrorCode : 0,
            );
        }

        if ($this->isSuccess() && ! $this->isTaxPayerResponse()) {
            $this->processSuccessResponse();
        }

        return $this;
    }

    private function processSuccessResponse(): void
    {
        $responseObj = $this->responseObj;

        if ($responseObj === null) {
            return;
        }

        $this->documentNumber = $responseObj->getDocumentNumber();
        $downloadPdf = $this->config['download_pdf'] ?? true;

        if (! $downloadPdf) {
            $this->content = $this->rawBody();

            return;
        }

        if (! method_exists($responseObj, 'getPdfFile')) {
            return;
        }

        $pdfData = $responseObj->getPdfFile();

        if (empty($pdfData)) {
            return;
        }

        $this->pdfFile = $pdfData;

        if ($this->config['save_pdf'] ?? false) {
            $this->savePdf();
        }
    }

    private function savePdf(): void
    {
        if ($this->pdfFile === null || $this->documentNumber === null) {
            return;
        }

        $pdfPath = $this->config['storage']['pdf_path'] ?? 'szamlazzhu/pdf';
        $fileName = $pdfPath.'/'.$this->documentNumber.'.pdf';

        if ($this->storeFile($fileName, $this->pdfFile, SzamlazzhuException::PDF_FILE_SAVE_FAILED)) {
            $this->log(SzamlazzhuException::PDF_FILE_SAVE_SUCCESS.": {$fileName}");
        }
    }

    private function saveResponseXml(): void
    {
        if ($this->xmlData === null) {
            return;
        }

        $xmlPath = $this->config['storage']['xml_path'] ?? 'szamlazzhu/xml';

        $name = $this->schemaType->value;
        $postfix = $this->isFailed() ? 'error-' : '';

        $typeSuffix = match ($this->responseType) {
            ResponseType::Xml, ResponseType::TaxPayerXml => '-xml',
            ResponseType::Text => '-text',
        };

        $fileName = $xmlPath.'/response-'.$postfix.$name.$typeSuffix.'-'.date('Y-m-d_H-i-s').'.xml';

        $contents = $this->isTaxPayerResponse() ? $this->rawBody() : $this->xmlData->asXML();

        if ($contents === false) {
            $this->log(SzamlazzhuException::XML_FILE_SAVE_FAILED.": {$fileName}", 'warning');

            return;
        }

        $this->storeFile($fileName, $contents, SzamlazzhuException::XML_FILE_SAVE_FAILED);
    }

    /**
     * The document exists at szamlazz.hu by now: failing here would lose its number.
     */
    private function storeFile(string $path, string $contents, string $failureMessage): bool
    {
        try {
            if (Storage::disk($this->config['storage']['disk'] ?? 'local')->put($path, $contents)) {
                return true;
            }

            $this->warn("{$failureMessage}: {$path}");
        } catch (Throwable $exception) {
            $this->warn("{$failureMessage}: {$path} - {$exception->getMessage()}");
        }

        return false;
    }

    /**
     * The answer of another server, such as the error page of a proxy, is not a success.
     */
    private function checkFields(): void
    {
        $isFromAgent = match (true) {
            $this->isInvoiceResponse() => $this->hasAgentHeader() || $this->isAgentDocument(),
            $this->isProformaResponse() => $this->responseObj?->isSuccess() || $this->responseObj?->isError(),
            default => true,
        };

        if (! $isFromAgent) {
            throw new ResponseException(SzamlazzhuException::NO_SZLAHU_KEY_IN_HEADER);
        }
    }

    private function hasAgentHeader(): bool
    {
        $keys = implode(',', array_keys($this->rawHeaders()));

        return preg_match('/(szlahu_)/', $keys) === 1;
    }

    private function isAgentDocument(): bool
    {
        if ($this->responseType !== ResponseType::Xml || $this->xmlData === null) {
            return false;
        }

        return isset($this->xmlData->sikeres) || $this->xmlData->getName() === 'szamla';
    }

    private function buildResponseTextData(): void
    {
        $xmlData = new SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><response></response>');
        $headers = $xmlData->addChild('headers');

        foreach ($this->rawHeaders() as $key => $value) {
            $headers->addChild($key, htmlspecialchars((string) $value));
        }

        if ($this->isReceiptResponse()) {
            $content = base64_encode($this->rawBody());
        } else {
            $downloadPdf = $this->config['download_pdf'] ?? true;
            $content = $downloadPdf ? base64_encode($this->rawBody()) : htmlspecialchars($this->rawBody());
        }

        $xmlData->addChild('body', $content);
        $this->xmlData = $xmlData;
    }

    private function buildResponseXmlData(): void
    {
        if ($this->isTaxPayerResponse()) {
            $xmlData = $this->parseXml($this->rawBody(), extended: true);
            $this->xmlData = $this->removeNamespaces($xmlData);

            return;
        }

        $xmlData = $this->parseXml($this->rawBody());
        $headers = $xmlData->addChild('headers');

        foreach ($this->rawHeaders() as $key => $value) {
            $headers->addChild($key, htmlspecialchars((string) $value));
        }

        $this->xmlData = $xmlData;
    }

    private function parseXml(string $xml, bool $extended = false): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);

        try {
            return $extended
                ? new SimpleXmlExtended($xml, LIBXML_NOCDATA)
                : new SimpleXMLElement($xml, LIBXML_NOCDATA);
        } catch (Exception $exception) {
            throw new ResponseException(
                SzamlazzhuException::RESPONSE_XML_PARSE_FAILED.": {$exception->getMessage()}",
                0,
                $exception,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function buildResponseObjData(): void
    {
        $data = $this->getDataArray();
        $result = $data['result'] ?? [];

        if ($this->isInvoiceResponse()) {
            $this->responseObj = InvoiceResponse::parseData($result, $this->responseType);
        } elseif ($this->isProformaResponse()) {
            $this->responseObj = ProformaDeletionResponse::parseData($result);
        } elseif ($this->isReceiptResponse()) {
            $this->responseObj = ReceiptResponse::parseData($result, $this->responseType);
        } elseif ($this->isTaxPayerResponse()) {
            $this->responseObj = TaxPayerResponse::parseData($result);
        }

        if ($this->responseObj === null) {
            return;
        }

        if ($this->responseObj->isError() || $this->hasInvoiceNotificationSendError()) {
            $this->errorCode = $this->responseObj->getErrorCode() !== null
                ? (int) $this->responseObj->getErrorCode()
                : null;
            $this->errorMsg = $this->responseObj->getErrorMessage();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getDataArray(): array
    {
        $result = [];

        if (! $this->isTaxPayerResponse()) {
            $result['documentNumber'] = $this->documentNumber;
        }

        if ($this->xmlData !== null) {
            try {
                $result['result'] = json_decode(json_encode($this->xmlData, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new ResponseException(SzamlazzhuException::INVALID_JSON.": {$exception->getMessage()}", 0, $exception);
            }
        } else {
            $result['result'] = $this->content;
        }

        return $result;
    }

    // TODO(v2.x): replace the regex-based namespace stripping with a DOM localName rewrite.
    private function removeNamespaces(SimpleXMLElement $xml): SimpleXMLElement
    {
        $xmlString = $xml->asXML();

        $cleanedXml = $xmlString === false ? null : preg_replace(
            ['/xmlns[^=]*="[^"]*"/i', '/<(\/?)([a-zA-Z0-9]+):/'],
            ['', '<$1'],
            $xmlString,
        );

        if ($cleanedXml === null) {
            throw new ResponseException(SzamlazzhuException::RESPONSE_XML_PARSE_FAILED);
        }

        return $this->parseXml($cleanedXml, extended: true);
    }

    public function toPdf(): ?string
    {
        return $this->pdfFile;
    }

    public function toXml(): ?string
    {
        if ($this->xmlData === null) {
            return null;
        }

        return $this->xmlData->asXML() ?: null;
    }

    public function toJson(): ?string
    {
        $data = $this->getDataArray();
        $json = json_encode($data);

        if ($json === false) {
            return null;
        }

        return $json;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function toArray(): ?array
    {
        return $this->getDataArray();
    }

    public function isSuccess(): bool
    {
        return ! $this->isFailed();
    }

    public function isFailed(): bool
    {
        if ($this->responseObj === null) {
            return true;
        }

        return $this->responseObj->isError();
    }

    public function getDocumentNumber(): ?string
    {
        return $this->documentNumber;
    }

    public function getResponseObj(): ?ResponseContract
    {
        return $this->responseObj;
    }

    public function getErrorMsg(): ?string
    {
        return $this->errorMsg;
    }

    public function getErrorCode(): ?int
    {
        return $this->errorCode;
    }

    public function getPdfFile(): ?string
    {
        return $this->pdfFile;
    }

    public function hasInvoiceNotificationSendError(): bool
    {
        if (! $this->isInvoiceResponse() || $this->responseObj === null) {
            return false;
        }

        if ($this->responseObj instanceof InvoiceResponse) {
            return $this->responseObj->hasInvoiceNotificationSendError();
        }

        return false;
    }

    public function getTaxPayerData(): ?string
    {
        if (! $this->isTaxPayerResponse()) {
            return null;
        }

        return $this->rawBody();
    }

    private function isInvoiceResponse(): bool
    {
        return $this->schemaType === SchemaType::Invoice;
    }

    private function isProformaResponse(): bool
    {
        return $this->schemaType === SchemaType::Proforma;
    }

    private function isReceiptResponse(): bool
    {
        return $this->schemaType === SchemaType::Receipt;
    }

    private function isTaxPayerResponse(): bool
    {
        return $this->schemaType === SchemaType::TaxPayer;
    }

    private function isXmlResponse(): bool
    {
        if ($this->isTaxPayerResponse() && $this->responseType === ResponseType::TaxPayerXml) {
            return true;
        }

        if ($this->isInvoiceResponse() && $this->responseType === ResponseType::Xml) {
            return true;
        }

        if ($this->isReceiptResponse() && $this->responseType === ResponseType::Xml) {
            return true;
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function rawHeaders(): array
    {
        return $this->rawResponse['headers'] ?? [];
    }

    private function rawBody(): string
    {
        return $this->rawResponse['body'] ?? '';
    }

    protected function logChannel(): ?string
    {
        return $this->config['log_channel'] ?? null;
    }
}
