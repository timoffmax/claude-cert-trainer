<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Controller\QuizController;
use App\Entity\Question;
use App\Entity\User;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Opens a run over questions the caller chose (a drill, a retry or a review) for the three controllers that start one.
 */
final readonly class ChosenRunOpener
{
    /**
     * Takes the quiz runner, the session's attempt holder and the URL generator.
     *
     * @param QuizRunner $quizRunner
     * @param ActiveAttempt $activeAttempt
     * @param UrlGeneratorInterface $urlGenerator
     */
    public function __construct(
        private QuizRunner $quizRunner,
        private ActiveAttempt $activeAttempt,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Starts the user's run over the questions, makes it the session's attempt and redirects to its first question.
     *
     * @param User $user
     * @param QuizSetup $setup
     * @param array<int, Question> $questions keyed by id, not empty
     *
     * @return RedirectResponse
     */
    public function open(User $user, QuizSetup $setup, array $questions): RedirectResponse
    {
        $attempt = $this->quizRunner->startWith($user, $setup, $questions);
        $this->activeAttempt->remember($attempt);
        $parameters = [QuizController::POSITION => QuizController::FIRST_POSITION];
        $url = $this->urlGenerator->generate(QuizController::ROUTE_QUESTION, $parameters);

        return new RedirectResponse($url);
    }
}
