# RedPen — build plan

**Editorial QA for Craft CMS 5.** Enforces a house style guide on every entry: banned and preferred
terms, brand capitalization, readability, structure, accessibility and typography — with optional
grammar review from a self-hosted LanguageTool server or a bring-your-own-key LLM.

- Package `justinholtweb/craft-redpen`, namespace `justinholtweb\redpen`, handle `redpen`
- PHP ^8.2, Craft ^5.3, license proprietary
- Editions: **Lite** (free) and **Pro** ($99 install + $79/yr)

## Why it is built this way

The obvious implementation — call a free grammar API — does not survive contact with reality:

- **LanguageTool's public endpoint forbids exactly this use.** `api.languagetool.org` explicitly
  disallows automated requests, caps at 20 req/min per IP, and truncates suggestions at 30
  misspelled words. LanguageTool also began paywalling free cloud usage in December 2025. Self-hosting
  is genuinely free (LGPL) but wants a ~2 vCPU / 4 GB Java server, so it can only ever be *optional*.
- **Server-side spellcheck needs system binaries.** `enchant`, `pspell`, `php-spellchecker` and
  `php-speller` all shell out to hunspell/aspell. Those are absent on most shared hosts and on Craft
  Cloud, so a plugin depending on them silently does nothing for a large share of buyers.
- **Plain spellcheck is already free.** Every browser red-squiggles CKEditor and text inputs. Shipping
  that as a paid feature is not a product.

So the default backend is a **pure-PHP rule engine with zero dependencies and zero running cost**,
and it checks the things browsers and generic AI plugins do badly: *house style*. The network-backed
checkers are strictly opt-in additions on top.

## Architecture

Craft is kept at the edges. `rules/`, `extractors/`, `text/` and `models/` are plain PHP behind
seams (`HttpClientInterface`, `ClockInterface`) so the suite runs with no database and no app boot —
the same split that keeps Telescope's tests under a second. Only `services/`, `controllers/`,
`fields/`, `widgets/` and the console commands touch Craft.

### Core domain

| Piece | Role |
| --- | --- |
| `text\Fragment` | One checkable span of text pulled from one field, plus an offset map back to the source value |
| `text\OffsetMap` | Translates plain-text offsets back to positions in the original HTML, so highlighting works |
| `models\Issue` | ruleId, message, severity, category, offset/length, excerpt, suggestions, replacement, field handle, block path |
| `rules\RuleInterface` | `id()`, `label()`, `category()`, `defaultSeverity()`, `check(Fragment): Issue[]` |
| `models\Profile` | A named house style: which rules are on, at what severity, with what options |
| `checkers\CheckerInterface` | A validation backend: `check(Fragment[], Profile): Issue[]` |

Severity is `notice` (recorded only), `warning` (shown, still saves) or `error` (blocks the save).
Set per rule, per profile.

### Registries (all extensible by event)

- `Rules` — rule id → rule instance
- `Extractors` — field class → the extractor that can pull text out of it
- `Checkers` — backend handle → checker instance
- `Profiles` — project-config-backed CRUD, assignable per section / entry type / field / site

### Backends

1. **`RuleEngineChecker`** — the local rule library. Always on, both editions.
2. **`LanguageToolChecker`** — POSTs to a **self-hosted** endpoint the admin configures. No public
   API default, by design; the setting ships empty and the checker reports unavailable until set.
3. **`LlmChecker`** — BYO Claude or OpenAI key. Real grammar rewriting and brand-voice review. The
   site owner pays their own tokens. **Never auto-applies** — suggestions land in a diff with
   per-suggestion accept/reject.

### Tables

- `redpen_audits` — one row per site-wide scan (totals, score, timing)
- `redpen_issues` — issues found by an audit, for the report screens
- `redpen_ignores` — per element + rule + text-hash dismissals, so "this one is fine" sticks
- `redpen_signoffs` — Pro: proofread-by/at, cleared when the content changes

## Edition split

| | Lite (free) | Pro ($99) |
| --- | --- | --- |
| Rule library | ✅ all rules | ✅ |
| Review panel on entry edit | ✅ | ✅ |
| Manual "check now" | ✅ | ✅ |
| One global default profile | ✅ | ✅ |
| Multiple profiles, per-section assignment | — | ✅ |
| Save-time validation (warn / block) | — | ✅ |
| Site-wide audit + report + dashboard widget | — | ✅ |
| LanguageTool + LLM backends | — | ✅ |
| Console command for CI | — | ✅ |
| Editorial sign-off | — | ✅ |

Gating goes through one helper (`Plugin::getInstance()->isPro()`) rather than scattered `is()` calls,
so the boundary is auditable in one place.

## Phases

1. **Foundation** — composer, `Plugin.php`, editions, settings, install migration, permissions, CP
   nav, project scaffolding. ← *in progress*
2. **Rule engine core** — models, `RuleInterface`, `Rules` registry, extractors (plain text, HTML,
   Matrix recursion, title, table, asset alt), HTML offset mapping, first working rules.
3. **Full rule library** — terminology, style, structure, accessibility, typography, readability,
   inclusive language.
4. **Style profiles** — project-config CRUD, per-section assignment, custom dictionary and term lists.
5. **CP integration** — review sidebar panel, Ajax check endpoint, click-to-highlight JS across
   CKEditor / plain text / Matrix, save-time validation, dismissals.
6. **Network backends** — LanguageTool and LLM checkers, diff-with-accept UI.
7. **Audit + reporting** — queue job, report screens, dashboard widget, `redpen/check` console command.
8. **Tests, docs, verification** — Pest suite, install in the plugin-testing harness, verify in the
   CP end to end, README + CHANGELOG, tag.

## Decisions on record

- **Name:** keeping RedPen despite the dormant Java tool at redpen.cc (Apache-2.0, `cc.redpen`
  namespace). No namespace collision, no registered trademark found; only mild search overlap.
- **Editions over one tier** (Justin, 2026-07-26): free Lite widens the funnel toward the paid family.
- **All three backends in v1** (Justin, 2026-07-26), accepting that LanguageTool needs a local Docker
  container to verify properly.
- **No public LanguageTool endpoint, ever** — their terms forbid it and shipping it as a default
  would break every install at once when they rate-limit.
- **Suggestions are never auto-applied.** An editorial tool that silently rewrites copy is a liability.
