# claude-cert-trainer

claude-cert-trainer is a self-hosted web app that prepares you for two Anthropic certifications:

- "Claude Certified Architect - Foundations" (exam code CCAR-F);
- "Claude Certified Developer - Foundations" (exam code CCDV-F).

You select one certification in the header. Every page then shows only that certification. Each user account keeps
its own progress. The app runs on your own computer or on a small Linux server in your LAN.

What the app is not:

- It is **unofficial**. It is not affiliated with Anthropic, and Anthropic does not endorse it.
- It is not a source of truth. It is a study aid. Anthropic did not review the questions, and an answer can be wrong
  or out of date. Examine each doubtful answer in the Anthropic documentation.
- It holds no real exam items.
- It is not for the internet. Use it on a trusted LAN only.

![A wrong answer with its marks, the explanation and the documentation link](docs/images/feedback.png)

## The certifications

The exam guides of Anthropic give these facts:

| | Architect - Foundations (CCAR-F) | Developer - Foundations (CCDV-F) |
|---|---|---|
| Questions | 60 | 70 (60 scored and 10 unscored) |
| Time limit | 120 minutes | 120 minutes |
| Pass mark | 720 on a scaled score from 100 to 1,000 | 720 on a scaled score from 100 to 1,000 |
| Domains | 5 | 8 |

The timed exam of the app asks 70 questions for CCDV-F and scores all of them: the app cannot know which items the
real exam does not score.

The domains of CCAR-F. The questions are multiple-choice and multiple-response items, and each item states how many
responses to select. The exam shows 4 scenarios, which it takes at random from a bank of 6 scenarios. Each scenario
frames a set of questions.

| Domain | Weight |
|---|---|
| Agentic Architecture & Orchestration | 27% |
| Tool Design & MCP Integration | 18% |
| Claude Code Configuration & Workflows | 20% |
| Prompt Engineering & Structured Output | 20% |
| Context Management & Reliability | 15% |

The domains of CCDV-F (exam guide v1.1 of 7 December 2026):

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

Only people who work at an organisation of the Claude Partner Network can take an exam: see the
[eligibility page](https://anthropic-partners.skilljar.com/page/certification-eligibility) of Anthropic.

The app compares your share of right answers with a pass line of 72%. This line is an estimate for both
certifications: the real exam scales its scores and publishes no percent, so 720 of 1,000 is not 72% of the
questions.

## Features

- A certification selector in the header: the questions, the runs, the statistics and the roadmap follow it.
- One question bank per certification. The CCAR-F bank covers all 30 task statements of its exam guide. The CCDV-F
  bank covers all 24 objectives of its exam guide.
- Training and exam runs over the bank of the selected certification.
- A pick by the exam weights: a run over all domains takes each domain in the proportion of the real exam.
- A timed exam with the length and the time of the selected certification, with flags and a question grid. An exam
  run does not name the domain of a question.
- A roadmap per certification: the official courses, the exam guide, the practice in the app and the registration,
  with your own "done" marks. The app only links to the pages of Anthropic.
- Clear feedback: each answer shows if you picked it and if it is correct.
- An explanation for each question, with a link to the Anthropic or MCP documentation.
- A debrief after each quiz: the score per domain, a filter for the mistakes, and a retry of the mistakes.
- A list of your weak questions, and a drill over them.
- A study page per task statement or objective: your coverage and accuracy, the documentation pages its questions
  cite, and a one-click practice of its questions.
- A spaced review: the questions you answered come back at growing intervals, from 1 to 35 days.
- Statistics per domain, per category (task statement or objective) and per week, and a readiness state per domain.
- Fixes of bad bank answers, shared by all accounts, with a JSON export and import.
- User accounts, each with its own attempts, statistics and weak questions.
- Private question packs that git does not track.
- Daily backups of the database and the fixes on a server.
- A light and a dark theme, and a layout for phones.

<img src="docs/images/mobile-dark.png" alt="A timed exam question on a phone in the dark theme" width="320">

## Quick start

You need:

- PHP 8.4.1 or later and Composer 2;
- `make`;
- `curl`, and `sha256sum` or `shasum`, for `tools/fetch-tailwind` (it downloads the pinned Tailwind CSS binary).

[Install](docs/install.md) lists the PHP extensions and the other ways to run the app. Its
[Quick start](docs/install.md#quick-start) shows the plain commands without `make`.

1. Clone the repository.
2. Open the folder of the repository in a terminal.
3. Run these commands:

   ```bash
   make setup
   make serve
   ```

4. Open the address that `make serve` shows. The default is port 8010 on `127.0.0.1`.
5. Log in as `admin` with the password `change-me-now`.
6. Set a new password. The app shows only the "Change password" page until you do.

[Install](docs/install.md) explains each step and the Docker setup. [Deploy](docs/deploy.md) puts the app on a
Linux server with HTTPS. The server uses a certificate from its own local certificate authority. Install its root
certificate one time on each device (see [Trust the certificate](docs/deploy.md#trust-the-certificate)).

## Documentation

- [User guide](docs/user-guide.md): select a certification, follow the roadmap, start a quiz, read the feedback,
  drill weak questions, read the statistics.
- [Accounts](docs/accounts.md): the first login, sign-up, passwords, roles and the fixes export.
- [Install](docs/install.md): run the app on your computer, with or without Docker, and the configuration.
- [Deploy](docs/deploy.md): run the app on a Linux server with HTTPS, backups and the production runtime.
- [Question banks](docs/question-banks.md): the public question packs, their licence, and private packs.
- [Answer checks](docs/answer-checks.md): the optional doc link map and the answer check files.
- [Development](docs/development.md): tests, quality checks, CI, releases and the project layout.
- [Docs index](docs/README.md): every docs file on one page.

## Licence

claude-cert-trainer is free software under the GNU General Public License, version 3 or later (GPL-3.0-or-later).
The app is a derivative of a GPL project, so it keeps that licence. The question banks are original work for this
project, and they have the same licence. See `LICENSE` for the licence text and the copyright holder.
