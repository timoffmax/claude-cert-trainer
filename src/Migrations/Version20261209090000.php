<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Adds attempt.skips_doubted: whether the attempt's pool left out the questions the answer check doubted.
 */
final class Version20261209090000 extends AbstractMigration
{
    /**
     * Describes the migration in the migrations status list.
     *
     * @return string
     */
    #[Override]
    public function getDescription(): string
    {
        return 'Add attempt.skips_doubted (the pool left out the questions the answer check doubted)';
    }

    /**
     * Adds the column; the stored attempts keep NULL (no rule), so the next setup takes the default of their mode.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attempt ADD COLUMN skips_doubted BOOLEAN DEFAULT NULL');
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
        $this->addSql('ALTER TABLE attempt DROP COLUMN skips_doubted');
    }
}
