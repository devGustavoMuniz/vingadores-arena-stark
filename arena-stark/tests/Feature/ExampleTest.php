<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_a_successful_response()
    {
        // a página inicial é a vitrine de eventos
        $this->get(route('home'))->assertRedirect('/events');
        $this->get('/events')->assertOk();
    }
}
