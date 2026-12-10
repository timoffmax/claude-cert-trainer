<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Adds the nullable explanation of a bank question (the newer banks explain each answer).
 */
final class Version20261207211616 extends AbstractMigration
{
    /**
     * Describes the migration in the migrations status list.
     *
     * @return string
     */
    #[Override]
    public function getDescription(): string
    {
        return 'Add question.explanation';
    }

    /**
     * Adds the column; existing rows keep NULL until the next bank import.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE question ADD COLUMN explanation CLOB DEFAULT NULL');
    }

    /**
     * Drops the column again (SQLite 3.35 or later).
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE question DROP COLUMN explanation');
    }
}
