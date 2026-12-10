<?php

declare(strict_types=1);

namespace App\Tests\Js;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs assets/js/quiz-wizard.js under Node with a fake setup page; skipped when no node binary is on the PATH. */
final class QuizWizardScriptTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../../assets/js/quiz-wizard.js';

    private const string HARNESS = __DIR__ . '/quiz-wizard-harness.js';

    private const string LENGTH_ERROR = 'Choose one of the offered lengths.';

    private const string ALL_DOMAINS = 'All, by the exam weights';

    private const string AGENTIC = 'Agentic Architecture & Orchestration';

    private const string TOOLS = 'Tool Design & MCP Integration';

    private const array FRESH_SUMMARY = ['mode' => 'training', 'topics' => self::ALL_DOMAINS, 'length' => '10 (the default)', 'doubted' => 'Asked'];

    protected function setUp(): void
    {
        exec('command -v node', $output, $exitCode);

        if (0 !== $exitCode) {
            self::markTestSkipped('No node binary on the PATH.');
        }
    }

    public function testAFreshPageOpensTheFirstOfThreeStepsAsAWizard(): void
    {
        $state = $this->runScript('fresh', '');

        self::assertTrue($state['wizard']);
        self::assertTrue($state['noValidate']);
        self::assertSame(1, $state['step']);
        self::assertSame(1, $state['current']);
        self::assertSame(['', '', ''], $state['states']);
        self::assertSame(['next'], $state['buttons']);
        self::assertNull($state['focused']);
        self::assertSame(0, $state['links']);
        self::assertSame(self::FRESH_SUMMARY, $state['summary']);
        self::assertSame('10', $state['length']);
    }

    public function testAPageWithoutTheWizardFormStaysAsItIs(): void
    {
        $state = $this->runScript('none', '');

        self::assertFalse($state['wizard']);
        self::assertSame(0, $state['step']);
    }

    public function testTheLastSetupOpensAtTheSummaryWithEveryStepDone(): void
    {
        $state = $this->runScript('last', '');

        self::assertSame(3, $state['step']);
        self::assertSame(['back', 'start'], $state['buttons']);
        self::assertSame(['(done)', '(done)', ''], $state['states']);
        self::assertSame(2, $state['links']);
        self::assertNull($state['focused']);
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('navigation')]
    public function testNavigationMovesTheStepTheIndicatorAndTheFocus(string $steps, array $expected): void
    {
        $state = $this->runScript('fresh', $steps);
        $actual = array_intersect_key($state, $expected);
        ksort($actual);
        ksort($expected);

        self::assertSame($expected, $actual);
        self::assertSame([], $state['errors']);
        self::assertSame(0, $state['submitted']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function navigation(): iterable
    {
        yield 'next opens the domains and focuses their title' => ['next', ['step' => 2, 'current' => 2, 'done' => 1, 'states' => ['(done)', '', ''], 'links' => 1, 'focused' => 'heading-2', 'buttons' => ['back', 'next']]];
        yield 'the domains need no choice: the last step shows Back and Start' => ['next,next', ['step' => 3, 'current' => 3, 'done' => 2, 'states' => ['(done)', '(done)', ''], 'links' => 2, 'focused' => 'heading-3', 'buttons' => ['back', 'start']]];
        yield 'next on the last step stays' => ['next,next,next', ['step' => 3, 'current' => 3, 'done' => 2, 'buttons' => ['back', 'start']]];
        yield 'back returns and focuses the title' => ['next,next,back', ['step' => 2, 'current' => 2, 'done' => 1, 'focused' => 'heading-2', 'buttons' => ['back', 'next']]];
        yield 'back on the first step stays' => ['back', ['step' => 1, 'focused' => null]];
        yield 'a summary Change link opens its step in return mode' => ['next,next,goto-1', ['step' => 1, 'current' => 1, 'focused' => 'heading-1', 'buttons' => ['next'], 'nextLabel' => 'Back to summary']];
        yield 'Next in return mode goes back to the summary' => ['next,next,goto-1,check-mode-exam,next', ['step' => 3, 'focused' => 'heading-3', 'nextLabel' => 'Next']];
        yield 'Next in return mode on the domains goes back to the summary' => ['next,next,goto-2,next', ['step' => 3, 'focused' => 'heading-3', 'nextLabel' => 'Next']];
        yield 'Back ends the return mode' => ['next,next,goto-2,back', ['step' => 1, 'nextLabel' => 'Next']];
        yield 'a done indicator item opens its step' => ['next,next,indicator-1', ['step' => 1, 'focused' => 'heading-1', 'nextLabel' => 'Next']];
        yield 'an indicator item of a step not done yet does nothing' => ['indicator-3', ['step' => 1, 'focused' => null]];
        yield 'Enter in a field goes to the next step' => ['enter-mode', ['step' => 2, 'focused' => 'heading-2']];
        yield 'Enter in a domain box goes to the last step' => ['next,enter-topics[]', ['step' => 3, 'focused' => 'heading-3']];
    }

    public function testTickedDomainsShowInTheSummaryInPageOrderAndNoneMeansTheExamWeights(): void
    {
        $none = $this->runScript('fresh', '');
        $two = $this->runScript('fresh', 'check-topics[]-tool_design_mcp,check-topics[]-agentic_architecture');
        $cleared = $this->runScript('fresh', 'check-topics[]-tool_design_mcp,uncheck-topics[]-tool_design_mcp');

        self::assertSame('(optional, all)', $none['topicCount']);
        self::assertSame(self::ALL_DOMAINS, $this->summary($none)['topics']);
        self::assertSame('(2 ticked)', $two['topicCount']);
        self::assertSame(self::AGENTIC . ', ' . self::TOOLS, $this->summary($two)['topics']);
        self::assertSame('(optional, all)', $cleared['topicCount']);
        self::assertSame(self::ALL_DOMAINS, $this->summary($cleared)['topics']);
    }

    public function testATickedDomainLeavesTheDefaultLengthOfTheModeAlone(): void
    {
        $training = $this->runScript('fresh', 'check-topics[]-agentic_architecture');
        $exam = $this->runScript('fresh', 'check-mode-exam,check-topics[]-agentic_architecture');

        self::assertSame('10', $training['length']);
        self::assertSame('60', $exam['length']);
        self::assertSame('60 (the default)', $this->summary($exam)['length']);
    }

    public function testADomainFromALinkOpensTheSummaryWithTheDomainTicked(): void
    {
        $state = $this->runScript('topic', '');

        self::assertSame(3, $state['step']);
        self::assertSame(self::AGENTIC, $this->summary($state)['topics']);
        self::assertSame('(1 ticked)', $state['topicCount']);
        self::assertSame(['(done)', '(done)', ''], $state['states']);
    }

    public function testAServerErrorOfTheDomainsOpensTheirStepAndTakesTheFocus(): void
    {
        $state = $this->runScript('topics-error', '');

        self::assertSame(2, $state['step']);
        self::assertSame(2, $state['current']);
        self::assertSame('topics-error', $state['focused']);
    }

    public function testAChangedDomainClearsTheServerErrorOfTheDomains(): void
    {
        $shown = $this->runScript('topics-error', '');
        $changed = $this->runScript('topics-error', 'check-topics[]-agentic_architecture');
        $otherField = $this->runScript('topics-error', 'back,check-mode-exam');

        self::assertSame(['topics-error'], $shown['serverErrors']);
        self::assertSame([], $changed['serverErrors']);
        self::assertSame(['topics-error'], $otherField['serverErrors']);
    }

    public function testTheChangeLinksOfTheSummaryOpenTheModeAndTheDomainsInReturnMode(): void
    {
        $topics = $this->runScript('last', 'change-topics');
        $mode = $this->runScript('last', 'change-mode');

        self::assertSame([2, 'heading-2', 'Back to summary'], [$topics['step'], $topics['focused'], $topics['nextLabel']]);
        self::assertSame([1, 'heading-1', 'Back to summary'], [$mode['step'], $mode['focused'], $mode['nextLabel']]);
    }

    public function testTheDomainsLinkOfTheHintOpensTheDomainsInReturnMode(): void
    {
        $state = $this->runScript('last', 'hint');
        $back = $this->runScript('last', 'hint,check-topics[]-tool_design_mcp,next');

        self::assertSame(2, $state['step']);
        self::assertSame('Back to summary', $state['nextLabel']);
        self::assertSame(3, $back['step']);
        self::assertSame(self::TOOLS, $this->summary($back)['topics']);
    }

    public function testChoicesStayOnBackAndShowInTheSummary(): void
    {
        $state = $this->runScript('fresh', 'check-mode-exam,next,check-topics[]-tool_design_mcp,next,back,back,next,next,check-length-20');

        self::assertSame(3, $state['step']);
        self::assertSame(['mode' => 'exam', 'topics' => self::TOOLS, 'length' => '20', 'doubted' => 'Skipped'], $state['summary']);
    }

    public function testTheDefaultLengthFollowsTheMode(): void
    {
        $training = $this->runScript('fresh', '');
        $exam = $this->runScript('fresh', 'check-mode-exam');

        self::assertSame('10', $training['length']);
        self::assertSame('10 (the default)', $this->summary($training)['length']);
        self::assertSame('60', $exam['length']);
        self::assertSame('60 (the default)', $this->summary($exam)['length']);
    }

    public function testTheDefaultLengthGoesBackWhenTheSetupDoes(): void
    {
        $state = $this->runScript('fresh', 'check-mode-exam,check-mode-training');

        self::assertSame('10', $state['length']);
    }

    public function testAPickedLengthStaysWhateverTheSetup(): void
    {
        $state = $this->runScript('fresh', 'next,next,check-length-20,goto-1,check-mode-exam,next,goto-2,check-topics[]-agentic_architecture,next');

        self::assertSame(3, $state['step']);
        self::assertSame('20', $state['length']);
        self::assertSame('20', $this->summary($state)['length']);
    }

    public function testAPickedDefaultStaysPickedWhenTheSetupChanges(): void
    {
        $state = $this->runScript('fresh', 'check-length-10,check-mode-exam');

        self::assertSame('10', $state['length']);
        self::assertSame('10', $this->summary($state)['length']);
    }

    public function testTheLastSetupLengthFollowsTheDefault(): void
    {
        $state = $this->runScript('last', 'goto-1,check-mode-exam,next');

        self::assertSame('60', $state['length']);
        self::assertSame('60 (the default)', $this->summary($state)['length']);
    }

    public function testALengthRenderedAsPickedStaysWhenTheSetupChanges(): void
    {
        $state = $this->runScript('picked', 'goto-1,check-mode-exam,next');

        self::assertSame('20', $state['length']);
        self::assertSame('20', $this->summary($state)['length']);
    }

    public function testTheSkipDoubtedBoxFollowsTheModeUntilTheUserChangesIt(): void
    {
        $fresh = $this->runScript('fresh', '');
        $exam = $this->runScript('fresh', 'check-mode-exam');
        $back = $this->runScript('fresh', 'check-mode-exam,check-mode-training');
        $unticked = $this->runScript('fresh', 'check-mode-exam,uncheck-skip_doubted-1,check-mode-training,check-mode-exam');
        $ticked = $this->runScript('fresh', 'check-skip_doubted-1,check-mode-exam,check-mode-training');

        self::assertFalse($fresh['skipDoubted']);
        self::assertTrue($exam['skipDoubted']);
        self::assertSame('Skipped', $this->summary($exam)['doubted']);
        self::assertFalse($back['skipDoubted']);
        self::assertFalse($unticked['skipDoubted']);
        self::assertSame('Asked', $this->summary($unticked)['doubted']);
        self::assertTrue($ticked['skipDoubted']);
    }

    public function testASkipDoubtedBoxRenderedAgainstTheModesDefaultStaysWhenTheModeChanges(): void
    {
        $state = $this->runScript('skip-picked', 'check-mode-exam,check-mode-training');

        self::assertTrue($state['skipDoubted']);
        self::assertSame('Skipped', $this->summary($state)['doubted']);
    }

    public function testNextRefusesAStepWithNothingChosenAndFocusesItsFirstChoice(): void
    {
        $state = $this->runScript('empty', 'next');

        self::assertSame(1, $state['step']);
        self::assertSame(['Choose training or exam.'], $state['errors']);
        self::assertSame('mode-training', $state['focused']);
        self::assertSame(2, $state['invalid']);
        self::assertSame('Not chosen', $this->summary($state)['mode']);
    }

    public function testAChoiceClearsTheErrorAndNextGoesOn(): void
    {
        $state = $this->runScript('empty', 'next,check-mode-training,next');

        self::assertSame(2, $state['step']);
        self::assertSame([], $state['errors']);
        self::assertSame(0, $state['invalid']);
    }

    public function testEnterBeforeTheLastStepNeverSubmits(): void
    {
        $state = $this->runScript('empty', 'enter-mode');

        self::assertSame(0, $state['submitted']);
        self::assertSame(1, $state['step']);
        self::assertSame(['Choose training or exam.'], $state['errors']);
    }

    public function testASubmitBeforeTheLastStepGoesToTheNextStepInsteadOfPosting(): void
    {
        $state = $this->runScript('fresh', 'next,submit');

        self::assertSame(0, $state['submitted']);
        self::assertSame(3, $state['step']);
    }

    public function testEnterOnTheLastStepSubmits(): void
    {
        $state = $this->runScript('fresh', 'next,next,enter-length');

        self::assertSame(1, $state['submitted']);
    }

    public function testStartSubmitsACompleteSetup(): void
    {
        $state = $this->runScript('fresh', 'next,next,submit');

        self::assertSame(1, $state['submitted']);
        self::assertSame([], $state['errors']);
    }

    public function testStartSubmitsASetupOfTickedDomains(): void
    {
        $state = $this->runScript('fresh', 'check-mode-exam,next,check-topics[]-agentic_architecture,check-topics[]-tool_design_mcp,next,submit');

        self::assertSame(1, $state['submitted']);
        self::assertSame(['mode' => 'exam', 'topics' => self::AGENTIC . ', ' . self::TOOLS, 'length' => '60 (the default)', 'doubted' => 'Skipped'], $state['summary']);
    }

    public function testAServerErrorOpensItsStepAndFocusesTheError(): void
    {
        $state = $this->runScript('server-error', '');

        self::assertSame(1, $state['step']);
        self::assertSame(1, $state['current']);
        self::assertSame('mode-error', $state['focused']);
        self::assertSame(['mode-error', 'setup-error'], $state['serverErrors']);
    }

    public function testAServerErrorOfTheModeGoesWhenTheGroupIsValid(): void
    {
        $state = $this->runScript('server-error', 'check-mode-training');

        self::assertSame(['setup-error'], $state['serverErrors']);
    }

    public function testTheScriptErrorReplacesTheServerErrorOfTheSameGroup(): void
    {
        $state = $this->runScript('server-error', 'next');

        self::assertSame(['Choose training or exam.'], $state['errors']);
        self::assertSame(['setup-error'], $state['serverErrors']);
    }

    public function testStartOpensTheFirstStepWithNothingChosenInsteadOfPosting(): void
    {
        $state = $this->runScript('fresh', 'next,next,uncheck-mode-training,submit');

        self::assertSame(0, $state['submitted']);
        self::assertSame(1, $state['step']);
        self::assertSame('mode-training', $state['focused']);
        self::assertContains('Choose training or exam.', $this->errors($state));
    }

    public function testAPageWithoutAFirstStepOpensStepOne(): void
    {
        $state = $this->runScript('no-first-step', '');

        self::assertNull($state['firstStepAttribute']);
        self::assertSame(1, $state['step']);
        self::assertNull($state['focused']);
    }

    public function testATimedExamErrorTakesTheFocusAfterTheWizardOpens(): void
    {
        $state = $this->runScript('timed-error', '');

        self::assertTrue($state['wizard']);
        self::assertSame(1, $state['step']);
        self::assertSame('timed-error', $state['focused']);
        self::assertSame(['id' => 'timed-error', 'block' => 'center'], $state['scrolled']);
    }

    public function testAPageWithoutATimedExamErrorScrollsNowhere(): void
    {
        $state = $this->runScript('fresh', '');

        self::assertNull($state['scrolled']);
    }

    public function testAServerLengthErrorOpensTheLastStepWithNoPresetChosenAndGoesOnceOneIs(): void
    {
        $opened = $this->runScript('length-error', '');
        $setupChanged = $this->runScript('length-error', 'goto-1,check-mode-exam,next');
        $picked = $this->runScript('length-error', 'check-length-40');

        self::assertSame(3, $opened['step']);
        self::assertSame('length-error', $opened['focused']);
        self::assertSame(5, $opened['invalid']);
        self::assertNull($opened['length']);
        self::assertSame('Not chosen', $this->summary($opened)['length']);
        self::assertNull($setupChanged['length']);
        self::assertSame(['length-error'], $setupChanged['serverErrors']);
        self::assertSame([], $picked['serverErrors']);
        self::assertSame(0, $picked['invalid']);
        self::assertSame('40', $this->summary($picked)['length']);
    }

    public function testStartRefusesNoChosenLengthAndFocusesTheFirstPreset(): void
    {
        $state = $this->runScript('length-error', 'submit');

        self::assertSame(0, $state['submitted']);
        self::assertSame(3, $state['step']);
        self::assertSame([self::LENGTH_ERROR], $state['errors']);
        self::assertSame([], $state['serverErrors']);
        self::assertSame('length-5', $state['focused']);
    }

    public function testStartPostsAPickedPreset(): void
    {
        $state = $this->runScript('fresh', 'next,next,check-length-5,submit');

        self::assertSame(1, $state['submitted']);
        self::assertSame('5', $state['length']);
    }

    public function testTheLongestPresetIsTheRealExamLength(): void
    {
        $state = $this->runScript('fresh', 'next,next,check-length-60,submit');

        self::assertSame(1, $state['submitted']);
        self::assertSame('60', $state['length']);
        self::assertSame('60', $this->summary($state)['length']);
    }

    public function testAnExamOfAnotherLengthAndOtherDomainsNeedsNoChangeOfTheScript(): void
    {
        $exam = $this->runScript('other-exam', 'check-mode-exam');
        $back = $this->runScript('other-exam', 'check-mode-exam,check-mode-training');
        $picked = $this->runScript('other-exam', 'next,check-topics[]-dev_tools_mcp,check-topics[]-agentic_architecture,next,check-length-70,submit');

        self::assertSame('70', $exam['length']);
        self::assertSame('70 (the default)', $this->summary($exam)['length']);
        self::assertSame(self::ALL_DOMAINS, $this->summary($exam)['topics']);
        self::assertSame('10', $back['length']);
        self::assertSame(1, $picked['submitted']);
        self::assertSame('70', $picked['length']);
        self::assertSame('70', $this->summary($picked)['length']);
        self::assertSame(self::AGENTIC . ', Tools and MCP', $this->summary($picked)['topics']);
        self::assertSame('(2 ticked)', $picked['topicCount']);
    }

    /**
     * @return array<string, mixed>
     */
    private function runScript(string $page, string $steps): array
    {
        $arguments = array_map('escapeshellarg', [self::HARNESS, self::SCRIPT, $page, $steps]);
        $joined = implode(' ', $arguments);
        $command = "node {$joined}";
        exec($command, $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));

        $decoded = json_decode(implode('', $output), associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $result = [];

        foreach ($decoded as $key => $value) {
            $result[(string)$key] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, ?string>
     */
    private function summary(array $state): array
    {
        $summary = $state['summary'];
        self::assertIsArray($summary);
        $result = [];

        foreach ($summary as $key => $value) {
            $result[(string)$key] = is_string($value) ? $value : null;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return list<mixed>
     */
    private function errors(array $state): array
    {
        $errors = $state['errors'];
        self::assertIsList($errors);

        return $errors;
    }
}
