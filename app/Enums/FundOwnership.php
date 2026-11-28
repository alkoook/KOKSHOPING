<?php

namespace App\Enums;

enum FundOwnership: string
{
    case Platform = 'platform';
    case ThirdParty = 'third_party';
}
