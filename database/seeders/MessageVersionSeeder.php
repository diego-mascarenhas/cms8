<?php

namespace Database\Seeders;

use App\Models\Message;
use Illuminate\Database\Seeder;

class MessageVersionSeeder extends Seeder
{
    public function run(): void
    {
        $messages = Message::query()
            ->where('type_id', 1)
            ->whereDoesntHave('versions')
            ->with('template')
            ->lazyById();

        foreach ($messages as $message)
        {
            $html = $message->resolveMailHtml();
            if (trim($html) === '')
            {
                continue;
            }

            $message->versions()->create([
                'team_id' => $message->team_id,
                'version' => 1,
                'subject' => $message->name,
                'mail_html' => $html,
                'metadata' => $message->metadata,
            ]);
        }
    }
}
