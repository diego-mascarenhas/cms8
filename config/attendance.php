<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Idle auto-pause (milliseconds)
    |--------------------------------------------------------------------------
    |
    | When a jornada is running and the user is inactive for this long, the
    | navbar timer pauses attendance. Activity resumes only if the pause was
    | triggered by idle detection (not a manual pause).
    |
    */
    'idle_ms' => (int) env('ATTENDANCE_IDLE_MS', 300000),

];
