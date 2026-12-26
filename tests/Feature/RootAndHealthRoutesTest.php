<?php

namespace Tests\Feature;

use Tests\TestCase;

class RootAndHealthRoutesTest extends TestCase
{
    public function test_the_root_url_answers_404(): void
    {
        $this->get('/')->assertNotFound();
    }

    public function test_the_health_url_answers_200(): void
    {
        $this->get('/up')->assertOk();
    }
}
