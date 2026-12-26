<?php

namespace Tests\Unit;

use App\Services\PhpReleaseCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhpReleaseCatalogTest extends TestCase
{
    public function test_supported_branch_compares_the_installed_patch_with_php_net(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://www.php.net/releases/index.php*' => Http::response(['8.3.38' => ['version' => '8.3.38']]),
        ]);
        Cache::flush();
        $catalog = new PhpReleaseCatalog;

        $this->assertTrue($catalog->updateAvailable([
            'version' => '8.3', 'patch_version' => '8.3.37', 'package_version' => '8.3.37-1', 'status' => 'installed',
        ]));
        $this->assertFalse($catalog->updateAvailable([
            'version' => '8.3', 'patch_version' => '8.3.38', 'package_version' => '8.3.38-1', 'status' => 'installed',
        ]));
        $this->assertSame('8.3.38', $catalog->latestPatch('8.3'));
    }

    public function test_eol_branch_compares_the_package_revision(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://www.php.net/releases/index.php*' => Http::response([]),
        ]);
        $catalog = new PhpReleaseCatalog;

        $this->assertTrue($catalog->updateAvailable([
            'version' => '8.1', 'patch_version' => '8.1.34', 'package_version' => '8.1.34-9', 'status' => 'installed',
        ]));
        $this->assertFalse($catalog->updateAvailable([
            'version' => '8.1', 'patch_version' => '8.1.34', 'package_version' => '8.1.34-20', 'status' => 'installed',
        ]));
        $this->assertTrue($catalog->packageUpdateAvailable('8.4.28-1+deb', '8.4.29-1+deb'));
        $this->assertFalse($catalog->packageUpdateAvailable('1:7.4.33-43+deb', '7.4.33-43'));
        $this->assertFalse($catalog->updateAvailable([
            'version' => '8.4', 'patch_version' => null, 'package_version' => null, 'status' => 'installed',
        ]));
    }
}
