<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends LaravelTestCase
{
    protected string $testStorage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStorage = sys_get_temp_dir().'/elephpant-tests-'.bin2hex(random_bytes(8));
        File::makeDirectory($this->testStorage.'/views', 0700, true);
        $this->app->useStoragePath($this->testStorage);
        config(['view.compiled' => $this->testStorage.'/views']);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->testStorage)) {
                File::deleteDirectory($this->testStorage);
            }
        } finally {
            parent::tearDown();
        }
    }
}
