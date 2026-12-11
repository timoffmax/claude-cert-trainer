# Question banks

This page tells you where the questions come from and under which licence. It also explains how the import reads
the banks and how to add a private pack.

## The public packs

The app ships one public pack per certification:

| Pack | Certification | Domain files | Categories |
|---|---|---|---|
| `banks/claude-architect/` | Architect - Foundations (CCAR-F) | 5 | the 30 task statements of the exam guide |
| `banks/claude-developer/` | Developer - Foundations (CCDV-F) | 8 | the 24 objectives of the exam guide v1.1 |

Each pack holds these files:

- the YAML files with the questions, one file per exam domain;
- `SOURCE`: the version (the date of the last change), the licence and a note;
- `LICENSE`: a pointer to the licence of the project;
- `README.md`: the file names and the format of the question files.

[banks/claude-architect/README.md](../banks/claude-architect/README.md) and
[banks/claude-developer/README.md](../banks/claude-developer/README.md) describe the format and the rules.

The category of each question names its task statement or objective, for example "1.1 Agentic loops" (CCAR-F) or
"1.1 Architecture and runtime selection" (CCDV-F). The CCDV-F exam guide gives its objectives no number: the
numbers are ours.

## How the questions were written

- The questions were written for this project. The sources are the task statements and objectives of the public
  exam guides and the live Anthropic documentation.
- Each question has an explanation and a link to a documentation page.
- Anthropic did not review the questions.
- The packs hold no real exam items.

An answer can be wrong or out of date. Examine each doubtful answer in the Anthropic documentation. An admin can
save a fix for a wrong answer (see [Fixes](user-guide.md#fixes)).

## Licence

The question packs are original work under the GPL-3.0-or-later, like the app. The app is a derivative of a GPL
project. The app runs on [Symfony](https://symfony.com) and [FrankenPHP](https://frankenphp.dev) (both MIT).

## How the import reads the banks

`app:bank:import` reads the public packs first (`claude-architect`, then `claude-developer`), then the private
packs in name order. It prints one line per pack. It never deletes a question.

### Stable keys

Each question has a stable key. The attempts, the fixes and the answer checks find a question by this key.

- A question of a public pack has the key `<pack>:<id>`, for example `claude-architect:D1T1-01` or
  `claude-developer:D1O1-01`.
- A question of a private pack has the key `private:<name>:<id>`.

Never change the id of a published question. A new id makes a new question, and the import retires the old one. The
app never asks a retired question.

An answer key is a hash of the answer text, so a reworded answer gets a new key. Each attempt item keeps a copy of
the answers that it showed. When an import removes or rewords an answer of the item, or makes an answer correct that
the item did not show, the item uses its copy. Its page shows the old texts. The grading uses one version of the
correct marks. When the item showed all current correct answers, the current marks grade it. In all other cases, the
stored marks of its copy grade it. While the question has a fix, such an item does not count in the statistics (see
[Fixes](user-guide.md#fixes)).

### Domains

The file name gives the exam domain of each question in the file (`src/Bank/SourceTopicMap.php`). The domain gives
the certification: a question has no other certification mark. A file name is unique over all certifications, so the
CCDV-F names start with `dev-`.

- A file with an unknown name in a public pack stops the import.
- A public pack holds only the domains of its own certification. The import leaves out the questions of a file of
  another certification's domain and counts them as invalid.
- The import skips a private pack folder with a file of an unknown name.

### Questions that the import skips

The import skips and counts these questions:

- a question that the bank marks `out_of_scope`;
- a question with no correct answer;
- a question of a public pack in a file of another certification's domain;
- a duplicate in a private pack (see [Duplicates](#duplicates)).

### Code in questions

The pages show code as code, and the stored text does not change (see
[Code in questions and answers](user-guide.md#code-in-questions-and-answers)). In a public pack, put the code of a
question between two fence lines of three backticks.

### Duplicates

Two questions are duplicates when their normalised texts are the same. The import and the quiz picker both remove
duplicates.

- The import skips and counts a question of a private pack when an earlier pack holds its text for the same
  certification. The earlier packs are the public packs and the private pack folders before it in name order. The
  same text in a domain of another certification is no duplicate.
- Repeats inside a public pack stay.
- The picker keeps a text that a public pack and a private pack both hold only in the public pack.
- Inside the private packs, the picker keeps only the copy of the earliest pack folder in name order, then the
  lowest id. This rule includes the stored rows of a skipped private folder.
- A kept copy counts as seen when you answered a dropped copy of the same text.

## Private packs

A private pack is a question pack that you may not publish. The app reads it like a public bank, but git never
tracks it. A private pack can hold questions of each certification: the file name of a data file decides.

1. Put the pack in `banks-private/<name>/` (git-ignored).
2. Add a SOURCE file with a `version` line and a `format` line.
3. Run the import.

The `format` line takes one of two values:

- `categories-yaml`: the format of [banks/claude-architect/README.md](../banks/claude-architect/README.md).
- `choices-json`: a list of `{id, type, stem, code, choices, correct, explanation, documentationUrl}`, one file per
  domain. The import puts the `code` below the `stem`, after a blank line.

The file name gives the exam domain, as in a public pack, and the domain gives the certification. Use these names,
with the extension `.yml` or `.yaml` for `categories-yaml` and `.json` for `choices-json`.

For CCAR-F:

- `agentic-architecture`
- `tool-design-mcp`
- `claude-code`
- `prompt-engineering`
- `context-management`

For CCDV-F:

- `dev-agents-workflows`
- `dev-applications-integration`
- `dev-claude-code`
- `dev-eval-testing-debugging`
- `dev-model-selection`
- `dev-prompt-context`
- `dev-security-safety`
- `dev-tools-mcp`

A file `claude-code` holds CCAR-F questions, and a file `dev-claude-code` holds CCDV-F questions. One folder can
hold files of both certifications. The users see a question only while its certification is selected.

> **Warning:** before this version, a `dev-*` file name was unknown and its folder was skipped. Now such a file
> imports as CCDV-F. Run `php bin/console app:bank:import --dry-run` and read the line of each private pack before
> you deploy.

In both formats, write a question text (the `stem`) without a blank line. The pages show all text after the first
blank line of a private question as a code block.

The import keys the questions `private:<name>:<id>`. Without a `banks-private/` folder, it reads no private pack
and changes no private question. A `banks-private/` folder with no pack folder in it is an empty private pack: the
import retires all stored private questions.

The import skips a pack folder that it cannot read, and names it in its output with the reason. The stored questions
of that folder stay as they are. A pack folder cannot be read when it has one of these problems:

- no SOURCE file, or an unknown format;
- a data file with an unknown name, or no data file of its format;
- a broken or unreadable file, or a SOURCE or data file over 2 MB;
- a text that is not valid UTF-8;
- a `:`, `\` or file pattern character in its name;
- an id with `:` or `#`, or an id that is there twice;
- an id that gives a key `private:<name>:<id>` of more than 80 characters.

`bin/deploy` copies `banks-private/` from the working copy into the build, so the server gets it.

> **Warning:** a pack that you remove locally is deleted on the server at the next deploy. The dry run lists it.

When you remove the last pack, keep the empty `banks-private/` folder. `bin/deploy` then copies the empty folder,
and the import on the server retires the private questions. Without the folder, the server gets no `banks-private/`,
and its private questions stay live.

Two names are reserved. Both stay git-ignored with the packs:

- `banks-private/doc-links.json`: the doc link map of the links that only private packs have.
- `banks-private/<name>/checks.json`: the answer checks of that pack (never a data file). A `checks.json` that is
  no JSON object skips its folder, like a broken data file.

See [Doc links and answer checks](answer-checks.md) for the format of both files.
