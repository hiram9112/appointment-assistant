<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;

abstract class TestCase extends BaseTestCase
{
    protected function runScheduleTick(): void
    {
        // Run the due events once without waiting for sub-minute repeats on a frozen clock.
        $previousTime = Carbon::getTestNow();
        $this->freezeTime();

        try {
            $this->artisan('schedule:interrupt')->assertSuccessful();
            $this->artisan('schedule:run')->assertSuccessful();
        } finally {
            Carbon::setTestNow($previousTime);
        }
    }
}
