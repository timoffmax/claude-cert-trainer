# Roadmaps

One file per certification: `<code>.yml` (`ccar-f.yml` for "Claude Certified Architect - Foundations", `ccdv-f.yml`
for "Claude Certified Developer - Foundations"). The code is the value of `App\Enum\Certification`. The roadmap
page (`/roadmap`) shows the file of the certification that the signed-in user selected. The app only links to the
pages: it never connects to them.

Each user marks a step as done on the page. The app stores a mark per user, certification and item key (the table
`roadmap_tick`). The user guide describes the page: docs/user-guide.md "The roadmap".

The courses, the exam guides and the certification pages are Anthropic's own material on Anthropic's sites. This
app is unofficial: it is not affiliated with or endorsed by Anthropic.

## Format

```yaml
certification: ccar-f            # the code of the file name
stages:
  - key: core                    # 1-64 lower-case letters, digits or hyphens; unique among the stages
    title: Core courses          # 1-120 characters
    optional: true               # optional key; such a stage does not count in the overall progress
    items:                       # at least one
      - key: core-first-course   # same rule as a stage key; unique among all items of the file
        title: 'First course'    # the title as the linked page writes it
        url: https://academy.claude.com/courses/first-course
        access: public           # public | partner (needs a Claude Partner Network account)
        minutes: 90              # optional key, 1-6000; leave it out when the source states no duration
        summary: 'One short sentence.'   # optional key, 1-200 characters
  - key: practice
    title: Practise in this app
    kind: practice               # exactly one such stage, without items: the page builds its rows
```

## Rules

- A key never changes after it ships: the stored marks of the users point at it. A mark of a removed key counts
  nowhere.
- A link is a plain `https` link (no credentials, port, query or anchor) to a host of
  `App\Roadmap\RoadmapRules::LINK_HOSTS`. That list holds exactly the hosts that the files use.
- `access: public` means that the linked page opens without an account. `access: partner` means that the page is on
  the Partner Academy and needs an account of a Claude Partner Network organisation.
- A course is in one stage only: the first stage of the official path that lists it.
- `minutes` is the duration that the linked page or its catalogue states. Never estimate one.
- Every certification has a file, and `roadmaps/` holds no other `.yml` file.
- Never put a roadmap file into `banks/<pack>/`: the import reads each `.yml` file there as a domain file.
- `App\Roadmap\RoadmapLoader` checks the format, the keys, the link hosts and that no link is in the file twice;
  `tests/Roadmap/CommittedRoadmapTest.php` runs it on each file. It cannot check that an `access` mark is true.
- `bin/deploy` ships only tracked files, so commit a new roadmap file before a deploy.
