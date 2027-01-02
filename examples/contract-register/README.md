# A register of contracts

A small client of the store: the contracts that the units of an organisation have with others. It speaks HTTP with the store and has no
access to its database. The people, companies and contracts are made up.

```sh
make install                       # once; all of them in the root of the repository
make example                       # pages on http://localhost:8002, and their store on http://localhost:8001 with 2000 counterparties
make example COUNTERPARTIES=200    # a smaller register
make example LARGEST=2500          # one counterparty with so many more contracts
make example-change DRY_RUN=1      # what would be done to the type of the contracts
make example-change                # change it, while the pages are used
make example-clean                 # start over, for example after a change in definitions/ that needs a migration
```

`make example` can be repeated: what is already in the store is left as it is.

A counterparty with their addresses and the names of who looks after them. Reading needs a token of the store:

```sh
TOKEN=$(curl -s http://localhost:8001/access-tokens -H 'Content-Type: application/json' \
  -d '{"profile": "register_reader", "actor": "me"}' | sed 's/.*"token":"\([^"]*\)".*/\1/')
curl -G http://localhost:8001/objects/counterparty -H "Authorization: Bearer $TOKEN" -d limit=1 \
  --data-urlencode 'select=name,unit{name},contact{last_name},counterparty_address{kind,city}'
```

## Who sees what

There is no login, and the pages are served to this machine only. Whoever opens them chooses an employee and one of three [profiles](definitions/profiles) first. Nothing proves either choice.

| Profile | What is seen | Forms |
|---|---|---|
| [`register_reader`](definitions/profiles/register_reader.json) | the whole register | yes |
| [`unit_staff`](definitions/profiles/unit_staff.json) | the employees, counterparties and contracts of the employee's own unit. An e-mail address, a birth date, a phone number and a tax number are masked, and relations are hidden | no |
| [`auditor`](definitions/profiles/auditor.json) | the contracts of every unit with their terms and issues, and of a counterparty or an employee nothing that is personal | no |

- **The pages ask for a token for each employee**, and look up the unit for it themselves. It is kept in their cache until shortly before it ends, and replaced when the store does not take it any more.
- **What can be asked for is read from the definitions**, because the store gives each profile its own: a page leaves out a column, a filter or a list that is not in them.
- **A mask is an object of its own on the way through the pages**, shown as `….org (masked)`. It cannot be encoded, so it is never written back.
- **Forms, deleting and restoring are there only for the profile that shows everything.** What another one hides or masks would be lost with the first change.
- **A filter reaches only the fields of its own type.** Addresses, terms and issues do not say which unit they belong to, so `unit_staff` has no rule for them, and does not see them. A field with the unit in each of them would change that.
- A contract can be with a counterparty of another unit. Its staff see that there is one, and not who.

## The pages

Whoever changes something becomes the `Caller-Identity`. Writes need no token.

- **Counterparties** by a part of the last name or of the name of a company, whatever its case and accents, among those the profile shows. Also by kind, unit and tag, and a card for each with addresses, contracts and issues.
- **Contracts** by unit, status and end.
- **Addresses** by city and postal code, because a filter of the store does not reach them from their counterparty.
- **Forms** for a counterparty and a contract. What is wrong is said at its field, and what was typed stays.
- **When somebody else was faster**, the form comes back with their changes beside yours, and is saved only when you say so again.
- **A number is given to one contract only.** The store sees to that, and the form names the counterparty of the contract that has it, when whoever types can see that.
- **Handing a counterparty over** to another unit, with a new contact and the contracts of its unit. Contracts that other units concluded stay with those.
- **The history** of a counterparty and a contract, with every revision to look at and to restore.
- **Deleting** names what would go along and what is in the way. **What was deleted together comes back together**, and a page names what did not come back and why. **Erasing** is asked for on a page of its own.

## How the forms work

- **The page makes the id of a new object**, so a form that is sent twice creates one object.
- **Every write sends the revision it was decided on** as `Expected-Revision`. The changes of somebody faster are found by comparing three contents: the revision the form was opened
  with, the one that is there now, and what was typed.
- **A handover is one request**, kept whole or not at all, as long as the counterparty has fewer than 1000 contracts to move. With more it takes several, and the counterparty goes with the last one.
  When one of them fails, the page says how many contracts have gone. Handing over again goes on with the others, also later and from another browser.
- **The checks a type cannot make** are in `CounterpartyRules` and `ContractRules`.
- **A form is taken only from these pages**, by the `Origin` the browser sends with it. With `curl`, add `-H 'Origin: http://localhost:8002'`.

## A type that changes

[`change/`](change) holds the files a merge request would change: the [type as it is in the end](change/types/contract.json) and what leads there. `make example-change` puts them over those of `definitions/`, and has the [command of the store](../../docs/definitions.md#doing-it) do the rest.

| File in `change/migrations/contract/` | Kind | What it does |
|---|---|---|
| [`01-signed_on.json`](change/migrations/contract/01-signed_on.json) | in place | a contract gets the day it was signed, which can be left empty |
| [`02-runs_until.json`](change/migrations/contract/02-runs_until.json) | a migration | `ends_on` becomes `runs_until`, because a contract that is renewed does not end. `payment.frequency` is a number, `payment.times_a_year` |

- **Another program does the work**: `app:migrations:run` of the store, which `make example` starts with it.
- **The pages work before, during and after.** `ContractShape` knows both names of a field, and the definition says which one there is. What was asked for between the two is asked for once more.
- **While contracts are migrated they can be read, and nothing of them can be saved.** A form says so when it is opened, and keeps what was typed when it is sent.
- **A form from before the change comes back in the fields of now**, filled with what was typed, and is saved when it is sent again. Without that the store would refuse it, because no old document fits.
- **An earlier revision is shown with the names of its time.** It can be restored when it is the one the migration wrote again.
- **A list in the order of a field begins again** when its next page is asked for after the change, and says so.

## The types

They are in [`definitions/types/`](definitions/types), one file for each, beside the profiles: a [directory the store takes](../../docs/definitions.md), which finds the order itself.

- **Units** and **categories of contracts** are trees: each points at the one above it.
- **What only one sort of contract says has a type of its own**, `lease_terms` and `supply_terms`, deleted with its contract. Another sort is another file.
- **A counterparty cannot be deleted while they have contracts.** Their addresses go with them.

`make example-check` holds the example to the store.
