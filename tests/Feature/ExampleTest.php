<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_public_home_is_institutional_and_uses_only_demo_data(): void
    {
        config(['school.institution' => 'Colegio de Ejemplo']);
        $student = Student::firstOrFail();

        $this->get(route('home', ['vista' => 'notas']))
            ->assertOk()
            ->assertSee('Colegio de Ejemplo')
            ->assertSee('Iniciar sesión')
            ->assertSee('Datos ficticios')
            ->assertSee('Planilla de calificaciones')
            ->assertSee('Una plataforma para todos.')
            ->assertSee('href="'.route('login').'"', false)
            ->assertDontSee('Rutas del portal')
            ->assertDontSee('href="'.route('audit.index').'"', false)
            ->assertDontSee($student->display_name)
            ->assertDontSee($student->document_number);

        $this->get(route('login'))->assertOk();
        $this->get(route('home', ['vista' => ['invalida']]))->assertOk();
    }

    #[DataProvider('activeProfiles')]
    public function test_active_profiles_receive_their_own_access(string $role, string $label, string $destination): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]))->get(route('home'))
            ->assertOk()->assertSee($label)->assertSee('href="'.route($destination).'"', false);
    }

    public static function activeProfiles(): array
    {
        return [
            ['admin', 'Ir al panel', 'dashboard'],
            ['teacher', 'Mi espacio docente', 'dashboard'],
            ['student', 'Mi portal', 'family.index'],
            ['guardian', 'Mi portal familiar', 'family.index'],
        ];
    }

    public function test_inactive_account_has_only_safe_logout_access(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => false]))->get(route('home'))
            ->assertOk()->assertSee('Cerrar sesión')
            ->assertSee('action="'.route('logout').'"', false)
            ->assertDontSee('href="'.route('dashboard').'"', false)
            ->assertDontSee('href="'.route('audit.index').'"', false);
    }

    public function test_teacher_home_excludes_coordination_links(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'teacher']))->get(route('home'))
            ->assertOk()->assertSee('href="'.route('sheets.index').'"', false)
            ->assertDontSee('href="'.route('audit.index').'"', false);
    }
}
