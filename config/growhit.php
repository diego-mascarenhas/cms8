<?php

return [

    /*
    | Team that receives Growhit landing leads as contacts.
    | Same default as idoneo-axis (CMS8_TEAM_ID).
    */
    'lead_team_id' => (int) env('GROWHIT_LEAD_TEAM_ID', 2),

    'lead_notify_email' => env('GROWHIT_LEAD_NOTIFY_EMAIL', env('NOTIFICATION_EMAIL')),

];
