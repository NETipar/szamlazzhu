<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Monolog\Handler\TestHandler;
use NETipar\Szamlazzhu\Client;
use NETipar\Szamlazzhu\Document\Invoice;
use NETipar\Szamlazzhu\Exceptions\ResponseException;

const STORED_PDF = 'szamlazzhu/pdf/E-TESZT-2026-001.pdf';

/** The root of the disk is inside a file, so the disk fails whatever its `throw` setting is. */
function breakStorageDisk(): void
{
    config(['filesystems.disks.local' => ['driver' => 'local', 'root' => __FILE__.'/storage', 'throw' => false]]);
}

/** A directory stands in the place of the PDF, so the disk cannot write the file. */
function blockStoredPdf(bool $throw): void
{
    Storage::fake('local', ['throw' => $throw])->makeDirectory(STORED_PDF);
}

function fakeCreatedInvoice(): void
{
    Http::fake([
        'www.szamlazz.hu/*' => Http::response('%PDF-1.4 fake', 200, [
            'szlahu_szamlaszam' => 'E-TESZT-2026-001',
            'Content-Type' => 'application/pdf',
        ]),
    ]);
}

beforeEach(function () {
    config([
        'szamlazzhu.api_key' => 'test-agent-key',
        'szamlazzhu.session.driver' => 'null',
        'logging.default' => 'app',
        'logging.channels.app' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'logging.channels.invoicing' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ]);
});

it('returns the number and the PDF of a created invoice when the PDF cannot be stored', function (Closure $break) {
    fakeCreatedInvoice();
    $break();

    $result = app(Client::class)->generateInvoice(new Invoice);

    expect($result->getDocumentNumber())->toBe('E-TESZT-2026-001')
        ->and($result->toPdf())->toBe('%PDF-1.4 fake')
        ->and(warningsOf('app'))->toHaveCount(1)
        ->and(warningsOf('app')[0]->message)->toStartWith('[Szamlazzhu] PDF fájl mentése sikertelen: '.STORED_PDF);

    Http::assertSentCount(1);
})->with([
    'a disk that cannot be created' => [fn () => breakStorageDisk()],
    'a disk that throws' => [fn () => blockStoredPdf(throw: true)],
    'a disk that fails silently' => [fn () => blockStoredPdf(throw: false)],
    'a disk that is not configured' => [fn () => config(['szamlazzhu.storage.disk' => 'missing'])],
]);

it('logs no success for a PDF that a silent disk did not store', function () {
    config(['szamlazzhu.log_channel' => 'invoicing']);
    fakeCreatedInvoice();
    blockStoredPdf(throw: false);

    app(Client::class)->generateInvoice(new Invoice);

    $handler = logger()->channel('invoicing')->getLogger()->getHandlers()[0];

    expect($handler->hasDebugThatContains('PDF fájl mentése sikeres'))->toBeFalse()
        ->and(warningsOf('invoicing'))->toHaveCount(1)
        ->and(warningsOf('app'))->toBeEmpty();
});

it('returns the number of a created invoice when the answer cannot be stored', function () {
    config(['szamlazzhu.save_pdf' => false, 'szamlazzhu.save_response_xml' => true]);
    fakeCreatedInvoice();
    breakStorageDisk();

    $result = app(Client::class)->generateInvoice(new Invoice);

    expect($result->getDocumentNumber())->toBe('E-TESZT-2026-001')
        ->and(warningsOf('app'))->toHaveCount(1)
        ->and(warningsOf('app')[0]->message)->toStartWith('[Szamlazzhu] XML fájl mentése sikertelen: szamlazzhu/xml/response-');
});

it('throws the error of szamlazz.hu when the refusal cannot be stored', function () {
    config(['szamlazzhu.save_response_xml' => true]);
    Http::fake([
        'www.szamlazz.hu/*' => Http::response('Sikertelen bejelentkezés', 200, [
            'szlahu_error' => 'Sikertelen bejelentkezés',
            'szlahu_error_code' => '3',
        ]),
    ]);
    breakStorageDisk();

    app(Client::class)->generateInvoice(new Invoice);
})->throws(ResponseException::class, '[3], Sikertelen bejelentkezés');
