<?php

namespace App\Enums;

/** Why an item is on the job sheet: it is part of the client's contract, or someone asked for it. */
enum JobOrderItemSource: string
{
    case Contract = 'contract';
    case ByRequest = 'by_request';
}
