<?php

namespace App\Enums;

enum ReviewCommentStatus: string
{
    case Active = 'active';
    case Resolved = 'resolved';
}
