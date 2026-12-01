<?php

namespace Tests;

class CommercialPostgresTestCase extends TestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (! app()->environment('testing') || config('database.default') !== 'pgsql'
            || ! preg_match('/^qaturia_commercial_test_[0-9]+$/', config('database.connections.pgsql.database'))) {
            throw new \RuntimeException('Commercial concurrency tests require a dedicated qaturia_commercial_test_<number> database.');
        }
        if (! self::$migrated) {
            $this->artisan('migrate', ['--force' => true, '--no-interaction' => true])->assertSuccessful();
            self::$migrated = true;
        }
        config(['commercial.analysis_enabled' => true, 'commercial.evidence_enabled' => true]);
    }
}
