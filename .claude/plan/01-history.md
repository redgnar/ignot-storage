# 01 — stage 2, history

**Status: approved on 2026-12-29.** Requirements: [`docs/prd.md`](../../docs/prd.md), "Objects, revisions and
audit". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when every kept revision of an object, and who wrote it, can be read and restored.

## Asked and built as proposed

The owner had the plan built to its end, and corrects the blocks afterwards.

1. **Who says that a write keeps no revision?** Proposed: the caller, for each write, and a revision is kept unless they
   say otherwise. The alternative is a rule in the definition of the type, which cannot tell a draft saved every
   few seconds from the save that matters.
2. **How is a revision of an older type version restored?** Proposed: it is checked like any other write against the
   active version, and refused with every finding when it does not fit. Nothing is dropped or filled in silently: the caller can
   read the revision, adjust it and write it. The alternative is to run the steps of the migration on it, which can be added in
   stage 5 without breaking anybody.
3. **Does the audit keep values?** Proposed: only the names of the fields that changed. Values are what revisions
   are for, and a second copy would also have to be found and removed by a forced deletion. Given up: on a type that is audited
   but not versioned, and after a write that kept no revision, nobody can say what the value was before.

## Decisions

### The options of a type

- `versioned` and `audited` in the definition, both `false` when left out, so definitions already stored stay what they are.
- `versioned` adds a table. `audited` fills two more columns of the table of changes.
- **They cannot be switched on for a type that exists.** Changing a type is stage 5.

### Kept revisions

- `data_<type>_revisions`, keyed by the object and the number of its revision: the content as JSON, the version of the
  type, who and when, and the number it was restored from.
- **The current state is stored twice**, in the data table and as a revision. Stage 3 needs that: a pinned reference is a
  foreign key to a kept revision.
- `Keep-Revision: false` on a write keeps none. The number still grows, so the kept ones have gaps.
- **The same content sent again without that header keeps the current state**, if it was not kept yet. Drafts are saved
  without revisions, and the final save usually has the content of the last draft. It gets no new revision number and no
  change number, because the object did not change.
- `Keep-Revision` on a type without revisions is refused: accepted and ignored, it would be a false promise.

### Expected revision

- `Expected-Revision: 4` on a write or a restore. When the object is at another revision the answer is `412` and nothing changes. `0`
  means that the object must not exist yet. Without the header the last write wins, as now.
- **Content that is already there is a success, whatever revision was expected.** Otherwise repeating a write whose answer
  was lost would be refused because of its own first attempt.
- A header of our own instead of `If-Match` with an `ETag`: a tag stands for the bytes of an answer, and those will also depend on the
  profile of the caller in stage 4.
- **A write answers with `Object-Revision`**, so that the next one can expect it without a read in between.

### Restoring

- `POST /objects/{type}/{id}/revisions/{revision}/restore`, answered with `204`.
- It is a write with the old content: a new revision with a new number, and no later one is removed.
- **It always keeps a revision**, and before that the current state, if that was not kept. A restore can always be undone.
- Restoring what the object already holds changes nothing, so it can be repeated.

### Audit

- **An entry is a row of the table of changes**, because each belongs to exactly one change. Every change has its number, the
  object, its revision, the operation (`create`, `update`, `restore`) and the time; for an `audited` type also who made it and which
  fields it changed. A table of its own was planned and built first: see the corrections below.
- An entry is written for every change, also when no revision is kept.
- **Reads are not audited**, and neither are refused writes.

### Changes since N

- `GET /changes/{type}?after=N&limit=…`: object, revision, operation and time, in the order of the commits, for every type.
- It says *that* an object changed, not what it holds. An object changed three times is there three times, and the reader fetches
  its current state.
- **A number the type has not reached yet is refused.** It means that the database was restored from a copy or the
  reader asks the wrong store, and an empty answer would hide the changes it is going to miss.

## Blocks

| # | Block | Done when |
|---|---|---|
| 1 | **Keeping revisions** | a write to a versioned type keeps the whole content or, when told so, none, in the transaction of the write |
| 2 | **Reading revisions** | the history of an object is listed, newest first and in pages, and each kept revision can be read |
| 3 | **Expected revision and restoring** | of two writers that expect the same revision one is refused; a restore can be undone |
| 4 | **Audit** | every change of an audited type says who made it and which fields it touched |
| 5 | **Changes since N** | a reader that starts from its last number misses no change while others write |

- **Block 1** also brings the events the aggregate records, postponed from stage 1: from here on there is somebody to read them.
  The repository writes the revision, and later the audit, from what the aggregate recorded.
- **Block 2**: `GET /objects/{type}/{id}/revisions` lists numbers, who and when, without the contents;
  `GET /objects/{type}/{id}/revisions/{revision}` shows one. A revision that was not kept is a `404` that says so.
- **Block 4**: `GET /objects/{type}/{id}/audit`, in pages.
- **Block 5** is tested with several writers at once on PostgreSQL and MariaDB. `make test-scale` also checks that a page of changes and
  a page of revisions are read from an index.

**What the building corrected:**

- **A revision does not carry its change number**, which the PRD asked for. A state kept afterwards would need the number
  of an earlier change, and nothing reads it: the number of the revision already orders the history of an object.
- `Keep-Revision: false` is accepted for a type without revisions, because nothing is promised that is not kept.
- **The refusal of a revision that does not fit the active version comes with stage 5.** Until then a type has one version, so
  the case cannot be built or tested.
- **The audit lost its own table.** It repeated the object, the operation and the time of the change with the same number, and was
  written while every other write to the type waits. In one table a write needs one insert less, and the audit of an existing type
  can be switched on without a new table. Given up: the two cannot be trimmed apart.
- **Every change keeps the number of the revision it made**, audited or not, so that a reader of the changes can tell whether it has that state already.

- **The table of revisions has its whole shape from block 1**, with the number a revision was restored from, which only block 3
  writes. The review found that a type defined between the blocks would otherwise have failed after the third.
- **An answer with changes has no `next`, but `last` and `more`.** Its reader keeps `last` between runs, also when there is nothing
  new, and `null` on the last page would have taken it away. An empty page does not have to be the end once access rules leave
  rows out, so `more` says it.
- **`last` is a text to be sent back as it is.** The refusal of a number not reached does not protect a reader after the database
  is brought back from a copy: new changes soon pass the old number. A mark of the copy can be put into the text later without
  breaking anybody. Until then the readers have to be told.
- **`after=latest`** was missing: a new reader would have had to go through every change ever made.
- **A restore is told as a `restore`**, not as an `update`. Readers have to cope with operations they do not know anyway.
- `make test-scale` got a type of its own for the history: a thousand objects with a thousand changes each.

Every block runs its tests on all three databases, and brings its documentation and the corrections of the PRD with it.

## What the later stages have to mind

- **Stage 3**: whatever deletes objects of several types takes the numbers of their changes in a fixed order of types, or two such
  deletions can block each other. A forced deletion has to say whether the changes of the object stay: they hold who made them.
- **Stage 4**: revisions are JSON, so rules compiled to conditions on columns do not reach them. The audit names fields that the
  caller may not see, and restoring needs a rule for them.
- **Stage 5**: a write reads the type before its transaction, so one that began before a cutover could still go to the old table. A
  migrated object must not count as kept because its revision was kept in the old shape. When the audit of a type is switched on,
  its earlier changes have neither an author nor fields, and its reader has to leave them out.

## Left out

- **Switching the options on for an existing type**, and reading a revision with the definition of its own version: stage 5.
  Until then a type has one version. The version is stored with each revision from the start.
- **Trimming revisions.** The PRD forbids it.
- **Comparing two revisions.** A client can read both.
- **The audit of a whole type or of one caller.** It needs indexes of its own; add it when somebody asks.
- **Forced deletion**, which also removes revisions: stage 3, with the other rules of deletion.
- **Who may read the history.** There is no access control before stage 4, and masks will have to cover revisions as well.
