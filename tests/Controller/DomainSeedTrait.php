<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\Certification;
use App\Enum\ExamTopic;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Seeds questions per exam domain for the tests of the weighted pick. The class also uses QuestionFactoryTrait.
 */
trait DomainSeedTrait
{
    /**
     * Adds that many questions to each named domain, next to the seeded ones.
     *
     * @param array<string, int> $counts
     */
    private function seedDomains(array $counts): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach ($counts as $domain => $count) {
            for ($index = 1; $count >= $index; ++$index) {
                $entityManager->persist($this->makeQuestion("{$domain}-{$index}", examTopic: ExamTopic::from($domain)));
            }
        }

        $entityManager->flush();
    }

    /**
     * Adds that many questions to every exam domain of the certification.
     */
    private function seedEveryDomain(int $count, Certification $certification = Certification::ClaudeArchitect): void
    {
        $domains = array_column(ExamTopic::of($certification), 'value');
        $this->seedDomains(array_fill_keys($domains, $count));
    }
}
