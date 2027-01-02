# Connect an application

By tasks, for somebody with no time. The examples are machines and the inspections of them, and a test sends each request to the store, in this order.

The store has [two doors](architecture.md#two-doors), each with an address of its own:

| Door | Who goes there | What it answers |
|---|---|---|
| management | your servers, inside the network. Where it asks for a key, they send it as `Application-Key` | everything |
| public | whoever reads with a token: pages, partners, copies | objects, files, types and changes, only to be read |

`make up` starts a management door, once the [tables are there](../README.md#from-an-empty-checkout-to-a-listed-object). A public one beside it, on port 8010:

```sh
docker compose run --rm -d --no-deps -e DOOR=public -p 127.0.0.1:8010:8000 php
```

## To the first list

**1. Say what the data is.** The type that is pointed at comes first. All kinds of fields: [`type-definition.md`](type-definition.md).

```http
POST /types
Content-Type: application/json

{"name": "machine", "description": "A machine in one of our workshops.", "fields": [
  {"name": "name", "kind": "text", "max_length": 100, "required": true, "filterable": true, "classification": "public", "description": "What people call it."},
  {"name": "workshop", "kind": "text", "max_length": 40, "required": true, "filterable": true, "classification": "public", "description": "Where it stands."},
  {"name": "price", "kind": "decimal", "precision": 10, "scale": 2, "classification": "finance", "description": "What we paid, in euro."}
]}
```

```http
POST /types
Content-Type: application/json

{"name": "inspection", "description": "One inspection of a machine.", "fields": [
  {"name": "machine", "kind": "reference", "to": "machine", "required": true, "classification": "public", "description": "What was inspected."},
  {"name": "workshop", "kind": "text", "max_length": 40, "filterable": true, "classification": "public", "description": "The workshop of the machine, copied from it."},
  {"name": "done_on", "kind": "date", "required": true, "filterable": true, "classification": "public", "description": "The day."},
  {"name": "result", "kind": "choice", "options": ["passed", "failed"], "required": true, "filterable": true, "classification": "public", "description": "How it ended."}
]}
```

**2. Write.** The id is yours, a UUID of version 7. More: [`writing-objects.md`](writing-objects.md).

```http
POST /writes
Content-Type: application/json
Caller-Identity: workshop-app/anna

{"writes": [
  {"put": {"type": "machine", "id": "0195c1a2-7b3e-7f10-9c44-000000000001", "content": {"name": "Lathe 1", "workshop": "north", "price": 1200.5}}},
  {"put": {"type": "inspection", "id": "0195c1a2-7b3e-7f10-9c44-000000000002", "content": {"machine": "0195c1a2-7b3e-7f10-9c44-000000000001", "workshop": "north", "done_on": "2026-12-01", "result": "failed"}}}
]}
```

**3. Say who sees what.** Until a profile names a type, nobody can read it. More: [`access.md`](access.md).

```http
PUT /profiles/reads_everything
Content-Type: application/json

{"description": "Sees everything.", "types": {
  "machine": {"classifications": {"public": "show", "finance": "show"}},
  "inspection": {"classifications": {"public": "show"}}
}}
```

Who keeps a copy of everything can have [a rule for every type](access.md#a-rule-for-every-type), and then finds new ones in `GET /changes`.

**4. Ask for a token and read.** It is valid for 15 minutes, unless `valid_for` says otherwise.

```http
POST /access-tokens
Content-Type: application/json

{"profile": "reads_everything", "actor": "anna"}
```

```http
GET /objects/inspection?filter=result == 'failed'&sort=-done_on&select=done_on,result,machine{name}
Authorization: Bearer {token of reads_everything}
```

The query has to be percent-encoded. What can be asked for: [`reading-objects.md`](reading-objects.md).

## A web page

**A browser lets a page read the store when the store names the origin of the page**: `ALLOWED_ORIGINS=https://register.example.org` at the [public door](architecture.md#two-doors). Or serve both from one origin: your server, or the proxy in front of it, hands an address such as `/store/…` on to the public door, with its `Authorization`.

1. Your server knows who is signed in. It asks the management door for a token for that person, and gives it to the page.
2. The page reads with that token, and asks your server for another token when it gets `401`.
3. `GET /types/inspection` says what this profile sees, the options of each choice included. Build columns and filters from it. What an answer looks like is there as a [JSON Schema](reading-objects.md#the-schema-of-a-type), for a generator of code:

```http
GET /types/inspection/schema
Authorization: Bearer {token of reads_everything}
```

- `next` is the `cursor` of the next page. **Nothing says how many objects there are**, so offer "more" and no page numbers.
- A link to a file takes a [token for that one file](access.md#for-one-file).
- Writing goes through your server, because the public door only reads.

## A service that keeps a copy

It needs a profile that shows all it copies, and has no filter on those types, such as `reads_everything`. It asks at either door.

**To begin**, and to begin again:

1. Ask for the place in the changes, and keep the `last`.
2. Read every page of the objects, and put them in the place of the whole copy.

```http
GET /changes/inspection?after=latest
Authorization: Bearer {token of reads_everything}
```

```http
GET /objects/inspection?limit=100
Authorization: Bearer {token of reads_everything}
```

**Then, every time:**

1. Ask which types have something new: those whose `last` is not the one you have.
2. Ask for the changes of each after your `last`, with the objects. Keep the `object` a change has, and remove the one that is `null`.
3. Keep the new `last` together with the objects. While `more` is true, go on with 2.

```http
GET /changes
Authorization: Bearer {token of reads_everything}
```

```http
GET /changes/inspection?after=0&select=*
Authorization: Bearer {token of reads_everything}
```

- **`409` means: begin again.** The type was [migrated](type-definition.md#migrating-a-type), or the store was brought back from a copy.
- **The order matters**: first the changes, then the objects. Whatever happens in between is then found by the next round.
- A large object is a reason for a smaller `limit`, and so is a page that is refused with `400`.
- `401` needs another token. At any other refusal stop and call somebody, and do not take it for a deletion.
- **A change of the profile is not in `/changes`.** Whoever changes it has to tell you to begin again.

More: [what changed since](reading-objects.md#what-changed-since).

## A partner with limited access

```http
PUT /profiles/partner
Content-Type: application/json

{"description": "Looks after the machines of one workshop.", "parameters": ["workshop"], "types": {
  "machine": {"filter": "workshop == given.workshop", "classifications": {"public": "show"}},
  "inspection": {"filter": "workshop == given.workshop", "classifications": {"public": "show"}}
}}
```

```http
POST /access-tokens
Content-Type: application/json

{"profile": "partner", "values": {"workshop": "north"}, "actor": "partner-7", "valid_for": 86400}
```

```http
GET /objects/inspection?select=*,machine{name}
Authorization: Bearer {token of partner}
```

- **A filter cannot go along a reference**: `machine.workshop` is refused, in a profile and in a list. That is why an inspection has a `workshop` of its own. **Who moves a machine writes its inspections too**, in the same [`POST /writes`](writing-objects.md#several-objects-at-once), or the former partner goes on seeing them.
- **A token lasts a day at most, and only the management door gives one.** So a partner needs a small service of yours, which knows who they are and hands them tokens.
- **A profile with a filter gets no `/changes`.** A partner who keeps a copy reads the whole list again. Objects with another `revision` have changed, and those that are missing are gone.

## An application that writes

The store checks the type, the references and the unique values. This is left to you:

- **Who your users are and what they may change.** The store believes the `Caller-Identity` it gets, and every application that may use the management door may write everything.
- **Ids.** Make the id before the first attempt and keep it, so that a request can be sent again. If your own key is [`unique`](type-definition.md#unique-values), a second object with it is refused, and the refusal names the first.
- **The whole content, every time.** A field you leave out is emptied, also one that somebody added and you do not know. So read the object with a profile that shows everything, change it, and send it back with [`Expected-Revision`](writing-objects.md#not-writing-over-somebody-elses-change).
- **Rules between fields**, such as an end after a beginning.
- **Values copied from another object**, such as `workshop` above.
- **Waiting.** `503` is worth another try after a moment. `409` that names a migration lasts until that is over.
- **Types and profiles in your own repository**, sent in order with each release: [a type](type-definition.md#changing-a-type) before those that point at it, and the profiles after the types.

Whoever runs the store has [commands to schedule](architecture.md#what-has-to-run). Without `app:migrations:run` the next section stops at its first step.

## Renaming a field without breaking readers

A `rename` takes the old name away at once: every reader that uses it is refused, and a profile that names it opens nothing of the type until it is saved again. So use two migrations, here from `result` to `outcome`.

**1. Add the new name, filled from the old one.** The old one is no longer `required`, so that it can be left out later. [Try it first](type-definition.md#what-a-dry-run-says) with `"dry_run": true`.

```http
POST /types/inspection/migrations
Content-Type: application/json

{"definition": {"name": "inspection", "description": "One inspection of a machine.", "fields": [
  {"name": "machine", "kind": "reference", "to": "machine", "required": true, "classification": "public", "description": "What was inspected."},
  {"name": "workshop", "kind": "text", "max_length": 40, "filterable": true, "classification": "public", "description": "The workshop of the machine, copied from it."},
  {"name": "done_on", "kind": "date", "required": true, "filterable": true, "classification": "public", "description": "The day."},
  {"name": "result", "kind": "choice", "options": ["passed", "failed"], "filterable": true, "classification": "public", "description": "Use outcome."},
  {"name": "outcome", "kind": "choice", "options": ["passed", "failed"], "filterable": true, "classification": "public", "description": "How it ended."}
]}, "steps": [{"set": {"field": "outcome", "value": "old.result"}}], "dry_run": false}
```

Readers go on as before, and nobody can write inspections until it is over.

**2. Let every writer fill both.** What was written before they all did has no `outcome`. Write those objects again until there are none:

```http
GET /objects/inspection?filter=outcome == null
Authorization: Bearer {token of reads_everything}
```

**3. Let readers and profiles use the new name**, each in its own time. A profile that names the old field in `fields` or in its `filter` is saved with the new one.

**4. Take the old name away** when nobody uses it. Writers have to leave it out from then on.

```http
POST /types/inspection/migrations
Content-Type: application/json

{"definition": {"name": "inspection", "description": "One inspection of a machine.", "fields": [
  {"name": "machine", "kind": "reference", "to": "machine", "required": true, "classification": "public", "description": "What was inspected."},
  {"name": "workshop", "kind": "text", "max_length": 40, "filterable": true, "classification": "public", "description": "The workshop of the machine, copied from it."},
  {"name": "done_on", "kind": "date", "required": true, "filterable": true, "classification": "public", "description": "The day."},
  {"name": "outcome", "kind": "choice", "options": ["passed", "failed"], "required": true, "filterable": true, "classification": "public", "description": "How it ended."}
]}, "steps": [{"remove": {"field": "result"}}, {"set": {"field": "outcome", "value": "old.outcome ?? old.result"}}], "dry_run": false}
```

After each of the two, a follower is told `409`, and a [copy](#a-service-that-keeps-a-copy) begins again by itself.
