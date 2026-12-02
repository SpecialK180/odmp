# Open Dart Match Protocol (ODMP)

Version 1.0

## 1. Purpose

ODMP transfers X01 dart matches from a **sender**, which records them, to a
**receiver**, which stores or processes them, while they are played and after
they have finished. The key words MUST, MUST NOT, SHOULD and MAY are used as in
RFC 2119. Section 15 defines conformance.

## 2. Terminology

| Term | Meaning |
|---|---|
| Account | Owner of the data at the receiver, derived from the token (section 4). All identifiers are scoped to one account |
| Device | The board or station a match is recorded on (`source.device`) |
| Snapshot | The complete data of a match at one point in time |
| Fixture | A match the receiver has scheduled before it is played (section 12) |
| Player register | The receiver's list of players. The receiver owns it, assigns every player's `id` and maintains the players (section 12) |
| Side | One player, or a group of players throwing in turns |
| Leg / Set | A game from the start score to zero / a group of legs won by the side that first wins the required legs |
| Round | One visit of every side in a leg |
| Visit | The darts of one turn; counts as three darts, except the visit that finishes the leg |
| Double | A dart in `D1`–`D20` or `Bull`; under `bull` = `50_50` also `25` |
| Checkout | The visit that finishes a leg |

## 3. Responsibilities

The **sender** applies the rules of the match (section 7.2): entry, finish,
bust, order of play, and who wins legs, sets and the match. It determines
every value it sends.

The **receiver** maintains the players and assigns their `id` (section 12). It
checks the format, the arithmetic and that the parts of a message agree
(section 9, rule 7). It does not check whether a dart, visit,
checkout, outcome or the order of play (`starter_side`, turns) follows from
`game`.

A receiver MAY run its own plausibility checks on what it accepts. It still
answers a message that passes section 9 with `ack`, and it need not tell the
sender. It MAY mark such a match as suspicious and keep it out of derived data
(rankings, records) until its operator releases it. A receiver does not take a
sender's statements as verified: a token holder can send any match.

## 4. Setup

The receiver gives the sender a **base URL** (section 13) and a **token**, a
secret that authorises the sender for one account. The receiver issues and
revokes tokens in its own administration, MAY issue one per device, and
answers a revoked token with `unauthorized`.

A receiver MAY restrict a token, for example to certain message types, to one
`source.device` or to reading, and answers an operation outside the
restriction with `forbidden`. Without restriction, any token of an account may
send any message for any match of the account, including deleting matches of
other devices.

## 5. Message envelope

| Member | Type | Description |
|---|---|---|
| `protocol` | string | `"odmp/1"` |
| `type` | string | Message type, section 6 |
| `sent_at` | string | Time of sending |
| `source` | object | `client` (required, 1–200), `version` (required, 1–200), `device` (optional, 1–40, stable and unique within the account; one per board), `system` (optional, free text naming the scoring system) |
| `payload` | object | Content per message type |

```json
{
  "protocol": "odmp/1",
  "type": "match.completed",
  "sent_at": "2026-11-12T22:12:40+01:00",
  "source": { "client": "example-sender", "version": "1.0.0", "device": "board-4" },
  "payload": {}
}
```

Answers use the same envelope; the receiver fills `source` with its own values.

**Timestamps** follow RFC 3339 with a time zone. A sender SHOULD use the local
offset of the venue. `-00:00` means `Z`.

**JSON.** Messages, answers and documents are I-JSON (RFC 7493): UTF-8 without
byte order mark or unpaired surrogates; no duplicate member names; integers
without fraction or exponent (`3`, not `3.0`) within ±(2⁵³−1). A violation is
answered with `invalid_message`. A receiver MAY refuse nesting deeper than 32
levels the same way.

**Strings.** Lengths count Unicode code points. Strings contain no control
characters (U+0000–U+001F, U+007F). A `name` contains a non-whitespace
character.

**Unknown members** are ignored. **Unknown values** are refused:
`unsupported_capability` for `type` and `detail_level`, `unsupported_rules`
for a member of `game`, `invalid_message` otherwise. For members listed in the
capabilities document (section 11), a sender uses only the listed values.

## 6. Message types

### 6.1 Sender to receiver

| Type | Payload |
|---|---|
| `match.updated` | Match (section 7) with `outcome` = `in_progress` |
| `match.completed` | Final match, `outcome` = `won`, `drawn` or `abandoned` |
| `match.corrected` | Replacement of the match with this `match_id`, outcome as in `match.completed` |
| `match.deleted` | `{ "match_id": "<uuid>", "revision": <integer> }` |
| `player.create` | `{ "name": "<text>", "external_id": "<text>" }`, section 12 |

### 6.2 Receiver to sender

| Type | Payload |
|---|---|
| `ack` | `{ "stale": false, "revision": 4 }`, answer to a match message |
| `player.ack` | `{ "created": true, "player": { "id": "p-1001", "name": "Jane Doe", "external_id": "scorer-7", "client": "example-sender" } }`, answer to `player.create`, section 12 |
| `reject` | `{ "code": "<code>", "message": "<text>" }`, section 10 |

- `stale` is `true` if the message was accepted but not applied because the receiver holds the same or a higher revision (rule 1). A duplicate is answered this way.
- `revision` is the highest revision the receiver holds for the match.
- `message` is human-readable; for `invalid_message`, `unsupported_rules`, `unsupported_capability` and `inconsistent_result` it names the member.
- `retry_after` (seconds) accompanies `rate_limited`.
- `players` accompanies `player_conflict`: the existing players (section 12, `players`) that carry the name.
- A reject with `unsupported_version` carries a supported `protocol`. A sender reads `type` and `payload.code` of any reject regardless of `protocol`.

Every delivery receives exactly one answer, in the response to its request.

## 7. Match

```json
{
  "match_id": "6f1d2c9a-3b7e-4a4c-9e21-7d0b8f3a6c55",
  "revision": 37,
  "played_at": "2026-11-12T20:31:07+01:00",
  "ended_at": "2026-11-12T21:12:40+01:00",
  "event": "Example League – Matchday 4 – Group A",
  "match_number": "12",
  "fixture_id": "fx-2026-04-12",
  "ranked": true,
  "detail_level": "result",
  "game": {
    "start_score": 501, "in": "straight", "out": "double", "bull": "25_50",
    "format": "best_of", "legs_to_win": 3, "max_legs": null, "sets_to_win": null, "max_rounds": null
  },
  "sides": [
    { "side": 1, "players": [ { "name": "Jane Doe" } ] },
    { "side": 2, "players": [ { "name": "John Doe" } ] }
  ],
  "result": { "outcome": "won", "winner_side": 1, "legs": [3, 2], "sets": null, "set_scores": null, "set_winners": null }
}
```

| Member | Description |
|---|---|
| `match_id` | UUID, section 7.1 |
| `revision` | Integer ≥ 1, section 9 |
| `played_at` | Time the match was set up, before its first dart. Unchanged in every snapshot; only `match.corrected` MAY change it. The receiver does not compare it between snapshots; it uses it for `too_old` |
| `ended_at` | Optional. Time the match ended, not before `played_at`; present exactly in finished matches |
| `event` | Optional. Event, competition, round or matchday, 1–500 |
| `match_number` | Optional. Number or label within the event, 1–40 |
| `fixture_id` | Optional. The fixture this match plays (section 12), 1–100 |
| `ranked` | Optional. Sender's statement: competitive (`true`) or practice (`false`) |
| `detail_level` | `result`, `visits` or `throws`, section 8 |
| `game` | Rules, section 7.2 |
| `sides` | Two or more sides, section 7.3 |
| `result` | Section 7.5 |
| `legs` | At `visits` and `throws`. Section 7.6; empty while no leg has begun |
| `checkout_stats` | Optional, section 7.7 |

### 7.1 Match identifier

A sender generates the `match_id` when it creates the match and stores it with
the match data, across restarts. It is a random UUID (version 4) or a
name-based UUID (version 5). A bridge to another scoring system MAY derive a
version 5 UUID from values that never repeat for another match, for example
`source.client`, `source.device`, the game number there and its creation time.
Other UUID versions (RFC 9562, versions 1–8) are accepted. It is written in
lowercase hexadecimal; uppercase is `invalid_message`. All messages about a
match use its `match_id`; the receiver treats it as opaque and compares it as
written.

### 7.2 Game rules (`game`)

| Member | Values | Meaning |
|---|---|---|
| `start_score` | 2–9999 | Start score per leg; a side MAY carry its own (section 7.3) |
| `in` | `straight`, `double`, `master` | Darts score from the first dart / double / double or treble on; before that they score 0 |
| `out` | `straight`, `double`, `master` | The finishing dart is any dart / a double / a double or treble |
| `bull` | `25_50`, `50_50` | `25_50`: `25` is a single worth 25, `Bull` a double worth 50. `50_50`: both worth 50, both doubles |
| `format` | `best_of`, `first_to` | Best of N: `legs_to_win` = `floor(N/2) + 1`; first to N: `legs_to_win` = N. With sets it applies to the legs of a set |
| `legs_to_win` | ≥ 1 | Legs to win the match, or a set if `sets_to_win` is set |
| `max_legs` | ≥ 1 or `null` | Legs after which the match ends regardless; "best of 6" = `legs_to_win` 4, `max_legs` 6, may end 3:3 |
| `sets_to_win` | ≥ 1 or `null` | Sets to win the match; `null` for no sets |
| `max_rounds` | ≥ 1 or `null` | Round limit per leg |

`game` describes the agreed format as information. A match may end otherwise,
for example after a retirement or by the organiser; `legs` and `result` state
what happened. The day of a match is the date of `played_at` in the offset as
written, not converted. A receiver MAY apply its own day boundary (for example
an evening that ends after midnight) and documents it. The sender chooses the starter of each leg by any method and
states it in `starter_side`.

The sender scores as follows (section 3):

- **Dart:** single = number, double = 2×, treble = 3×, `25` and `Bull` per `bull`, `None` = 0; 0 until `in` is met. A visit's `score` is the sum of its darts; `remaining` is the score left after it.
- **Bust:** a dart that would leave below 0, exactly 1 with `out` ≠ `straight`, or 0 without satisfying `out`. The visit ends with that dart, has `score` 0, `darts_thrown` 3 and leaves `remaining` unchanged. `darts` lists the darts thrown, each with the score it would have scored.
- **Order of play:** the sides throw in turn from `starter_side` in the order of `sides`. Which player of a side throws is stated in `player`.

### 7.3 Sides

```json
{ "side": 2, "start_score": 401, "players": [ { "name": "John Doe" } ] }
```

- `side`: numbered 1, 2, 3, … in array order.
- `start_score`: optional handicap start score, 2–9999; otherwise `game.start_score`.
- `players`: one or more; the order is not a throwing order. A sender that records the thrower sets `player` on every visit of the side, otherwise on none; the receiver does not derive the thrower.

### 7.4 Player

| Member | Description |
|---|---|
| `id` | Optional. Identifier the receiver assigned to the player, 1–80, opaque (section 12) |
| `name` | Display name, 1–80 |
| `external_id` | Optional. Identifier in the sender's system, 1–80, stable and unique within account and `source.client` |

A player with `id` is identified by it; `name` and `external_id` are then
information, and `name` may change at the receiver. Otherwise a player with
`external_id` is identified by it together with `source.client`; `name` may
then change. Otherwise the player is identified by `name`, compared after NFC
normalisation, trimming, collapsing inner whitespace and case folding
(`"John Doe"` = `" john  doe "`). Players of one match have different
identities; two with the same name both carry an `id` or an `external_id`.
`player` of a visit carries the same identifying member as in `sides`.
A player known only by name is a different player once the name differs; a
sender that corrects names keeps `id` or `external_id`.

A sender SHOULD send `id` for every player it has one for (section 12). A
receiver refuses an `id` it does not know with `unknown_player`. Whether a
player without `id` is accepted is the receiver's policy
(`players.id_required`, section 11); where it is accepted, the receiver resolves
the player by `external_id` or `name` as it sees fit. A receiver with a player
register SHOULD NOT create players from names it does not know: the match keeps
the name as sent, unassigned, until its operator assigns a player, and the
assignment survives a `match.corrected` or a later snapshot of the same match.
A sender that only reads names from a display (a bridge) sends them as shown,
creates no players with `player.create` and sends no `external_id` derived
from a name. A receiver that only shows live data may ignore players entirely.

### 7.5 Result (`result`)

| Member | Description |
|---|---|
| `outcome` | `in_progress`, `won`, `drawn` or `abandoned` |
| `winner_side` | The winning side if `won`, otherwise `null` |
| `legs` | Legs won per side, in the order of `sides`; with sets the sum over all sets |
| `sets` | Sets won per side, or `null` |
| `set_scores` | Per set in order of play, the legs won per side, e.g. `[[3, 1], [2, 3], [3, 0]]`; a running set shows its current score. `null` without sets |
| `set_winners` | Per entry of `set_scores` the side that won it, or `null` for a running or undecided set, e.g. `[1, 2, 1]`. `null` without sets |

- `in_progress`: set up or being played. Counts are current (all 0 before the first leg); `legs` MAY be empty and its last leg MAY be running.
- `won`: decided for `winner_side`, by play, retirement or decision.
- `drawn`: ended without a winner.
- `abandoned`: ended without a result; counts show the score at that moment.

The counts need not reach `legs_to_win`; the sender decides the outcome.

### 7.6 Legs, visits and darts

```json
{
  "leg": 1, "set": null, "starter_side": 2, "winner_side": null, "ended_by": null,
  "visits": [
    { "side": 2, "player": { "name": "John Doe" }, "score": 60, "remaining": 441,
      "bust": false, "darts_thrown": 3,
      "darts": [ { "score": 20 }, { "score": 20 }, { "score": 20 } ] },
    { "side": 1, "player": { "name": "Jane Doe" }, "score": 100, "remaining": 401,
      "bust": false, "darts_thrown": 3,
      "darts": [ { "score": 60, "sector": "T20" }, { "score": 20, "sector": "S20" },
                 { "score": 20, "sector": "S20", "coordinates": [3, 130] } ] }
  ]
}
```

| Leg member | Description |
|---|---|
| `leg` | Number from 1, within the set if sets are used, otherwise within the match |
| `set` | Set number from 1, or `null` |
| `starter_side` | The side that threw first; required |
| `winner_side` | The leg winner, or `null` |
| `ended_by` | `checkout`: the last visit reaches 0 and belongs to `winner_side`. `round_limit`: no finish within `max_rounds`; `winner_side` by the sender's tie-break or `null`. `abandoned`: unfinished, no winner; only the last leg of a finished match. `null`: running, no winner; only the last leg of a match in progress |
| `visits` | In order of play; empty for a leg whose starter is known but not yet thrown |

A leg without a winner counts for no side. Only the last visit of a leg
reaches 0: a leg ends with the first checkout, and with three or more sides the
others are not placed.

| Visit member | Description |
|---|---|
| `side` | The side of the visit |
| `player` | Optional. The thrower, a member of `side`, with the identifying member as in `sides` |
| `score` | 0–180, 0 for a bust |
| `remaining` | 0 or more |
| `bust` | `true` for a bust |
| `darts_thrown` | 3, except the checkout: the number of the finishing dart (1–3) |
| `darts` | Optional at `visits`, required at `throws`: `darts_thrown` entries, or 1–3 in a bust |
| `open` | Optional, `true` for a visit still being thrown |

| Dart member | Description |
|---|---|
| `score` | Required, 0–60 |
| `sector` | Optional. `S1`–`S20`, `D1`–`D20`, `T1`–`T20`, `25`, `Bull`, `None` |
| `coordinates` | Optional. `[x, y]` in mm from the centre, x right, y up |

**Open visit.** In a `match.updated` the last visit of the running leg MAY be
open: `open` = `true`, `bust` = `false`, 1–3 `darts`, `darts_thrown` equal to
their number, `score` their sum and `remaining` above 0. Statistics ignore it.

### 7.7 Checkout statistics (`checkout_stats`)

At `visits` the receiver cannot derive checkout attempts, so the sender MAY
supply them:

```json
[
  { "player": { "name": "Jane Doe" }, "checkout_attempts": 12, "checkout_hits": 4 },
  { "side": 2, "checkout_attempts": 9, "checkout_hits": 2 }
]
```

- Each entry has exactly one of `player` (section 7.4) or `side`; at most one entry per player and per side, and a side with a `side` entry has no `player` entries.
- `checkout_attempts`: darts thrown while the remaining score equalled a sector value satisfying `out`.
- `checkout_hits`: at most `checkout_attempts`; where visits are present, equal to the checkouts in them.

## 8. Detail levels

| `detail_level` | Content |
|---|---|
| `result` | `game`, `sides`, `result` |
| `visits` | plus `legs` with visits; `darts` optional |
| `throws` | plus `darts` in every visit |

`checkout_stats` MAY accompany `visits` and `throws`.

A receiver derives statistics from visits: 3-dart average (points / darts × 3,
darts as in `darts_thrown`), First-9 average (first three visits of the player,
or of the side, per leg), high visits, checkouts, highest finish and darts per
leg won by checkout. Player values use visits with `player`, side values all
visits of the side. Where fewer than three visits exist, First-9 uses those.
Visits of `won` and `drawn` matches count (rule 12), open visits do not. Names
of statistics and thresholds for highlights are the receiver's.

At `throws` a receiver MAY derive checkout attempts: a dart is an attempt when
the remaining score before it can be finished with one dart (`double`: 2–40
even and 50; `master`: also multiples of 3 up to 60; `straight`: any single
dart score). Derived values take precedence over `checkout_stats`.

## 9. Processing rules

1. **Revisions.** For every `match_id` the receiver keeps the highest applied `revision`, also after withdrawal; with `limits.max_age_days` set it MAY drop the record once that many days have passed since the last message of the match. A match message is applied only if its revision is higher; otherwise nothing changes and the answer is `ack` with `stale: true`. A rejected revision is not kept. Comparing and storing happen atomically.
2. **Choosing a revision.** A sender counts per match from 1, one up per message (snapshot, completion, correction, deletion). A message takes its revision when it is sent for the first time and keeps it: the receiver may have applied a sent message although the answer was lost, so a message is never altered once it may have been accepted (rule 3). A message replaced before its first sending (rule 9) takes no revision. If a revision sent for the first time is answered `stale: true`, the sender sets its counter above the `revision` in the `ack` and resends the latest message of the match under the next revision.
3. **Duplicates** are recognised by `match_id` and `revision` alone. A sender sends different data only under a revision not yet accepted.
4. **Snapshots.** Every match message is a complete snapshot that replaces the stored match. A sender SHOULD send `match.updated` after every visit and MAY send it after every dart, at creation, and when it adds a leg before its first visit. Updates MAY use a lower detail level; `match.completed` SHOULD carry at least the highest level sent before. A match stays in progress until another outcome arrives. A receiver MAY treat the most recently updated running match of a device as its live match, and MAY treat a running match that has received no message for a time of its own choosing as abandoned (not shown, not counted); it changes neither data nor revision, and a later message revives the match. Live updates after every visit are the normal case.
5. **Completion and corrections.** `match.corrected` replaces the match, finished or running; for an unknown match it acts like `match.completed`. A `match.completed` for a finished match acts like `match.corrected`. A `match.updated` with a higher revision returns a finished match to in progress.
6. **Deletion and restoring.** `match.deleted` withdraws the match; for an unknown match the revision is recorded, so earlier messages arriving later are stale. Deleting a withdrawn match is answered with `ack`. A later match message with a higher revision restores the match; rule 8 applies. A match its operator deletes at the receiver counts as withdrawn the same way.
7. **Consistency.** A mismatch is answered with `inconsistent_result`:
   - **Outcome:** fits the message type; `winner_side` is set exactly for `won`; `ended_at` as in section 7.
   - **Score:** per side, the sums of `set_scores` equal `result.legs`; `set_winners` has one entry per `set_scores` entry; `result.sets` equals the wins per side in `set_winners`.
   - **Legs** (at `visits`, `throws`): numbering as in section 7.6; `result.legs` and `set_scores` equal the leg wins; every leg ends as `ended_by` states.
   - **Visits:** `player` belongs to `side`; a side's first visit in a leg starts from its start score; `remaining` = previous remaining − `score`; bust has `score` 0; only the last visit reaches 0; `darts_thrown` is 3 unless the visit reaches 0; open visits as in section 7.6.
   - **Darts:** count as in section 7.6; outside a bust they sum to `score`.
   - **Checkout statistics:** as in section 7.7; the hits check for a player entry applies when every visit of the side carries `player`.
8. **Fixtures.** A fixture has at most one match that is not withdrawn. Any match message whose `fixture_id` another such match holds is answered with `fixture_taken`. Withdrawal releases the fixture. A match that holds a fixture keeps it when the receiver removes the fixture from its list. The receiver does not check the sides or rules of a match against its fixture; `fixture_id` is the only key between them.
9. **Retries.** Without an answer, a sender resends the message unchanged, waiting about 1 s first and doubling up to about 60 s. After `rate_limited` it waits `retry_after`. It keeps a message until it is answered or replaced: a newer message of the same match replaces every older message of that match that is still unanswered, sent or not, and the replaced one is not sent again. After other rejects, rule 10 applies.
10. **After a reject.** A sender shows every reject except `rate_limited` to its operator with code and `message`, never discards silently, and acts by code:

    | Code | Sender |
    |---|---|
    | `rate_limited` | Waits `retry_after`, resends unchanged |
    | `unauthorized`, `forbidden` | Keeps its messages (rule 9 applies, so a later message of a match replaces the kept one) and stops sending until the token is replaced, then resends them; a message already sent is resent unchanged |
    | `unsupported_version`, `unsupported_capability`, `unsupported_rules`, `too_large` | Rereads the capabilities; sends a snapshot that fits, e.g. at a lower detail level, under the same revision, or discards |
    | `invalid_message`, `inconsistent_result` | Discards; later snapshots are sent as usual |
    | `unknown_fixture`, `fixture_taken` | Keeps until the operator decides; MAY resend without or with another `fixture_id` under the same revision |
    | `unknown_player` | Keeps until the operator decides; rereads `players`, then MAY resend with a known `id` or, if the receiver accepts it, without `id`, under the same revision |
    | `player_conflict` | Shows the players named in the reject; the operator picks one of them, or the name is changed and `player.create` is sent again |
    | `too_old` | Discards |

11. **Order of checks.** A receiver answers with the first failing step:
    1. token: `unauthorized`; `rate_limited` MAY be answered here;
    2. size: `too_large`;
    3. JSON (section 5): `invalid_message`;
    4. `protocol`: `unsupported_version`;
    5. `type`: `unsupported_capability`; `payload.match_id`, `payload.revision`: `invalid_message`; token restriction: `forbidden`;
    6. revision (rule 1): `ack` with `stale: true`;
    7. format, capabilities, age: `invalid_message`, `unsupported_capability`, `unsupported_rules`, `too_old`;
    8. consistency (rule 7): `inconsistent_result`;
    9. references: `unknown_player` (section 7.4), then fixture (rule 8): `unknown_fixture`, `fixture_taken`;
    10. apply, `ack` with `stale: false`.

    Because step 6 precedes the full check, a duplicate always gets `stale: true`. With several faults in one step, the receiver names one.

    `player.create` has no revision, so steps 6 and 8 do not apply to it. Step 5 checks `name` and `external_id` (`invalid_message`), step 9 is the name check of section 12 (`player_conflict`), and step 10 applies the message and answers with `player.ack`.

12. **Derived data and duplicates.** Data a receiver derives from a match (rankings, records, ratings, standings) belongs to the match: it is derived from the last applied snapshot, replacing earlier values. Only `won` and `drawn` matches count; the data of a match disappears when it is `in_progress` or `abandoned` or withdrawn. A receiver MAY suspect the same match from two senders (same players, close `played_at`, same result) and report it to its operator; it never merges them itself. A fixture already prevents this (rule 8).

## 10. Error codes

| Code | Meaning |
|---|---|
| `unsupported_version` | `protocol` not supported |
| `unsupported_capability` | Message type or detail level not accepted |
| `unsupported_rules` | Rules not accepted: values of `game`, number of sides or players, side `start_score` (section 11) |
| `invalid_message` | Format violated |
| `inconsistent_result` | Data contradicts itself (rule 7) |
| `unknown_fixture` | `fixture_id` unknown |
| `fixture_taken` | Fixture held by another match (rule 8) |
| `unknown_player` | A player `id` is unknown, or a player has no `id` where `players.id_required` is set (section 7.4) |
| `player_conflict` | `player.create` names a player that exists under another identity (section 12) |
| `too_old` | `played_at` older than `limits.max_age_days` |
| `too_large` | Larger than `limits.max_message_bytes` |
| `unauthorized` | Token missing, invalid or revoked |
| `forbidden` | Token does not permit the operation |
| `rate_limited` | Too many messages; see `retry_after` |

## 11. Capabilities

```json
{
  "protocol": ["odmp/1"],
  "message_types": ["match.updated", "match.completed", "match.corrected", "match.deleted", "player.create"],
  "detail_levels": ["result", "visits", "throws"],
  "sides": { "min": 2, "max": 3 },
  "players_per_side": { "min": 1, "max": 2 },
  "rules": {
    "start_scores": [301, 501], "in": ["straight", "double", "master"],
    "out": ["straight", "double", "master"], "bull": ["25_50", "50_50"],
    "sets": true, "max_legs": true, "max_rounds": true, "handicap": false
  },
  "limits": { "max_message_bytes": 1048576, "max_age_days": 365 },
  "players": { "id_required": false, "name_max": 80 },
  "resources": ["players", "fixtures"]
}
```

- `sides`, `players_per_side`: smallest and largest number; `min` defaults to 1.
- `rules.start_scores`: accepted start scores for `game` and sides; `null` for 2–9999.
- `rules.sets`, `max_legs`, `max_rounds`: whether `sets_to_win`, `max_legs`, `max_rounds` may be non-null; `rules.handicap`: whether sides may carry `start_score`.
- `limits.max_age_days`: oldest accepted `played_at` in days; `null` for no limit.
- `players.id_required`: `true` if every player of a match needs an `id`; `false` or absent if players without `id` are accepted (section 7.4). A receiver that lists `player.create` in `message_types` creates players for senders. `players.name_max`: longest `name` it accepts in `player.create` (1–80, default 80); it never shortens a name silently, and `player.ack.name` is what it stored.

The document may depend on the account and is requested with the token. A
sender SHOULD reread it daily and after the rejects named in rule 10.

## 12. Resources

A receiver offers the resources listed in `resources`, each limited to the
token's account. A page that is not the last carries `next`, the opaque path
and query of the next page relative to the base URL, e.g.
`"/v1/players?page=2"`.

### `players`

```json
{ "players": [
  { "id": "p-1001", "name": "Jane Doe", "external_id": "scorer-7", "client": "example-sender" },
  { "id": "p-1002", "name": "John Doe" }
] }
```

`id` is the identifier the receiver assigned; it never changes, and a sender
uses it in `player` of a match (section 7.4). `external_id` and `client` (the
`source.client`) appear together for players a sender has created or linked
with `player.create`. Senders use the list for name suggestions and to match
their own players.

#### Creating a player (`player.create`)

The receiver maintains the players. A sender that has no `id` for a player asks
the receiver to create it:

```json
{
  "protocol": "odmp/1",
  "type": "player.create",
  "sent_at": "2026-11-12T20:03:00+01:00",
  "source": { "client": "example-sender", "version": "1.0.0", "device": "board-4" },
  "payload": { "name": "Jane Doe", "external_id": "scorer-7" }
}
```

`name` (1–80) and `external_id` (1–80, unique within account and
`source.client`) are required. `source.client` names the product, not an
installation: with several installations of one product in an account, a sender
makes `external_id` unique across them. The receiver MAY check more, for example length
or characters, and refuses the message with `invalid_message`. The answer is
`player.ack` with the stored player; `name` is the one the receiver stored, and
the sender uses it from then on:

```json
{ "created": true, "player": { "id": "p-1001", "name": "Jane Doe", "external_id": "scorer-7", "client": "example-sender" } }
```

- **Creation is idempotent.** If the account has a player with this `source.client` and `external_id`, the receiver answers with that player and `created: false`, and changes nothing, not even the name. A sender therefore resends the same message after a lost answer (rule 9) and never creates a player twice.
- **Names are not merged.** If another player of the account carries the name (compared as in section 7.4) and has another `external_id` or none, the receiver creates nothing and answers `player_conflict` with `players` naming the existing ones. The operator of the sender picks one of them and stores its `id`, or changes the name.
- A created player is available at once; there is no approval step. The receiver MAY change or merge players in its administration; `id` stays valid.
- A token restricted to reading or to match messages gets `forbidden` (section 4).
- `player.create` has no revision and is not a snapshot; rules 1 to 6 do not apply to it.

### `fixtures`

Scheduled matches not held by a match that is not withdrawn; a fixture leaves
the list when a match takes it and returns when that match is withdrawn.

```json
{ "fixtures": [ {
  "fixture_id": "fx-2026-04-12",
  "scheduled_at": "2026-11-12T20:30:00+01:00",
  "event": "Example League – Matchday 4 – Group A",
  "match_number": "12",
  "ranked": true,
  "game": { "start_score": 501, "in": "straight", "out": "double", "bull": "25_50", "format": "best_of",
            "legs_to_win": 3, "max_legs": null, "sets_to_win": null, "max_rounds": null },
  "sides": [
    { "side": 1, "players": [ { "name": "Jane Doe" } ] },
    { "side": 2, "players": [ { "name": "John Doe" } ] }
  ]
} ] }
```

`scheduled_at`, `event`, `match_number`, `ranked` and `game` are optional. A
sender playing a fixture copies `fixture_id` and uses the listed sides and
rules. Optional query parameters `from` and `to` (date or timestamp, inclusive;
a date covers the whole local day of `scheduled_at`) narrow the list; a
receiver without them lists everything, so the sender filters as well.

## 13. HTTPS binding

Paths are relative to the base URL; `/v1/` serves `odmp/1`. Sections 5 to 9 do
not depend on HTTP: a sender in the same process as the receiver MAY hand it a
message directly and gets the same `ack` or `reject`. Token, size and rate
checks belong to the HTTPS binding; every other step of rule 11 applies.

| Operation | Request | Response |
|---|---|---|
| Send | `POST /v1/messages` | `ack` or `reject` |
| Capabilities | `GET /v1/capabilities` | Section 11 |
| Players | `GET /v1/players` | Section 12 |
| Fixtures | `GET /v1/fixtures` | Section 12 |

Content type `application/json; charset=utf-8`; TLS 1.2 or later with
certificate verification and no fallback to HTTP; `Authorization: Bearer
<token>`.

| Answer | Status |
|---|---|
| `ack` / `player.ack` | 200 |
| `unauthorized` / `forbidden` / `too_large` | 401 / 403 / 413 |
| `rate_limited` | 429 with `Retry-After` = `retry_after` |
| other `reject` | 200 |

- 401, 403, 413 and 429 SHOULD carry a `reject` body; a sender treats the status as the code even without one.
- `GET` uses the same statuses; an unoffered resource gets 404.
- **No answer** (retry per rule 9): no response, 408, 5xx, or a 200 without a valid `ack` or `reject`.
- **Setup fault:** any other status, e.g. 400, 404, 405, 415 without `reject`. The sender handles it like `unauthorized` and reports the status.

## 14. Versioning

`protocol` carries the major version; a new one changes the meaning of members
and appears in `capabilities.protocol`. Within a major version only optional
members and new values are added, values only for members the capabilities
document lists, and a sender uses them only once listed. Other value sets
(`format`, `outcome`, `ended_by`, `sector`, …) change only with a new major
version.

## 15. Conformance

A **receiver** conforms if it offers `POST /v1/messages` and `GET
/v1/capabilities`; accepts `match.completed` at least at `result` plus all
types and levels it lists, with `player.create` as section 12 describes if it
lists it; applies section 9; and answers the test vectors in
`examples/`: `valid/` and `accepted/` with `ack`, `invalid/` with the reject
code in `_expect.code`. Examples using types, levels or rules it does not list
MAY get `unsupported_capability` or `unsupported_rules`. Listed resources
follow section 12.

A **sender** conforms if it sends only messages following sections 5–8 and
the receiver's capabilities, applies section 3 and rules 2 and 3, and handles
answers per rules 9, 10 and section 13.

`schema/odmp-1.schema.json` (JSON Schema 2020-12) describes the format but not
rule 7. Where schema or examples differ from this text, the text applies.

## 16. Security considerations

- **Tokens** are secrets: never logged or sent in messages; stored protected by the sender, as a hash by the receiver where possible, and compared in constant time.
- **Token scope:** a stolen unrestricted token can overwrite or withdraw any match of the account. Per-device tokens with restrictions (section 4) prevent this.
- **`source` is not authenticated.** A receiver that relies on `source.device` ties it to the token.
- **Limits first:** check token and size before parsing, limit nesting, rate-limit per token. Duplicate member names are refused so no two parsers read different values.
- **Revisions:** an accidentally high revision blocks the match until the sender resynchronises (rule 2); senders count up by 1, and revisions above 2⁵³−1 are invalid.
- **Free text** is data and is escaped before display.
- **Browsers:** a sender that runs in a browser exposes its token to the user and needs CORS from the receiver, which this document does not define. A sender SHOULD send from a server.

## 17. Privacy

Player names and their matches are personal data.

- A sender sends only players its operator may pass on; it MAY send a pseudonym with an `external_id`.
- `coordinates` reveal more than results; send them only where used.
- A receiver documents retention and how player data are deleted; deleting players is outside the protocol. `player.create` passes a name to the receiver: a sender sends it only for players its operator may pass on and MAY use a pseudonym.
- `players` lists only the requesting account's players.
