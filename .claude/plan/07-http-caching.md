# 07 — HTTP caching by the version of an object

**Status: draft, to be worked out by whoever takes it.** It starts when stage 4 ([access profiles](https://github.com/redgnar/ignot-storage/blob/main/.claude/plan/06-access-profiles.md)) is merged,
because an answer then depends on the token too. Read `CLAUDE.md` first. The owner decides after the measurement, before anything of block 2 is built.

Both ideas are the owner's, of 2026-12-31:

1. Answers carry headers that let a cache keep every version of an object.
2. A list then brings only ids, and the objects come one by one, most of them from the cache.

## What is there today

- `GET /files/…` has an `ETag`, the hash of the bytes, and answers `304`. Objects, lists and revisions have no headers for caches.
- Every object in an answer says its `revision`, in lists too, for versioned and unversioned types. `select` makes a list as short as one field.
- `GET /objects/{type}/{id}/revisions/{revision}` answers with the content of one version, of versioned types only.

## Block 1: headers

| Address | Proposed | What to watch |
|---|---|---|
| an object | `ETag`, and `304` while nothing changed | an answer with opened references also changes when one of them does, or a dependent object. Either their versions are in the tag, or such an answer has none |
| one revision | kept for long, and not asked for again | the content of an erased object must not live on in a cache. With a long life it does: to be decided by the owner |
| a list | none at first | it changes with any object of the type |

- **The tag has to be found without reading the object**, or a `304` saves only the way back. To be measured.
- **An answer belongs to a profile, its version and the values of the token**, and not to an object alone. A new profile must not get, or confirm, what an old one saw. Only `private` caches at first.
- `select` is part of the address, so it needs nothing.
- A test for each: changed, unchanged, another profile, a changed profile, deleted, erased, on every database.

## Block 2: lists of ids

**To be measured first**, with the 4.5 million objects of the example and through HTTP, with one connection of HTTP/1.1 and with HTTP/2:

- A page of 50 as today, with everything in one answer.
- Ids and revisions, then the missing objects one by one, with a cache that is empty, half full and full.
- The same with ids and revisions, then all missing objects in one request, if that is worth a new way of asking.
- Each with small objects, with large ones, and with references that many objects share, such as units and categories.

Time until everything is there, bytes, and queries in the database. What to expect, and not proven: an empty cache makes 51 requests of one, so small objects lose; large ones, and what many share, win.

**To be decided with the numbers:** whether a list gets a way to ask for ids and revisions only, whether many objects can be asked for by id and revision, or whether documentation of the present way is enough.

## Deliberately left out

- A cache inside the store, or one shared by many callers.
- Telling caches that something changed. `/changes` is there for whoever keeps copies.
