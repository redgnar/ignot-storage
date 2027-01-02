# Tokens from your own login service

A page or a partner can read with a token that the store did not give out: one that is **signed by somebody you registered**, an *issuer*. No server of yours has to stand in between, and nobody asks the management door for each token.

Use the [tokens of the store](access.md) unless one of these is your case:

- your page already signs people in, and its login service signs tokens for them;
- a partner signs the tokens of their own people, and may reach only their own part.

Either way a token opens what its [profile](access.md) and its values open, and it only reads. Behind the check of the token nothing differs.

## A login service

**1. Save the profile** it may give, here `unit_reader` with the parameter `unit`, as for [any other token](access.md).

**2. Register the service**, at the management door:

```http
PUT /issuers/login
Caller-Identity: operations/anna
```

```json
{
  "description": "Signs in the people of the contract register.",
  "issuer": "https://login.example.org",
  "audience": "https://store.example.org",
  "keys": [{"id": "2027-01", "algorithm": "ES256", "public_key": "-----BEGIN PUBLIC KEY-----\n…\n-----END PUBLIC KEY-----\n"}],
  "profiles": ["unit_reader"],
  "values": {"unit": {"claim": "unit_id"}},
  "actor_claim": "sub"
}
```

| Member | What it says |
|---|---|
| `issuer` | the `iss` of its tokens, letter for letter. No two registrations have the same |
| `audience` | what has to be in `aud`, letter for letter. Choose a name that only this store has, or a token for another application of the same service opens the store too |
| `keys` | 1 to 5 **public** keys. `id` is the `kid` of the tokens, `algorithm` is `ES256`, with a key of the curve P-256, or `RS256`, with one of 2048 bits or more. `public_key` is PEM |
| `profiles` | 1 to 20 profiles it may give, and no other |
| `profile_claim` | the claim that names one of them. It can be missing when there is a single one |
| `values` | where the value of each parameter comes from: `{"claim": "…"}`, or `{"fixed": …}`, which no token can change. Every parameter of every profile has to be there |
| `actor_claim` | the claim that says who reads, often `sub` |
| `longest_life` | how many seconds a token may be valid: 900 unless it is given, and 3600 at most |
| `issued_after` | a time, such as `2027-01-02T12:00:00Z`. Tokens issued until then are refused |

- The answer is `201` for a new issuer and `204` for a changed one, with its revision in `Object-Revision`. `GET /issuers/login` answers with the document as it can be sent back. Who changed it last is in the log.
- **`Expected-Revision` keeps two people from undoing each other**: `412` says that somebody was faster, and `0` that there must be none yet. It works for `PUT` and `DELETE`.
- Every change is a line in the log, with the name of the issuer and the caller.
- **A private key is refused and not kept.** It has still been sent over the network, so make a new pair.

**3. Let the service sign** a JSON Web Token with the `kid` of the key in its header, and these claims:

```json
{
  "iss": "https://login.example.org",
  "aud": "https://store.example.org",
  "iat": 1798761600,
  "exp": 1798762500,
  "sub": "u-17",
  "unit_id": "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11"
}
```

- `iat` and `exp` have to be there. `nbf` is obeyed when it is.
- Most services call such claims *custom*, and want a name that is an address, such as `https://store.example.org/unit_id`. That works too.
- A value is a text, a number or a boolean, as in a token of the store. Who reads is a text, and is known as `login:u-17`.
- The whole token has at most 8192 characters. Leave groups and roles out of it, because nothing here reads them.

**4. The page reads** at the public door, with the token in `Authorization: Bearer …`. Serve both [from one origin](connecting.md). At `401` it asks the service for another one.

## A partner who signs

A partner gets a registration of their own. **What ties them to their part is `fixed`**: whatever they write into their tokens, they stay there.

```json
{
  "description": "The workshop in the north signs its own tokens.",
  "issuer": "https://login.north.example",
  "audience": "https://store.example.org",
  "keys": [{"id": "2027-01", "algorithm": "ES256", "public_key": "-----BEGIN PUBLIC KEY-----\n…\n-----END PUBLIC KEY-----\n"}],
  "profiles": ["workshop"],
  "values": {"workshop": {"fixed": "north"}},
  "actor_claim": "sub"
}
```

They make the pair of keys, and send you the public one only:

```sh
openssl ecparam -name prime256v1 -genkey -noout -out store.private.pem
openssl ec -in store.private.pem -pubout -out store.public.pem
```

- **Ask them for the key on a way that nobody else can write to.** Whoever gets their own key registered is the partner for the store.
- **An issuer is trusted with everything its registration opens.** Whoever breaks into it can read as each of its people. So give each partner profiles that open no more than they need, and put into a `claim` only what they may choose freely.
- Another partner is another registration. Neither can sign for the other.

## Changing a key

1. Add the new key to the registration, beside the old one.
2. Let the issuer sign with the new one.
3. After `longest_life` take the old one out.

**The store does not fetch keys from anywhere.** When a service changes them by itself, a small program of yours has to read its list and send it with `PUT /issuers/{name}`. Otherwise every page that uses the service stops with the change.

## When something goes wrong

A signed token cannot be ended by itself, because the store does not know which there are: `DELETE /access-tokens` with one is `409`. That is why they are short.

| What happened | What to do |
|---|---|
| a token was stolen | wait for its end, or set `issued_after` to 30 seconds from now: every token this issuer has signed ends, and its people need new ones. Those of these 30 seconds are refused too. With an earlier time, a token from a clock that is ahead can stay valid |
| a key was stolen | take it out of the registration |
| the issuer is not to be trusted any more | `DELETE /issuers/{name}` |
| one person has to go | the issuer stops signing for them, and their last token ends by itself |
| a profile shows too much | change it. Tokens that were signed before show less, too |

**All of it counts with the next request**, on every server.

### Why a token is refused

The answer is always the same `401`, because a better one would help whoever is guessing. **The reason is in the log of the store**, with the name of the issuer once it is known, and never with the token or a claim:

| In the log | Look at |
|---|---|
| `a signed token that cannot be read, or does not say by whom and with which key` | `iss` in the claims and `kid` in the header. Both have to be there, and encrypted tokens are not read |
| `a signed token of an issuer that is not registered` | `iss` against `issuer`, also a `/` at the end |
| `a signed token that names a key its issuer does not have` | `kid` against `keys`. Did the service change its key? |
| `a signed token that was not signed with the key and the algorithm of its issuer` | whether the public key belongs to the pair, and `alg` |
| `a signed token that is not for this store` | `aud` against `audience` |
| `a signed token that does not say when it was issued and when it ends` | `iat` and `exp` |
| `a signed token that is valid for longer than its issuer may say` | `exp` minus `iat` against `longest_life` |
| `a signed token from the future` | the clocks: 30 seconds of difference are allowed |
| `an ended token` | the page has to get another one in time |
| `a signed token issued before the moment its registration names` | `issued_after` |
| `a signed token that names no profile its issuer may give` | the `profile_claim` against `profiles` |
| `a signed token for a profile that is not there any more` | whether the profile was deleted |
| `the token has no value for a parameter` | `values`, and whether the claim is there. A profile that was changed can ask for one more |
| `a signed token with a claim that is not one value` | a list, an object or `null` where a single value belongs |
| `a value of the token does not fit its field` | the claim against the field the filter compares it with |
| `a signed token that does not say who reads, or not as it can be kept` | the `actor_claim`: a text, and short enough |
| `a token that is too large` | claims that nobody needs here |
| `a token in the address that is not for one file` | a signed token works only in `Authorization`. For a link to a file use a [token for that one file](access.md#for-one-file) |
