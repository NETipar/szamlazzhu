<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use NETipar\Szamlazzhu\Client;
use NETipar\Szamlazzhu\Document\Invoice;

/*
 * The Számla Agent reads the request document and the attachments from multipart file parts.
 * Guzzle builds the multipart body, so these tests hold the parts steady across its versions.
 */

function fakeAgentAnswer(string $body = '%PDF-1.4 fake'): void
{
    Http::fake([
        'www.szamlazz.hu/*' => Http::response($body, 200, [
            'szlahu_szamlaszam' => 'E-TESZT-2026-001',
        ]),
    ]);
}

it('sends the request document as a file part named after the request', function () {
    fakeAgentAnswer();

    app(Client::class)->generateInvoice(new Invoice);

    Http::assertSent(function (Request $request) {
        $body = $request->body();

        return $request->isMultipart()
            && str_contains(
                $body,
                'Content-Disposition: form-data; name="action-xmlagentxmlfile"; filename="action-xmlagentxmlfile.xml"',
            )
            && str_contains($body, '<xmlszamla ');
    });
});

it('names the file part after each request type', function () {
    fakeAgentAnswer(
        '<?xml version="1.0" encoding="UTF-8"?>'
        .'<xmlszamlavalasz><alap><szamlaszam>E-TESZT-2026-001</szamlaszam></alap></xmlszamlavalasz>',
    );

    app(Client::class)->getInvoiceData('E-TESZT-2026-001');

    Http::assertSent(function (Request $request) {
        return str_contains(
            $request->body(),
            'Content-Disposition: form-data; name="action-szamla_agent_xml"; filename="action-szamla_agent_xml.xml"',
        );
    });
});

it('sends invoice attachments as numbered file parts', function () {
    fakeAgentAnswer();

    $first = tempnam(sys_get_temp_dir(), 'szamlazzhu');
    $second = tempnam(sys_get_temp_dir(), 'szamlazzhu');

    file_put_contents($first, 'első melléklet');
    file_put_contents($second, 'második melléklet');

    try {
        app(Client::class)->generateInvoice(
            (new Invoice)->addAttachment($first)->addAttachment($second),
        );
    } finally {
        unlink($first);
        unlink($second);
    }

    Http::assertSent(function (Request $request) use ($first, $second) {
        $body = $request->body();

        return str_contains($body, 'name="attachfile1"; filename="'.basename($first).'"')
            && str_contains($body, 'első melléklet')
            && str_contains($body, 'name="attachfile2"; filename="'.basename($second).'"')
            && str_contains($body, 'második melléklet');
    });
});

it('sends the request headers of the agent client', function () {
    fakeAgentAnswer();

    app(Client::class)->generateInvoice(new Invoice);

    Http::assertSent(function (Request $request) {
        return $request->hasHeader('charset', 'UTF-8')
            && $request->hasHeader('PHP', PHP_VERSION)
            && $request->hasHeader('API', '2.0');
    });
});
