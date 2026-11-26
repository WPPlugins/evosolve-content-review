# Evosolve Content Review 2.0.1

Every important page has an owner, a review schedule and a record that it was checked. Tracked pages and posts get automatic due dates, a review queue with one-click "Still accurate" and "Snooze 1 week" actions, a weekly email digest per owner, an editor sidebar panel, a posts-list column, a dashboard widget with an admin-bar overdue count, an activity log with CSV exports, and an optional public "Last reviewed" line with schema output. Reviews never modify content or modified dates.

## Features

- Check schedules per item with defaults per content type, manual date override.
- Review owners, personal "My reviews" view, weekly digest via WP-Cron.
- Block-editor sidebar panel and classic-editor meta box; REST API.
- Posts-list "Review" column (sortable), dashboard widget, admin-bar count.
- Activity log with date filter; CSV exports for queue and log.
- Optional public "Last reviewed" line (shortcode, block, auto-insert) plus schema.org output.
- First-run setup suggesting stale-prone pages; migration from Content Review: Dates & Notes.

## Requirements

- WordPress 6.6 or later; PHP 8.1 or later; single-site WordPress.

## Install from ZIP

1. Back up your site, then upload `evosolve-content-review-2.0.1.zip` in **Plugins → Add Plugin → Upload Plugin** and activate it.
2. Complete the one-time setup, or configure **Settings** later.
3. If the earlier private "Content Review: Dates & Notes" is active, deactivate it first; records migrate automatically.

## Folder layout

| Path | Purpose |
|---|---|
| `evosolve-content-review.php` | Bootstrap, constants, duplicate guard |
| `includes/` | Plugin, Schema, Reviews, Queue, Admin, Digest, REST, Editor, display |
| `assets/` | Admin CSS, editor JS |
| `blocks/last-reviewed/` | "Last reviewed" block |
| `uninstall.php` | Drop tables, delete options, clear cron |
| `readme.txt` | WordPress.org listing source |

PHP namespace `AIPluginFactory\EvosolveContentReview`; registered names use the `aipluginfactory_cr_` / `aipluginfactory-cr-` prefix.

## Licence

GPL-2.0-or-later, see `LICENSE.txt`. Made by AI Plugin Factory (https://aipluginfactory.com/).
