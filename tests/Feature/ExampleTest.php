<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_la_portada_lleva_al_ingreso_a_quien_no_inicio_sesion(): void
    {
        $response = $this->get('/');

        $response->assertRedirect(route('login'));
    }
}
