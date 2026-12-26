<?php

namespace Tests\Unit;

use App\Services\ForgeRebootCheck;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class ForgeRebootCheckTest extends TestCase
{
    public function test_inspect_reads_reboot_and_php_package_lines(): void
    {
        Process::fake([
            '*' => Process::result(output: "reboot:1\nphp:8.3:8.3.37-1:8.3.38-1\n"),
        ]);

        $result = (new ForgeRebootCheck)->inspect('192.0.2.8', 22);

        $this->assertTrue($result['reboot_required']);
        $this->assertSame([
            ['version' => '8.3', 'installed' => '8.3.37-1', 'candidate' => '8.3.38-1'],
        ], $result['php_packages']);
        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command)
            && $process->command[0] === 'ssh'
            && in_array('forge@192.0.2.8', $process->command, true));
    }

    public function test_inspect_returns_unknown_when_ssh_fails_or_ip_is_invalid(): void
    {
        Process::fake([
            '*' => Process::result(errorOutput: 'Permission denied', exitCode: 255),
        ]);
        $check = new ForgeRebootCheck;

        $this->assertSame(['reboot_required' => null, 'php_packages' => []], $check->inspect('192.0.2.8'));
        $this->assertSame(['reboot_required' => null, 'php_packages' => []], $check->inspect('not-an-ip'));
        Process::assertRanTimes(fn (PendingProcess $process): bool => true, 1);
    }
}
