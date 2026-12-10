<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

/**
 * Holds the SQL of the rows that the migration tests store before a migration and compare after it.
 */
final class StoredRows
{
    public const string QUESTION_SQL = "INSERT INTO question (stable_key, bank, track, category, exam_topic, relevance, text, answers, shuffle_answers, content_hash) VALUES ('simulator:symfony:one', 'simulator', 'symfony', 'Forms', 'forms', 'current', 'Text', '[]', 1, 'hash')";

    public const string ITEM_SQL = "INSERT INTO attempt_item (position, answer_order, selected_keys, flagged, answered_at, is_correct, was_scored, correct_keys_at_grading, attempt_id, question_id) VALUES (1, '[\"a\",\"b\"]', '[\"a\"]', 0, '2026-12-01 10:01:00', 1, 1, '[\"a\"]', 1, 1)";

    public const string ATTEMPTS_SQL = 'SELECT * FROM attempt ORDER BY id';

    public const string ITEMS_SQL = 'SELECT * FROM attempt_item ORDER BY id';
}
