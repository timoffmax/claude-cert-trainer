# Claude Architect questions

Questions written for claude-cert-trainer for the exam "Claude Certified Architect - Foundations" (CCAR-F). The
sources are the task statements of the public exam guide and the live Anthropic documentation. The questions are
GPL-3.0-or-later, like the project. Anthropic did not review them. They are no real exam items.

The questions of the exam "Claude Certified Developer - Foundations" (CCDV-F) are in
[banks/claude-developer/](../claude-developer/README.md).

## Files

One YAML file per exam domain (`*.yml` or `*.yaml`). The file name gives the exam domain. An unknown file name stops
the import, and a file of another certification's domain is left out and counted as invalid. Use these names:

| File | Domain |
|---|---|
| `agentic-architecture.yml` | 1. Agentic Architecture & Orchestration |
| `tool-design-mcp.yml` | 2. Tool Design & MCP Integration |
| `claude-code.yml` | 3. Claude Code Configuration & Workflows |
| `prompt-engineering.yml` | 4. Prompt Engineering & Structured Output |
| `context-management.yml` | 5. Context Management & Reliability |

The list is `SourceTopicMap::FILE_TOPICS` in `src/Bank/SourceTopicMap.php`. A file name is unique over all
certifications.

## Format

```yaml
categories:
  - name: "1.1 Agentic loops"            # the task statement that the pages show
    questions:
      - id: "D1T1-01"                     # unique and stable: the stable key is "claude-architect:<id>"
        type: "single"                    # optional; "true-false" keeps the answer order
        question: "Which stop reason tells the loop to run a tool?"
        answers:
          - { value: "tool_use", correct: true }
          - { value: "end_turn", correct: false }
        explanation: >-
          Plain text. A blank line starts a new paragraph; `inline code` shows as code.
        documentation: "https://platform.claude.com/docs/en/build-with-claude/handling-stop-reasons"
        # out_of_scope: true              # optional: the import skips the question
```

Rules:

- Name each category after one task statement of the exam guide: its number and a short title, for example
  "1.1 Agentic loops". The statistics page groups the results by this name.
- Build an id from the domain, the task statement and a number: `D1T1-01` is question 01 of task statement 1.1.
- An id is unique across the five files.
- Never change the `id` of a published question: a new id is a new question, and the old one is retired.
- Mark one or more answers `correct: true`. The import skips a question without a correct answer.
- Give each question an `explanation` and a `documentation` link.
- `documentation` is an absolute http(s) link without a query string. The pages do not show another link.
- In a question or an answer, `inline code` shows as code. To show a code block, write the question as a YAML block
  text (`question: |`) and put the code between two fence lines of three backticks.
- Set the SOURCE `version` line to the date of the change when you edit a file.

docs/question-banks.md "Question banks" has the rules of the import (stable keys, duplicates, private packs).
