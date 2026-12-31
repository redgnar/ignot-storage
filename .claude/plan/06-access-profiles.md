# 06 — access profiles: who sees which objects and which fields

**Status: built.** Changed to access tokens on 2026-12-31, as the owner described them, with two doors, and approved the same day. Requirements: [`docs/prd.md`](../../docs/prd.md), "Profiles". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when two callers with different profiles send the same request and get different objects and differently masked fields, and when a test that walks every endpoint finds no way to learn what a
profile keeps back.

## What it is

A profile is set up once. It says, for each type, which objects can be reached and what is seen of them:

```json
{
  "description": "Looks after the contracts of one unit.",
  "parameters": ["unit"],
  "types": {
    "contract": {
      "filter": "unit == given.unit and status != 'draft'",
      "classifications": {"internal": "show"}
    },
    "counterparty": {
      "classifications": {"internal": "show", "pii": "mask"},
      "fields": {"name": "show", "born_on": "hide"}
    }
  }
}
```

- **What is not named is not there.** A type without a rule does not exist for the profile, and a field whose classification has no rule is hidden. So a field added later with a new classification is
  hidden until somebody decides about it.
- **`filter`** is a filter as in a list, checked against the type when the profile is saved.
- **`show`, `mask` or `hide`** for each classification, and for a single field where it differs from its classification.
- **A profile is replaced as a whole** with `PUT /profiles/{name}`, and holds from the next request.

### Access tokens

An application asks for a token before somebody reads, and gives the values the profile leaves open:

```http
POST /access-tokens

{"profile": "unit_worker", "values": {"unit": "0195…"}, "actor": "u-17", "valid_for": 900}
```

- **The token stands for the profile, its values and the person** the audit names. Whoever holds it can change none of them, so it can be given to a browser. That is what a header with the name of a profile could not offer.
- **The request for a token names no fields and no masks.** They are in the profile. A value that is missing, that the profile does not know, or that does not fit the field is refused with a finding.
- **Every token ends**: after 15 minutes unless the application says otherwise, and after 24 hours at the latest. An expired one is `401`.
- **It is sent as `Authorization: Bearer …`.** For a redirect, an application asks for a token for one file: `"only": {"type": "contract", "id": "0195…", "file": "scan"}`. Only such a token is taken from the address, because
  addresses end up in logs and in the history of a browser. It ends after 60 seconds, and 5 minutes at the latest.
- **A token is a random text, and the database keeps only its hash.** So it says nothing to whoever sees it, and it can be withdrawn with everything that was issued for a profile. The nightly command removes the expired ones.

## Decided by the owner

All three on 2026-12-31, as proposed. The access tokens came after them: the value of a parameter is given when a token is asked for, and not in a header with each request.

1. **What happens to a request that names no profile?**
   - **It is refused, always (proposed).** Whoever may see everything says so with a profile that shows everything. A forgotten header then never opens the store. Every client has to send one more header,
     the example too.
   - It sees everything, as today. Nothing changes for those who use the store now, and one forgotten header shows all personal data.
2. **What may somebody write who does not see everything?** First decided: they may, and what they do not see stays as it was. Then the owner asked whether links should write at all, and agreed that
   they should not.
   - **Only applications write, at the management door, without a profile (proposed).** An application changes the whole object for its users, and decides itself what each of them may change. It has to read the object with a token
     that shows everything first: a mask it had read would be written as the value. The documentation says so, and nothing in the store can notice it.
   - Whoever holds a token writes with it, and hidden fields stay. That needs a block of its own, and opens writing to browsers.
3. **Can a profile get values from the caller?** "The contracts of my unit" differs from person to person.
   - **Yes, by name (proposed)**: the profile says `unit == given.unit`, and the application gives the unit when it asks for a token. One profile serves all units.
   - No: a profile for each unit. Nothing new in the filter, and hundreds of profiles that differ in one value.

## Two doors

Whoever can ask for a token can ask for any profile, so that must not be possible for a browser. The owner thought of the network and a port of its own, and of other ways to be added as adapters.

- **The same image is started twice, each with a port of its own.** The setting `DOOR` says which one it is, and not a header or an address, which a caller could choose:

| Door | Who reaches it | What it answers |
|---|---|---|
| `public` | browsers and whoever holds a token | only reading: objects, files, and the definitions the token shows |
| `management` | applications, inside the network | everything: reading, writing, deleting and restoring objects, uploading files, `/access-tokens`, `/profiles`, defining types |

- **Without the setting it is the public door**, so a mistake closes something instead of opening it. There, everything that belongs to the management answers `404`.
- **On both doors reading needs a token.** One way, one set of tests. Writing needs none: it is done by the applications that run the processes, never by a link or a browser.
- **No path of its own for the management.** An object is read and written at the same address, so a prefix would mean two addresses for one thing. The port separates them. An installation with one port and a gateway needs one
  rule: from outside, only `GET` on `/objects`, `/files` and `/types`.
- **Who asks for a token is a port with adapters** (`TrustedCallers`). The first believes everybody who reaches the management door. The second takes a key for each application, for an installation whose
  network is shared. More, such as certificates or the tokens of a login service, come when an installation needs them.
- **Every address belongs to one door**, and a test over all routes fails for one that names none. `ingot-forms` keeps its groups of addresses the same way, and leaves the rest to a gateway. Doors and tokens could be
  taken over there later. This plan does not touch it.

## Decided here, unless the owner objects

- **One profile for a request.** Two at once would need a rule for what wins.
- **The store still does not know people.** The application logs them in and says in the token who they are. The PRD says that a profile arrives with each call; block 1 changes that sentence.
- **Defining types and profiles is not covered by profiles.** It is possible at the management door only.
- **Two masks to start with**: the last four characters of a text with at least eight, and the year of a date. Every other value is masked as a whole. An object says in `masked` which of its fields are,
  so that nobody takes a mask for the value or for a missing one.
- **Hiding and masking happen in the SQL**, as the PRD asks: the value never leaves the database.

## Where something could leak

This table is the heart of the stage. Each row gets a test on every database.

| Way | What the profile gets |
|---|---|
| one object, a list | an object outside the filter does not exist: `404`, and it is not in a list |
| filter and order | a hidden or masked field is an unknown field, with the same words, otherwise the value could be guessed by asking |
| an opened reference | under the rules of its own type. One that is not visible is its id and nothing else |
| dependent objects, `referrers` | only what is visible |
| a deletion that is refused | everything that is in the way: only trusted applications delete, without a profile |
| an address with a token for a file | that file and nothing else, until the token ends |
| a file, and what is known about it | nothing when the field is hidden or masked, or the object is not visible |
| revisions | under the same rules, if the object as it is now is visible. Of a deleted object only for a profile without a filter on that type |
| audit | the names of hidden fields are left out |
| `/changes` | only for a profile without a filter on that type. Otherwise it would name objects the profile cannot see, or be silent when one leaves its view |
| `GET /types` | types and fields that are not visible are missing |
| writing, deleting, restoring, uploading | nothing at the public door, with or without a token |

## Blocks

1. **Profiles and tokens**: the document with a finding at each wrong entry, `PUT`, `GET` and `DELETE /profiles/{name}`, a list; issuing, checking and ending tokens; the two doors and both adapters; the tables, documentation. No request for an object uses them yet.
2. **Rows**: a token with every request, types and objects that are not visible, on every way of reading. A profile that hides or masks something is refused for reading until block 3, so that no half of it can be used.
3. **Fields**: hidden and masked ones, in content, `select`, filters, order, revisions, audit and definitions.
4. **Proof**: a test that takes every route of the service, so that a new endpoint fails it until somebody says what it shows; the example with a profile for a unit and one for an auditor; the time
   of a list with and without a profile at 4.5 million objects; a review by three reviewers.

## What it gives up

- **The token and its profile are read with every request**, one small query more. An application has to ask for a token first, and again when it ends.
- **A filter of a profile is part of every list**, so it can make one slow. A [lookup](05-lookups.md) that begins with the field of the filter helps.
- **On MariaDB, a profile whose filter is an entry of a list that most objects have can be refused with `503`** when somebody orders by another field. The first page of a million objects by date, by the way of looking for
  the entry:

  | | 900 000 objects have it, from the entries | for each object | 50 objects have it, from the entries | for each object |
  |---|---|---|---|---|
  | PostgreSQL | 0.01 s | 0.01 s | 0.02 s | 2.3 s |
  | MariaDB | 5.2 s | 0.01 s | 0.01 s | 6.8 s |
  | SQLite | 1.7 s | 0.01 s | 0.01 s | 0.4 s |

  No way is fast for both, so it stayed as it was, from the entries. PostgreSQL is free to turn that around by its statistics, and does. `EXISTS` is the same as `IN` for MariaDB.
- **A page takes longer where more is left out**, so somebody who measures can guess that there is more. This is accepted.

## Deliberately left out

- Users, groups, logging in, and which user has which profile.
- Rules through a reference, such as "contracts of counterparties from Lublin".
- A mask written by the author of a profile.
- Who has read what. The audit is about changes.

## What the building corrected

### Block 1

- **A key needs a header of its own.** The plan did not say how an application shows it. `Authorization` is taken by the token at the same door, so it is `Application-Key`.
- **A profile is one document in one table.** The PRD had a second table for the rules of each type. Nothing asks for a single rule, and a profile is replaced and read as a whole.
- **Without a setting the management door does not start.** `DOOR` closes when it is forgotten, and `TRUSTED_CALLERS` has no default either: "everybody" has to be said.
- **`/changes` is not at the public door.** The table of doors names objects, files and definitions, and the table of leaks a rule for `/changes`. The narrower one was taken. A profile without a filter could
  read it at the management door.
- **A classification no field has is accepted**, unlike an unknown field. It hides nothing that would otherwise be seen, and classifications have no list to be checked against.
- **Of a field in a structure nobody sees more than of the whole.** Both have a classification, and the first version did not say which one counts. The stricter does, the whole can be named in `fields`
  too, and a rule that would show more is refused. Found by the review.
- **A repeated key is refused.** JSON keeps the last one, so a second entry for a type took the filter of the first away without a word. Found by the review.
- **Fields are named in the notation of filters**, such as `phones.note`.
- **A file in a list cannot be the one of a token**, because the field alone does not say which one.
- **A parameter is reported as unused only when every filter could be read.** Otherwise a mistake in a filter would bring findings that are not true.

Left for block 2:

- A profile can change after a token was issued, so a token may lack a value, or have one that no longer fits. Such a token has to be refused, not read without the condition.
- The definition of a type can change after a profile was saved. A filter that cannot be read any more has to close the type.
- An unknown, withdrawn or ended token is refused by one exception. It has no HTTP status yet, because no endpoint can meet it.

### Block 2

- **A profile opens a type only when it shows every field of it.** The plan said so for a profile that hides or masks. A classification without a rule hides too, so it counts as well. It is judged for each type, so the
  other types of the profile can be read.
- **401 asks for another token, and 403 for another profile.** A value that is missing or no longer fits since the profile was changed is `401`, because a new token can have it. A filter that no longer fits its type is
  `403`: every token of the profile would fail alike.
- **A filtered profile gets `404` for a deleted object, and nothing of its files.** The row the filter would look at is gone, so nothing says whether the object was one of theirs. `410` would confirm that it was there.
- **A deletion that is refused still names everything.** The table of leaks wanted it narrowed to what is visible. But a deletion is for trusted applications, which have no profile to narrow it by, so the row was corrected.
- **A reference to a type without a rule cannot be told from a broken one by guessing.** The refusal of a filter or a cursor used to name the type, and to accept its address. Now both take only an id there.
- **What a `select` asks of a type without a rule is passed over**, not refused, so one request serves several profiles.
- **The referrers of a request are read as a list is**, with its limit of time and in one snapshot. So they can be refused with `503`, which they could not before.
- **The access log had to go.** RoadRunner writes whole addresses, and a token for a file stands in one.
- **`GET /types` names types that are shown in part**, although `GET /types/{name}` refuses them. The rule about fields needs every definition, and block 3 makes the refusal go away.
- **A condition on a list has two forms.** In a list of objects it starts from the entries that match. Where the objects are known already it looks at their entries only: SQLite collected all that match again for
  every owner, 13 seconds for the dependents of 100 of them in a million, and now 0.1.

### Block 3

- **The type itself is cut, and not each answer.** A `VisibleType` has a type without the hidden fields, in which a `MaskedField` stands for a masked one. The queries, the parsers and the definition were given that type
  already, so they needed no check of their own. What cannot be compared is a class of its own and not a flag somebody would have to ask for.
- **Revisions are masked in PHP.** They are one JSON document, and three databases take one apart in three ways. It is done where the document is read, and `FieldsTest` holds both ways to the same result.
- **`masked` is beside the content, with a pointer to each value.** An opened object has no place for a member that could not be a field of its type, so one list covers all of them.
- **A missing value shows as missing, also behind a mask.** `mask` is described as "that there is one". Telling them apart is what `masked` is for, and whoever wants to keep that back hides the field.
- **A mask on a list does not say how many entries it has.** The plan left it open, and a number is something that is known about them.
- **Nothing is left of a structure or a list when each of its fields is hidden.** An empty one would say that it is there, and an entry of which nothing is seen would be counted.
- **A profile that shows no field of a type at all gets `403`.** An object of nothing but an id would need a read of no field.
- **What points somewhere through a hidden field is looked at before its type is.** Otherwise the refusal of that type would say that something points there.
- **A lookup with a hidden or masked field is missing from the definition**, because it names the field.
- **The audit names a structure when only a hidden field in it was changed.** It has the names of whole fields only. Leaving the structure out would keep back changes that can be seen. An entry of hidden changes alone stays, without names: the
  number of the revision says as much.
- **`GET /types` still does not read the definitions**, so it names a type with a rule that shows none of its fields.
- **Masks cost nothing that can be measured**: a page of 50 with a text, a number, a reference, a structure and a list masked took 25 ms on PostgreSQL and 28 ms on MariaDB, and 26 and 29 ms with everything shown.
- **The number of characters is that of code points**, which all three databases and PHP count alike. An accent that is a character of its own counts, so at least a half of what is seen stays hidden, but not always four letters.
- **Entries of which every field is hidden are left out by the query, and not after it.** Skipped afterwards they still counted against the 100 000 values of an answer, so a refusal said that they were there. Found by the review.
- **The cut of a revision relies on one definition, the present one.** `DbalRevisionReader` gives `ObjectContentParser::shown()` the fields of the `VisibleType`, and `DbalAuditReader` compares the names of an entry with them.
  What that means for stage 5 is [below](#for-stage-5).

### Block 4

- **One list says what each route shows**: `tests/EveryRoute.php`. The tests of the use cases and of single ways stay beside it, because a comparison of whole answers does not say what went wrong.
- **A route that answers without a token is held to something too**: it may only name what it was sent. Before, a `POST` that reads would have passed at the management door.
- **Two things differ between the two worlds, and are left out of the comparison**: a visible reference to a hidden object still shows its id, and a change of hidden fields alone still adds a revision. Both are documented.
- **The example has three profiles and not two.** Forms are open only to whoever sees everything they write, and neither the staff of a unit nor an auditor does. So the profile for everything stays, and is the one that edits.
- **The staff of a unit see no addresses, terms and issues.** Those have no unit of their own, and a rule through a reference is left out of this stage on purpose. A real register would repeat the unit in them.
- **A mask is an object in the example, and cannot be encoded.** So writing one back is an error in the program, and not a matter of remembering.
- **The example has no field with a file**, and its store has the management door only. That an address opens one file at the public door is shown by `EveryRouteTest`.

**Measured** through HTTP on a copy of the example's register, on PostgreSQL: 1.5 million contracts and 0.6 million counterparties, 4.5 million objects in all. The units were made uneven for this: a large one with 728 000 contracts, a
middle one with 30 000, a small one with 200. Pages of 50, 100 requests each, the variants in turn, while other programs used the machine. Median and 95th percentile in milliseconds; "before" is the
code of `main` before this stage, on the same data:

| | before | everything shown | masks | large unit | middle unit | small unit |
|---|---|---|---|---|---|---|
| contracts by end, three references opened | 43 / 64 | 49 / 65 | | 54 / 77 | 62 / 210 | 40 / 48 |
| counterparties by name | 27 / 34 | 30 / 36 | 30 / 39 | 30 / 38 | 36 / 46 | 28 / 34 |
| contracts from a yearly value, by start | 46 / 54 | 48 / 58 | | 48 / 57 | 57 / 70 | 45 / 53 |
| persons by birth date, by first contact | 34 / 41 | 37 / 43 | | 39 / 45 | | 27 / 33 |
| one contract, three references opened | 36 / 43 | 39 / 49 | | 39 / 54 | | |
| one counterparty | 21 / 40 | 23 / 35 | 23 / 34 | 24 / 45 | | |
| list of revisions | 13 / 15 | 15 / 18 | 15 / 18 | 15 / 18 | | |
| one revision | 12 / 15 | 14 / 17 | 14 / 17 | 15 / 17 | | |

- **A token and its profile cost one statement and 2 to 6 ms**: 24 statements instead of 23 for that page of contracts, 4 instead of 3 for a revision. A filter and masks add none.
- **The filter on an entry of a list**: a tag that 180 000 of the 600 000 counterparties have, and one that 50 have. By name 35 / 43 and 28 / 34, by first contact among persons 50 / 77 and 26 / 30, against 37 / 43 with everything shown.
- **The slow one is the first page of active contracts by their end**, as it was before this stage: the contracts that ended long ago come first in that order. The later pages take 40 to 60 ms.

| First page of active contracts by end | before | everything shown | large unit | middle unit | small unit |
|---|---|---|---|---|---|
| no lookup | 424 / 550 | 439 / 573 | 444 / 575 | 457 / 554 | 42 / 49 |
| a lookup of unit, status and end | 438 / 528 | 459 / 560 | 43 / 50 | 43 / 50 | 39 / 45 |

- **A lookup that begins with the unit helps whoever has a filter on the unit, and nobody else.** It is needed where the condition of the reader and that of the profile are rare together at the beginning of the order.
  Lookups of the unit and the end, and of the unit and the name, changed the time of all statements for a page of the middle unit only from 10 to 9 ms and from 7 to 4 ms, and took 84 and 42 MB.
- **Not measured at this size**: MariaDB and SQLite, many requests at once, and the first read after a start with nothing in memory.

### The review of the whole stage

Three reviewers found no way to see something hidden, and this:

- **A rule for a field that is gone was passed over**, and the classification counted instead. A field with a new name would have become visible as soon as types can change. Now the type is closed, like with a filter that does not fit.
- **A request for a token could be refused with a finding about a query nobody sent**, when the filter of the profile did not fit any more. The finding is at `/profile` now.
- **A token for a hidden or masked file was issued and opened nothing.** It is refused in the words for an unknown field.
- **Nothing held that a token in two places is refused.** A test does now.
- **Whoever runs the store could not tell why access was refused.** One line in the log says it. It has a logger of its own, because the one of the framework leaves such lines out, and writes whole addresses when it does not.
- **In the example, two values with the same mask looked unchanged**, and an order by a hidden name was an error after the profile was changed.
- The documentation did not say what slow downloads do to the public door, what an upgrade needs, that clocks have to agree, and that the last `PUT` of a profile wins.

## The stage as a whole

- **What the PRD asks of the stage holds**: two profiles get different rows and fields from the same query, and a masked field cannot be filtered on.
- **The best decision was to cut the type and not the answers.** Whatever takes a `VisibleType` needs no check of its own.
- **What the reviews found was seldom a value and mostly a sign that there is one**: a refusal, a count, a limit, an empty list. The comparison of two worlds looks for exactly that, and would have been worth having in block 2.
- **One sentence had become wrong on the way**: `docs/reading-objects.md` said that any content without masks can be sent back, which was true until fields could be hidden.

What stays open:

- Whoever writes an object back that was read with hidden or masked fields loses them, and the store does not notice. Only the documentation says so.
- On MariaDB a filter on an entry most objects have can still be refused with `503`, as [above](#what-it-gives-up).
- Rules through a reference are the first thing the example missed.

## For stage 5

- **`DbalRevisionReader` is changed there too.** The cut has to be applied to the definition of the revision's own version.
- **Even then a field with a new name leaks from old revisions.** A rule for the new name says nothing about the old one, and `CheckProfile` refuses a name the type no longer has. Either rules follow a field to its new name, or a field of an old version is
  shown only when the present one is.
- **When a classification is changed in place, the stricter one of then and now counts for an old revision.**
- `DbalAuditReader` keeps only names the type has now, so old entries lose the old ones. `DbalFileReader` looks for the field a file was uploaded for by its stored name, so a new name makes the file `404`.
- **One type a profile does not fit also closes others**: a `select` that reaches it, and the `referrers` of what it points at, are `403` too (`VisibleTypes::through()`).
- `SaveProfile` checks a profile against the types before its transaction, so a type can change in between.
- Each new route needs an entry in `tests/EveryRoute.php`.
