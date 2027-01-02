# 13 — rights to write, in the same profiles

**Status: approved on 2027-01-02, with every recommendation in it.** Package C of the [review](11-architecture-review.md), changed by the owner: not limits for applications, but rights to write in profiles, the same way as rights to read. How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when somebody of one unit changes a draft of that unit with their own token, cannot touch anything else, learns from no refusal what the profile keeps from them, and the example no longer decides itself who may save a contract.

This takes back a decision of [plan 06](06-access-profiles.md): "Only applications write, at the management door, without a profile". That stays possible. What is new is a write **with a token**.

## Who writes

| At the door | Without a token | With a token |
|---|---|---|
| management | everything, as today, signed with `Caller-Identity` | what the profile allows |
| public | `401` | what the profile allows |

- **The `actor` of the token is the author**, in the object, its revisions and the audit. A `Caller-Identity` beside a token is refused: there would be two answers to one question.
- **Nothing is writable unless a profile names it**, so every profile there is today goes on only reading.
- **One thing changes for applications**: a token sent with a write is ignored today, and counts from then on.
- A token for one file writes nothing.

## The notation

Two additions to the rule of a type. **`write` is a fourth word beside `show`, `mask` and `hide`**: the value is seen and can be changed. **`may` says what can be done with the objects.** This is `unit_staff` of the example, with the types that change:

```json
"counterparty": {
  "filter": "unit == given.unit",
  "classifications": {"internal": "show", "pii": "mask"},
  "fields": {"name": "show", "first_name": "show", "phones": "show", "phones.number": "mask", "relations": "hide",
             "contact": "write", "known_since": "write", "tags": "write"},
  "may": {"change": {}}
},
"contract": {
  "filter": "unit == given.unit",
  "classifications": {"internal": "write"},
  "fields": {"number": "show", "termination": "show"},
  "may": {
    "create": {"filter": "status == 'draft'"},
    "change": {"filter": "status == 'draft'"},
    "delete": {"filter": "status == 'draft'"}
  }
}
```

- **Because it is one word, nobody can be allowed to write what they do not see**, and the stricter of the whole and its part holds as it does now: nothing in `termination` can be written.
- **The `filter` of the type always counts, before and after a write.** That of `create`, `change` or `delete` is a second condition, and may use `given`. So nobody takes an object into their reach or out of it, and nobody here makes a draft active.
- **A profile is refused when it promises what cannot be done**: `write` without `create` or `change`; `create`, or a structure with a field to `write`, without `write` for each `required` field in it; `write` for a list of structures of which a part is not `write`, because its entries
  have no name by which a hidden part could be kept.
- When a later change of the type brings that about, reading goes on, and the write concerned is `403`. The answer to the change names the profile, as it does now. `shows_more` also names fields that become writable.
- **`GET /types/{name}` says what this reader may do**: `"writable": true` at a field, and `"may": ["create", "change"]`. The filters stay unsaid.

## Changing an object

`PUT` stays the whole content, **as far as the writer sees it**. What was read can be sent back as it is:

```http
GET /objects/counterparty/0195…c1
{"id": "0195…c1", "revision": 4, "content": {"name": "Hill Bakery", "email": "….org", "phones": [{"number": "…4567"}], "contact": null, …}, "masked": ["/email", "/phones/0/number"]}

PUT /objects/counterparty/0195…c1
Expected-Revision: 4
{"name": "Hill Bakery", "email": "….org", "phones": [{"number": "…4567"}], "contact": "0195…e7", …}
```

| A field that is | Left out | Sent |
|---|---|---|
| `write` | empty afterwards, as today | the new value |
| `show` or `mask` | stays | as it was shown: stays. Anything else: `object.not_writable` |
| `hide` | stays | `object.unknown_field`, as for a name nobody has used |

- **A masked field can be sent back with its mask.** The proposal was to treat it as unknown. But the definition names it, and every client would have to cut out what `masked` points at. A mask is compared with the mask, so a right guess of the whole value is refused like a wrong one.
- **The store puts the stored values under the sent ones** in the transaction, after the lock. From there on it is a write like any other, with every rule of the type.
- **An object they do not see is `404`**, also for a change. One they see and may not change is `403`. A content with which they would not reach it any more is `422`, `object.out_of_reach` at the root: it does not say which condition, because that can be about a hidden field.
- **The database answers whether a filter holds**, under the lock and in the transaction of the write: before it about the stored object, and after it about the new content. When the second answer is no, everything is rolled back. Filters exist only as queries, and a second reading of them in PHP would one day disagree about a letter or a decimal.
  The price: `object.out_of_reach` comes when nothing else is wrong, and not together with the other findings.
- `412` goes before `object.not_writable`: otherwise a field that somebody else has changed in between would look like a forbidden change.
- **`Expected-Revision` stays a choice, also for who does not see everything.** What they do not see stays as it is stored, so they cannot write over it. A change they could have seen is lost without it, and that is so for every writer today. To demand it here would protect nothing more.
- **Sending it again changes nothing** and is `204`, also for who may only create.

**Creating** asks for the filter after the write only. A field that is not `write` cannot be sent, because there is nothing it could match. **An id that an object they do not see has is `409`**, in the same words whether that one is deleted or only out of reach. That something has this id cannot be kept secret: the write cannot
succeed. Who may not create gets `404` for both.

## What a write may say about what is hidden

Stages 4 and 6 showed that refusals, ids and counts tell more than values. Without a token all answers stay as they are.

| Case | With a token |
|---|---|
| a reference to an object they cannot see | `object.no_such_target`, as for one that is not there, and without the name of a type they do not know. One that was in this field before may stay |
| a unique value that a hidden object has | `object.value_taken` without `ids`. **That the value is taken is said**, so do not give `write` for a unique field whose values are a secret. Names of hidden fields in the same entry are left out |
| a deletion that hidden objects prevent | `object.referenced` names those they see, and says once that there are others, without type, field, number or id |
| a deletion that takes hidden objects along, or clears references in them | it happens, and nothing is said: see decision 2 |
| a deletion that is too large, or reaches a type that is being migrated | the same `409` without numbers and names |
| a file that belongs to a hidden object | `object.no_such_file` |
| an upload under an id that is taken | `409`, as today |
| a second `DELETE` of the same object | `404` where the type has a filter, because a deleted object is not seen there; otherwise `204` as today |

## The other ways to write

- **`POST /writes`**: each write obeys its own rule, and each refusal is a finding at its place. An object they do not see is `object.not_found`, and one they may not touch `object.not_allowed`. References are looked at together, as today, so a contract and its new counterparty can come in one request. Filters are asked after all writes, once for each type.
- **Uploads** need `write` for the field, and `create` or `change` for the type.
- **Restoring, `?restore=true` and `?erase=true` are `403` with a token.** An old revision can hold values the writer does not see, or may not change. Whoever wants an old state reads the revision, which already shows them only their part, lays it over the present content and sends that as a `PUT`.
  Bringing back what was deleted, and removing it for good, stays with applications.
- **A profile is read with every request**, so a change of it counts for the next write with a token that was issued before. A write that has begun ends by the rules it began with. Its filters are read against the type as it is inside the transaction.

- **`"dry_run": true` in `POST /writes`** makes every check, also the unique values and the filters after the write, and rolls everything back. Refusals are the same, and a success has the revisions that would have been given. It works with and without a token, and others wait for it as for a real one. It
  promises nothing: a moment later the store can be another one.

## Why does this person not see it?

```http
POST /profiles/unit_staff/explain

{"values": {"unit": "0195…u1"}, "type": "counterparty", "id": "0195…c1"}
```
```json
{"fits": true,
 "object": {"state": "present", "meets": {"filter": false, "change": true}},
 "fields": [
   {"field": "contact", "visibility": "write", "rule": "/types/counterparty/fields/contact"},
   {"field": "email", "visibility": "mask", "rule": "/types/counterparty/classifications/pii"},
   {"field": "phones.note", "visibility": "show", "rule": "/types/counterparty/classifications/internal"}
 ]}
```

- **`rule` points into the profile**, at the entry that decided: of a part and its whole the stricter one, and its own when both say the same. It is `null` where nothing names the field, which is why it is hidden. `state` is `present`, `deleted` or `none`.
- **Without an `id` it is about the type alone**, so a team can keep the answers as tests of its profiles, in a store without objects.
- **No value of an object is in the answer**, and of a filter only whether it holds, not which part of it fails. The same classes decide as for a reader, or the explanation would one day be wrong.
- **No `content` can be given.** Whether it may be written says a dry run with a token of that profile, with every other check. A second way would be a second truth.
- **Management door only, without a token**: whoever is there can write the profile and get a token for it anyway. The public door has no such address.

## Who did it, and not over somebody else's change

- **With `TRUSTED_CALLERS=key`, a `Caller-Identity` is the name of the key, or begins with it and a `/`**: `billing/anna`. So is the `actor` of a token. Otherwise it is `400`, or a finding at `/actor`. Today the name is thrown away, and one application can sign as another.
  With `network` nothing changes, because nobody is known there.
- **Profiles**: each has a `revision`, in the header `Object-Revision` of `GET` and `PUT /profiles/{name}`. `Expected-Revision` works as for an object.
- **Types**: `PUT /types/{name}`, `/lookups` and `/migrations` take `Expected-Version: 2.1`, compared with the `version` of the type. `412` when it is another one. Two changes of the lookups alone are not told apart, because they leave the version as it is.
- **Both keep who changed them last, and each change is a line in the log.** `Caller-Identity` is optional there, so that no script of today is refused; without it the name of the key is kept, and with `network` nothing. `GET /profiles` shows it. Of a type only the table and the log have it, because `GET /types` is for readers.

## Decided by the owner on 2027-01-02

1. **The public door takes writes with a token**, as the last block but the example: for objects, `/writes` and uploads. So a page can save without a server of its own. No setting is needed, since a profile without `may` writes nothing. What changes: "the public door only reads" is a sentence in the documentation, in `DoorsTest` and in the defaults
   of each route; allowed origins (plan 12) get `PUT`, `POST` and `DELETE`; a stolen token can then destroy and not only read; and a proxy has to limit uploads and requests, because four workers wait for locks there too.
2. **A deletion may take along what the person does not see.** Deleting a contract takes its terms along, for which `unit_staff` has no rule. Whoever defined the type said that the terms go with the contract, and a refusal would tell that there are some. The other way is safer for what nobody thought of, and makes `delete` useless
   for most profiles.
3. **One filter for before and after is enough, for now.** With it nobody can be allowed to make a draft active and then no longer change it, which is the beginning of a workflow. A second filter, `"to"`, can be added later without changing a profile.

## Blocks

| | Block | Size |
|---|---|---|
| 1 | The name of the key in `Caller-Identity` and `actor` | small |
| 2 | Revision, expected version and author of profiles and types. The first two were [built with plan 15](15-definitions-from-a-directory.md), the author is left | medium |
| 3 | `write` and `may` in profiles, their checks, and what `GET /types/{name}` says. Nothing can be written yet | medium |
| 4 | `PUT` of one object with a token at the management door | large |
| 5 | `DELETE`, `POST /writes` and uploads with a token | large |
| 6 | `dry_run` in `POST /writes` | small |
| 7 | `POST /profiles/{name}/explain` | medium |
| 8 | The public door | small |
| 9 | The example: forms of `unit_staff` with the token of the person | medium |

- **Order**: 3, 4, 5, 8, and 9 after 5. 7 after 3, whose words it explains. 1 before 4, because the actor becomes an author there.
- **Side by side**: 1 with 3, 7 with 4, and 6 with any but 5, which changes the same use case. 2 with any but 3: both touch how a profile is saved. 8 needs the origins of plan 12 only for a page elsewhere.
- **Built one after another**: 1, 2, 3, 4, 5, 7, 6, 8, 9.
- **One place decides**, as for reading: a `WritableType` beside the `VisibleType`, and the use cases get nothing else. A route that writes says in `tests/EveryRoute.php` what it answers with a token, and the test that compares a store with and without what is hidden asks these too. Each difference it
  may find is a row of the table above.

## What it gives up

- **Some secrets cannot be kept from who may write**: that an id or a unique value is taken, and that something prevents a deletion.
- **A new field of a classification that can be written can be written at once**, and an old client that does not know it empties it, as applications do today.
- **Each write with a token costs more**: the filter twice, and the objects it points at. Block 4 measures it on the example.
- Installations with keys whose applications sign without their name are refused from block 1 on. It belongs into the notes of that release (plan 14).

## Left out on purpose

- **Rights for applications**: an application that shall do less uses a token.
- **Who may define types and profiles.** That stays with the management door.
- A field that can be written only once, limits of how much somebody writes, checks of a whole object, which are [plan 16](16-validation-scripts.md), and changing who belongs to which unit: handing over stays with an application.
- A lasting credential for a partner. It was in package C, and the owner asked for rights instead.

## What the building corrected

### Block 1

- **A door that lets somebody in now knows who it is**, and hands that on to whoever reads the headers. Nothing else can answer whether a name belongs to the key.
- Tokens that were issued before with another `actor` go on until their end, a day at most.

### Block 2

- **The revision of profiles and the expected versions came with [plan 15](15-definitions-from-a-directory.md)**, which needed them first. They are as this plan has them. The author was left, and is built here.
- **When it was changed is kept too**, because a name without a day helps nobody who looks for a reason.
- **A migration keeps whoever started it**, and not the command that switches the type.

### Block 3

- **The notation is the one of this plan.** That a profile writes less after a change of the type is named in a list of its own, `no_longer_writes`, because `findings` already means that nothing is opened any more.
- **A token has to have an author to write with.** `Reader` has `writesAs`, and without it nothing is writable, whatever the profile says. So another way to make a reader begins without rights to write.
- **A token is checked against the values of the filters in `may` too**, when it is issued. Where such a filter does not fit the type any more, tokens are still issued: they read.
