# ignot-storage — agent guide

**What the code does now is described here and in `README.md`** — those two are kept current.
`.claude/plan/` is the record of how it got here: the decisions, their reasons, and what each
stage changed, in the words of the time. Read plans for *why*, not for *what is*.

## Language

All code, comments, documentation, commit messages: **English**. Conversation with the user: Polish.

## Domain model (do not re-litigate)

`docs/prd.md` holds the agreed requirements and `.claude/plan/00-roadmap.md` the order they are
built in. A rule moves here once code keeps it, and is not reopened in passing.

- **No table grows with the objects of more than one type.** The registry of objects, their changes and
  everything later kept about them are generated for each type.

## How we work

- **A larger piece of work starts with a plan** in `.claude/plan/NN-name.md`, read and corrected by
  the owner before anything is built. It says what is decided and why, what it gives up, and what
  is deliberately left out.
- **When it is built, the plan gets a closing section: what the building corrected.** Reversals are
  recorded next to the thing they changed, not tidied away.
- **Work with no plan leaves no trace of why it happened.** A session that did such work ends with
  a session record in the same directory: an index of its blocks, and the reasons that have no
  other home.
- **Take a correction as a design input.** When the owner reverses a decision, look for the better
  rule behind it rather than patching the wording.
- **Measure before writing a sentence.** Check a claim against the running system, not by reading
  the code. A claim made in passing is still a claim.
- **Read the library rather than reasoning about it.** `vendor/` settles in minutes what a failing
  deployment would settle later.
- **Prove a regression test is not a tautology**: run it with the fix removed and see it fail.

## Executing a plan

- **One block of a plan is one branch and one merge request**, ready to merge: green pipeline,
  documentation and tests included, nothing left "for later" that the block promised.
- **Review and fix in a loop, three rounds at most.** A round is: a reviewer that did not write
  the code reads the diff, the remarks are triaged, the real defects are fixed together. Stop as
  soon as a round finds no real defect.
- **After the third round, if real defects are still being found, stop and ask** whether to go on,
  listing what is open. Do not start a fourth round unasked, and do not call the block ready.
- Remarks are triaged, not obeyed: fix what a user of the code could hit, reject the rest with a
  one-line reason in the merge request.
- `make ci` is green before every push, and the pipeline is green before the merge request is
  reported as ready.
- **Merging is the owner's.** The next block starts from the merged `main`.

## Design principles

The shape of this codebase is **hexagonal architecture with DDD elements**: a model that
knows nothing about the outside, ports declaring what it needs, adapters filling them, and
use cases as the only entry into a transition.

- **DDD**: an aggregate owns its invariants and transitions, value objects carry the rules a
  primitive cannot, exceptions are the vocabulary of refusal, and a repository is an interface the
  domain declares — never a persistence detail leaking upwards. The ubiquitous language is what
  the code is named after.
- **DRY**: one place per rule. A write never answers with the document a `GET` already serves —
  a second copy is a second truth.
- **YAGNI**: the domain model says no on purpose. Do not add a seam, an abstraction or a config
  knob for a case nobody asked for; add it when the second caller appears.
- **SOLID**: one action per endpoint and one `__invoke` per use case (S); a catalogue grows by
  adding a variant, not by editing a switch (O); adapters are substitutable behind their port,
  which is what lets the unit suite run on fakes (L); ports stay narrow — a use case that needs a
  transaction does not receive an entity manager (I); every layer depends on interfaces it
  declares itself, and the service configuration is the only place an implementation is named (D).

## Architecture ground rules

Four layers, and the dependency arrows only ever point inwards:
**UserInterface → Application → Domain**, with **Infrastructure → Domain, Application**.
Deptrac enforces it, including what the inner layers may lean on: a dependency in no layer is
*uncovered* rather than a violation, so third-party code needs layers too.

- **A controller is one action**: a class with `__invoke()`, named after what it does. Never group
  endpoints to share a constructor.
- **Ports are declared where they are needed and implemented outward.** The domain declares what
  the model needs to keep its own rules; the application declares what a use case needs. Nothing
  above Infrastructure names an implementation class.
- **The domain speaks in value objects, not primitives.** No `string` and no `array` in the public
  face of the domain or of a port: a text is a type of its own (`TypeName`, `FieldName`), so that one
  cannot be passed for another, and a list is a typed collection that checks its elements and keeps
  the rules about them as a whole. A number with a limit is a type of its own too
  (`DecimalPrecision`, `PageSize`). A `bool`, a count, and an array that never leaves a method stay as they are.
- **A class name says what it belongs to when read alone**, without its namespace: `MajorVersion` and
  `ChoiceOption`, not `Major` and `Option`.
- **A value object is the last guard, not the report.** It throws on the first thing wrong; the full
  list of findings, each at its pointer, comes from the validation before it. Both read the rule from
  one place.
- **The aggregate owns its transitions and refuses what breaks them.** A caller cannot skip the
  check: it is an invariant, not a courtesy.
- **The aggregate is not an entity.** The ORM maps a row with no behaviour, never the model; both
  directions of the translation live in the repository adapter, and a round-trip test catches a
  half-mapped field.
- **A use case orchestrates, it does not decide.** It opens the transaction and takes the locked
  read, so the state checked cannot change before the write. Re-checking a rule the model already
  keeps duplicates it.
- **Transitions record what happened** as past-tense events, and the write follows the record. A
  refused transition records nothing.
- **Exceptions live in `Exception/` next to the layer that raises them**, carry the id they are
  about, and say nothing about HTTP.
- **One error format**: RFC 9457 `application/problem+json`, mapped in a single place. A new
  exception nobody mapped fails loudly.
- **A finding points at the thing that is wrong**, never at what surrounds it, and every
  independent complaint is in the one answer.
- **Requests arrive as DTOs**, validated at the boundary — never read `Request` directly, never
  hand-roll envelope validation.
- **A write never answers with the thing it wrote.** A creation returns the id and a `Location`;
  a use case returns `void` or an identity, never the aggregate.
- **Persistence stays platform-neutral**: portable column types, moments in UTC, migrations built
  through the schema API rather than raw SQL.
- **A cached artifact is only as current as the code that derived it.** Clearing the cache is part
  of a change to the rules behind it, not an afterthought.

## Comments

Code explains itself: prefer a better name, a smaller method or a value object to a comment.

- **Comment only what the code cannot say**: a trap, a constraint from outside, a decision against
  the obvious. None is the normal case, and **three lines is the maximum**.
- **Describe only the code it stands on**, never what happens in another class, file or system.
- **Never explain the change.** A comment has to make sense to somebody who did not see the diff;
  why something was changed belongs in the commit message and the merge request.
- The same holds in every file: YAML, Makefile, Dockerfile, CI. PHPDoc that PHPStan needs and the
  GIVEN / WHEN / THEN markers are exempt.

## Testing (PHPUnit)

- **While working, run the narrowest thing that covers the change**, picked by what was changed.
  When a change reaches further than expected, widen once to the suite that covers the callers
  rather than re-running everything each time.
- **`make ci` once, at the end** — the final gate, not the loop.
- Every functionality gets a test; bodies follow **GIVEN / WHEN / THEN** comments; method names
  describe behavior; error-path tests assert the pointer and the error code, not only that
  something was refused.
- Tests mirror `src/` under `tests/`, layer for layer. Suites: `unit` (Domain, Application — no
  kernel, no DB, in-memory fakes of the ports) and `integration` (Infrastructure, UserInterface —
  the kernel), `storage` (one set of tests run against every kind of file storage) and `conformance` (one set of tests run against every supported database). A
  conformance test drops what it creates: MariaDB commits on DDL, so rollback cannot be relied on.
  The suite starts by dropping every table, so it is only ever pointed at a database of its own.
- **`make test-scale DB=…` is run by hand**, after a change to the queries, the indexes or the tables of a type: it
  fills a type with a million objects, another with a million changes, and checks that every page is read through an index.
- **A fake may never be more permissive or stricter than production** — the unit suite would agree
  with the bug.
- **Test both sides of every boundary**: the refused side alone leaves the limit itself unpinned.
- **A fixture that cannot be rolled back is deleted by the test that planted it**, the way the
  product deletes it.
- **An escaped mutant is a question about the code first**: a missing case or a redundancy, and
  only then a missing test.
- **When the same mistake is made twice, write an invariant test** that walks every place it could
  happen, rather than another test beside one of them.

## Quality gates (all must pass before any commit)

**Hard rule: run `make ci` before declaring any task done; a task with a red `make ci` is not
finished.** The one exception is a change that touches **only Markdown or comments**. A change set
that mixes prose with code is a code change.

Every tool runs through a make target, inside the pinned Docker image — never call phpunit,
phpstan, composer or `bin/console` directly, and never on the host. If an isolated run has no
target, add one rather than reaching for a raw command. `make ci` covers code style, static
analysis, layer boundaries, every suite, mutation testing over the domain, and the dependency
audit. **The pipeline only calls make targets**: everything in `make ci` on the lowest supported PHP,
split into two jobs, and `make check` (the same without the coding standard and mutation testing) on the next one. A gate that is not in `make ci`
does not exist.

PHPStan: level `max` with strict rules, no baseline, no `@phpstan-ignore` unless truly unavoidable
(then explain why). Formatting is php-cs-fixer's job; every PHP file starts with
`declare(strict_types=1);`.

## Where documentation goes

Putting something in the wrong place is how two documents start disagreeing:

| File | Holds |
|---|---|
| `docs/prd.md` | the requirements as agreed |
| `README.md` | what this is, the domain model, setup, links to the rest |
| `docs/type-definition.md` | everything somebody needs to describe a type; `DocumentedDefinitionTest` holds its example and its kinds to the code |
| `docs/writing-objects.md` | everything somebody needs to write an object; `DocumentedObjectTest` does the same for it |
| `docs/reading-objects.md` | everything somebody needs to read objects; `DocumentedObjectTest` holds its example to the code |
| `docs/access.md` | everything somebody needs to set up an access profile and to ask for a token; `DocumentedAccessTest` holds its examples and its words to the code |
| `examples/contract-register/` | a client of the store: it speaks HTTP only and shares no class with `src/`; what it does and how it is started is in its `README.md` |
| `docs/architecture.md` | everything somebody needs to work on it: layers, storage, gates, operations |
| `.claude/plan/` | why it is the way it is |
| this file | the rules the code and the agent keep |

- Generated documentation is never edited by hand.
- **Nothing in the pipeline reads Markdown**, so a document that claims to list everything of some
  kind gets a test holding it to the code.

## Repo conventions

- **No reference to any project outside the `ingot`/`ignot` family**, in code, comments, documents
  or commit messages. Third-party packages the code uses are not projects in this sense.
- **Never commit or push on your own initiative** — finish with a green `make ci`, report,
  and leave git to the user unless explicitly asked in the current conversation. Being asked to
  execute a plan block is being asked: it covers that block's branch, commits, pushes and merge
  request, never a push to `main` and never the merge.
- **Never add `Co-Authored-By` (or similar) trailers** to commit messages.
- **`composer.lock` is committed.** `make install` obeys it, `make update` is the deliberate act of
  moving it, and the new lock goes in the same commit as whatever needed it.
- Do not commit `vendor/`, `var/`, caches or `.idea/`.
- **`.env` is not in the repository; `.env.dist` is.** Every variable is documented there with a
  value a development machine can use, and **nothing in it may be a real secret**.
