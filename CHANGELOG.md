# Changelog

## 0.2.0 — Unreleased

- Agents can see what is due, log and undo their care, and add, edit, archive and restore plants over MCP with
  `sprout_read` and `sprout_write`. Needs McpServer 0.7.0.
- Replaying an upgrade now keeps the feeding dates set since installation.

## 0.1.0 — 2026-12-13

- List a project's plants by room with how often each needs water and, optionally, feed.
- See what needs care today and what comes next, counted from the care actually logged, with who did it last.
- Log watering or feeding in one tap, with Undo; one entry per plant, kind and day, and a tap from an outdated page
  says who cared for the plant meanwhile instead of logging it twice.
- Log care on an earlier day, browse and remove history, edit, archive with Undo, restore and delete plants.
- Hand your plants to another project member for a trip, with one task on the board listing the care for each day.
- Find plants from the Switchboard palette and read due care and history through a personal Kanboard API token.
- Feeding counts from the day it was turned on, so adding a feed interval to an older plant does not make it overdue.
- Feed can be logged only for plants with a feeding schedule.
- A trip whose cover has left the project no longer shows that person as covering.
- Overlapping trips by the same person are refused under concurrent submits on MySQL and PostgreSQL too.
- A task reservation left by an interrupted request can be replaced after ten minutes.
- When two requests create a trip's task at once and both see the same task linked, neither reports a duplicate.
