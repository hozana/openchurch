<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit;

use App\Admin\Domain\Model\Commune;
use PHPUnit\Framework\TestCase;

final class CommuneTest extends TestCase
{
    public function testTheLabelTellsTheHomonymsApart(): void
    {
        self::assertSame('Lyon (69001, 69002, 69003…)', new Commune('69123', 'Lyon', ['69001', '69002', '69003', '69004'], 45.758, 4.8351, 519127)->label());
        self::assertSame('Saint-Étienne (42000, 42100, 42230)', new Commune('42218', 'Saint-Étienne', ['42000', '42100', '42230'], 45.4301, 4.379, 174082)->label());
        self::assertSame('Bron (69500)', new Commune('69029', 'Bron', ['69500'], 45.7386, 4.9093, 0)->label());
        self::assertSame('Sans code postal', new Commune('00000', 'Sans code postal', [], 45.0, 4.0, 0)->label());
    }
}
