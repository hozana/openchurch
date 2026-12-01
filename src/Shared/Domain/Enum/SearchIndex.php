<?php

declare(strict_types=1);

namespace App\Shared\Domain\Enum;

enum SearchIndex: string
{
    case PARISH = 'parish';

    case DIOCESE = 'diocese';

    /** Located places, one document per parish they belong to: a search can then keep the nearest place of each parish */
    case PLACE = 'places';

    public function getName(): string
    {
        return 'enum_search_index';
    }
}
