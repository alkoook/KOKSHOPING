<?php

namespace App\Enums;

enum FeedbackType: string
{
    case Suggestion = 'suggestion';
    case Opinion = 'opinion';
    case Complaint = 'complaint';

    public function label(): string
    {
        return trans('enums.FeedbackType.'.$this->value, [], 'ar');
    }
}
