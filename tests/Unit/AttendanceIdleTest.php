<?php

namespace Tests\Unit;

use App\Support\AttendanceIdle;
use Tests\TestCase;

class AttendanceIdleTest extends TestCase
{
    public function test_threshold_has_a_one_minute_floor(): void
    {
        config(['attendance.idle_ms' => 5_000]);

        $this->assertSame(60_000, AttendanceIdle::thresholdMs());
    }

    public function test_auto_pause_only_while_running_and_active(): void
    {
        $this->assertTrue(AttendanceIdle::shouldAutoPause(true, false, 300_000, 300_000));
        $this->assertFalse(AttendanceIdle::shouldAutoPause(true, true, 300_000, 300_000));
        $this->assertFalse(AttendanceIdle::shouldAutoPause(false, false, 300_000, 300_000));
        $this->assertFalse(AttendanceIdle::shouldAutoPause(true, false, 299_999, 300_000));
    }

    public function test_auto_resume_only_after_idle_pause(): void
    {
        $this->assertTrue(AttendanceIdle::shouldAutoResume(true, true, true));
        $this->assertFalse(AttendanceIdle::shouldAutoResume(true, true, false));
        $this->assertFalse(AttendanceIdle::shouldAutoResume(true, false, true));
    }
}
