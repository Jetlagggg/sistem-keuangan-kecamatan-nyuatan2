<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ProxyTrustTest extends TestCase
{
    use RefreshDatabase;

    public function test_forwarded_header_is_ignored_without_trusted_proxies(): void
    {
        Route::get('/_test/ip', fn () => request()->ip());

        $this->withHeader('X-Forwarded-For', '203.0.113.9')
            ->get('/_test/ip')
            ->assertOk()
            ->assertSee('127.0.0.1');
    }
}
