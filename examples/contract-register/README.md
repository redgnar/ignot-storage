# A register of contracts

A small client of the store: the contracts that the units of an organisation have with others. It speaks HTTP with the store and has no
access to its database. The people, companies and contracts are made up.

```sh
make install                       # once; all of them in the root of the repository
make example                       # pages on http://localhost:8002, and their store on http://localhost:8001 with 2000 counterparties
make example COUNTERPARTIES=200    # a smaller register
make example-clean                 # start over, for example after a change in types/ of more than the lookups
```

`make example` and the commands it runs can be repeated: what is already in the store is left as it is.

A counterparty with their addresses and the names of who looks after them. Reading needs a token of the store:

```sh
TOKEN=$(curl -s http://localhost:8001/access-tokens -H 'Content-Type: application/json' \
  -d '{"profile": "register_reader", "actor": "me"}' | sed 's/.*"token":"\([^"]*\)".*/\1/')
curl -G http://localhost:8001/objects/counterparty -H "Authorization: Bearer $TOKEN" -d limit=1 \
  --data-urlencode 'select=name,unit{name},contact{last_name},counterparty_address{kind,city}'
```

## The pages

There is no login, and they are served to this machine only. They read with one token for everybody, of a [profile](profiles/register_reader.json) that shows everything, and keep it in their cache until
shortly before it ends.

- **Counterparties** by the beginning of the name, kind, unit and tag, and a card for each with addresses, contracts and issues.
- **Contracts** by unit, status and end.
- **Addresses** by city and postal code, because a filter of the store does not reach them from their counterparty.

## The types

They are in [`types/`](types), one file for each, numbered so that a type comes after those it points at.

- **Units** and **categories of contracts** are trees: each points at the one above it.
- **What only one sort of contract says has a type of its own**, `lease_terms` and `supply_terms`, deleted with its contract. Another sort is another file.
- **A counterparty cannot be deleted while they have contracts.** Their addresses go with them.

`make example-check` holds the example to the store.
