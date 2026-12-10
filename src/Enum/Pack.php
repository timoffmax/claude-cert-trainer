<?php

declare(strict_types=1);

namespace App\Enum;

use App\Bank\BankFolders;

/**
 * Names one imported question pack: its folder and its bank; the import reads them in case order.
 */
enum Pack: string
{
    case ClaudeArchitect = 'claude-architect';
    case ClaudeDeveloper = 'claude-developer';
    case Private = 'private';

    /**
     * Returns the public packs (one per certification), in import order.
     *
     * @return list<self>
     */
    public static function publicPacks(): array
    {
        $result = [];
        $packs = self::cases();

        foreach ($packs as $pack) {
            if (null !== $pack->certification()) {
                $result[] = $pack;
            }
        }

        return $result;
    }

    /**
     * Returns the bank whose questions this pack holds.
     *
     * @return Bank
     */
    public function bank(): Bank
    {
        return match ($this) {
            self::ClaudeArchitect => Bank::ClaudeArchitect,
            self::ClaudeDeveloper => Bank::ClaudeDeveloper,
            self::Private => Bank::Private,
        };
    }

    /**
     * Returns the certification whose questions a public pack holds; null for Private, whose packs take any.
     *
     * @return Certification|null
     */
    public function certification(): ?Certification
    {
        return match ($this) {
            self::ClaudeArchitect => Certification::ClaudeArchitect,
            self::ClaudeDeveloper => Certification::ClaudeDeveloper,
            self::Private => null,
        };
    }

    /**
     * Tells whether the import skips a question whose text an earlier pack holds (only the private packs do).
     *
     * @return bool
     */
    public function skipsEarlierDuplicates(): bool
    {
        return (self::Private === $this);
    }

    /**
     * Returns the pack's folder: banks/<pack> for a public pack, the private folder (one sub-folder per pack) for Private.
     *
     * @param BankFolders $folders
     *
     * @return string
     */
    public function directory(BankFolders $folders): string
    {
        return match ($this) {
            self::Private => $folders->privateDirectory,
            default => "{$folders->publicDirectory}/{$this->value}",
        };
    }
}
