<?php

namespace App\Tests\Support;

/**
 * Runs a test under a given PHP default timezone and restores the previous one afterwards.
 * Production runs in UTC while its users are on Swiss time: dates only go wrong when the two differ,
 * so a test about them has to pin the server's timezone instead of inheriting the machine's.
 */
trait ServerTimezoneTrait
{
    private ?string $timezoneBeforeTest = null;

    protected function setServerTimezone(string $timezone): void
    {
        $this->timezoneBeforeTest ??= date_default_timezone_get();
        date_default_timezone_set($timezone);
    }

    /** @after */
    protected function restoreServerTimezone(): void
    {
        if ($this->timezoneBeforeTest !== null) {
            date_default_timezone_set($this->timezoneBeforeTest);
            $this->timezoneBeforeTest = null;
        }
    }
}
