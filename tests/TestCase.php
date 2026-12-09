<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Ninguna prueba sale a internet (listas de PLD, Stripe, etc.) ni escribe documentos reales en disco
        Http::preventStrayRequests();
        Storage::fake(config('filesystems.documents'));
        \App\Services\Pld\PldScreening::flushStatic();
    }
}
