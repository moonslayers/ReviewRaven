<?php

namespace App\Enums;

enum PullRequestReviewStatus: string
{
    case Pending = 'pending';
    case Reviewed = 'reviewed';
    case Failed = 'failed';
    case Running = 'running';
}
