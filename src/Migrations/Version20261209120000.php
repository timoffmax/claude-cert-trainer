<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Adds attempt.topics: the exam topics the attempt's setup picked.
 */
final class Version20261209120000 extends AbstractMigration
{
    /**
     * Describes the migration in the migrations status list.
     *
     * @return string
     */
    #[Override]
    public function getDescription(): string
    {
        return 'Add attempt.topics (the exam topics the setup picked)';
    }

    /**
     * Adds the column; the stored attempts keep NULL, which reads as every topic.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attempt ADD COLUMN topics CLOB DEFAULT NULL');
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
        $this->addSql('ALTER TABLE attempt DROP COLUMN topics');
    }
}
