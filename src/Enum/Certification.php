<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names one certification exam the app trains for, with its exam numbers; the value is the stored code and the name
 * of its roadmap file.
 */
enum Certification: string
{
    case ClaudeArchitect = 'ccar-f';
    case ClaudeDeveloper = 'ccdv-f';

    /** The request field that names one certification. */
    public const string FIELD = 'certification';

    public const string MESSAGE_UNKNOWN = 'Pick a certification from the list.';

    private const string ROADMAP_EXTENSION = 'yml';

    /**
     * Returns the exam code as the exam guide writes it ("CCAR-F").
     *
     * @return string
     */
    public function code(): string
    {
        return strtoupper($this->value);
    }

    /**
     * Returns the full name of the exam.
     *
     * @return string
     */
    public function examName(): string
    {
        return "Claude Certified {$this->label()}";
    }

    /**
     * Returns the short name the pages show.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::ClaudeArchitect => 'Architect - Foundations',
            self::ClaudeDeveloper => 'Developer - Foundations',
        };
    }

    /**
     * Returns the number of questions a timed exam of the app asks.
     *
     * @return int
     */
    public function examLength(): int
    {
        return match ($this) {
            self::ClaudeArchitect => 60,
            self::ClaudeDeveloper => 70,
        };
    }

    /**
     * Returns the minutes the exam allows.
     *
     * @return int
     */
    public function examMinutes(): int
    {
        return match ($this) {
            self::ClaudeArchitect, self::ClaudeDeveloper => 120,
        };
    }

    /**
     * Returns the pass mark of the real exam, on its scaled score.
     *
     * @return int
     */
    public function passScore(): int
    {
        return match ($this) {
            self::ClaudeArchitect, self::ClaudeDeveloper => 720,
        };
    }

    /**
     * Returns the top of the real exam's scaled score.
     *
     * @return int
     */
    public function scoreScale(): int
    {
        return match ($this) {
            self::ClaudeArchitect, self::ClaudeDeveloper => 1000,
        };
    }

    /**
     * Returns the share of right answers the app compares with the pass line: an estimate, because the real exam
     * scales its scores and publishes no percent.
     *
     * @return int
     */
    public function passMarkPercent(): int
    {
        return match ($this) {
            self::ClaudeArchitect, self::ClaudeDeveloper => 72,
        };
    }

    /**
     * Returns the banks that can hold a question of this certification: its public bank, then the private packs.
     *
     * @return list<Bank>
     */
    public function banks(): array
    {
        $publicPack = $this->pack();
        $publicBank = $publicPack->bank();

        return [$publicBank, Bank::Private];
    }

    /**
     * Returns the public pack that holds the questions of this certification.
     *
     * @return Pack
     */
    public function pack(): Pack
    {
        return match ($this) {
            self::ClaudeArchitect => Pack::ClaudeArchitect,
            self::ClaudeDeveloper => Pack::ClaudeDeveloper,
        };
    }

    /**
     * Returns the exam guide's word for one category of a public bank: a task statement or an objective.
     *
     * @return string
     */
    public function categoryNoun(): string
    {
        return match ($this) {
            self::ClaudeArchitect => 'task statement',
            self::ClaudeDeveloper => 'objective',
        };
    }

    /**
     * Returns the name of the roadmap file of this certification.
     *
     * @return string
     */
    public function roadmapFile(): string
    {
        $extension = self::ROADMAP_EXTENSION;

        return "{$this->value}.{$extension}";
    }

    /**
     * Returns the exam domains of this certification, in the order of its exam guide.
     *
     * @return list<ExamTopic>
     */
    public function topics(): array
    {
        return ExamTopic::of($this);
    }
}
