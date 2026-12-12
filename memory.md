# Pegwork memory

Purpose: project context and decision rationale not derivable from code or git.

- Why build: justified only by BarnCRM for WordPress needing one coherent schema/forms/automation layer.
- Email delivery built in, not left to an SMTP plugin (Brandon, 2026-12-11): offered FluentSMTP (free, already does Gmail and Outlook sign-in) as the simpler baseline; he chose built-in so there is one plugin and delivery status shows in Pegwork's own screens (receipts and acknowledgments need reportable delivery). Sending stays behind `wp_mail()` so every caller and `wp_mail_failed` keep working. No automatic WordPress-default fallback: it would send mail that fails domain alignment without anyone noticing.
- Live installs wait for a live email test (Brandon, 2026-12-12): Pegwork 0.5.0 is installed on no live website until a real sending test passes; email delivery has only been tested locally so far.
- Secrets master key (2026-12-11): `PEGWORK_SECRETS_KEY` when defined, else derived from the wp-config salts, so a DB copy alone never reveals a secret and setup needs no wp-config edit; salt or key changes mean re-entering secrets. Supersedes BarnCRM Milestone C's "refuse to save without the constant".
- Why one plugin with switches: every module depends on the core registry and event bus, so splitting adds version-compat and API burden for one maintainer with no user gain.
- Why JSON-in-git as source of truth: avoids ACF-style DB drift.
- Stored content keys never contain the product prefix, so renames never migrate content.
- Name rationale (2026-10-17): pegs hold a timber frame's joints together, the way one shared data model holds types, forms and flows together. Vetted against wordpress.org plugins and themes, Packagist, npm, GitHub and web searches.
- Automation builder starts record-triggered and scheduled; visual canvas comes later.
- Export is one package dir, not one per source, and import stores the package manifest in `pegwork_schema.manifest` (PR 6): the gate needs a file-package export and the export of its DB import to be byte-identical, and keeping the manifest preserves package id and version for the PR 8 clean-diff sign-off.
- Trashed records in automation steps (v4 PR 4, 2026-10-25): refused in the engine (`update_record`, `relate`), not in core `Records`. Making `Records::get()` return null for trash would break `record.status_changed` to `trash` triggers, which bind the trashed record; refusing only in `update()` would make the public API inconsistent (reads trash, refuses writes) and change 0.3.0 callers for no named need. The design's "Records refuses trashed records" is met at the engine boundary.
