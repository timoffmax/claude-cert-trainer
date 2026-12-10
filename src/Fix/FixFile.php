<?php

declare(strict_types=1);

namespace App\Fix;

/**
 * Names the fields of the fixes JSON file; a fix is keyed by the question's stable key and its answers by text.
 */
final class FixFile
{
    public const string FORMAT = 'claude-cert-trainer-fixes';

    public const int VERSION = 1;

    public const string KEY_FORMAT = 'format';

    public const string KEY_VERSION = 'version';

    public const string KEY_FIXES = 'fixes';

    public const string KEY_STABLE_KEY = 'stable_key';

    /** The question text, for a reader of the file only; the import never reads it. */
    public const string KEY_QUESTION = 'question';

    public const string KEY_STATUS = 'status';

    public const string KEY_CORRECT_ANSWERS = 'correct_answers';

    /** Correct keys kept as keys: the answer text is gone (a stale fix) or several answers share it. */
    public const string KEY_CORRECT_KEYS = 'correct_keys';

    public const string KEY_NOTE = 'note';

    public const string KEY_DOC_URL = 'doc_url';

    public const string KEY_BASED_ON_HASH = 'based_on_hash';

    public const string KEY_UPDATED_AT = 'updated_at';

    public const int TIME_MAX_LENGTH = 40;

    public const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public const int JSON_DEPTH = 16;
}
