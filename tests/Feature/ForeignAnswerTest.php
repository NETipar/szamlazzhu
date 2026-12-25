<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use NETipar\Szamlazzhu\Client;
use NETipar\Szamlazzhu\Document\Invoice;
use NETipar\Szamlazzhu\Exceptions\ResponseException;

function answerWith(string $body, int $status = 200, array $headers = []): void
{
    config(['szamlazzhu.save_pdf' => false]);

    Http::fake(['www.szamlazz.hu/*' => Http::response($body, $status, $headers)]);
}

dataset('answers of another server', [
    'the 502 page of a proxy' => ['<html><head><title>502 Bad Gateway</title></head><body><hr>nginx</body></html>', 502],
    'a page with an entity' => ['<html><body>Bad&nbsp;Gateway<br>a & b</body></html>', 502],
    'a well-formed page' => ['<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body><p>Bad Gateway</p></body></html>', 200],
    'a line of text' => ['Bad Gateway', 502],
]);

it('does not take the answer of another server for a deleted proforma', function (string $body, int $status) {
    answerWith($body, $status);

    app(Client::class)->deleteProforma('D-TESZT-1');
})->with('answers of another server')->throws(ResponseException::class, 'Érvénytelen válasz!');

it('does not take the page of another server for an xml answer to an invoice request', function (Closure $request) {
    config(['szamlazzhu.response_type' => 2]);
    answerWith('<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body><p>Bad Gateway</p></body></html>', 502);

    $request(app(Client::class));
})->with([
    'generateInvoice' => [fn (Client $client) => $client->generateInvoice(new Invoice)],
    'getInvoiceData' => [fn (Client $client) => $client->getInvoiceData('E-TESZT-2026-001')],
    'getInvoicePdf' => [fn (Client $client) => $client->getInvoicePdf('E-TESZT-2026-001')],
])->throws(ResponseException::class, 'Érvénytelen válasz!');

it('reads an invoice data answer that only its document tells to be from szamlazz.hu', function () {
    answerWith('<?xml version="1.0" encoding="UTF-8"?>'
        .'<szamla xmlns="http://www.szamlazz.hu/szamla"><alap><szamlaszam>E-TESZT-2026-001</szamlaszam></alap></szamla>');

    $result = app(Client::class)->getInvoiceData('E-TESZT-2026-001');

    expect($result->isSuccess())->toBeTrue()
        ->and($result->toArray()['result']['alap']['szamlaszam'])->toBe('E-TESZT-2026-001');
});

it('takes a deletion for done when only a header tells that szamlazz.hu answered', function () {
    answerWith('OK', 200, ['szlahu_id' => '100001']);

    expect(app(Client::class)->deleteProforma('D-TESZT-1')->isSuccess())->toBeTrue();
});

it('throws when the agent refuses the deletion of a proforma in the headers', function () {
    answerWith('xmlagentresponse=ERROR', 200, [
        'szlahu_error' => 'Hi%C3%A1nyz%C3%B3+adat',
        'szlahu_error_code' => '57',
    ]);

    app(Client::class)->deleteProforma('D-TESZT-1');
})->throws(ResponseException::class, 'Agent hiba: [57], Hiányzó adat');

it('throws when the agent refuses the deletion of a proforma in the body alone', function () {
    answerWith('<?xml version="1.0" encoding="UTF-8"?>'
        .'<xmlszamladbkdelvalasz xmlns="http://www.szamlazz.hu/xmlszamladbkdelvalasz">'
        .'<sikeres>false</sikeres><hibakod>335</hibakod><hibauzenet><![CDATA[A díjbekérő nem létezik.]]></hibauzenet>'
        .'</xmlszamladbkdelvalasz>');

    app(Client::class)->deleteProforma('D-TESZT-1');
})->throws(ResponseException::class, 'Agent hiba: [335], A díjbekérő nem létezik.');

it('reads a refusal whose text has an escaped character', function () {
    answerWith('<xmlszamladbkdelvalasz><sikeres>false</sikeres><hibakod>335</hibakod>'
        .'<hibauzenet>Kovács &amp; Társa Kft.</hibauzenet></xmlszamladbkdelvalasz>');

    app(Client::class)->deleteProforma('D-TESZT-1');
})->throws(ResponseException::class, 'Agent hiba: [335], Kovács & Társa Kft.');
