<?php

declare(strict_types=1);

namespace Tests;

use App\Services\DB;
use App\Services\View;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected bool $useDatabase = false;

    protected function setUp(): void
    {
        parent::setUp();

        shippedSettings([]);

        if ($this->useDatabase) {
            $this->setUpDatabase();
        }
    }

    protected function setUpDatabase(): void
    {
        DB::init();
    }

    protected function tearDown(): void
    {
        if (isset(View::$connection)) {
            View::$connection->disconnect();
        }

        parent::tearDown();
    }
}
