# 10 — diagnostics: what works, what is slow, and what to do about it

**Status: approved on 2027-01-01.** Asked for by the owner on 2027-01-01: observability and metrics, "so that one can diagnose what works and what has to be improved because it is not efficient". How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when somebody who does not know the code finds the slow list of the example with one command, adds the lookup it proposes, and sees in the numbers that it helped.

Today the store says nothing about its speed. It logs refused tokens, lost files and broken migrations, and whoever asks why something is slow has to look into the database.

## 1. Metrics

RoadRunner serves them in the format of Prometheus, at a port of its own that belongs to neither door. Any common tool can collect and draw them.

| What is measured | By |
|---|---|
| how many requests, how long each took and how it ended | route, type, status |
| how much of that was the database, and how many queries | route, type |
| how long a write waited for others, was run again, or gave up with `503` | type |
| how many objects a page or a deletion had | route, type |
| how many workers are busy, their memory, requests that wait for one | — |
| how far a migration is, and files that wait to be removed | type |

- **No id, value, person, token or address is in a metric**, only names of routes and types. That also keeps their number small.
- **Measuring never breaks or delays a request.** When it fails, the request goes on.

## 2. What is slow, and the advice

Metrics say that lists of contracts are slow. They do not say which ones. So the store also counts the **shapes** of its lists: what is compared and in which order, without the values.

```
contract   unit == ? and status == ?   sort ends_on   1 240 times   0.44 s typical   1.9 s longest
```

- **Each worker counts in memory and adds to one table every half a minute**, after an answer was sent, so reading does not wait for writing. A worker that is killed loses half a minute.
- At most 200 shapes for each type are kept, for 30 days. The condition of an access profile is part of the shape, because it is part of the query.
- **A request that takes longer than a limit, 1 second unless set otherwise, writes one line to the log**: route, type, shape, time, and how much of it was the database. No values.

**`bin/console app:diagnose`** reads all of it and answers in plain sentences, the most expensive first:

| It says | For example |
|---|---|
| which list needs a [lookup](../../docs/type-definition.md#lookups), ready to be sent | `contract`: add `{"equal": ["unit", "status"], "sort": "ends_on"}`, used 1 240 times, 9 minutes in all |
| which lookup or `filterable` nobody has used for 30 days | each of them slows every write down |
| which list no lookup can help, and why | a condition on a list in the order of another field |
| what somebody has to run | statistics were not refreshed for 9 days; a migration has waited for 2 hours; the purge does not run |
| that there is nothing to do | every list of the last 30 days took less than 0.2 s |

- It changes nothing, and proposes only what it can derive from a shape and the definition.
- `--format=json` gives the same to a program, and the command ends with `1` when something does not work, as opposed to being slow. So it can be watched like `app:types:check`.
- For that, each of the store's own commands leaves the time of its last run behind.

## Blocks

1. **Metrics**: the port, the numbers above, a limit of names, a test that no value gets into them.
2. **Shapes and the log of slow requests.**
3. **`app:diagnose`**, and its proof on the 1.5 million contracts of the example: the slow list is found, the proposed lookup is added, the list gets fast. What measuring costs is measured too: no more than 2 % of a request's time.

One pull request of its own, built beside stage 6.

## What it gives up

- **Whoever wants charts and alarms needs a tool that collects the metrics.** The documentation has an example for it. The command works without one.
- A shape tells that somebody asks for contracts by unit and status. That is why it is at neither door, and only on the machine of the store.

## Deliberately left out

- **Traces through several systems** (OpenTelemetry). Worth it when a request goes through several services and somebody collects them. The store would be one step in them.
- Screens of its own, alarms, and lookups that are added without asking.
