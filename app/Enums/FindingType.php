<?php

namespace App\Enums;

enum FindingType: string
{
    case Bug = 'bug';
    case Security = 'security';
    case Performance = 'performance';
    case Style = 'style';
    case Minor = 'minor';
    case Nitpick = 'nitpick';
    case Outside = 'outside';
    case Duplicate = 'duplicate';
}
