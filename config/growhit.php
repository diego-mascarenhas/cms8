<?php

return [

    /*
    | Team that receives Growhit landing leads as contacts.
    | Same default as idoneo-axis (CMS8_TEAM_ID).
    */
    'lead_team_id' => (int) env('GROWHIT_LEAD_TEAM_ID', 2),
    'game_url' => env('GROWHIT_GAME_URL', 'https://play.growhit.net'),

    'lead_notify_email' => env('GROWHIT_LEAD_NOTIFY_EMAIL', env('NOTIFICATION_EMAIL')),

    /** Bonus AI credits granted to referrer and invitee when a recommendation is accepted. */
    'referral_credits' => (int) env('GROWHIT_REFERRAL_CREDITS', 50),

];
