# User guide

This guide shows how to practise with claude-cert-trainer for two Anthropic exams: "Claude Certified Architect -
Foundations" (CCAR-F) and "Claude Certified Developer - Foundations" (CCDV-F). It is for learners. To create or
manage accounts, see [Accounts](accounts.md).

The app is unofficial and is a study aid. Anthropic did not review the questions, and an answer can be wrong or out
of date. Examine each doubtful answer in the Anthropic documentation.

## The certifications

The app trains for one certification at a time. You select it in the header (see "Select a certification").

| | Architect - Foundations (CCAR-F) | Developer - Foundations (CCDV-F) |
|---|---|---|
| Timed exam in the app | 60 questions | 70 questions |
| Time limit | 120 minutes | 120 minutes |
| Pass mark of the real exam | 720 of 1,000 | 720 of 1,000 |
| Pass line in the app (an estimate) | 72% | 72% |
| Domains | 5 | 8 |

The real CCDV-F exam has 70 questions and scores 60 of them. The app asks 70 questions and scores all of them.

Each domain has a weight: its share of the questions of the real exam. The domains of CCAR-F:

| Domain | Weight |
|---|---|
| Agentic Architecture & Orchestration | 27% |
| Tool Design & MCP Integration | 18% |
| Claude Code Configuration & Workflows | 20% |
| Prompt Engineering & Structured Output | 20% |
| Context Management & Reliability | 15% |

The domains of CCDV-F:

| Domain | Weight |
|---|---|
| Agents and Workflows | 17% |
| Applications and Integration | 20% |
| Claude Code | 8% |
| Eval, Testing, and Debugging | 10% |
| Model Selection and Optimization | 12% |
| Prompt and Context Engineering | 15% |
| Security and Safety | 8% |
| Tools and MCP | 10% |

Each question also has a category. In the CCAR-F bank, the category is a task statement of the exam guide, for
example "1.1 Agentic loops". In the CCDV-F bank, the category is an objective of the exam guide, for example
"1.1 Architecture and runtime selection".

### Select a certification

The header shows the code of the selected certification, for example **CCAR-F**. A new account starts with CCAR-F.

![The open certification menu in the header with both certifications, CCAR-F selected](images/certification-switch.png)

1. Select the code in the header. On a phone, open **Menu**: the certification buttons are below the links.
2. Select a certification.

The app stores the choice in your account. The dashboard, the **New quiz** page, the attempt list, the question
list, the statistics, the review, the weak list, the roadmap and the study page show again for the new
certification. From each
other page, for example an attempt, a question or an open quiz, the app goes to the dashboard. The **New quiz**
page has the same buttons under **Switch the certification**.

After a switch:

- The dashboard, the wizard, the question list, the statistics, the weak list, the review, the attempt list, the
  roadmap and the study page show only the selected certification. Nothing is deleted: switch back to see the other data.
- Each new quiz asks only questions of the selected certification.
- An open quiz stays open and keeps its own certification, time limit and pass line. The dashboard card names its
  certification. A new quiz closes it, as each new quiz does.
- A closed quiz of the other certification still opens by its address. Its page shows its own certification. It
  offers no retry and no practice: switch to its certification first.
- A page that was open in another tab before the switch cannot start a quiz or mark a roadmap step. The app shows
  "The certification changed. Check the page and start again." and changes nothing. Load the page again.

## The pages

The header has these links:

- **Dashboard**: your open quiz, if there is one, your progress, one recommended next step and the buttons to start
  a new quiz. See "The dashboard".
- **Roadmap**: the study path to the exam of the selected certification. See "The roadmap".
- **Study**: each task statement (CCAR-F) or objective (CCDV-F) with your coverage, your accuracy, its documentation
  links and a practice. See "Study by task statement or objective".
- **New quiz**: the quiz wizard.
- **Attempts**: all your quizzes of the selected certification, newest first, also the open and abandoned ones. A closed quiz opens its review
  with the debrief. An open quiz has **Continue**, or **Save result** when its time ended. The **Domains** column shows
  the ticked domains, or "All" for a quiz without a ticked domain. A drill and a review show a dash, because they ask
  their own questions. The column also says "doubted questions skipped" for a quiz that left out the doubted
  questions.
- **Questions**: every question of the selected certification, with filters by bank, domain, relevance, fix and
  answer check, and a text search. The question page has a **Certification** row.
- **Stats**: your statistics.
- **Review**: the questions that are due for a spaced review, and the review run.
- **Weak**: your weak questions and the drill.

On a narrow screen the links are in the **Menu** list. The certification menu is next to the account menu. The
account menu holds **Change password**, **Log out** and the theme buttons.

Every page shows only the selected certification. The sections below say "the exam" for the exam of that
certification.

## The roadmap

The **Roadmap** page is the study path to the exam of the selected certification. It has these stages:

1. **Core courses**: the official courses of Anthropic for every learner.
2. **Role courses**: the official courses for the role of the certification.
3. **Exam prep courses**: the official courses that prepare for the exam.
4. **Exam guide**: the official exam guide.
5. **Practise in this app**: one row per domain.
6. **Register for the exam**: who can take an exam, and the certification page.
7. **Go deeper** (optional): more courses. This stage does not count in the progress line.

![The CCDV-F roadmap with the done marks, the Public and Partner marks and the stage totals](images/roadmap.png)

About the links:

- The courses, the exam guide and the certification pages are material of Anthropic on the sites of Anthropic. The
  app only links to them. Each link opens in a new tab.
- A step with the mark **Partner** needs an account of a Claude Partner Network organisation. The exam needs one
  too. A step with the mark **Public** opens without an account.
- A step shows its duration when its source states one. A stage shows the sum.

To track your progress:

1. Open a step and do it on the site of Anthropic.
2. Select **Mark as done** next to the step. **Done - undo** removes the mark.

The page shows "n of m done" per stage. The line at the top counts the steps of the stages that are not optional,
and the domains that are ready. Each account has its own marks, per certification. The app cannot know if you
finished a course: the mark is your own note.

The stage **Practise in this app** shows each domain with its weight, its readiness and its coverage. **Practise**
starts a training quiz of 10 questions of the domain. **Set up** opens the wizard with the domain ticked. See
"Readiness per domain" and "Practise a domain".

## Study by task statement or objective

The **Study** page lists the task statements of CCAR-F, or the objectives of CCDV-F, by domain in the order of the
exam guide. They are the categories of the question banks. Each row shows:

- the name, for example "2.3 Batch processing";
- the coverage: how many of its questions have at least one scored answer of a closed quiz ("3/10 seen"). As in
  the coverage of the **Stats** page, only the questions that can count are in it: a question with a disputed or a
  stale fix is left out;
- your accuracy: your scored answers of the category, and a bar with the pass line;
- **Practise**: a training quiz of up to 10 questions of the category in that domain, from every bank. The questions
  that you did not answer yet come first. The doubted questions stay in, as in a new training setup.

Open a row to see the documentation pages that its questions cite, the most cited page first, with the number of
questions for each. A link that an admin fix sets replaces the link of the bank, as on the feedback page. Read the
pages, then select **Practise** to check yourself. Most links lead to the Anthropic or the MCP documentation; a
private pack or a fix can cite another page. The links open in a new tab. The app fetches nothing.

![The CCAR-F study page with task statement 1.1 open, its documentation pages and the coverage, accuracy and Practise of each row](images/study.png)

A practice is a training quiz over the domain of the row: the **Attempts** page and the review show that domain,
not the name of the task statement or objective. **Practise** closes an open quiz, as each new quiz does. The page
warns you when a quiz is open. A name without a question starts nothing and shows a message.

The **Stats** page links to this page at its end.

## The dashboard

The dashboard is the start page. It shows these parts, from top to bottom:

- **Quiz in progress** or **Open quiz**: only while a quiz is open. The card shows the mode. It also shows the
  domains when the quiz has ticked domains: a drill and a review have none. When the quiz belongs to the
  certification that is not selected, the card shows its code before the mode. See "Start a quiz".
- **Next step**: one recommended action with one button.
- The progress row and **Weakest domains**: only after your first scored answer.
- **Practice** and **Exam simulation**: **New quiz** opens the wizard, and the other button starts the timed exam.

![The dashboard with the next step, the progress row and the weakest domains](images/dashboard.png)

The progress row shows five numbers:

- the score of your last timed exam, next to the pass line of 72% (an estimate: see "The pass line");
- the accuracy of the last 30 days;
- the questions with a scored answer, of all questions that can count;
- the number of weak questions, with a link to the weak list;
- the number of reviews that are due, with a link to the **Review** page.

**Weakest domains** lists up to three domains with the lowest readiness accuracy. Only a domain with at least 10
answered questions is in the list. **Practise** starts a training quiz of 10 questions of that domain. For the
accuracy and the states, see "Readiness per domain".

The dashboard chooses the next step by the first rule that applies:

1. You have no scored answer: **Start 10 training questions**.
2. Reviews are due: **Review N due questions**. The run is the review of the **Review** page.
3. You have weak questions: **Drill N weak questions**. The run is the drill of the **Weak** page.
4. You saw at least 100 questions, and one of these conditions applies: **Start the timed exam**.
   - Each domain with a state is ready, and your last timed exam was not below the pass line of 72%.
   - You closed no timed exam in the last 7 days.
5. In all other cases: **Start 10 training questions**. Training asks the questions that you did not answer first.

The dashboard does not send a beginner to the timed exam: below 100 seen questions, rule 5 applies in place of
rule 4. The number is the **Questions seen** count of the progress row. When fewer than 100 questions can count, the
limit is all of them. After a timed exam below the pass line, the dashboard waits 7 days before it recommends the
timed exam again. A domain that is at risk is no next step: use **Practise** in the **Weakest domains** table.

A review run or a drill that starts from the dashboard asks at most 20 questions. The button of rule 2 shows the
number of one run. The button of rule 3 shows the weak count, at most 20; a question with the same text as another
takes one place in the drill, so the drill can ask fewer. The text above each button shows the full count.

The training quiz of rules 1 and 5 takes 10 questions from every domain, by the exam weights. It becomes the last
setup of the wizard. Each button starts a quiz, so it closes an open quiz, as each new quiz does. While a quiz is
open, its **Continue** or **Resume** is the main button.

## Start a quiz

The **New quiz** page first names the selected certification. Below it is a wizard of three steps: **Mode**,
**Domains** and **Start**. The last step shows a summary before you start.

![The new-quiz wizard at its Start step, with the summary of the certification, the mode, the domains by the exam weights and the length](images/quiz-setup.png)

1. Select the mode: **Training** or **Exam**.
2. Optional: tick the exam domains to practise. Without a tick, the quiz takes every domain.
3. Select the length: 5, 10, 20, 40 or the length of the real exam (60 for CCAR-F, 70 for CCDV-F). Tick or clear
   **Skip questions the answer check doubts**.
4. Examine the summary. Select **Change** next to a line to return to its step. Then **Back to summary** returns to
   the summary.
5. Select **Start**.

Some rules:

- Domains are optional. Without a ticked domain, the quiz takes each domain in the proportion of the real exam. The
  summary then shows "All, by the exam weights". See "The pick by the exam weights".
- When you tick domains, the quiz takes only the ticked domains. The exam weights do not apply then.
- The timed exam ignores the domains.
- The default length for an exam is the length of the real exam: 60 for CCAR-F, 70 for CCDV-F. It is 10 for
  training. The length follows the mode until you pick a length.
- **Skip questions the answer check doubts** leaves out each question whose answer check says "looks wrong" or
  "undecided", or has a trust below 80%. A question without a check stays. A question whose answers an admin's fix
  replaced stays too. An outdated check does not count. This rule is stricter than the **Check** filter of the
  **Questions** page: that filter and the prefill of a fix take a trust below 50%.
- The public banks ship without answer checks, so the box changes nothing for their questions. See the section about
  the "AI-checked" panel.
- In a new setup, the box is on for an exam and off for training. It follows the mode until you change it. Without
  JavaScript, set the box yourself: it does not follow the mode.
- With the setup of your last quiz, the box shows the choice of that quiz. When that choice is not the default of
  its mode, the box does not follow the mode: set it yourself.
- When no question is left, the wizard shows "No question matches this setup." Clear the box, or change the mode or
  the domains.
- The wizard opens at the summary with the setup of your last training or exam quiz: its mode, domains and the skip
  rule. The length is the default length again, because a small question pool can make a run shorter.
- The wizard is one form and one POST. The server checks every value.
- When a step has an error, the wizard opens that step and shows the message. A refused length keeps its error.
- Without JavaScript, the page shows all steps as one form.

### The pick by the exam weights

A training quiz, an exam and a timed exam without a ticked domain follow the weights of the real exam. Each domain
gets its share of the length. The app rounds the shares so that their sum is the length.

CCAR-F (27%, 18%, 20%, 20% and 15%):

| Length | Agentic Architecture | Tool Design & MCP | Claude Code | Prompt Engineering | Context Management |
|---|---|---|---|---|---|
| 60 | 16 | 11 | 12 | 12 | 9 |
| 40 | 11 | 7 | 8 | 8 | 6 |
| 20 | 5 | 4 | 4 | 4 | 3 |
| 10 | 3 | 2 | 2 | 2 | 1 |
| 5 | 1 | 1 | 1 | 1 | 1 |

CCDV-F (17%, 20%, 8%, 10%, 12%, 15%, 8% and 10%):

| Length | Agents and Workflows | Applications and Integration | Claude Code | Eval, Testing, and Debugging | Model Selection | Prompt and Context | Security and Safety | Tools and MCP |
|---|---|---|---|---|---|---|---|---|
| 70 | 12 | 14 | 6 | 7 | 8 | 10 | 6 | 7 |
| 40 | 7 | 8 | 3 | 4 | 5 | 6 | 3 | 4 |
| 20 | 3 | 4 | 2 | 2 | 2 | 3 | 2 | 2 |
| 10 | 2 | 2 | 1 | 1 | 1 | 1 | 1 | 1 |
| 5 | 1 | 1 | 0 | 1 | 1 | 1 | 0 | 0 |

A CCDV-F quiz of 5 questions cannot take all eight domains.

More rules:

- In each domain, the app first picks the questions that you did not answer yet.
- A domain with too few questions gives all that it has. The other domains fill its open places.
- A quiz with ticked domains, a drill and a review do not use the weights.

Only one quiz is open at a time. The dashboard shows the open quiz with **Continue** or **Resume**. A new quiz closes
the open one:

- An open training, drill or review run with at least one answer finishes. Its scored answers count in the statistics,
  in the weak list and in the review schedule. The questions without an answer do not count.
- An open exam or timed exam with time left, and a run without an answer, is abandoned. An abandoned quiz does not
  count: the Attempts page and its own page show no score for it.
- A timed exam that ran out of time keeps its result.

**Abandon** discards the open quiz with its answers, in every mode. The one exception is a timed exam that ran out of
time: it closes as expired and keeps its result. In a training, drill or review run, select **Finish now** to keep the
answers.

## Training, exam and timed exam

- **Training**: the app shows the verdict and the explanation after each answer. The app first picks the questions
  that you did not answer yet, so repeated training runs go through the whole bank. It then shuffles the picked
  questions, so the order on the screen is random. An answer in an abandoned quiz does not count here: the app offers
  that question as a new one. Tick your answers and select **Check answer**.
  When you do not know the answer, select **I don't know, show the answer** instead of a guess. The app ignores the
  ticked boxes, shows the verdict **Not known** and stores a wrong answer. When the run finishes, this answer counts
  as every wrong answer does, and the question becomes a weak question. A drill and a review have the same button. An
  exam does not.
- **Exam**: the app shows the verdicts at the end. The app first picks the questions that you did not answer yet, as
  in training.
- **Timed exam**: the length and the time of the real exam. For CCAR-F: 60 questions in 120 minutes. For CCDV-F: 70
  questions in 120 minutes, all scored. The app takes the questions from every domain by the exam weights. Start it
  on the dashboard or with the button below the wizard.

![A timed exam question with the timer and the question grid, two questions flagged](images/exam.png)

The answers of every question are checkboxes, because the real exam has items with more than one right answer.
Tick each answer that you think is right.

The line above a question names the mode and, in training, a drill and a review, the domain of the question. An exam
and a timed exam name only the mode, so that the domain gives no hint. The review of the closed quiz shows the
domains.

In an exam and in a timed exam, tick **Flag for review** to return to a question later. The **All questions** grid
shows each question, its state and its flag. Select a cell to open its question. The cell saves the answer and the
flag of the open page first, as **Next**, **Previous** and **Save** do. The browser keeps no copy of an exam
question page: after the **Back** button of the browser, the page loads again with the saved answer.

To finish an exam or a timed exam:

1. Select **Save and check before finish**. The app saves the open page and shows the **Check before you finish**
   page. Nothing is graded yet.
2. Read the counts of answered, unanswered and flagged questions. An unanswered question counts as wrong.
3. Select a number to return to that question, or **Back to the questions**.
4. Select **Finish and see the result**.

The timed exam always skips the questions the answer check doubts. A drill asks your weak questions or the mistakes
of one quiz, and a review asks your due questions, doubted or not.

In a timed exam:

- The countdown also counts the time while the computer sleeps.
- The server deadline decides. Only the answers that you saved in time count.
- The marks, the explanations and the answer checks show only in the review at the end.

If the time ends while the page is closed, the dashboard shows **Time is up**. Select **Save expired result** to
store the result.

## Answer feedback

After an answer in training, a **Correct** or **Wrong** banner shows. After **I don't know, show the answer**, the
banner is **Not known**. Each answer gets a colour, a symbol and a text:

- your answer, correct;
- your answer, wrong;
- a correct answer that you missed.

![A wrong answer with its marks, the explanation and the documentation link](images/feedback.png)

The same marks show in the review of an exam.

Each item of the feedback and of a review has a **Question page** link. The question page shows the question as the
bank holds it: the answers are in the bank's order, so their letters can differ from your quiz. An exam or a timed
exam shows this link only in its review.

## The review of a closed quiz

Open **Attempts** and select a closed quiz. The review shows the summary, the debrief and each question with its
marks. The first row of the summary is the certification of the quiz. A timed exam also shows the time that you
used against the limit of 120 minutes. An exam and a timed exam show their score against the pass line of 72%, an
estimate (see "The pass line").

The **Debrief** card shows for a finished or expired quiz. An abandoned quiz has no debrief. The card has three parts:

- The counts: right, wrong, not answered and not scored. "I don't know" counts as wrong. An answered question that
  a fix takes out of the score counts as not scored. A question without an answer counts as not answered, scored or
  not.
- **Score per domain**: the correct and the scored questions of each domain of this quiz, the lowest score first.
- **Next**: the buttons below.

| Button | What it starts |
|---|---|
| **Retry the N mistakes** | A drill over the scored questions of this quiz that you got wrong or did not answer. |
| **Practise** and a domain | A training quiz of 10 questions of one domain of this quiz. See "Practise a domain". |

The retry is a drill: it shows the feedback after each answer, and its answers count as the answers of a drill do.
The **Attempts** list shows it as **Drill**. It asks the mistakes of this quiz, which are not always weak questions.
It does not ask a retired question or a question that a fix excludes. N counts only the questions that the retry
asks, and the page tells you how many retired mistakes it leaves out. When every mistake is retired, the page shows
no retry button and says so.

**Practise** takes the domain with the lowest score that has a mistake. When no training can ask a question of that
domain, it takes the next domain with a mistake. When no such domain has a question, the page shows no **Practise**
button.

Each button closes an open quiz, as each new quiz does. The page warns you when a quiz is open.

A quiz of the certification that is not selected shows no button. The page tells you to switch to its certification.

The **Questions** card filters and finds the questions of the quiz:

- **All**, **Wrong and unanswered** and **Flagged** select the questions that the page shows. Each link shows its
  count. **All** is the default.
- **Wrong and unanswered** shows the questions of the counts "wrong" and "not answered". A wrong answer that is not
  scored shows only in **All**.
- The grid has one cell per question. A cell shows the verdict as a colour, a symbol and a text for screen readers.
  Select a cell to go to that question. A cell of a question that the filter hides opens the **All** view.

## Code in questions and answers

- Text between two backticks shows as inline code, in a question and in an answer. Doubled backticks around the text
  work the same way.
- A line with a backtick that has no partner shows as plain text, with its backticks.
- A fenced block (a line of three backticks, the code lines, a line of three backticks) shows as a code block. The
  code snippet below a question of a private pack shows the same way. In a private pack, all text after the first
  blank line of a question shows as code (see [Private packs](question-banks.md#private-packs)).
- A code block keeps its line breaks and its indent. A long line does not wrap: scroll the block sideways. With the
  keyboard, move to the block with Tab and scroll it with the arrow keys.

The question page, the feedback, the attempt review and the question browser show code this way. The lists that cut
a long question text show the stored text. The app adds no syntax colours.

## Explanations

When a bank explains its answer, the explanation shows below the answers. Each question of a public bank has an
explanation and a **Read the docs** link to the Anthropic documentation or, for some MCP questions, to the MCP
documentation (modelcontextprotocol.io). You see it on the feedback page, in the attempt review and on the question
page. When a fix changes the correct answers, the explanation is marked as the bank's original explanation.

## The "AI-checked" panel

The app can show an automatic check of the bank's marked answer under the explanation. A maintainer makes the check
data offline against the documentation. The check can be wrong too.

The public banks ship without check data. Thus the panel shows only for a question that has a check, for example in a
private pack with its own check file. Without a check, the page shows no panel, and the **Check** column of the
**Questions** page shows a dash.

The panel shows:

- a trust value, for example "AI-checked: 92% sure the marked answer is right";
- a bar for the trust value and a band: **High confidence** (80% and up), **Medium confidence** (50% to 79%) or
  **Low confidence** (below 50%);
- a short reason;
- links to the documentation.

What the messages mean:

- **"The bank's marked answer looks wrong."**: the check thinks that the bank is wrong. When it finds the right
  answers, it shows their letters. Examine the docs links. An admin can save a fix for the question.
- **"The check could not decide"**: the check is unsure. Read the docs links before you trust the bank.
- **"This check is about the bank's original answer, not your fix."**: an admin's fix overrides the bank's correct
  answers.
- **"outdated"**: the bank changed the question after the check. The app hides the old result, because it could
  mislead.

A timed exam shows the panel only in its review. For the check files and rules, see
[Doc links and answer checks](answer-checks.md).

### Find the questions with a wrong, unsure or low-trust check

The **Questions** page shows the check of each question in the **Check** column: the verdict ("looks right",
"looks wrong" or "undecided") and the trust, for example "looks wrong trust 30%". An outdated check shows as
"outdated" ("check outdated" in the card layout of a phone or a small tablet).

1. Open **Questions**.
2. Select a value in the **Check** filter. Then select **Filter**.

The **Check** filter has these values:

- **Marked answer looks wrong**: the check thinks that the bank is wrong.
- **Could not decide**: the check is unsure.
- **Low trust (below 50%)**: the trust is in the low band.
- **Wrong, unsure or low trust, no fix yet**: one of the three cases above applies, and the question has no fix.

With a **Check** filter, the list shows the lowest trust first. An outdated check does not count.

## Weak questions and drills

A question is weak from its last wrong answer until you answer it right 2 times in a row. Only answers of finished or
expired quizzes count. "I don't know" is a wrong answer. An exam question that you do not answer does not become
weak and keeps its state: a weak question stays weak. It counts as wrong only in the score and in the accuracy.

1. Open **Weak**.
2. Optional: select a domain. Then select **Filter**.
3. Optional: type the number of questions, from 1 to 200. The default is 20.
4. Select the **Drill** button. It shows the domain and the number of weak questions.

A drill shows the feedback after each answer, as in training. Finish the drill to update the list. A new quiz also
finishes an open drill that has an answer. The **Drill** button first closes the open quiz, and the new drill takes the
questions that are weak after that. When no weak question is left, no drill starts and a message says so. The retry of
the mistakes of one quiz is also a drill: see "The review of a closed quiz".

## Spaced review

The **Review** page repeats each question you answered at growing intervals. Each question has a box:

| Box | Next review after |
|-----|-------------------|
| 1   | 1 day             |
| 2   | 3 days            |
| 3   | 7 days            |
| 4   | 16 days           |
| 5   | 35 days           |

- A question enters box 1 with its first scored answer. That answer already moves it. An exam question that you did
  not answer has no answer, so it does not enter a box and does not move.
- A right answer moves the question one box up. A wrong answer returns it to box 1.
- A right answer in box 5 keeps the question in box 5 for another 35 days.
- Only the first answer of a question per day moves it. The day is the day of the server time zone, as for the weeks
  of the statistics.
- A question is due from the start of its due day.
- Answers of every mode count, but only scored answers of finished or expired quizzes.
- A retired or excluded question is never due. A fix grades the past answers again, so the boxes can change.

The page shows the number of questions that are due now, the number that comes due in the next 7 days, and the number
of questions per box. The number that is due now counts a text that is due in several banks once, as the run asks one
copy of it. The dashboard shows the same number.

1. Open **Review**.
2. Optional: type the number of questions, from 1 to 200. The default is 20.
3. Select the **Review** button. It shows the number of due questions.

A review takes the most overdue questions, asks them in a random order, and shows the feedback after each answer, as
in training. A text that is due in several banks takes one place. It does not repeat a missed question in the same
run: the question is due again the next day. A review counts in the statistics as a drill does. When a quiz is open,
the start first closes it by the rule of a new quiz, then reads the due questions.

The weak list and its rule of 2 right answers in a row do not change.

## Statistics

The **Stats** page shows your progress:

- **Accuracy per domain**: for all time and for the last 30 days, with the trend against the 30 days before, and the
  readiness of each domain;
- **Domain by week**: each domain by ISO week, for the last 12 weeks;
- **Timed exams**: your timed-exam scores against the pass line of 72% (an estimate);
- **Per category**: the results per bank, and per category in each bank;
- **Single vs multiple answers**: the results for questions with one right answer and with more than one;
- **Coverage per domain**: how much of each domain you saw.

![The statistics page with the accuracy, the latest answer and the readiness per domain, and the Practise and Set up actions](images/stats.png)

In **Per category**, open a bank to see its categories. In the CCAR-F bank, a category is a task statement of
the exam guide. In the CCDV-F bank, a category is an objective of the exam guide. A private pack shows as its own
bank with its own categories.

The page counts only the answers of quizzes of the selected certification.

Only scored answers of finished or expired quizzes count. An open or abandoned quiz does not count. An unanswered exam
question counts as wrong in the accuracy and in the exam scores. It does not count in the **Latest answer** column, in
the readiness, in the weak list or in the review schedule. Each account has its own statistics. The weeks use the time
zone that the server sets.

### The pass line

The real exam of each certification passes at 720 on a scaled score from 100 to 1,000. It scales the scores and
publishes no percent of right answers. The app cannot compute a scaled score. It compares your share of right
answers with a line of 72%.

- The line is an estimate. 720 of 1,000 is not 72% of the questions.
- A score above the line in the app does not mean that you pass the real exam.
- Use the line to compare your own results over time.

### Readiness per domain

The all-time accuracy counts each answer, so a question that you repeated five times counts five times. The
**Latest answer** column counts only the newest scored answer of each question. It shows the right answers of the
answered questions of the domain.

The **Readiness** column compares that accuracy with the pass line of 72%. The states start 5 points below and 5
points above the line.

| State           | Rule                                    |
|-----------------|-----------------------------------------|
| Not enough data | fewer than 10 answered questions        |
| At risk         | below 67%                               |
| Borderline      | from 67% to 76%                         |
| Ready           | 77% or more                             |

The state is an estimate, because the pass line is an estimate and an answer of the bank can be wrong. Use the state
to choose what to practise, not as a forecast of your exam result. A retired question does not count in this
accuracy. Its answers stay in the all-time accuracy.

### Practise a domain

Each domain row of the accuracy table and of the coverage table has two actions:

- **Practise** starts a training quiz of 10 questions of that domain. The doubted questions stay in, as in a new
  training setup. This quiz is then your last quiz: the **New quiz** page opens with its setup, which has that domain
  as the only ticked domain. Clear the tick in step 2 to take every domain again.
- **Set up** opens the **New quiz** summary with that domain as the only ticked domain. The other values are the
  setup of your last quiz, or the defaults. Change any part, then select **Start**.

**Practise** closes an open quiz, as each new quiz does. The page warns you when a quiz is open. When the domain has
no question, the page shows a message and starts nothing.

## Fixes

Some bank answers are wrong. An admin can save a fix on the question page. The fix applies to every user:

- **Disputed**: the question is still asked, but it is not scored.
- **Overridden**: the admin's correct answers grade the question.
- **Excluded**: the question is never asked and is not scored.

A fix grades all past answers again, so your scores and weak questions can change. When the bank changes or drops a
question after a fix, the fix shows under **Needs review** on the **Questions** page. That list shows the fixes of
the selected certification. There are two cases:

- **stale**: the bank changed the question after the fix. Until an admin saves the fix again or removes it, the
  bank's answers grade the question, and its answers do not count in the statistics.
- **question retired**: the bank dropped the question. A new id also retires the question and makes a new one (see
  [Stable keys](question-banks.md#stable-keys)). The app never asks a retired question. The fix does not move to
  the new question by itself. An admin finds the new question and saves the fix there again.

When the bank changes the answers that a quiz showed you, that quiz keeps the answers that you saw. Your review shows
the old texts. An open quiz grades your answer on the answers that you saw. When you saw all current correct
answers, the current correct marks apply. In all other cases, the marks at the time of your quiz apply. While the
question has a fix, that answer does not count in the statistics. When an admin removes the fix, the answer counts
again. See [Stable keys](question-banks.md#stable-keys).

Only an admin saves a fix. Other users see the fix without the form. See [Roles](accounts.md#roles).

### Make a fix from the answer check

An admin can fill the fix form from a check with a wrong or unsure verdict, or with a trust below 50%. The app saves
nothing until the admin saves the fix.

1. Open **Questions**. Select **Wrong, unsure or low trust, no fix yet** in the **Check** filter. Then select
   **Filter**.
2. Open a question.
3. Read the "AI-checked" panel and its links.
4. Under **Your fix**, select **Prefill from the check**.
5. Examine the form. When the check suggests answers, the status is **Overridden** and those answers are ticked.
   When the check suggests no answers, the status of the fix stays, and a question without a fix gets **Disputed**.
   An empty doc link gets the first docs link of the check.
6. Change the form where the check is wrong. Then select **Save the fix**.

To drop the proposal, select **Discard the proposal**. The link **Prefill from the check** shows only for a check
that is not outdated and that has a "looks wrong" or "undecided" verdict or a trust below 50%. The link does not
show when the saved fix already has the values of the proposal.

## Themes

The app has a light and a dark theme. By default it follows the setting of your operating system. To change it,
select **System**, **Light** or **Dark** in the account menu. Before you log in, the buttons are in the header. The
choice stays in this browser only. Without JavaScript, the app follows the system setting and hides the buttons.

## Phone layout

The app works on a phone:

- Below 1280 CSS pixels, the header links move into the **Menu** list. It works without JavaScript.
- Below 768 CSS pixels (phones and small tablets), wide tables show one card per row.
- During a quiz, a bar at the top shows the question number. In an exam it also has a link to the question grid, and
  in a timed exam the time left.
- The answer buttons stay at the bottom of the screen.

<img src="images/mobile-dark.png" alt="A timed exam question on a phone in the dark theme" width="320">
