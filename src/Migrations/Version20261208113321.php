<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Kernel;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Adds the accounts: the app_user table with the default account "admin" (ROLE_ADMIN, password "change-me-now", to be
 * changed at the first login) and attempt.user_id, which gives every existing attempt to admin.
 */
final class Version20261208113321 extends AbstractMigration
{
    public const string DEFAULT_USERNAME = 'admin';

    /** The first password of the default account; the app asks for a new one at the first login. */
    public const string DEFAULT_PASSWORD = 'change-me-now';

    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** The JSON of the default account's roles: it saves the shared fixes (App\Entity\User::ROLE_ADMIN). */
    private const string ADMIN_ROLES = '["ROLE_ADMIN"]';

    private const int MUST_CHANGE_PASSWORD = 1;

    /** The attempt columns of the first schema, in their order. */
    private const string ATTEMPT_COLUMNS = 'id, mode, source, scope, category_keys, length, question_ids, seed, status, started_at, deadline_at, finished_at, scored_count, correct_count';

    private const string ITEM_COLUMNS = 'id, position, answer_order, selected_keys, flagged, answered_at, is_correct, was_scored, correct_keys_at_grading, attempt_id, question_id';

    private const string ATTEMPT_TABLE_SQL = 'CREATE TABLE attempt (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, mode VARCHAR(20) NOT NULL, source VARCHAR(20) NOT NULL, scope VARCHAR(20) DEFAULT NULL, category_keys CLOB NOT NULL, length INTEGER NOT NULL, question_ids CLOB NOT NULL, seed INTEGER NOT NULL, status VARCHAR(20) NOT NULL, started_at DATETIME NOT NULL, deadline_at DATETIME DEFAULT NULL, finished_at DATETIME DEFAULT NULL, scored_count INTEGER NOT NULL, correct_count INTEGER NOT NULL';

    /**
     * Describes the migration in the migrations status list.
     *
     * @return string
     */
    #[Override]
    public function getDescription(): string
    {
        return 'Add app_user with the default account "admin" (ROLE_ADMIN), and attempt.user_id (existing attempts go to admin)';
    }

    /**
     * Creates app_user and the default account, then rebuilds attempt with user_id (SQLite cannot add a NOT NULL
     * foreign key column). Dropping attempt cascades to attempt_item and drops its id counter, so both are copied back.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function up(Schema $schema): void
    {
        $utc = new DateTimeZone(Kernel::TIME_ZONE);
        $now = new DateTimeImmutable('now', $utc);
        $createdAt = $now->format(self::DATETIME_FORMAT);
        $hash = password_hash(self::DEFAULT_PASSWORD, PASSWORD_BCRYPT);
        $attemptColumns = self::ATTEMPT_COLUMNS;
        $itemColumns = self::ITEM_COLUMNS;
        $this->addSql('CREATE TABLE app_user (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, username VARCHAR(32) NOT NULL, password VARCHAR(255) NOT NULL, roles CLOB NOT NULL, must_change_password BOOLEAN NOT NULL, created_at DATETIME NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX uniq_app_user_username ON app_user (username)');
        $this->addSql(
            'INSERT INTO app_user (username, password, roles, must_change_password, created_at) VALUES (?, ?, ?, ?, ?)',
            [self::DEFAULT_USERNAME, $hash, self::ADMIN_ROLES, self::MUST_CHANGE_PASSWORD, $createdAt],
        );
        $this->copyOut();
        $this->addSql(self::ATTEMPT_TABLE_SQL . ', user_id INTEGER NOT NULL, CONSTRAINT FK_18EC0266A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql(
            "INSERT INTO attempt ({$attemptColumns}, user_id) SELECT {$attemptColumns}, (SELECT id FROM app_user WHERE username = ?) FROM __temp__attempt",
            [self::DEFAULT_USERNAME],
        );
        $this->addSql("INSERT INTO attempt_item ({$itemColumns}) SELECT {$itemColumns} FROM __temp__attempt_item");
        $this->restoreSequence();
        $this->dropCopies();
        $this->addSql('CREATE INDEX idx_attempt_finished_at ON attempt (finished_at)');
        $this->addSql('CREATE INDEX idx_attempt_status ON attempt (status)');
        $this->addSql('CREATE INDEX idx_attempt_user ON attempt (user_id)');
    }

    /**
     * Rebuilds attempt without user_id (every attempt and item stays, without its owner), then drops app_user.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function down(Schema $schema): void
    {
        $attemptColumns = self::ATTEMPT_COLUMNS;
        $itemColumns = self::ITEM_COLUMNS;
        $this->copyOut();
        $this->addSql(self::ATTEMPT_TABLE_SQL . ')');
        $this->addSql("INSERT INTO attempt ({$attemptColumns}) SELECT {$attemptColumns} FROM __temp__attempt");
        $this->addSql("INSERT INTO attempt_item ({$itemColumns}) SELECT {$itemColumns} FROM __temp__attempt_item");
        $this->restoreSequence();
        $this->dropCopies();
        $this->addSql('CREATE INDEX idx_attempt_status ON attempt (status)');
        $this->addSql('CREATE INDEX idx_attempt_finished_at ON attempt (finished_at)');
        $this->addSql('DROP TABLE app_user');
    }

    /**
     * Copies attempt, attempt_item and the attempt id counter into temporary tables, then drops attempt (its items
     * and its counter go with it).
     *
     * @return void
     */
    private function copyOut(): void
    {
        $attemptColumns = self::ATTEMPT_COLUMNS;
        $itemColumns = self::ITEM_COLUMNS;
        $this->addSql("CREATE TEMPORARY TABLE __temp__attempt_sequence AS SELECT seq FROM sqlite_sequence WHERE name = 'attempt'");
        $this->addSql("CREATE TEMPORARY TABLE __temp__attempt AS SELECT {$attemptColumns} FROM attempt");
        $this->addSql("CREATE TEMPORARY TABLE __temp__attempt_item AS SELECT {$itemColumns} FROM attempt_item");
        $this->addSql('DROP TABLE attempt');
    }

    /**
     * Gives the rebuilt attempt table the old id counter, so that the id of a deleted attempt is never used again.
     *
     * @return void
     */
    private function restoreSequence(): void
    {
        $this->addSql("DELETE FROM sqlite_sequence WHERE name = 'attempt'");
        $this->addSql("INSERT INTO sqlite_sequence (name, seq) SELECT 'attempt', seq FROM __temp__attempt_sequence");
    }

    /**
     * Drops the temporary copies.
     *
     * @return void
     */
    private function dropCopies(): void
    {
        $this->addSql('DROP TABLE __temp__attempt_item');
        $this->addSql('DROP TABLE __temp__attempt');
        $this->addSql('DROP TABLE __temp__attempt_sequence');
    }
}
