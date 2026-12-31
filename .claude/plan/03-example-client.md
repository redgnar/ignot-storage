# 03 — an example client: a register of contracts

**Status: approved on 2026-12-30.** Requirements: [`docs/prd.md`](../../docs/prd.md), "Users and use cases" and the
risk "The store is never used outside development". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when somebody can start the store and the example with two commands, look up a counterparty, change a contract, see its history and hand
counterparties over to another unit, and when the list of what the store lacked on the way has been read by the owner.

**The list is the point, the application is the means.** Until now only tests have used the store, and they ask what we thought of.

## Decided by the owner

1. **What comes after stage 3?** **Decided on 2026-12-30: connecting a client**, before profiles. Files are built beside it.
2. **Which one?** **Decided on 2026-12-30: a small example application**, about organisational units, contracts and counterparties.

## The model

Names and fields are made up for this example. All data is generated.

| Type | What it holds | Points at | Kept |
|---|---|---|---|
| `unit` | name, address, status | `parent`, another unit | versioned |
| `employee` | name, e-mail, phones, role | `unit` | audited |
| `contract_category` | name, months of notice, renews by itself | `parent`, another category | |
| `counterparty` | person or company, name, birth date, phones, tags, relations with other counterparties | `unit`, `contact`, `relations.other` | versioned, audited, erasable |
| `counterparty_address` | kind, street, city | `counterparty`, deleted with them | erasable |
| `contract` | number, status, dates, yearly value, how it is paid, how it ended | `counterparty`, `unit`, `category` | versioned, audited, erasable |
| `lease_terms`, `supply_terms` | what only a contract of that sort says | `contract`, deleted with it | versioned, erasable |
| `issue` | number, dates, status, amounts, list of events | `contract`, `handler` | versioned, audited, erasable |

## Why this subject

It asks for things no test of ours has asked for. What is expected of each, to be checked by building:

| The register needs | Today |
|---|---|
| to find a counterparty by a part of the name, in any case of letters | a filter only compares whole values |
| contracts of the counterparties of one city | a filter does not go through a reference |
| everything below one unit in the tree | the client walks the tree, level by level |
| a new sort of contract with fields of its own | a new type, without a deployment; the client has to know its name |
| fields required of a company but not of a person | a type cannot say it; the client checks |
| a unit with a manager among its employees | two types cannot point at each other |
| no two contracts with one number | nothing is unique but the id |
| a counterparty handed over with all their contracts | many writes; one that fails in the middle leaves half of them |
| the number of contracts in a list and the sum of their values | no counts or sums |
| one more field in a type that already has data | not until stage 5 |
| the signed contract as a file | not until the plan for files |

**None of these is fixed in passing.** Each is written down with what the client had to do instead. A defect, such as a wrong answer, is
fixed at once in a merge request of its own.

## Decisions

- **It lives here, in `examples/contract-register/`**, and is a client like any other: it speaks HTTP only, and shares no class and no table with the store. The PRD keeps
  connectors of real systems in projects of their own; an example belongs with what it explains.
- **PHP with Symfony and Twig, pages made on the server**, no build step for a frontend. Its own `composer.json`, so the store gets no new dependency.
- **No database of its own**, except the copy for searching in block 4. The store is the only place of the data.
- **The types are JSON files**, sent by a command that can be repeated.
- **The data is generated from a seed**, so that every run gives the same: 2000 counterparties by default, more on request.
- **Its gates are in `make ci`**: coding standard, PHPStan on the same level, and tests against the real store. No mutation testing.
- **No login.** Whoever opens it chooses an employee, who becomes the `Caller-Identity`. It is served on the local machine only.

## Blocks

| # | Block | Done when |
|---|---|---|
| 1 | **Types and data** | `make example` defines the types and fills them; a test holds the definitions to the store |
| 2 | **Looking up** | a list of counterparties and one of contracts, with filters, order and pages; the card of a counterparty with addresses, contracts and issues |
| 3 | **Working** | a counterparty and a contract are created and changed; two people editing at once are told; history, restoring, deleting and erasing |
| 4 | **Processes** | counterparties are handed over to another unit and an interrupted run can be continued; a copy for searching follows `/changes` |
| 5 | **What it showed** | the table above with what really happened, how long the pages take, and a proposed order of what to build next |

### 1. Types and data

**What the building corrected:**

- **The example has a store of its own**, `example-store` with the database `contract_register`, so that it meets neither the types nor the data somebody
  develops with.
- **Filling never changes what is there**: every object is sent with `Expected-Revision: 0`. Repeating it finishes an interrupted run, and
  leaves alone what somebody has changed or deleted since.
- **Made-up data has to agree with itself.** The first version drew every value alone, so contracts began before their unit existed and people signed at 16. A test now walks the
  whole register.
- **15 243 objects of 2000 counterparties took a minute**, six at a time against four workers on PostgreSQL. There is no way to send many
  objects in one request. The first version of the data for 20 000 counterparties was 134 280 objects more and took 10 minutes, with other tests running on the same machine.
- **An entry of `relations` cannot require its `other`**, because a field that is cleared by a deletion cannot be required. After the other counterparty
  is deleted, "a guarantor" without a name stays.
- **An object that points at something deleted since is written without that reference**, unless the reference is required. Otherwise a register that is
  enlarged later would silently lack objects.

### 2. Looking up

**What the building corrected:**

- **The beginning of a name can be asked for after all**: from `Now` up to `Now` with the highest character there is behind it. It reads an index, and the letters have to be in the same case. So 2 in the
  list below is about the middle of a text and about the case.
- **Whoever looks for a city gets a list of addresses**, each with its counterparty, instead of a list of counterparties. For looking somebody up that is enough. The contracts of the counterparties of a city
  would still need a query for each hundred of them, so 5 stays in the list, below the others.
- **The issues of a counterparty are found through the contracts on the page**, with one more request, for the same reason.
- **The client must not repeat a list that took too long.** It repeated every `503` five times, so a list given up after 5 seconds would have been asked for 30 seconds. Only writes are repeated now, and a store that does not answer at all is reported at once.
- **Choosing who one is comes with block 3**, because reading asks for no caller.

Whole pages with 4.5 million objects behind them, in the mode for development, medians of nine: 52 to 131 ms for the lists of counterparties and addresses, 90 ms for all contracts, 205 ms for a card,
which takes three requests. Without its lookup, the active contracts of a unit took 800 ms. **The active contracts of all units that end soon took 777 ms**, and that lookup does not help them: it begins with the unit. A list
of its own needs a lookup of its own.

### 3. Working

**What the building corrected:**

What the store made easy:

- **A form that is sent twice needs nothing.** The id is made with the empty form, and the second write finds its content there and succeeds.
- **Somebody who was faster is found by `Expected-Revision`, and shown by the revisions.** The content the form was opened with is still there, so the client can tell what they changed from
  what was typed. The first idea was to keep all that was typed: it would have taken back their changes in fields nobody touched. Now those go into the form, and only a field both changed is to be decided.
- **A JSON Pointer is the name of an input**: `/phones/1/number` needs no table that translates it. The client only has to drop empty rows before it sends and shows them, or the numbers differ.
- **Deleting is asked in advance**: `/referrers` says what is in the way, what goes along and what loses its reference, and a refusal names the same.

What the client had to do instead:

- **The rules between fields are checked by the client**: a company has a tax number and no birth date, an active contract has a number, a terminated one a termination. **They are said first, and those of the store
  only after them**, because a document cannot be checked without writing it. So somebody may correct a form twice.
- **A number that no other contract has** is looked for before every write, also before a restoration: a number given away since comes back with an earlier revision or with a
  deleted contract, and the first version did not see that. A number given between the question and the write is still there twice.
- **Every name behind an id is a request of its own.** `id` is an unknown field for a filter, and a revision opens no reference. The history asks for each person in it, the page of a deletion for each object it names.
- **The history comes from two lists**: the revisions say whether there is content and what was restored, the audit says what was done and to which fields. Each has a cursor of its own, and the client joins them by the number of
  the revision.
- **A deletion is undone for one object only.** A counterparty comes back without the addresses, which are not versioned and so are gone, and nothing says what had gone along. Before a deleted one is erased, nothing
  can tell either which others that would erase. The page can only warn of both.
- **An entry of `relations` whose other counterparty was deleted** is left out of the form, and so goes with the next change.
- **Another counterparty is found in two steps**: the beginning of the name, then a choice of ten, because a list of all of them is too long and there are no scripts here.

Decided on the way:

- **`Caller-Identity` is the id of the employee**, not the name or the e-mail: it stays in the audit after an erasure, and it does not change when a name does.
- **Whoever writes is asked before the form is opened.** When the choice is lost in between, the form comes back instead of the question, so that nothing typed is lost.
- **A form of another site is refused by its `Origin`**, for every request that writes, so no form can forget a token and there is none to keep.
- **Addresses and the terms of a lease or a supply are only shown.** Their forms would ask the store for nothing new.

## What it showed so far

Kept while the blocks are built; block 5 closes it. Measured on 2026-12-30 and 31 with PostgreSQL on a development machine, one read at a time.
Nothing here is changed in passing.

**What holds:**

- **The model fits.** Trees, a person or a company in one type, relations between counterparties, and terms of their own for each sort of contract needed no way around.
- **Writing does not slow down as the tables grow**: 1.48 million new objects took 91 minutes, 270 a second on average, and none was refused.
  The next 1.67 million went in at 278 a second. From 3.5 to 4.0 million it was 126 a second, while the same machine ran test suites, and 251 again once those were over.
- **Data was added up to 4.5 million objects**, 600 000 counterparties and 1.5 million contracts, 7 GB. The owner ended it there: more of it would show nothing new.
- **A run can be interrupted and repeated.** The machine slept for 8 hours in the middle of one, and it went on by itself.
- **Reading by an id, by one reference, or in the order of one field stays level**: medians of 11 to 23 ms with 150 000 objects, 13 to 23 ms with 1.5 million, 12 to 23 ms with 4.5 million.
- **An object costs about 1.6 KB** of the database, with its indexes, revisions and changes.

**What does not, in the order proposed for building:**

| # | What | What it costs | What would help |
|---|---|---|---|
| 1, **built** as [lookups](05-lookups.md) | **A list filtered by one field and sorted by another gets slower with the data.** Every filterable field has an index of its own, so the active contracts of a unit by their end are found by walking the contracts of all units. | About 50 ms with 150 000 objects, 94 ms with 1.5 million, 554 ms with 4.5 million | An index of several fields, named in the definition. On a copy of 1.06 million contracts the query went from 328 ms to 0.1 ms, for an index of 69 MB beside 41 MB for one field |
| 2 | **No search by a part of a text.** `contains` and `like` are refused. | A counterparty is found only by the whole name, in the same case of letters | A filter for it, or the copy for searching of block 4 |
| 3 | **One object in one request**, also when nothing changes. | 15 million objects take about 15 hours; going again over 1.5 million that are already there took about an hour | A write of many objects |
| 4 | **No number of the objects found**, and no sums. | A list cannot say "1 of 340" | A count, perhaps with a limit |
| 5 | **A filter does not go through a reference.** `counterparty.name` is an unknown field. | Contracts of the counterparties of one city need two queries, and the client joins them | A filter through one reference. Block 2 could do without it |
| 6 | **A deletion leaves an empty entry in a list**: "a guarantor" of nobody. | Every client has to know and hide it | Removing the entry when its reference is cleared, as a choice in the definition |
| 7 | **Two types cannot point at each other.** | A unit cannot name its manager among the employees | Changing a type, stage 5 |
| 8 | **A type cannot require a field only of some objects**, nor a number that no other object has. | Block 3 checks the first in two classes of its own, and looks for the second before it saves or restores, which another write in between gets around | A unique field, before conditions between fields: only the first cannot be done by a client |
| 9 | **A filter cannot name ids**, and a revision opens no reference. | One request for each name: up to 20 people in a page of history, and 10 objects of each type that points at one to be deleted | `id` as a field of a filter |
| 10 | **A deletion with what goes along is not undone as a whole**, and nothing says afterwards what had gone along. | A counterparty comes back without the addresses | The deletion that took an object along, named in its audit |
| 11 | **A document cannot be checked without writing it.** | The findings of the client and those of the store come one after the other | A write that only checks |

## Deliberately left out

- Approvals, documents and mail: they ask the store for nothing new.
- Files and access profiles. The report of block 5 says what the example would do with them.
- Any real data, and any import.
