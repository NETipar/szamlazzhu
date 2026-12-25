<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use NETipar\Szamlazzhu\Client;
use NETipar\Szamlazzhu\Document\Invoice;

/**
 * Keeps the session in a cache store that fails when it is read, or when it is written. The
 * message of the failure quotes the value, as the one of a failed SQL query does.
 */
function breakSessionStore(bool $reading = false, bool $writing = false): void
{
    $store = new class($reading, $writing) extends ArrayStore
    {
        public function __construct(private bool $failsReading, private bool $failsWriting)
        {
            parent::__construct();
        }

        public function get($key)
        {
            return $this->failsReading ? throw new RuntimeException('The cache is unreachable') : parent::get($key);
        }

        public function put($key, $value, $seconds)
        {
            return $this->failsWriting ? throw new RuntimeException("Cannot store [{$value}]") : parent::put($key, $value, $seconds);
        }
    };

    Cache::extend('broken', fn () => new Repository($store));

    config([
        'cache.stores.broken' => ['driver' => 'broken'],
        'szamlazzhu.session.cache_store' => 'broken',
    ]);
}

function generateInvoiceNumber(): ?string
{
    return app(Client::class)->generateInvoice(new Invoice)->getDocumentNumber();
}

/** @return array<int, LogRecord> */
function warningsOf(string $channel): array
{
    $handler = Log::channel($channel)->getLogger()->getHandlers()[0];

    return array_values(array_filter(
        $handler->getRecords(),
        fn (LogRecord $record) => $record->level === Level::Warning,
    ));
}

beforeEach(function () {
    config([
        'szamlazzhu.api_key' => 'test-agent-key',
        'szamlazzhu.save_pdf' => false,
        'logging.default' => 'app',
        'logging.channels.app' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'logging.channels.invoicing' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ]);

    Http::fake([
        'www.szamlazz.hu/*' => Http::response('%PDF-1.4 fake', 200, [
            'szlahu_szamlaszam' => 'E-TESZT-2026-001',
            'Content-Type' => 'application/pdf',
            'Set-Cookie' => 'JSESSIONID=session-from-api; Path=/; HttpOnly',
        ]),
    ]);
});

it('returns the number of a created invoice when the session cannot be stored', function () {
    breakSessionStore(writing: true);

    expect(generateInvoiceNumber())->toBe('E-TESZT-2026-001');
});

it('sends the invoice without a session when the stored one cannot be read', function () {
    breakSessionStore(reading: true);

    expect(generateInvoiceNumber())->toBe('E-TESZT-2026-001');

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => ! $request->hasHeader('Cookie'));
});

it('logs a warning for a session it cannot read or store, without the session id', function () {
    breakSessionStore(reading: true, writing: true);

    generateInvoiceNumber();

    [$reading, $writing] = warningsOf('app');

    expect($reading->message)->toBe('[Szamlazzhu] The szamlazz.hu session could not be read: The cache is unreachable')
        ->and($writing->message)->toBe('[Szamlazzhu] The szamlazz.hu session could not be stored: Cannot store [***]');
});

it('logs the warning to the log channel of the package when it has one', function () {
    config(['szamlazzhu.log_channel' => 'invoicing']);
    breakSessionStore(writing: true);

    generateInvoiceNumber();

    expect(warningsOf('invoicing'))->toHaveCount(1)
        ->and(warningsOf('app'))->toBeEmpty();
});

it('returns the number of a created invoice when the warning cannot be logged either', function () {
    // The directory of the log is a file, so writing to the log throws.
    config(['logging.channels.app' => ['driver' => 'single', 'path' => __FILE__.'/laravel.log']]);
    breakSessionStore(writing: true);

    expect(generateInvoiceNumber())->toBe('E-TESZT-2026-001');
});
