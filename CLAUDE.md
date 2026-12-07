# CLAUDE.md

## Project documentation

All documentation lives in the `tech_docs/` folder. Reference the appropriate file based on what you need:

- **`tech_docs/OVERVIEW.md`** — General project description, capabilities, and typical workflow. Start here for high-level context.
- **`tech_docs/ARCHITECTURE.md`** — Directory structure, file layout, and key model methods. Reference when navigating the codebase or understanding how components connect.
- **`tech_docs/DATABASE.md`** — Database schema (all 7 tables) and field type definitions. Reference when working with data, queries, or form fields.
- **`tech_docs/EMAIL_SYSTEM.md`** — Email template placeholder syntax, replacement resolution, and event triggers. Reference when working on email-related features.
- **`tech_docs/FRONTEND.md`** — Site routing, URL patterns, AJAX endpoints, and JavaScript architecture. Reference when working on the public-facing form renderer or submission flow.
- **`tech_docs/ADMIN.md`** — Admin interface views and editors. Reference when working on backend/admin UI.
- **`tech_docs/DATA_FLOW.md`** — Submission data flow diagrams (new submission and edit). Reference when debugging or modifying the submission pipeline.
- **`tech_docs/MAINTENANCE.md`** — Step-by-step guides for common tasks (adding field types, email events, etc.), storage conventions, building and testing. Reference when extending functionality.
- **`tech_docs/SECURITY.md`** — Public access model (capability links), status gates, rate limits, captcha, server-side validation, error handling. **Read before changing any site controller, view, or URL.**
- **`tests/README.md`** — How to run the unit, integration and browser tests.

## Rules

- **Always update `CHANGELOG.md`** with a description of any changes made, under the appropriate version heading.
