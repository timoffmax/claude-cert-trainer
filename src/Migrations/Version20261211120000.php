<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Adds the answers an attempt item was asked with, and fills them for each stored item whose question still holds
 * exactly its answer keys; the other items keep NULL and the older grading.
 */
final class Version20261211120000 extends AbstractMigration
{
    /** The keys of the item's question now. */
    private const string QUESTION_KEYS = "SELECT json_extract(answer.value, '$.key') FROM question, json_each(question.answers) AS answer WHERE question.id = attempt_item.question_id";

    /** The keys the item was asked with. */
    private const string ITEM_KEYS = 'SELECT asked.value FROM json_each(attempt_item.answer_order) AS asked';

    /** The question's answers of the item's keys, in item order: SQLite feeds them to json_group_array in this order. */
    private const string ORDERED_ANSWERS = "SELECT answer.value AS value FROM json_each(attempt_item.answer_order) AS asked, question, json_each(question.answers) AS answer WHERE question.id = attempt_item.question_id AND json_extract(answer.value, '$.key') = asked.value ORDER BY asked.key";

    /**
     * Describes the migration in the migrations status list.
     *
     * @return string
     */
    #[Override]
    public function getDescription(): string
    {
        return 'Add attempt_item.asked_answers and fill it where the question still holds the item\'s answer keys';
    }

    /**
     * Adds the column, then copies the question's answers in item order into each item with the question's key set.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function up(Schema $schema): void
    {
        $questionKeys = self::QUESTION_KEYS;
        $itemKeys = self::ITEM_KEYS;
        $orderedAnswers = self::ORDERED_ANSWERS;
        $askedAnswers = "SELECT json_group_array(json(ordered.value)) FROM ({$orderedAnswers}) AS ordered";
        $hasNoRemovedKey = "NOT EXISTS (SELECT 1 FROM json_each(attempt_item.answer_order) AS asked WHERE asked.value NOT IN ({$questionKeys}))";
        $hasNoAddedKey = "NOT EXISTS (SELECT 1 FROM question, json_each(question.answers) AS answer WHERE question.id = attempt_item.question_id AND json_extract(answer.value, '$.key') NOT IN ({$itemKeys}))";

        $this->addSql('ALTER TABLE attempt_item ADD COLUMN asked_answers CLOB DEFAULT NULL');
        $this->addSql("UPDATE attempt_item SET asked_answers = ({$askedAnswers}) WHERE {$hasNoRemovedKey} AND {$hasNoAddedKey}");
    }

    /**
     * Drops the column (SQLite 3.35 or later); the older code grades every item with the question's current answers.
     *
     * @param Schema $schema
     *
     * @return void
     */
    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE attempt_item DROP COLUMN asked_answers');
    }
}
