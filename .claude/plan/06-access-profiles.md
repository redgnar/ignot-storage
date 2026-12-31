# 06 — access profiles: who sees which objects and which fields

**Status: changed to access tokens on 2026-12-31, as the owner described them, with two doors, and approved the same day.** Requirements: [`docs/prd.md`](../../docs/prd.md), "Profiles". How a block is executed is in `CLAUDE.md`, "Executing a plan".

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
  When stage 5 reads a revision with the definition of its own version, the rule of the profile has to be applied to that one with `TypeRule::shown()`. Its plan has to say which classification counts when a field has got another one since.
