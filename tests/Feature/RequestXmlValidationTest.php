<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use NETipar\Szamlazzhu\Client;
use NETipar\Szamlazzhu\Document\Invoice;
use NETipar\Szamlazzhu\Exceptions\XmlBuildException;

it('sends a valid request after another parse of the process left libxml errors behind', function () {
    config(['szamlazzhu.save_pdf' => false]);
    Http::fake(['www.szamlazz.hu/*' => Http::response('%PDF-1.4 fake', 200, ['szlahu_szamlaszam' => 'E-TESZT-2026-001'])]);

    // The CSS inliner of the markdown mails leaves such errors in the shared buffer of a queue worker.
    $previousState = libxml_use_internal_errors(true);
    (new DOMDocument)->loadHTML('<html><body><div>Kedves Ügyfelünk!</p></div></body></html>');

    try {
        $result = app(Client::class)->generateInvoice(new Invoice);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previousState);
    }

    expect($result->getDocumentNumber())->toBe('E-TESZT-2026-001');
});

it('refuses a text with a character that xml does not allow before sending', function () {
    Http::fake();

    $invoice = new Invoice;
    $invoice->header->setComment("Bérleti díj\x01");

    expect(fn () => app(Client::class)->generateInvoice($invoice))
        ->toThrow(XmlBuildException::class, 'Az összeállított XML nem érvényes');

    Http::assertNothingSent();
});
