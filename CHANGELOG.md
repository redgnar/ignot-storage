# Changelog

For each version first what whoever upgrades has to do, in this order, and then what is new.

## Next

**To do**

1. With `TRUSTED_CALLERS=key`, let each application sign with the name of its key: `Caller-Identity` and the `actor` of a token are `billing`, or begin with `billing/`. Any other name is refused.

**New**

- A profile can say [what may be written](docs/access.md#what-can-be-written), and the answer to a change of a type has `no_longer_writes`. No profile of before writes anything.
- The store keeps and logs [who changed a type or a profile](docs/architecture.md#who-changed-a-definition). `GET /profiles` has `changed_by` and `changed_at`.
