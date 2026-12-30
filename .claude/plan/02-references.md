# 02 — stage 3, objects made of parts and objects that point at each other

**Status: approved on 2026-12-30.** Requirements: [`docs/prd.md`](../../docs/prd.md), "References and
sub-objects", "Deletion and retention", "Selection and expansion". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when an order with an address, a list of items and a customer can be written in one document, read with the customer's name in
one request, and the customer cannot be deleted while the order points at them.

**Files are not here.** They bring a storage of their own, uploads and cleaning up after them, and nothing below needs them. They get
the plan `03-files.md` after this one, and stage 3 ends with it.

## Decided by the owner

Each departs from the PRD or fixes something it leaves open.

1. **A single structure, such as an address: columns of the main table, or a table of its own?** **Decided on 2026-12-30: a table of its
   own**, as in the PRD. Columns were proposed for the faster filters below. The owner put data prepared for analysis and processing
   first: fast searching can come from other tools. When a customer has many addresses, they are dependent objects.
2. **Is there a table of who points at what?** The PRD has `data_<type>_refs`. **Decided on 2026-12-30: no.** The index of each reference
   field answers the same question.
3. **What does deleting do to an object with revisions?** **Decided on 2026-12-30:** an ordinary deletion can be undone by restoring
   a revision, and a separate one erases the content for good, **only where the type allows it**.

## What was measured

On 2026-12-30, on PostgreSQL 18 and MariaDB 11.8 in containers with 2 and 3 processors, straight SQL without the service. 200 000 objects, of
which one in ten has no address. Medians in milliseconds.

| | PostgreSQL: columns / own table | MariaDB: columns / own table |
|---|---|---|
| a page of one city | 0.34 / 0.53 | 0.09 / 0.30 |
| a page in the order of the city | 0.31 / 0.35 | 0.37 / 0.68 |
| a page of those without a city | 0.11 / 0.24 | 0.16 / 1.24 |
| city **or** a field of the object, which has no index | 11.5 / 48 | 37 / 1105 |

| Replacing the list of one object | PostgreSQL: without / with a table of references | MariaDB: without / with |
|---|---|---|
| 10 entries | 0.9 / 1.2 | 1.5 / 2.0 |
| 100 entries | 2.1 / 3.6 | 4.3 / 7.0 |
| 1000 entries | 12 / 23 | 33 / 50 |

And four things about locks and reads, the same on both unless said otherwise:

- **A foreign key does not protect from pointing at a deleted object**, because the registry row stays after a deletion.
- **A read of an object and then of its list mixes two states** when a write comes in between, unless both are in one snapshot.
- Many objects can start to point at the same one at once.
- An object that points at another waits while that one is being written. On PostgreSQL it does not, if the write takes the weaker lock
  `FOR NO KEY UPDATE`. MariaDB has no such lock.

## Decisions

### Structures

- `{"name": "address", "kind": "structure", "fields": […]}`. In a document it is an object inside the object.
- **A table for each structure**, `data_customer_v1_address`, with one row for each object and a column for each field. Its
  fields are filtered and sorted like any other: `address.city == 'Lublin'`.
- **A structure without any value is no structure**: `{}`, one with only `null`s and `null` are the same content. A required
  structure needs a value; a required field of an optional one is required once the structure has another value.
- The limits on fields and on filterable ones hold for each table by itself.
- **A filter that joins a field of a structure and another field with `or` is slow** on many objects, see the measurement. The documentation says so.
- **A structure is for the one thing an object has.** What it has many of, each with a life of its own, such as the addresses of a customer, is a type
  whose objects depend on the customer.

### Lists

- `{"name": "items", "kind": "list", "max_items": 200, "of": {…}}`, where `of` is a structure or one of the simple kinds.
- **A table for each list**, `data_order_v1_items`, keyed by the object and the position. The order is that of the document.
- **An empty list and no list are the same.** A required list has an entry.
- `max_items` is at most 1000. More is a type of its own that points at its owner. A type has at most 10 structures and lists together.
- **Only a structure or a list that changed is written again**, as a whole. The audit names the list, not the entry.
- An entry holds simple fields and references. A structure or a list inside either of them is left out, see below.
- **An object, its structures and its lists are read in one snapshot**, one query for each table and page.
- A page whose objects have more than 10 000 entries together is refused with the advice to ask for fewer objects or fields. Cut short,
  it would look complete.

### Filters inside a list

- **A condition on a list holds when some entry meets it**: `items.quantity > 5`.
- **`not` and `!=` stay exact opposites**: `items.status != 'open'` finds the objects without any open entry. So
  `not (items.quantity < 5)` is not `items.quantity >= 5`, and the documentation says so with an example.
- Two conditions joined with `and` can be met by two different entries. Asking for one entry that meets both waits for somebody who needs it.
- A list cannot be sorted by what is in its entries.

### References

- `{"name": "customer", "kind": "reference", "to": "customer", "on_delete": "refuse"}`. One target type, which has to exist; a type can point at
  itself. Two types that point at each other have to wait for stage 5, when a type can be changed.
- In a document it is the id of the target. An address, as in the PRD, is accepted too: `/objects/customer/{id}`. A read answers with the id.
- It can stand in a structure and in a list.
- **It always has an index**, because a deletion has to look through it, so it can always be filtered: `customer == '0195…'`, `customer != null`.
  It counts as filterable.
- **A target that does not exist or is deleted is a finding at its pointer**, `/items/3/product`, with every other finding of that kind.
- The write locks its targets against deletion until it ends: first its own object, then the targets in the order of type and id, then the change
  number. One order for everybody keeps two writes from blocking each other for ever.
- **A new fixed table, `type_references`**, beside `types` and `type_versions`, has one row for each reference field of each type: the type that points,
  the path of the field (`customer`, `items.product`), the type it points at and `on_delete`. It is written with the definition of a type,
  repeats what the definition says so that the question "who points at `customer`" is one query, and grows with types, not with objects.
- **A change of the target is not a change of what points at it.**
- **Restoring a revision checks its references again**, and is refused when a target is gone.

### Deletion

- `DELETE /objects/{type}/{id}`, answered with `204`, also when repeated. It takes `Caller-Identity` and `Expected-Revision`.
- **It is a change**: it raises the revision, has a change number and the operation `delete`, and an entry in the audit. In a versioned type it is
  also a revision, one without content, so the numbers still have no gaps.
- The rows with the content go. **The registry row stays, marked**, so the id is never used again: a read answers `410`, and so does a write.
- **Restoring a revision brings a deleted object back**, in a versioned type. Without revisions a deletion is final.
- **Erasing**, `DELETE …?erase=true`, also removes the content of every revision, also of an object deleted before. The registry row and the changes stay: they hold
  who and when and the names of fields, never a value. It obeys the same rules about references.
- **Only a type defined with `erasable` allows erasing**, by default `false`; for any other it is refused with `409`. A type whose objects are deleted
  with an erasable owner has to be erasable too, and its definition is refused otherwise: an erased customer would leave the addresses in the revisions.

### What a deletion does to those that point

Declared on the reference field as `on_delete`:

| Rule | Then |
|---|---|
| `refuse`, the default | `409`, with the types and fields that point and some ids of each |
| `clear` | the reference loses its value, and each of the objects gets a change made by whoever deletes. Not for a required field |
| `cascade` | the object is deleted too, by the same rules. This is what the PRD calls a dependent object: the field is required, and a type has at most one |

- **Everything happens in one transaction, or nothing.** A deletion that would touch more than 1000 objects is refused with `409`.
- The change numbers are taken at the end, in the order of the types, so that two such deletions cannot block each other.
- `GET /objects/{type}/{id}/referrers` answers with what the `409` holds. All the objects of one type are a filtered list: `customer == '…'`.
- **An object holds nothing about those that point at it.** The new fixed table `type_references`, see "References", says which fields point at its
  type, and the index of each such field finds the objects.

### Reading what is pointed at

- **`select` takes the place of `fields`**: `select=number,customer{name},items{quantity,product{name}}`, for one object, for a list, and for a revision's
  own fields. `*` is every own field. Without it everything is shown, and references are ids.
- **Dependent objects are selected from their owner by the name of their type**: `select=name,customer_address{kind,city}`. Each owner shows the first 20
  in the order of their ids, and a `next` with which the list `customer == '…'` of that type goes on. A type cannot depend on one that has a field of
  its name.
- An opened reference is an object: `"customer": {"id": "…", "name": "…"}`.
- Objects are read by level and type, each one once for a request, all in one snapshot.
- At most 4 levels, and at most 10 000 opened objects for a page. Beyond that the request is refused, never cut short.
- An object that is already on the path from the root is shown as its id, as in the PRD.

## Blocks

| # | Block | Done when |
|---|---|---|
| 1 | **Structures** | an object with an address is written, read, filtered and sorted by the city, kept in a revision and restored |
| 2 | **Lists** | an order with items is written and read whole, and a read during writes never mixes two states |
| 3 | **Filters inside lists** | every operator and its opposite give the same objects on the three databases and in the fake |
| 4 | **References** | a write that points at nothing is refused at the pointer |
| 5 | **Deletion** | an object can be deleted, brought back and erased, and the readers of the changes learn of it |
| 6 | **Rules of deletion** | `refuse`, `clear` and `cascade` hold while others write |
| 7 | **Selection** | a page of orders with the names of their customers, and a page of customers with their addresses, is one request and a fixed number of queries |

- **Block 1 also brings every new shape of the existing tables**: the mark of deletion in the registry and revisions without content. The previous stage showed
  what happens otherwise. Types defined before it have to be defined again in a fresh database.
- **Block 1 gives indexes and keys names that no table can have.** Today a list `b_idx` would collide with the index of the field `b`.
- **Block 2 measures the memory** of the largest document and the largest page before the limits above are settled. Decoded, a document of small nested values
  takes a hundred times its length.
- **Block 7** measures how the first dependent objects of each owner on a page are read, before the number 20 is settled.
- **Block 6** is tested like the changes of stage 2: writers and deletions at once, and afterwards no reference points at a deleted object.
- `make test-scale` gets lists and references.
- Blocks 3 and 7 depend only on what is before them in kind: 3 on 2, 7 on 4. The order can be changed.

## What the building corrected

### Block 1, structures

- **Every object has a row in the table of a structure, also without the structure**; its columns are then empty. Without the row, the end of
  a list sorted by the city would look through all objects for those without one. With it, the index answers. Analysis has to leave out
  the empty rows.
- **A document has at most 20 000 objects and lists**, in place of the limit of 512 KB for nested values. The memory goes by their
  number, and the old limit refused an address with a long text. 20 000 of them take 14 MB.
- **A page joins the tables of the structures** instead of reading each on its own, so an object and its structures are always of one state.
- Measured with a million objects: pages filtered or sorted by the city take 10 to 80 ms. A filter on the object in the order of the city takes
  1.6 s on MariaDB, 0.5 s on SQLite and 0.2 s on PostgreSQL; objects without a city take 0.35 s to find on SQLite.

### Block 2, lists

- **An entry is described without a name, a classification and a description**, which it shares with its list. Inside the store it is a field like
  any other, called `value`, so every kind works in a list without code of its own.
- **The column of the position is `_position`**, because an item of an order may well have a field `position`.
- **An entry without a value is refused**, `null` as well as `{}`: leaving it out would move the others.
- **One limit on a document, 50 000 values**, in place of the 20 000 objects and lists above and of the 1000 members of an object. Measured: the change of an
  object of 50 000 values takes 23 MB and 0.3 s, of 200 000 values 92 MB and 1.1 s, and a worker may use 256 MB.
- **A refusal has at most 1000 findings.** A list repeats what an object can have wrong a thousand times.
- **The limit of a page counts values, not entries**: 100 000, an empty column of an entry too. One object is always read whole.
- **An entry in an answer leaves out its empty fields.** With them, an object of a thousand entries came back larger than a document may be, and could
  not be sent back.
- **SQLite needed another journal, `WAL`.** Without it a write could not be committed while somebody read, and the worker that tried was left inside a
  transaction. Pages could cause that before, and lists make reading longer.

### Block 3, filters inside lists

- **`== null` on a list says that no entry has a value**, so that `!= null` holds when some entry has one.
- **A list of simple values is named by itself**: `tags == 'urgent'`. A list of structures as a whole cannot be asked about.
- **The two halves need different SQL.** "Some entry" is `IN`, and "no entry" is a subquery with `LIMIT 1`. MariaDB answers `NOT EXISTS` and a common
  value by collecting every entry first, which took more than five seconds among a million objects. The second half and a switch of its optimizer
  brought that to 10 ms. `EXISTS` in place of `IN` made SQLite look through all objects for a rare value, 3.3 s in place of 0.01 s.
- What stays slow: on MariaDB a common value in the order of another field, 1.1 s, and `or` between two conditions on a list, 2.1 s, more with each further one.
  Two ways out were measured and left: without the switch of the optimizer, `or` with a common value takes over 8 s in place of 1 ms, and one subquery for the
  conditions on one list does the same to two common values in the order of another field.

### Block 4, references

- **The table `type_references` moves to block 5, and `on_delete` to block 6.** Nothing reads either of them before, and a definition that promised `cascade`
  while no deletion kept it would be false.
- **A reference that is not there is looked for after everything else in the document is right**, so its findings do not come together with the others. The
  search needs ids that were already read.
- **`filterable` can be left out or `true`**, and is not written back. `false` is refused.
- **Two objects that point at each other can block each other on MariaDB** when both are written at once. The store repeats one of the writes up to three
  times. Eight clients that keep writing the same two such objects still get `503` for one write in ten or more. PostgreSQL and SQLite have none of it.
- `FOR NO KEY UPDATE` of a write means that an ordinary `UPDATE` of the mark of deletion would not stop anybody from pointing at the object: a deletion has to
  begin with `FOR UPDATE`.

### Block 5, deletion

- **The default `refuse` came with the deletion**, because without it a deletion would leave references that point at nothing.
- **The registry has a second mark, `erased`.** Without it, erasing again would be another change every time. A type defined before it has to be defined again in
  a fresh database.
- **Erasing is a change of its own**, `erase`, also when the object was deleted before: whoever keeps copies of the revisions has to learn of it.
- **A revision without content cannot be restored**, `409`, and the list of revisions says which have content.
- An unknown parameter of a deletion is refused: a misspelled `erase` would leave the content and look like a success.

### Block 6, rules of deletion

- **`type_references` says nothing about `on_delete`.** The definitions are read anyway to learn where a field is, and they hold it. The field in the table is not read any more
  either, and stays for whoever reads the database. No migration came with this block.
- **The registry of a type that cascades has the column `owner_id`**, with an index. The content of a deleted object is gone, and erasing its owner still has to
  find it to erase its revisions. A type defined before is not affected: none could cascade.
- **`clear` has more limits than a required field.** A required list or structure that could be left without any value cannot have it inside either.
- **An entry of a list that held only the reference is removed**, because a list has no empty entries. The later ones move up.
- **`cascade` stands only in a field of the object itself.** An object that belongs to an owner through an entry of a list would belong to several.
- **What loses a reference is read twice**: once to lock it, and once more to change it, one object at a time. A thousand objects with their lists together
  would not fit in the memory of a worker, and taking the change number of a type before the locks could block a writer for ever.
- Measured: a deletion that changes 1000 objects takes 3 to 4 s on PostgreSQL, 3 s on MariaDB and up to 1.4 s on SQLite. The writes to the types it
  touches wait for the last part of it.
- `referrers` also names the fields nothing points with, with what a deletion would do. It does not name what points at a dependent, which can refuse the deletion too.
- **What a deletion changes is locked in one statement for each field.** Found in the review: one by one, a deletion of an object whose 500 referrers were written by
  four writers lost to a deadlock every time on PostgreSQL. It still does when 900 are written without any pause: it ends in `503` and changes nothing. Locking them before the
  object itself would close that too, and is left out until somebody needs it.
- **A deletion also has a limit of 100 000 values** in the objects it changes besides the one that is deleted. The writes to their types wait for it, and a thousand objects with long lists took
  half a minute.
- **The limit does not count characters.** Clearing a reference in 990 objects with a text of a million characters each took 14 s, and writes to their type were answered with `503` meanwhile.
- **For the owner:** erasing an owner with more than 1000 dependents deleted earlier is refused until enough of them are erased one by one. And a dependent that moved to another owner keeps
  its old revisions when the first owner is erased.

### Block 7, selection

- **20 dependent objects for each owner stay.** Their ids are read with one query for up to 100 owners, a limited part of it for each. Measured among a million sales, one
  buyer with a hundred thousand of them: a page of 100 buyers with 20 sales each takes 120 ms on PostgreSQL and 90 ms on MariaDB, and a page of 100 sales with their
  buyers 19 and 12 ms.
- **An object is read once for each level, not for the whole request.** The levels need different fields of it, and all reads are of one moment.
- **What is read and what is shown have limits of their own.** What is opened counts with the lists in the 100 000 values of a page, which take 61 MB to read, and can have 10 million
  characters. One large object opened in every item of an order is read once and written a thousand times, so what is opened can also show 100 000 values and 10 MB. The
  review ran out of memory with only the last of these: empty fields, long texts and dependent objects have to be counted before they are read or written.
- **A name used twice is refused**, except beside `*`. With `customer{name},customer{note}` one of them would be lost without a word.
- **Dependent objects need braces.** Without them there is nothing to say what to show, and a list of ids would look like a field.
- **An unknown parameter of a read of one object is refused**, as in a list. Before, `?fields=` was ignored there.

### The review of the whole stage

- **The column of a pinned reference will be `_<field>_rev`.** `<field>_rev` can already be the name of a field.
- **Every read of objects goes through `ObjectQuery`**, also of opened ones, which had two queries of their own. Only the ids of dependent objects are found apart from it.
- **A moment was read twenty times slower than any other value**, because of how PHP reads a `Z`. A page of nothing but moments ran out of time.

## Left out

- **Pinned references**, to one revision of the target. The PRD has them in stage 6, and allows switching them on in place, so waiting costs nothing.
- **A structure or a list inside a structure or a list.** The PRD allows two levels. The second needs another kind of key and table names that no
  longer fit in 63 bytes. It is refused as unknown, and can be added without changing what exists.
- **Selecting other objects that point back**, those that do not depend on the object. A filtered list answers it.
- **A copy of the target's fields** that outlives it.
- **The state of a target at a point in time**: stage 6.
- **Queries on a list without its object**: a possible extension in the PRD.

## What the later stages have to mind

- **Stage 4**: a row filter belongs to `ObjectQuery`, which every read of objects goes through, and to `ObjectSnapshot::firstDependents()`, which finds the ids of the dependent ones. A refused deletion and `referrers` name objects the caller may not see. An opened reference needs the rules of its own type. Erasing
  needs a right of its own; until then whoever reaches the service can erase what an `erasable` type holds.
- **Stage 5**: a new major version gets its own tables of structures and lists, and the references of the old one must not count any more when something is deleted. What is checked when a dependent type is
  defined, its name and whether it is `erasable`, has to be checked from the other side too when its owner gets a field or becomes `erasable`.
