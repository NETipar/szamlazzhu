<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Monolog\LogRecord;
use NETipar\Szamlazzhu\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * The warnings on a log channel that keeps its records in Monolog's TestHandler.
 *
 * @return array<int, LogRecord>
 */
function warningsOf(string $channel): array
{
    $handler = Log::channel($channel)->getLogger()->getHandlers()[0];

    return array_values(array_filter(
        $handler->getRecords(),
        fn (LogRecord $record) => $record->level === Level::Warning,
    ));
}
