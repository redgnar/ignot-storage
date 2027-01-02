# 17 — tokens signed by a registered issuer

**Status: approved and built on 2027-01-02**, without block 4. What the building changed is [at the end](#what-the-building-corrected). Chosen by the owner out of "Later" of the [review](11-architecture-review.md). Plans 12 and 13 are not approved yet. It can be built without them; it leans on plan 13 only for who wrote something. How a block is executed is in `CLAUDE.md`, "Executing a plan".

Done when a page whose login service signs tokens reads from the public door without a service of ours in between, when a partner signs their own and reaches nothing but their own part, and when each mistake in the table below has a test that fails without its defence.

Today every token is asked for at the management door, so each consumer needs a server inside the network. The tokens of today stay as they are, and stay the usual way.

## 1. The issuer

```http
PUT /issuers/partner_north
Caller-Identity: operations/anna

{
  "description": "The workshop in the north signs its own tokens.",
  "issuer": "https://login.north.example",
  "audience": "https://store.example.org",
  "keys": [{"id": "2027-01", "algorithm": "ES256", "public_key": "-----BEGIN PUBLIC KEY-----…"}],
  "profiles": ["partner"],
  "profile_claim": "store_profile",
  "values": {"workshop": {"fixed": "north"}, "unit": {"claim": "unit_id"}},
  "actor_claim": "sub",
  "longest_life": 900
}
```

- **Registered at the management door, like a profile**: with a revision, an author and a line in the log, as plan 13 has it for profiles. It gives nobody new power, because whoever reaches that door can issue any token today. It counts at once on every server, which a setting in the environment would not.
- **`profiles` are the only ones it may give.** The token names one of them in `profile_claim`; with a single profile the claim can be missing.
- **`values` says where each parameter comes from**: a claim, or a fixed value the issuer cannot change. So a partner who signs themselves stays in their own workshop, whatever they write into the token. Every parameter of the profiles has to be there, or the registration is refused.
- **The actor is `partner_north:` and the claim.** An issuer can only sign as its own people. The names of application keys have no colon, so the two are never taken for each other.
- **Two issuers cannot have the same `issuer`**, and a private key that is sent by mistake is refused and not kept.

**The token** is a JSON Web Token, sent as `Authorization: Bearer`. It has `iss`, `aud`, `iat`, `exp`, the `kid` of its key in the header, and the claims named above. A token of the store has 43 characters and no dot, so one look tells which of the two it is, and neither is tried as the other.

From there on nothing is new: the profile and the values make a `Reader` in `FindReader`, and everything behind it is the same.

## 2. What is checked, and by whom

**The signature is checked by a library.** Proposed: `lcobucci/jwt` 5.7, whose code was read for this. Its last release is of 2026-12-30, and it supports PHP 8.4 to 8.6. It compares the algorithm of the token with the one it is told to use, refuses RSA keys below 2048 bits, tokens with `crit` and encrypted ones, has
no `none`, and takes our clock. Another widely used one was read too: it leaves audience and issuer to the caller, does not look at `crit`, and keeps the allowed difference of the clocks in a static variable, which a worker that serves many requests should not have.

**It does not do everything**: with the check we need, a token without `exp` is valid for ever, because the stricter one also demands `nbf`, which many issuers leave out. So these are ours, in one class: `exp` and `iat` have to be there, and the limits of life, size and claims.

| Known mistake | The defence, each with a test |
|---|---|
| `alg: none`, or an algorithm the key is not for | the algorithm comes from the registered key, never from the token |
| a public key used as the secret of `HS256` | only `ES256` and `RS256` can be registered |
| a key the token brings along, or its address (`jwk`, `jku`, `x5u`) | never read. `kid` is only compared with the ids of this issuer |
| a token of issuer A that says it is from B | keys are looked up under `iss`, and never in those of all issuers |
| a token for another application, also of the same login service | `aud` has to contain our `audience`, letter for letter |
| no end, an end in ten years, or issued in the future | `exp` and `iat` have to be there, and `exp − iat` be at most `longest_life` |
| clocks that differ | 30 seconds are allowed, in both directions, and are not a setting |
| another profile, or values of somebody else | the lists of the registration; a claim for a `fixed` value is ignored |
| a claim of another kind: a list, a number, a name with a line break | the same classes as for a token of today: `ProfileName`, `GivenValue`, `CallerIdentity` |
| a huge token | more than 8 KB is refused before it is decoded |
| a token in a log or an address | refused in an address, where only tokens for one file may be. The log has the issuer and the reason, and never the token |
| an answer that helps to guess | `401` with the same words for every reason |

- **Nothing of a token is believed before its signature is checked**, except `iss` and `kid`, to find the key.
- **Nothing is remembered between requests**: each one reads the issuer and the profile with one query, as it reads the token and the profile today. What the check of a signature costs is measured.

## 3. Keys, and ending it early

- **Keys are registered, and not fetched.** An issuer has up to 5. To change one: add the new key, let the issuer sign with it, and take the old one away after `longest_life`.
- **A token cannot be ended early**, because the store does not know it. That is why they are short: 15 minutes unless the registration says more, an hour at most, where a token of the store can last a day.

| What happened | What the operator does |
|---|---|
| a token was stolen | waits for its end, or sets `"issued_after"` in the registration: every older token of this issuer ends at once, and its people get new ones |
| a key was stolen | takes the key out of the registration |
| the issuer is not to be trusted any more | `DELETE /issuers/{name}` |
| one person has to go | the issuer stops signing for them. Until then the profile can be changed, for all who have it |

- All of it counts with the next request on every server.
- **`DELETE /access-tokens` with such a token is refused** with `409`. Answering `204`, as it does for a token it has never seen, would say that it had ended.

## Blocks

| | Block | Size |
|---|---|---|
| 1 | The registration: document, checks, table, `GET`, `PUT` and `DELETE /issuers/{name}` | medium |
| 2 | The token: the library, our checks, the table of mistakes as tests | medium |
| 3 | The guide: a login service, and a partner who signs | small |
| 4 | Fetching keys, if the owner wants it | medium |

- **Order**: as in the table. A reviewer who looks only for ways around the check reads block 2, and it is not merged with an open question.
- `EveryRouteTest` asks everything once with a token of the store and once with a signed one of the same profile, and compares.
- **The lasting credential for a partner**, which plan 13 left out, is this. The example keeps the tokens of today, because it has no login service.

## Decided by the owner

**The store does not fetch the keys of an issuer from an address, at first.** Apart from its database and its storage of files it calls nobody today. Registered keys need no network, and a small script beside the store can fetch them and send them with `PUT /issuers/{name}`. What speaks for fetching them: many login services change their
keys by themselves, and then every page stops until somebody registers the new one.

If it is wanted later, as block 4: a command, `app:issuers:refresh`, and never a request that waits. `https` only, and the address comes from the registration, never from a token. No redirects, no address inside the own network unless the registration allows it, and checked where the connection is made and not only in the name. 5 seconds, 64 KB.
When it fails, the keys of before go on for a day, and `app:diagnose` says so.

## What it gives up

- **An issuer is trusted with everything its profiles open.** One that is broken into can sign as each of its people. The registration limits what that reaches, and nothing else does.
- No early end for a single token, and no list of those that are out.
- Who reads is known by what the issuer says. That is so today, with the application in its place.

## Left out on purpose

- **Encrypted tokens, secrets shared with an issuer, more algorithms**, and asking the issuer about each token.
- **Signed tokens for one file** in an address: they would be in logs of others, and live longer than a minute.
- **Signing anything ourselves**, and being the login of anybody.
- Rules that compute a profile from groups or roles. The issuer writes the profile into the token, or there is a registration for each.

## What the building corrected

**The registration**

- **The author is in the table and in the log, and not in the document.** `GET /issuers/{name}` answers with what can be sent back, and with the revision in `Object-Revision`. So `Caller-Identity` has to be there for `PUT` and `DELETE`, other than for a profile.
- **The expected revision works for `DELETE` too.** It has the names and answers that plan 15 gives a profile.
- **The library takes more keys than it should**: any curve of 256 bits, and for RSA an exponent of 1, with which everybody can sign. With an Ed25519 key it ends in an error. So the key is looked at before the library sees it, when it is registered and with every token.
- **Two who registered the same issuer at once could both hear `201`**, and the second key replaced the first. Creating and replacing are two methods now, so the second one begins again and hears `412`.
- There is no list of issuers, because the blocks name none.
- **What the plan left open**: 1 to 20 profiles; a fixed value is checked against the fields it is compared with when the registration is saved; a name of a claim, an audience and an `issuer` have at most 200 printable characters without spaces.
- **A profile that is deleted stays in the registration.** A foreign key would have let whoever deletes a profile change what an issuer may do. Its tokens are refused, and open again when a profile of that name is saved.

**The token**

- **`issued_after` has to be 30 seconds ahead to end everything.** Set to now, as the table above has it, it leaves a token whose clock was ahead.
- **The library reads the text and checks the signature, and nothing else.** Times and audience are checked by `CheckClaims`, with the rest: the constraint of the library that allows a token without `nbf` also allows one without `exp`, so it would have been two places.
- **The library does not look at the key when the algorithm differs**, or when a signature of `ES256` has another length. So the time of an answer said whether a key exists. An unknown issuer took 2.9 ms, an unknown key 4.9 and a wrong signature 5.4.
  Now a registration and a key that are nobody's stand in, and it is 4.7, 5.0 and 5.0 ms.
- **The algorithm is compared twice**, by us and by the library. Each alone keeps `none` and `HS256` out, so the proof that the test fails took both away.
- **Reading the registration costs more than the signature**: 2 ms against 0.3 to 0.6. Keeping it between requests would save that, and a change would not count at once any more.
- A claim that is `null` counts as there where it names the profile, and is refused: with a single profile only a claim that is missing may be left out.
- 20 000 tokens with one wrong character and 700 with odd claims and headers were tried. None with a wrong character was accepted, and none ended in an error.

**The guide**

- It is a page of its own, [`docs/issuers.md`](../../docs/issuers.md). `DocumentedIssuerTest` uses its examples, and holds its limits and its reasons for a refusal to the code.
- **Bringing a copy back brings back what was taken out of a registration**: a stolen key, or an issuer that was deleted. The plan forgot it, and [the page on installing](../../docs/installing.md#bringing-a-copy-back) says it.
