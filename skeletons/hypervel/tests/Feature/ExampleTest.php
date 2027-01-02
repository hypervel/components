<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class ExampleTest extends TestCase
{
    public function test_home_page_responds_successfully(): void
    {
        $this->get('/')->assertStatus(200);
    }
}
