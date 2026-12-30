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

## Deliberately left out

- Approvals, documents and mail: they ask the store for nothing new.
- Files and access profiles. The report of block 5 says what the example would do with them.
- Any real data, and any import.
