# 03 — an example client: the office of an insurance broker

**Status: approved on 2026-12-30.** Requirements: [`docs/prd.md`](../../docs/prd.md), "Users and use cases" and the
risk "The store is never used outside development". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when somebody can start the store and the example with two commands, look up a customer, change a contract, see its history and hand
customers over to another broker, and when the list of what the store lacked on the way has been read by the owner.

**The list is the point, the application is the means.** Until now only tests have used the store, and they ask what we thought of.

## Decided by the owner

1. **What comes after stage 3?** **Decided on 2026-12-30: connecting a client**, before files and profiles.
2. **Which one?** **Decided on 2026-12-30: a small example application**, with contracts, customers, brokers and employees.

## The model

General terms of the trade, with names and fields made up for this example. All data is generated.

| Type | What it holds | Points at | Kept |
|---|---|---|---|
| `broker` | name, address, status | `parent`, another broker | versioned |
| `employee` | name, e-mail, phones, role | `broker` | audited |
| `insurer` | name, address, contacts | | |
| `insurance_line` | name, months of notice, renews by itself | `parent`, another line | |
| `customer` | person or company, name, birth date, phones, tags, relations with other customers | `broker`, `advisor`, `relations.other` | versioned, audited, erasable |
| `customer_address` | kind, street, city | `customer`, deleted with them | erasable |
| `contract` | policy number, status, dates, premium, how it is paid, what is covered | `customer`, `broker`, `insurer`, `insurance_line` | versioned, audited, erasable |
| `motor_risk`, `home_risk` | what only a contract of that line has: a vehicle, a building | `contract`, deleted with it | versioned, erasable |
| `claim` | number, dates, status, amounts, list of events | `contract` | versioned, audited, erasable |

## Why this domain

It asks for things no test of ours has asked for. What is expected of each, to be checked by building:

| The office needs | Today |
|---|---|
| to find a customer by a part of the name, in any case of letters | a filter only compares whole values |
| contracts of the customers of one city | a filter does not go through a reference |
| everything below one broker in the tree | the client walks the tree, level by level |
| a new line of insurance with fields of its own | a new type, without a deployment; the client has to know its name |
| fields required of a company but not of a person | a type cannot say it; the client checks |
| a broker with a main contact among their employees | two types cannot point at each other |
| no two contracts of an insurer with one policy number | nothing is unique but the id |
| a customer handed over with all their contracts | many writes; one that fails in the middle leaves half of them |
| the number and the sum of premiums of a list | no counts or sums |
| one more field in a type that already has data | not until stage 5 |
| the policy as a file | not until the plan for files |

**None of these is fixed in passing.** Each is written down with what the client had to do instead. A defect, such as a wrong answer, is
fixed at once in a merge request of its own.

## Decisions

- **It lives here, in `examples/brokerage/`**, and is a client like any other: it speaks HTTP only, and shares no class and no table with the store. The PRD keeps
  connectors of real systems in projects of their own; an example belongs with what it explains.
- **PHP with Symfony and Twig, pages made on the server**, no build step for a frontend. Its own `composer.json`, so the store gets no new dependency.
- **No database of its own**, except the copy for searching in block 4. The store is the only place of the data.
- **The types are JSON files**, sent by a command that can be repeated.
- **The data is generated from a seed**, so that every run gives the same: 2000 customers by default, more on request.
- **Its gates are in `make ci`**: coding standard, PHPStan on the same level, and tests against the real store. No mutation testing.
- **No login.** Whoever opens it chooses an employee, who becomes the `Caller-Identity`. It is served on the local machine only.

## Blocks

| # | Block | Done when |
|---|---|---|
| 1 | **Types and data** | `make example` defines the types and fills them; a test holds the definitions to the store |
| 2 | **Looking up** | a list of customers and one of contracts, with filters, order and pages; the card of a customer with addresses, contracts and claims |
| 3 | **Working** | a customer and a contract are created and changed; two people editing at once are told; history, restoring, deleting and erasing |
| 4 | **Processes** | customers are handed over to another broker and an interrupted run can be continued; a copy for searching follows `/changes` |
| 5 | **What it showed** | the table above with what really happened, how long the pages take, and a proposed order of what to build next |

### 1. Types and data

**What the building corrected:**

- **The example has a store of its own**, `example-store` with the database `brokerage`, so that it meets neither the types nor the data somebody
  develops with.
- **Contracts, risks and claims are erasable too.** The approved table had only the customer and the address, but a plate or the description of a
  damage says as much about a person, and a type cannot get the option later.
- **Filling never changes what is there**: every object is sent with `Expected-Revision: 0`. Repeating it finishes an interrupted run, and
  leaves alone what somebody has changed or deleted since.
- **14 917 objects of 2000 customers took about a minute**, six at a time against four workers on PostgreSQL. There is no way to send many
  objects in one request.
- **An entry of `relations` cannot require its `other`**, because a field that is cleared by a deletion cannot be required. After the other customer
  is deleted, "a spouse" without a name stays.

## Deliberately left out

- Commissions, offers, documents and mail of a real office: they ask the store for nothing new.
- Files and access profiles. The report of block 5 says what the example would do with them.
- Any real data, and any import.
