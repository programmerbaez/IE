<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_public_home_explains_modules_without_opening_protected_routes(): void
    {
        $this->get(route('home', ['vista' => 'notas']))
            ->assertOk()
            ->assertSee('Sistema Académico IE')
            ->assertSee('Iniciar sesión')
            ->assertSee('Rutas del portal')
            ->assertSee('Datos ficticios')
            ->assertDontSee('aria-label="Abrir Auditoría"', false);
    }

    public function test_teacher_home_links_to_authorized_modules(): void
    {
        $this->actingAs(User::factory()->create())->get(route('home'))
            ->assertOk()
            ->assertSee('Ir al panel')
            ->assertSee('aria-label="Abrir Planillas de notas"', false)
            ->assertDontSee('aria-label="Abrir Auditoría"', false);
    }
}
