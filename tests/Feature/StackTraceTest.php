<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use NETipar\Szamlazzhu\Client;
use NETipar\Szamlazzhu\Document\CorrectiveInvoice;
use NETipar\Szamlazzhu\Document\Invoice;

/*
 * Error trackers collect the arguments of the calls in a stack trace, so the API key must not be among them.
 */

beforeEach(function () {
    $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    config(['szamlazzhu.api_key' => 'SECRET-AGENT-KEY']);
});

afterEach(function () {
    ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs);
});

function holdsApiKey(mixed $argument): bool
{
    if (is_array($argument)) {
        return array_filter($argument, holdsApiKey(...)) !== [];
    }

    return is_string($argument) && str_contains($argument, 'SECRET-AGENT-KEY');
}

/**
 * The calls in the traces of the exception and of its causes that got the API key as an argument.
 *
 * @return array<int, string>
 */
function callsWithApiKey(?Throwable $exception): array
{
    $calls = [];

    while ($exception !== null) {
        foreach ($exception->getTrace() as $frame) {
            if (holdsApiKey($frame['args'] ?? [])) {
                $calls[] = ($frame['class'] ?? '').'::'.$frame['function'];
            }
        }

        $exception = $exception->getPrevious();
    }

    return $calls;
}

it('keeps the api key out of the stack trace of a failed request', function (Closure $request, string $message) {
    $exception = null;

    try {
        $request();
    } catch (Throwable $exception) {
    }

    expect($exception?->getMessage())->toContain($message)
        ->and(array_filter(array_column($exception->getTrace(), 'args')))->not->toBeEmpty()
        ->and(callsWithApiKey($exception))->toBe([]);
})->with([
    'szamlazz.hu cannot be reached' => [
        function () {
            Http::fake(['www.szamlazz.hu/*' => Http::failedConnection()]);

            app(Client::class)->generateInvoice(new Invoice);
        },
        'Sikertelen kapcsolódás',
    ],
    'the document is refused before sending' => [
        function () {
            $invoice = new CorrectiveInvoice;
            $invoice->header->setSimpleItems(true);

            app(Client::class)->generateCorrectiveInvoice($invoice);
        },
        'Egyszerűsített számlaképet',
    ],
    'a text has a character that xml does not allow' => [
        function () {
            $invoice = new Invoice;
            $invoice->header->setComment("Bérleti díj\x01");

            app(Client::class)->generateInvoice($invoice);
        },
        'Az összeállított XML nem érvényes',
    ],
    'the response type is not known' => [
        function () {
            config(['szamlazzhu.response_type' => 9]);
            Http::fake(['www.szamlazz.hu/*' => Http::response('%PDF-1.4 fake')]);

            app(Client::class)->generateInvoice(new Invoice);
        },
        '9 is not a valid backing value',
    ],
    'the session driver is not known' => [
        function () {
            config(['szamlazzhu.session.driver' => 'unknown']);

            app(Client::class);
        },
        'Unsupported session driver: unknown',
    ],
]);
