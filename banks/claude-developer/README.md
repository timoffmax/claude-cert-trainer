# Claude Developer questions

Questions written for claude-cert-trainer for the exam "Claude Certified Developer - Foundations" (CCDV-F). The
sources are the objectives of the public exam guide v1.1 and the live Anthropic documentation. The questions are
GPL-3.0-or-later, like the project. Anthropic did not review them. They are no real exam items.

The questions of the exam "Claude Certified Architect - Foundations" (CCAR-F) are in
[banks/claude-architect/](../claude-architect/README.md).

## Files

One YAML file per exam domain (`*.yml` or `*.yaml`). The file name gives the exam domain. An unknown file name stops
the import, and a file of another certification's domain is left out and counted as invalid. Use these names:

| File | Domain | Objectives |
|---|---|---|
| `dev-agents-workflows.yml` | 1. Agents and Workflows | 3 |
| `dev-applications-integration.yml` | 2. Applications and Integration | 4 |
| `dev-claude-code.yml` | 3. Claude Code | 2 |
| `dev-eval-testing-debugging.yml` | 4. Eval, Testing, and Debugging | 2 |
| `dev-model-selection.yml` | 5. Model Selection and Optimization | 3 |
| `dev-prompt-context.yml` | 6. Prompt and Context Engineering | 4 |
| `dev-security-safety.yml` | 7. Security and Safety | 3 |
| `dev-tools-mcp.yml` | 8. Tools and MCP | 3 |

The list is `SourceTopicMap::FILE_TOPICS` in `src/Bank/SourceTopicMap.php`. The names start with `dev-` because a
file name is unique over all certifications.

## Format

```yaml
categories:
  - name: "1.1 Architecture and runtime selection"   # the objective that the pages show
    questions:
      - id: "D1O1-01"                     # unique and stable: the stable key is "claude-developer:<id>"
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

- Name each category after one objective of the exam guide: its number and a short title, for example
  "1.1 Architecture and runtime selection". The statistics page groups the results by this name.
- The exam guide lists the objectives of a domain without a number. The numbers ("1.1", "1.2") are ours: the domain
  number and the position of the objective in the guide.
- Build an id from the domain, the objective and a number: `D1O1-01` is question 01 of objective 1.1.
- An id is unique across the eight files.
- Never change the `id` of a published question: a new id is a new question, and the old one is retired.
- Mark one or more answers `correct: true`. The import skips a question without a correct answer.
- Give each question an `explanation` and a `documentation` link.
- `documentation` is an absolute http(s) link without a query string. The pages do not show another link.
- In a question or an answer, `inline code` shows as code. To show a code block, write the question as a YAML block
  text (`question: |`) and put the code between two fence lines of three backticks.
- Set the SOURCE `version` line to the date of the change when you edit a file.

docs/question-banks.md "Question banks" has the rules of the import (stable keys, duplicates, private packs).
