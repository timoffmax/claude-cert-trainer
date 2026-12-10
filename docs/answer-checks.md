# Doc links and answer checks

This page is for maintainers. It explains two optional data sets that a maintainer makes offline:

- the doc link map, which replaces a documentation link of a bank with a checked link;
- the answer checks, which show how sure a review is that a bank's marked answer is right.

The app ships with an empty doc link map and with no check file. The pages then show the link of the bank and no
"AI-checked" panel. The app only reads these files. It never connects to a site and never calls an AI service.

## The allowed hosts

One list of hosts applies to the links of the doc link map and to the evidence links of the answer checks. A link
must use https on one of these hosts, with a plain path, an optional anchor and no query string:

- `platform.claude.com`
- `code.claude.com`
- `docs.claude.com`
- `claude.com` and `www.claude.com`
- `anthropic.com` and `www.anthropic.com`
- `modelcontextprotocol.io`

The list is `DocLinkMapFile::CHECKED_URL_PATTERN` in `src/DocLink/DocLinkMapFile.php`.

The `documentation` link of a bank question does not use this list. It is a plain http(s) link without a query
string, on any host.

## The doc link map

There are two maps:

- `banks/doc-links.json` (tracked): the links of the public packs. It ships as an empty JSON object (`{}`).
- `banks-private/doc-links.json` (git-ignored): the links that only the private packs have.

Each map is one JSON object. The key is the link as the bank gives it:

```json
{
    "https://platform.claude.com/docs/en/old-page": {
        "url": "https://platform.claude.com/docs/en/new-page",
        "status": "redirected",
        "checked": "2026-12-10"
    }
}
```

- The `status` is `ok`, `redirected`, `anchor-missing`, `page-missing` or `unknown`.
- With `ok`, `redirected` or `anchor-missing`, the pages show `url` in place of the link of the bank.
- With `page-missing` or `unknown`, the pages show the link of the bank.
- `checked` is the date of the check, `YYYY-MM-DD`.

No command of the app writes the map: edit the file by hand. A missing file is an empty map. A malformed map stops
the import. The input hash of the import includes the map, so `app:bank:import --if-changed` imports again after a
map change.

## Answer checks ("AI-checked")

An answer check says how sure a review is that the bank's marked answer set is exactly right. The check files are in
two places:

- a public pack: `banks/checks/<pack>.json`, so `banks/checks/claude-architect.json` or
  `banks/checks/claude-developer.json` (no such file ships);
- a private pack: `banks-private/<name>/checks.json` (git-ignored; never commit it).

### The check format

Each file is one JSON object, keyed by the stable key of the question (see
[Stable keys](question-banks.md#stable-keys)):

```json
{
    "claude-architect:D1T1-01": {
        "content_hash": "<question.content_hash at the time of the check>",
        "trust": 92,
        "verdict": "correct",
        "suggested_keys": [],
        "explanation": "The loop runs a tool when `stop_reason` is `tool_use`.",
        "evidence": [
            {"kind": "docs", "url": "https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview", "label": "Tool use overview"}
        ],
        "checked": "2026-12-10"
    }
}
```

| Field | Rule |
|---|---|
| `content_hash` | The `question.content_hash` of the checked question (64 hex characters; the database has it after an import). |
| `trust` | A whole number from 0 to 100: how sure the check is that the marked answer set is exactly right. |
| `verdict` | `correct`, `wrong` or `unsure`. |
| `suggested_keys` | Optional. Answer keys of the right set, only with `wrong` and only when a clear right set exists. |
| `explanation` | 1 to 1,000 characters of plain text; `` `code` `` shows as inline code. |
| `evidence` | Up to 10 entries of `kind`, `url` and `label` (1 to 160 characters). |
| `checked` | The date of the check, `YYYY-MM-DD`. |

The only evidence `kind` is `docs` (the pages show "Docs"). Its `url` must be on [the allowed hosts](#the-allowed-hosts).

### Validate the checks

Run this command after a check file changes:

```bash
php bin/console app:checks:validate
```

Without a check file, the command prints "No answer check files." With check files, it names these problems and
ends with the exit code 1:

- each refused entry;
- each key that no question of the pack has;
- each suggested key that the question does not have;
- a file in `banks/checks/` whose name is no public pack.

An outdated entry is counted, not refused. The command reads the packs as the import does.

### How the import and the pages use the checks

- The import attaches each check to its question. It skips a malformed entry and names it in its output.
- A public check file that is no JSON object stops the import.
- The input hash includes the check files, so `--if-changed` imports again after a change.
- When the question changed after the check (another content hash), the check is outdated. The pages show only a
  short note.
- A quiz can leave out the questions that a current check doubts: the verdict `wrong` or `unsure`, or a trust below
  80. See [Start a quiz](user-guide.md#start-a-quiz).
- No score rule reads a check.

The [user guide](user-guide.md#the-ai-checked-panel) explains the panel, the **Check** filter of the Questions page
and the prefill of the fix form.
