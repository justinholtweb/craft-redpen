# Release Notes for RedPen

## 5.1.0 - 2026-12-16

### Added

- **Term lists can be edited on production** ([#3](https://github.com/justinholtweb/craft-redpen/issues/3)).
  Each style profile has a Term lists page where anyone with *Manage style profiles* can add to the
  banned-terms list, the brand-capitalisation list and the custom dictionary in any environment.
  These lists are stored in the database and checked as well as the profile's project-config lists;
  rule settings stay in project config. Where `allowAdminChanges` is off, the profile pages now lead
  to the Term lists page instead of a form that couldn't save.
- Rules can opt a `multiline` option into this with `'liveList' => true`.

### Fixed

- **"Show me" did nothing for a field on another tab** ([#1](https://github.com/justinholtweb/craft-redpen/issues/1)).
  The panel now switches to the field's tab before scrolling to it.
- **"Check now" marked unchanged entries as "Edited"** ([#2](https://github.com/justinholtweb/craft-redpen/issues/2)).
  It now saves a draft only when the form has changed. It also checks the draft the editor is on,
  so a first edit is reviewed rather than the saved entry.
- Dismissals are now stored against the entry rather than the draft they were made on, so they
  survive the draft being applied. Dismissing requires permission to save the entry itself.

## 5.0.1 - 2026-08-26

### Fixed

- **Running an audit over every section failed instead of auditing everything.** The Sections
  checkbox group posts Craft's hidden empty value, so leaving all of them unchecked — which the
  screen explicitly says means "audit every section" — arrived as `sections: ['']`. That became
  `section([''])`, which matches no section, and Craft aborted the query. The audit was recorded as
  Failed with 0 entries checked. Empty handles are now filtered out in both the controller and
  `AuditConfig::fromArray()`.
- **A failed audit gave no reason.** `QueryAbortedException` carries no message, so both the audit
  record and the log line read `Audit 1 failed:` with nothing after the colon. Both now fall back to
  the exception class name.

## 5.0.0

Initial release. Editorial QA for Craft 5: a pure-PHP house-style rule engine, with optional
self-hosted LanguageTool and bring-your-own-key AI backends.

### Added

- **Rule library** — twelve rules across terminology, grammar, accessibility, structure, typography,
  inclusive language, style and readability. Every rule is configurable per profile: on or off, its
  severity, and its own options.
- **Style profiles** stored in project config, so a style guide moves between environments with the
  rest of a site's configuration. Scopable to a section, a site, or both (Pro).
- **Review panel** on the entry edit screen — findings with click-to-reveal, one-click dismissal with
  undo, and a content-health score.
- **Save-time validation** (Pro) — `notice`, `warning` or `error` per rule, with errors optionally
  blocking the save. Never applies to drafts, revisions, propagating saves, resaves or disabled
  entries.
- **Self-hosted LanguageTool backend** (Pro). RedPen never calls LanguageTool's public API: its terms
  prohibit automated requests from applications like this one.
- **AI grammar review** (Pro) on your own Anthropic or OpenAI key. Suggestions are always shown for
  you to accept or reject — RedPen never rewrites copy on its own, and never trusts a model's
  character offsets.
- **Site-wide audits** (Pro) — a queued run over every entry, with a per-rule breakdown, the
  worst-offending entries, and a filterable findings table.
- **Content health dashboard widget** (Pro) with a score trend.
- **`redpen/check` console command** (Pro) with `--fail-on` for CI.
- **Extractors** for Plain Text, CKEditor, Redactor, Matrix (recursive, depth-limited) and Table
  fields, plus element titles.
- **Per-element dismissals** keyed to the offending text rather than its position, so a dismissal
  survives unrelated edits to the field but returns if the flagged phrase does.
- **Three extension points** — `Rules::EVENT_REGISTER_RULES`,
  `Extractors::EVENT_REGISTER_EXTRACTORS` and `Checkers::EVENT_REGISTER_CHECKERS` — for adding your
  own rules, field types and validation backends.
- Lite and Pro editions.
