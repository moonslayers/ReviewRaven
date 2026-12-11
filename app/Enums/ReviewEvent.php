<?php

namespace App\Enums;

enum ReviewEvent: string
{
    case Comment = 'COMMENT';
    case Approve = 'APPROVE';
    case RequestChanges = 'REQUEST_CHANGES';
}
