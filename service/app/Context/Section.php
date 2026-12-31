<?php

namespace App\Context;

enum Section: string
{
    case All = 'all';
    case Structure = 'structure';
    case Semantics = 'semantics';
}
