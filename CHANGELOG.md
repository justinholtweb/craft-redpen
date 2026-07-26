# Release Notes for RedPen

## Unreleased

### Added

- Initial build. Editorial QA for Craft 5: a pure-PHP house-style rule engine, with optional
  self-hosted LanguageTool and bring-your-own-key LLM backends.
- Twelve rules across terminology, grammar, accessibility, structure, typography, inclusivity, style
  and readability. Every rule is configurable per profile — enabled, severity, and its own options.
- Style profiles stored in project config, scopable to a section, a site, or both.
- Text layer that converts rich text to checkable prose and maps every finding back to its position in
  the original value, so issues can be highlighted in the editor.
- Extractors for Plain Text, CKEditor, Redactor, Matrix (recursive, depth-limited) and Table fields,
  plus element titles.
- Per-element issue dismissals, keyed to the offending text rather than its position, so a dismissal
  survives unrelated edits but returns if the phrase does.
- Lite and Pro editions.
