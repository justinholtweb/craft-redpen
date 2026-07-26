# Release Notes for RedPen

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
