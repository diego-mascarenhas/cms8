<?php

namespace Tests\Feature;

use App\Models\AcademyChapter;
use App\Models\AcademyCourse;
use App\Models\AcademyLesson;
use App\Models\Language;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcademyPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_academy_pages(): void
    {
        $this->get('/academy/list')->assertRedirect();
        $this->get('/academy/course/1')->assertRedirect();
    }

    public function test_authenticated_user_sees_team_courses_and_hides_other_teams(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Language::query()->create(['code' => 'es', 'name' => 'Español']);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $course = AcademyCourse::factory()->create([
            'team_id' => $team->id,
            'title' => 'Derecho Laboral interno',
            'language' => 'es',
            'status' => 'published',
        ]);
        $chapter = AcademyChapter::factory()->create([
            'course_id' => $course->id,
            'title' => 'Fundamentos',
        ]);
        AcademyLesson::factory()->create([
            'chapter_id' => $chapter->id,
            'title' => 'Bienvenida',
        ]);

        $otherTeam = Team::factory()->create();
        AcademyCourse::factory()->create([
            'team_id' => $otherTeam->id,
            'title' => 'Curso de otro equipo',
            'language' => 'es',
            'status' => 'published',
        ]);

        $this->actingAs($user)
            ->get('/academy/list')
            ->assertOk()
            ->assertSee('Derecho Laboral interno')
            ->assertDontSee('Curso de otro equipo');

        $this->actingAs($user)
            ->get('/academy/course/'.$course->id)
            ->assertOk()
            ->assertSee('Derecho Laboral interno')
            ->assertSee('Bienvenida');
    }
}
