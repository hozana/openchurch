<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Domain\Model\Place;

/**
 * The rules about the parish church that a place may break, checked before and after an admin write.
 */
final readonly class PlaceConsistency
{
    /**
     * @param list<array{Community, Place}> $parishChurchConflicts the parishes this place is the parish church of,
     *                                                             along with their other parish church
     */
    public function __construct(
        public array $parishChurchConflicts,
        public bool $isParishChurchWithoutParish,
    ) {
    }

    /**
     * The conflicts which the place didn't have before: an existing one doesn't hide a new one.
     *
     * @return list<array{Community, Place}>
     */
    public function newParishChurchConflicts(self $before): array
    {
        $existing = array_map(self::key(...), $before->parishChurchConflicts);

        return array_values(array_filter(
            $this->parishChurchConflicts,
            static fn (array $conflict): bool => !in_array(self::key($conflict), $existing, true),
        ));
    }

    /**
     * Entities get reloaded when a write is discarded: the conflicts are told apart by ids.
     *
     * @param array{Community, Place} $conflict
     */
    private static function key(array $conflict): string
    {
        return $conflict[0]->id?->toString().'/'.$conflict[1]->id?->toString();
    }
}
