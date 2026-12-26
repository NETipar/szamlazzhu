<?php

declare(strict_types=1);

namespace NETipar\Szamlazzhu\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

trait HasLogging
{
    protected function log(string $message, string $level = 'debug'): void
    {
        $logChannel = $this->logChannel();

        if ($logChannel !== null) {
            Log::channel($logChannel)->{$level}("[Szamlazzhu] {$message}");
        }
    }

    /**
     * Writes to the default log channel of the application when the package has none, because the
     * failure would show nowhere else. A log that cannot be written does not fail the request.
     */
    protected function warn(string $message): void
    {
        try {
            Log::channel($this->logChannel())->warning("[Szamlazzhu] {$message}");
        } catch (Throwable) {
        }
    }

    abstract protected function logChannel(): ?string;
}
