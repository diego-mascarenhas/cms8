<?php

namespace App\Enums;

enum MailerSpamSuggestionArea: string
{
    case Subject = 'subject';
    case Html = 'html';
    case Text = 'text';
}
