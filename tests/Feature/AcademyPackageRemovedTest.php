<?php

namespace Tests\Feature;

use App\Models\AcademyCourse;
use Tests\TestCase;

class AcademyPackageRemovedTest extends TestCase
{
    public function test_humano_academy_package_is_not_installed(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);

        $this->assertIsArray($composer);
        $this->assertArrayNotHasKey('idoneo/humano-academy', $composer['require'] ?? []);
        $this->assertFalse(class_exists(\Idoneo\HumanoAcademy\HumanoAcademyServiceProvider::class));
        $this->assertTrue(class_exists(AcademyCourse::class));
    }
}
