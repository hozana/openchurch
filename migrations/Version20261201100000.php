<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

final class Version20261201100000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Boolean field values, such as the isParishChurch field of places';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE field ADD bool_val TINYINT(1) DEFAULT NULL');
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE field DROP bool_val');
    }
}
