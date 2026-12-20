<?php

namespace App\Enums;

enum FeedbackStatus: string
{
    case New = 'new';
    case UnderReview = 'under_review';
    case Resolved = 'resolved';
    case Archived = 'archived';

    public function label(): string
    {
        return trans('enums.FeedbackStatus.'.$this->value, [], 'ar');
    }
}
