# The office of an insurance broker

A small client of the store. It speaks HTTP with it and has no access to its database. The people, companies and contracts
are made up.

```sh
make install                  # once; all of them in the root of the repository
make example                  # a store of its own on http://localhost:8001, filled with 2000 customers
make example CUSTOMERS=200    # a smaller office
make example-clean            # start over, for example after a change in types/
```

Both `make example` and the commands it runs can be repeated: what is already in the store is left as it is.

A customer with their addresses and the names of who looks after them:

```sh
curl -G http://localhost:8001/objects/customer -d limit=1 \
  --data-urlencode 'select=name,broker{name},advisor{last_name},customer_address{kind,city}'
```

## The types

They are in [`types/`](types), one file for each, numbered so that a type comes after those it points at.

- **Brokers** and **insurance lines** are trees: each points at the one above it.
- **What an insurance is about has a type for each kind**, `motor_risk` and `home_risk`, deleted with its contract. Another kind is another file.
- **A customer cannot be deleted while they have contracts.** Their addresses go with them.

`make example-check` holds the example to the store.
