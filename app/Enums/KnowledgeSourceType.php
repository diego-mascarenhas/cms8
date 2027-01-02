<?php

namespace App\Enums;

enum KnowledgeSourceType: string
{
    case Help = 'help';
    case CmsPost = 'cms_post';
    case Project = 'project';
    case ProjectNote = 'project_note';
}
