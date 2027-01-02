<?php

namespace Tests\Feature;

use App\Models\AcademyChapter;
use App\Models\AcademyCourse;
use App\Models\AcademyLesson;
use Tests\TestCase;

class TeamLizamaSeederTest extends TestCase
{
    public function test_academy_models_live_in_the_application(): void
    {
        $this->assertTrue(class_exists(AcademyCourse::class));
        $this->assertTrue(class_exists(AcademyChapter::class));
        $this->assertTrue(class_exists(AcademyLesson::class));
        $this->assertFalse(class_exists(\Idoneo\HumanoAcademy\Models\Course::class));
    }
}
