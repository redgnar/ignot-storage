# Connect an application

By tasks, for somebody with no time. The examples are machines and the inspections of them, and a test sends each request to the store, in this order.

The store has [two doors](architecture.md#two-doors), each with an address of its own:

| Door | Who goes there | What it answers |
|---|---|---|
| management | your servers, inside the network. Where it asks for a key, they send it as `Application-Key` | everything |
| public | whoever reads with a token: pages, partners | objects, files and types, only to be read |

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

**A browser cannot call the store from a page of another origin**, because the store sends no CORS headers. Serve both from one origin: your server, or the proxy in front of it, hands an address such as `/store/…` on to the public door, with its `Authorization`.

1. Your server knows who is signed in. It asks the management door for a token for that person, and gives it to the page.
2. The page reads through `/store/…`, and asks your server for another token when it gets `401`.
3. `GET /types/inspection` says what this profile sees, the options of each choice included. Build columns and filters from it.

- `next` is the `cursor` of the next page. **Nothing says how many objects there are**, so offer "more" and no page numbers.
- A link to a file takes a [token for that one file](access.md#for-one-file).
- **With a login service that signs tokens the page needs no server of yours for reading**, only the one origin: [`issuers.md`](issuers.md).
- Writing goes through your server, because the public door only reads.

## A service that keeps a copy

It needs a profile without a filter that shows all it copies, such as `reads_everything`. [`/changes`](reading-objects.md#what-changed-since) is **at the management door only**, so a service that only reads has to reach the door that writes too. Keep it inside the network.

**To begin**, and to begin again:

1. Ask for the version of the type, and keep the `version`.
2. Ask for the place in the changes, and keep the `last`.
3. Read every page of the objects, and put them in the place of the whole copy.

```http
GET /types/inspection
Authorization: Bearer {token of reads_everything}
```

```http
GET /changes/inspection?after=latest
Authorization: Bearer {token of reads_everything}
```

```http
GET /objects/inspection?limit=100
Authorization: Bearer {token of reads_everything}
```

**Then, every time:**

1. Ask for the version again. **When the number before the point is another one, begin again.** A [migration](type-definition.md#migrating-a-type) changes the objects and is not in `/changes`, so nothing else tells you that your copy has the fields of before.
2. Ask for the changes after your `last`. Read each object they name, once. `200`: keep it. `410`: remove it.
3. Keep the new `last` together with the objects. While `more` is true, go on with 2.

```http
GET /changes/inspection?after=0
Authorization: Bearer {token of reads_everything}
```

```http
GET /objects/inspection/0195c1a2-7b3e-7f10-9c44-000000000002
Authorization: Bearer {token of reads_everything}
```

- **The order matters**: the version, then the changes, then the objects. Whatever happens in between is then found by the next round.
- Each object is a request of its own. A filter cannot ask for several ids.
- `409` to an `after` means: begin again. So does [a database that was brought back from a copy](reading-objects.md#what-changed-since), and that somebody has to tell you.
- `401` needs another token. At any other refusal stop and call somebody, and do not take it for a deletion.
- A change of the profile is not in `/changes` either.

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
- **A profile with a filter gets no `/changes`.** A partner who keeps a copy reads the whole list again, and the version of the type. Objects with another `revision` have changed, and those that are missing are gone.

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

After each of the two, a [copy](#a-service-that-keeps-a-copy) begins again by itself.
