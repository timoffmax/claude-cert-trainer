# claude-cert-trainer

claude-cert-trainer is a self-hosted web app that prepares you for the Anthropic exam "Claude Certified Architect -
Foundations" (exam code CCAR-F). Each user account keeps its own progress. The app runs on your own computer or on a
small Linux server (for example a NAS) in your LAN.

What the app is not:

- It is **unofficial**. It is not affiliated with Anthropic, and Anthropic does not endorse it.
- It is not a source of truth. It is a study aid. Anthropic did not review the questions, and an answer can be wrong
  or out of date. Examine each doubtful answer in the Anthropic documentation.
- It holds no real exam items.
- It is not for the internet. Use it on a trusted LAN only.

## The exam

The exam guide of Anthropic gives these facts:

- The exam has 60 questions and a time limit of 120 minutes.
- The questions are multiple-choice and multiple-response items. Each item states how many responses to select.
- The pass mark is 720 on a scaled score from 100 to 1,000.
- The exam shows 4 scenarios, which it takes at random from a bank of 6 scenarios. Each scenario frames a set of
  questions.
- The exam has five domains:

| Domain | Weight |
|---|---|
| Agentic Architecture & Orchestration | 27% |
| Tool Design & MCP Integration | 18% |
| Claude Code Configuration & Workflows | 20% |
| Prompt Engineering & Structured Output | 20% |
| Context Management & Reliability | 15% |

Only people who work at an organisation of the Claude Partner Network can take the exam: see the
[official certification page](https://anthropic-partners.skilljar.com/claude-certified-architect-foundations-certification).

The app compares your share of right answers with a pass line of 72%. This line is an estimate: the real exam scales
its scores and publishes no percent, so 720 of 1,000 is not 72% of the questions.

## Features

- Training and exam runs over a question bank that covers all 30 task statements of the exam guide.
- A pick by the exam weights: a run over all domains takes each domain in the proportion of the real exam.
- A timed exam: 60 questions in 120 minutes, with flags and a question grid.
- Clear feedback: each answer shows if you picked it and if it is correct.
- An explanation for each question, with a link to the Anthropic or MCP documentation.
- A debrief after each quiz: the score per domain, a filter for the mistakes, and a retry of the mistakes.
- A list of your weak questions, and a drill over them.
- A spaced review: the questions you answered come back at growing intervals, from 1 to 35 days.
- Statistics per domain, per task statement and per week, and a readiness state per domain.
- Fixes of bad bank answers, shared by all accounts, with a JSON export and import.
- User accounts, each with its own attempts, statistics and weak questions.
- Private question packs that git does not track.
- Daily backups of the database and the fixes on a server.
- A light and a dark theme, and a layout for phones.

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

- [User guide](docs/user-guide.md): start a quiz, read the feedback, drill weak questions, read the statistics.
- [Accounts](docs/accounts.md): the first login, sign-up, passwords, roles and the fixes export.
- [Install](docs/install.md): run the app on your computer, with or without Docker, and the configuration.
- [Deploy](docs/deploy.md): run the app on a Linux server with HTTPS, backups and the production runtime.
- [Question banks](docs/question-banks.md): the public question pack, its licence, and private packs.
- [Answer checks](docs/answer-checks.md): the optional doc link map and the answer check files.
- [Development](docs/development.md): tests, quality checks, CI, releases and the project layout.
- [Docs index](docs/README.md): every docs file on one page.

## Licence

claude-cert-trainer is free software under the GNU General Public License, version 3 or later (GPL-3.0-or-later).
The app is a derivative of a GPL project, so it keeps that licence. The question bank is original work for this
project, and it has the same licence. See `LICENSE` for the licence text and the copyright holder.
