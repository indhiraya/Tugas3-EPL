<?php

namespace Tests\Unit;

use Tests\TestCase;

class AppServiceProviderUrlSchemeTest extends TestCase
{
    public function test_url_scheme_is_not_forced_to_https_outside_production(): void
    {
        $this->assertFalse(app()->isProduction());
        $this->assertSame('http://localhost', url('/'));
    }
}
