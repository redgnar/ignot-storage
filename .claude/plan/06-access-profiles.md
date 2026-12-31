# 06 — access profiles: who sees which objects and which fields

**Status: the three questions are decided, the plan waits for the owner's start.** Requirements: [`docs/prd.md`](../../docs/prd.md), "Profiles". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when two callers with different profiles send the same request and get different objects and differently masked fields, and when a test that walks every endpoint finds no way to learn what a
profile keeps back.

## What it is

A caller says with each request which profile it acts under. The profile says, for each type, which objects it reaches and what it sees of them:

```json
{
  "description": "Looks after the contracts of one unit.",
  "parameters": ["unit"],
  "types": {
    "contract": {
      "filter": "unit == given.unit and status != 'draft'",
      "classifications": {"internal": "show"},
      "write": true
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

## Decided by the owner

All three on 2026-12-31, as proposed.

1. **What happens to a request that names no profile?**
   - **It is refused, always (proposed).** Whoever may see everything says so with a profile that shows everything. A forgotten header then never opens the store. Every client has to send one more header,
     the example too.
   - It sees everything, as today. Nothing changes for those who use the store now, and one forgotten header shows all personal data.
2. **What may somebody write who does not see everything?** A `PUT` replaces the whole object, so a caller who does not see a field would delete its value without knowing.
   - **What they do not see stays as it was (proposed).** The store keeps the hidden and masked values, and refuses a document that names such a field. Somebody who sees only the end of a tax number can
     still correct the address. It is a block of its own.
   - They may not write objects of that type at all. Simpler, and such callers need a second, wider profile for writing.
3. **Can a profile get values from the caller?** "The contracts of my unit" differs from person to person.
   - **Yes, by name (proposed)**: the profile says `unit == given.unit`, and the caller sends `Access-Profile: unit_worker; unit="0195…"`. One profile serves all units. The store believes the value, as it
     believes the name of the profile.
   - No: a profile for each unit. Nothing new in the filter, and hundreds of profiles that differ in one value.

## Decided here, unless the owner objects

- **One profile for a request.** Two at once would need a rule for what wins.
- **The store believes the header.** It does not know who the caller is: whoever stands before it does, such as a gateway. That is what the PRD says.
- **Defining types and profiles is not covered by profiles**, just as it is open today. Whoever runs the store lets only administrators reach `/types` and `/profiles` for writing.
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
| dependent objects, `referrers`, a deletion that is refused | only what is visible. A refusal says that something else is in the way too, not what |
| a file, and what is known about it | nothing when the field is hidden or masked, or the object is not visible |
| revisions | under the same rules, if the object as it is now is visible. Of a deleted object only for a profile without a filter on that type |
| audit | the names of hidden fields are left out |
| `/changes` | only for a profile without a filter on that type. Otherwise it would name objects the profile cannot see, or be silent when one leaves its view |
| `GET /types` | types and fields that are not visible are missing |
| writing | an object outside the filter is `404`, also when the id is taken. A write that would move an object out of the filter is refused |
| a reference to something not visible | the same finding as for one that is not there |

## Blocks

1. **Profiles**: the document with a finding at each wrong entry, `PUT`, `GET` and `DELETE /profiles/{name}`, a list, the table, documentation. No request uses them yet.
2. **Rows**: the header, types and objects that are not visible, on every way of reading. A profile that hides or masks something is refused for reading until block 3, so that no half of it can be used.
3. **Fields**: hidden and masked ones, in content, `select`, filters, order, revisions, audit and definitions.
4. **Writing**: as decided in 2.
5. **Proof**: a test that takes every route of the service, so that a new endpoint fails it until somebody says what it shows; the example with a profile for a unit and one for an auditor; the time
   of a list with and without a profile at 4.5 million objects; a review by three reviewers.

## What it gives up

- **A profile in the database is read with every request**, one small query more.
- **A filter of a profile is part of every list**, so it can make one slow. A [lookup](05-lookups.md) that begins with the field of the filter helps.
- **Two requests can tell that something is there**: an id that is taken cannot be used again, and a page takes longer where more is left out. Ids are not guessable, so this is accepted.

## Deliberately left out

- Users, groups, logging in, and which user has which profile.
- Rules through a reference, such as "contracts of counterparties from Lublin".
- A mask written by the author of a profile.
- Who has read what. The audit is about changes.
