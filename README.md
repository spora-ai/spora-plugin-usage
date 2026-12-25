# spora-plugin-usage

Usage metering for Spora: every provider call and every tool call is priced, billed against a credit pool, and stopped when it reaches a limit.

This plugin contributes the **Usage** app to the host's Apps dropdown. The panel is a pre-built Vue SPA delivered as a separate Composer package (`spora-ai/spora-plugin-usage-frontend`, type `spora-plugin-frontend`). The two-package split lets the frontend evolve on its own release cadence and lets backend-only operators skip the bundle entirely.

## Install

```bash
composer require spora-ai/spora-plugin-usage
composer require spora-ai/spora-plugin-usage-frontend
```

Both packages are required: the PHP package ships the migration, the price book, the meter, the admin API and the admin-panel metadata (`UsageApp` → `VueAppInterface`), and the frontend package ships the Vue IIFE bundle that the host SPA lazy-loads from `/plugins/usage/main.js`.

Model and tool metering require `spora-ai/spora-core` ≥ 0.33.0. Core uses a null meter on its own. This plugin supplies the usage meter through `ContainerBuildingEvent`. Speech metering additionally requires Core's speech admission and settlement hooks and `SpeechSubject::operationId`.

## What it does

- **Meters every provider call and every tool call.** The core asks the meter before a request leaves and after it returns, so a run that is stopped by a limit is a run whose tokens are still counted.
- **Prices a model on its provider and its name**, and falls back to a row with an empty provider — so one price covers every provider that runs the same model. A tool is priced on its fully-qualified class name (the wire name changes between plugin releases, the class does not) and may be narrowed to a single operation.
- **Reports pricing gaps.** `GET /api/v1/usage/unpriced` lists calls without a price at the time of use and priced calls that incurred no charge because of credential ownership or unresolved attribution. Editing the price book leaves historical entries unchanged.
- **Charges the owner.** A group-shared agent charges the group pool; a user's own agent charges the user pool. An interactive run is charged to the individual as well as the owner; a run the platform started (a scheduled job) is charged to the owner alone — the trigger user of a platform-started run is whoever happened to fire the housekeeping, not an attribution.
- **Checks hard and soft limits.** A hard decision stops the run. A soft decision allows the call. Limits can apply to credits, total tokens, output tokens, model calls or tool calls over a rolling window or across all recorded time.
- **Falls back to a default.** A principal with no limits of their own is held to the default, so nobody is left unlimited by accident. See [Default limits](#default-limits).
- **Spends against a credit pool.** An operator can assign a balance in abstract credits. A missing pool imposes no balance check. A zero or negative balance blocks paid calls and calls with unknown cost. Explicitly free calls remain subject to token and call limits.
- **Reserves capacity for pending calls.** Concurrent checks include outstanding reservations. See [Admission and settlement](#admission-and-settlement) for expiry, conservative model estimates and limitations.
- **Keeps the history on the principal, not on the task.** The ledger snapshots the owner, because a transferred agent's tasks are re-pointed and a ledger that followed them would move a group's March history onto its new owner.

## What is billed

**Only the work the installation pays for.** A principal who runs an agent with their own provider key, or who configures a tool with their own credentials, pays their own provider bill — so the installation does not charge them for it either. The call is still metered and still counted against their limits; it simply costs no credits.

The rule in one line: **a metered event is billed when the configuration that served it was the installation's, and is not billed when the principal had a configuration of their own.**

- **A model** is served by one configuration row, and the row says who owns it: a principal-owned row (`is_global = false`) is that principal's own key, and the global default is the installation's.
- **A tool** is exempt from billing only when the core reports that the call used the principal's credentials. A settings row alone does not establish credential ownership. If Core reports conflicting credential sources the call is recorded without a charge.

Older cores lack call-time provenance. Model ownership is resolved from the agent configuration on those cores, and tool calls use the installation's price. Use a core with provenance for reliable exemptions.

Cache reads use the configured cached price. Cache writes use the ordinary input price. Anthropic reports cache counters separately from input; OpenAI includes them in input. The ledger records cache writes separately and records tool success for each attempt.

**The rule belongs to this plugin, not to the core.** Core's seam reports what was metered and has no opinion about who pays — another metering plugin may bill every event and be equally right. Nothing about this rule is in the core.

What it means for the limits:

- A **credit** limit does not see a call that was not billed. There are no credits to count.
- A **token** limit does see it. A cap on tokens is about the principal's own consumption, not about the installation's wallet.
- A **call** limit does see it, for the same reason: a rate cap, not a money cap.

A configuration whose scope cannot be resolved is **not** billed. The call is recorded, the operator can see it in the report, and charging a principal for a call whose payer is unknown is the worse mistake.

## Default limits

**A principal with no limits of their own is held to the default.** A limit set on one principal says nothing about the next one, so an operator who forgets to configure somebody leaves them unlimited. The defaults are the answer to that.

Three sets, and each one is optional:

| Scope   | Who it holds                                                        |
| ------- | ------------------------------------------------------------------- |
| `all`   | every principal that has no limits of their own                     |
| `user`  | the principals of a user — replaces `all` for users                |
| `group` | the principals of a group — replaces `all` for groups              |

**The type's set replaces the general one.** A principal of type `user` uses the `user` set when there is one, and the `all` set otherwise. An operator who wants users held to a tighter rule can say so without losing the rule that holds everybody else.

**An individual is a user, and a user is a principal of type `user`.** The individual scope — the person charged additionally for an interactive run — is held to the default for users. It has no limits of its own and no route to give it any, so before the defaults existed it was the one scope that could never be capped.

**A limit row of the owner's own — even a switched-off one — is a configuration**, so the default does not stand in for it. A principal with a generous limit of their own is not held to the default; a principal with no row at all is.

The cap is measured against the owner's **own** spend, as every limit is: a default of 1 000 credits a month holds each principal to 1 000 credits of their own.

**A summary reports the limits that govern a principal**, and every limit row says where it came from: `source` is `principal` for a row of their own and `default` for the operator's default that stands in for them. The overview of a principal nobody configured therefore does not claim it has no limits — it says which default holds it.

## Not in this release

**The individual scope is charged but cannot be configured directly.** An interactive run is charged to the triggering individual as well as to the owner, and the ledger records both. The admin API covers the **principal** scope only: there is no route that lists, limits or grants against a *user* scope, so a per-user allowance can only be created by writing the `usage_limits` / `usage_credits` rows directly. The **default for users** does reach it, because an individual is a user and a user is a principal of type `user` — so the default is the one cap an individual scope can have.

The scope is inert until it is configured — a scope with no limit row and no credit pool never blocks a run — so nothing is stopped invisibly. It is the *configuration* that is missing, not the enforcement.

## Windows

Every window is **rolling**, never a calendar boundary: a day cap is the last 24 hours, so a run at 23:59 and one at 00:01 are treated alike and the boundary never moves under the operator's feet. The spend is measured in 15-minute buckets, so a cap can be reached up to 15 minutes early and up to 15 minutes late — the sum rounds up rather than down, which is the safe direction for a limit.

## API surface

Eleven endpoints appear under `/api/v1/usage` after install. The two `me` routes answer for the caller's own visible principals; every other route is behind the admin gate.

- `GET /api/v1/usage/me` — the balances, the limits with what is left of each window, and the spend of the last 30 days of every principal the caller can act for.
- `GET /api/v1/usage/me/series?window=day|week|month` — the spend over a window, bucketed.
- `GET /api/v1/usage/principals` — every principal in the install, with the same picture.
- `GET /api/v1/usage/principals/{id}` — one principal, with its limits and its 30-day spend.
- `PUT /api/v1/usage/principals/{id}/limits` — replaces the **whole** set of limits for that principal; a limit that is absent from the payload is deleted.
- `PUT /api/v1/usage/principals/{id}/credits` — grants an amount (a positive number adds to the balance, a negative one takes from it) and records a grant row.
- `GET /api/v1/usage/prices` — the whole price book.
- `PUT /api/v1/usage/prices` — replaces the **whole** model/tool price book. Current clients include `replace_speech: true` to replace speech rows too; older clients that omit the marker leave existing speech rows untouched.
- `GET /api/v1/usage/defaults` — the default limit sets, one per scope.
- `PUT /api/v1/usage/defaults` — replaces the default limit sets that are **in the payload**; a scope that is not in the payload is left as it is.
- `GET /api/v1/usage/unpriced` — the models and tools that have been used without a price row, and the calls that had a price and were not billed.

A malformed value is a **400** and a value the server reads but will not store — a window outside the vocabulary, a negative cap — is a **422**. A missing principal is a **404**, and two rows in one payload that would collide are a **409**.

Speech prices are keyed by the exact `provider` and model `key`, with an explicit `minute_price` in credits per minute and an empty `operation`. Include `replace_speech: true` when intentionally replacing or deleting speech prices. Speech rows included without that marker are ignored, preserving the existing server-side speech price set for clients that predate speech pricing.

A speech request keeps the rate selected at admission. Settlement applies that rate to the measured duration and checks the current balance and limits. Price-book changes apply to later admissions.

## Settings

One setting, declared bare and rewritten by the host to `SPORA_USAGE_RETENTION_DAYS`:

- `retention_days` (integer, default 90) — age of detailed ledger records eligible for explicit cleanup. The current calendar month and a two-day time-zone buffer are always retained. Aggregate buckets remain available for all-time limits.

Run maintenance from the installed plugin directory, supplying the host's root directory. The default previews the deletion counts.

```sh
php scripts/retention.php /path/to/spora-host
php scripts/retention.php /path/to/spora-host --execute
```

Execution deletes eligible ledger details and expired reservations. Active reservations and aggregate buckets are preserved. Schedule the command through your operator's maintenance tooling if recurring cleanup is desired. Deleted ledger details cannot be recovered without a backup.

## Admission and settlement

A preflight locks the owner rows only while it checks balances and limits. Pending calls reserve their fixed tool price or a conservative maximum based on the input context window and output allowance. Completion replaces a hold with actual consumption in one transaction. A provider exception releases the hold when Core supports cancellation. Holds expire after 15 minutes in case a worker disappears. Calls that outlive a hold or exceed the provider bounds can exceed a limit. This mechanism does not guarantee exact prepaid billing.

Older Core versions without token bounds retain threshold checks for model calls. Prices and credential ownership are captured at preflight. A zero price allows a call despite an empty credit pool. Token and call limits still apply.

By default, a failed read only skips the unavailable input. The meter logs the failure and continues checking readable balances, pending usage and limits for each owner. If the price book is unavailable, the meter reserves calls and known token bounds and records any admitted call as unpriced without debiting credits. An unreadable counter or reservation can leave its own cap unenforced. If the transaction itself fails, the default is to log the error and allow the call.

Applications can register a stricter check with `UsageMeter::setAdmissionPolicy()`. It runs under the same owner locks, receives the context, subject and quote, and returns a decision or null. A null credit or token quote indicates an unknown cost or bound. A zero indicates that the call consumes none of that unit. When a policy is installed a failed preflight, including a price lookup error, denies the call.

Speech settlement deduplicates repeated settlement of the same Core request `operationId` while its ledger row is retained. Core creates a fresh ID for each transcription request, and each request can be charged independently.

Run the host schema installer before restarting workers. Schema 4 adds cache writes and tool outcomes, schema 5 adds transient holds, and speech metering adds duration, operation key, reservation kind and minute-price state. Replace all PHP workers and price-book writers before adding speech prices or enabling speech metering. Older price writers replace the entire price book and can delete speech prices. Older workers can count speech holds as model calls.

Both speech migrations check for speech prices, ledger rows, operation keys and active speech holds before rolling back. A rollback of an unused speech schema can proceed after workers finish and stop. If speech data already exists, preserve the current database, including prices and ledger data, and use a verified backup and restore plan for the target version. Restore speech prices and billing data before re-enabling speech metering after an upgrade.

## Translations

This plugin ships no translation catalogue. The host resolves a string through its own catalogue first and falls back to the English literal, so the operator copy renders in English until a `locales/<lang>.json` is added.

**Translated** — nothing yet.

**Never translated** — these strings are read by the model, so the operator sees exactly what the model sees: no tool description, no tool parameter description and no tool setting label is part of this plugin's surface.

When a catalogue is added, the key is the **English source string**, byte for byte — editing the English orphans the translation: the old entry matches nothing and the new English has no entry, so the string renders in English while the stale entry sits in the file looking perfectly fine. See the [plugin author guide → Translations](https://docs.spora-ai.com/develop/plugins/author-guide/translations).

## Reference

- [Concepts → Plugins](https://docs.spora-ai.com/reference/concepts/plugins-system) — the extension points a plugin uses, and the events it subscribes to
- [Plugin author guide](https://docs.spora-ai.com/develop/plugins/author-guide) — writing a plugin, shipping its frontend bundle, and its settings
- [REST API reference](https://docs.spora-ai.com/reference/api) — the host's endpoint list and the error registry

## License

MIT — see [LICENSE](LICENSE).
