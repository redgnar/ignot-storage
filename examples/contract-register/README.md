# A register of contracts

A small client of the store: the contracts that the units of an organisation have with others. It speaks HTTP with the store and has no
access to its database. The people, companies and contracts are made up.

```sh
make install                       # once; all of them in the root of the repository
make example                       # a store of its own on http://localhost:8001, filled with 2000 counterparties
make example COUNTERPARTIES=200    # a smaller register
make example-clean                 # start over, for example after a change in types/ of more than the lookups
```

`make example` and the commands it runs can be repeated: what is already in the store is left as it is.

A counterparty with their addresses and the names of who looks after them:

```sh
curl -G http://localhost:8001/objects/counterparty -d limit=1 \
  --data-urlencode 'select=name,unit{name},contact{last_name},counterparty_address{kind,city}'
```

## The types

They are in [`types/`](types), one file for each, numbered so that a type comes after those it points at.

- **Units** and **categories of contracts** are trees: each points at the one above it.
- **What only one sort of contract says has a type of its own**, `lease_terms` and `supply_terms`, deleted with its contract. Another sort is another file.
- **A counterparty cannot be deleted while they have contracts.** Their addresses go with them.

`make example-check` holds the example to the store.
