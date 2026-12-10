<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\Certification;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Selects a certification for the test user and reads texts from a page; the class also uses QuizBrowserTrait.
 */
trait CertificationPagesTrait
{
    private function logInFor(Certification $certification): void
    {
        $this->select($certification);
        $this->logIn();
    }

    /**
     * Stores the certification on the test user, as the selector in the header does.
     */
    private function select(Certification $certification): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = $this->testUser($entityManager);
        $user->selectCertification($certification);
        $entityManager->flush();
    }

    /**
     * @return list<string>
     */
    private function texts(Crawler $crawler, string $selector): array
    {
        return $crawler->filter($selector)->each(static fn (Crawler $node): string => $node->text());
    }
}
