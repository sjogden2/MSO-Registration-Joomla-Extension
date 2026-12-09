# Admin Interface

---

### Tournaments List (`view=tournaments`)

List of all tournaments with status badges (hover a badge for what the status means on the public site). The title opens the tournament editor; the submission count opens that tournament's Submissions view. Shows the frontend registration URL for each tournament as a link (new tab) with a copy-to-clipboard button.

**Options** toolbar button (users with `core.options`): component permissions (create / edit / delete / manage, enforced on the AJAX actions too) and the **captcha** used for new registrations — see [SECURITY.md](SECURITY.md#abuse-limits).

### Tournament Editor (`view=tournament&layout=edit`)

- Title, slug (auto-generated; must be unique, invalid characters are converted), status, description, BCC emails.
- **Status** — the help text under the field lists what each status does (same text as the list badge tooltip; language strings `COM_REGFORMS_STATUS_*_DESC`):

  | Status | Public site |
  |--------|-------------|
  | Draft | Not public (404). Logged-in managers can test it on the site: their submissions are saved as test entries and emails are sent. |
  | Open | Public. New registrations, edits, deletions and email resends are accepted. |
  | Closed | Public and read-only. Forms show stored entries in disabled fields; nothing can be submitted or changed. |
  | Hidden | Removed from the public site for everyone, managers included (404). For finished tournaments; the admin views still show everything. |

  Full rules: [SECURITY.md](SECURITY.md#tournament-status).
- **Testing a draft** — log in on the site (frontend login with a `core.manage` account) and open the
  registration URL: the forms work as when open (Submit, linked forms, fields filled from the
  parent, schedule widgets, emails including the BCC list). Everything submitted is a **test entry**.
- **Delete test entries (n)** toolbar button (`core.delete`; shown while test entries exist) — deletes
  every test entry of the tournament with everything under it, after a confirmation. Saving the
  tournament with a status other than Draft while test entries exist shows a warning, because their
  links (sent in the test emails) then reach a live tournament.
- Shows the form definition tree for this tournament.
- Inline buttons to add root/sub/linked forms.
- **Duplicate** toolbar button — copies the tournament (forms, fields, email templates; no submissions) as a new `draft` and opens it. Schedule field references are remapped to the copied fields.
- **Export JSON** toolbar button — downloads the full tournament definition (tournament settings, all form definitions, fields, and email templates) as a `.json` file (format version 2). Preserves the full form tree hierarchy and all field configuration. Submissions are not included.

### Tournaments List (`view=tournaments`) — Import

- **Import JSON** toolbar button — opens a file picker to upload a previously exported `.json` file, creating a new tournament in `draft` status with all form definitions, fields, and email templates reconstructed, in one transaction. Auto-appends "(Import)" to the title and ensures a unique slug. Schedule field references are remapped; files exported before version 2 cannot be remapped — the import shows a warning and those references must be re-selected.

### Form Definition Editor (`view=formdefinition&layout=edit`)

- Relationship type, parent form selector, title, code (URL-safe identifier, auto-generated from title), description, max instances.
- **Schedule configuration** (for linked forms): enable toggle, variant selector, field reference dropdowns (grouped by form), block schedule events with row-based timeslot entry and spreadsheet paste. The section is collapsed by default (expand "Variant, field references and block events"); ticking the enable toggle opens it, and a field in it that fails browser validation opens it too. Day field is at the end of timeslot rows; paste from spreadsheet expects tab-separated columns in order: Time, Teams, Day.
- **Close** returns to the form's tournament editor (the Tournaments list only for a new form opened without a tournament).
- Code must be unique within the tournament.
- Embedded field list with drag-and-drop reorder. Deleting a field that already has saved answers asks for a second confirmation stating how many answers will be permanently deleted.
- Embedded email template list with delete and duplicate buttons per template (both use AJAX, not nested forms).

### Form Field Editor (`view=formfield&layout=edit`)

- Field type selector, label, field code (URL-safe, auto-generated from label, prevents spaces/uppercase; unique within the form), help text, required toggle.
- SCHEDULE timeslot capacity: default 1, `0` = unlimited (single-select variant only).
- Dynamic sections for options (choice fields) and field_config (grids, scales, media, number min/max, schedule event config).
- **Paste Options from Spreadsheet** button — supports newline/comma/tab/semicolon/pipe-separated lists, configurable row and column separators with auto-detect, two-column paste (second column sets capacity limit), and Replace or Append import modes.
- **Per-option capacity limits** for choice fields — each option can have a max selection count across all submissions.
- Show in results toggle.

### Email Template Editor (`view=emailtemplate&layout=edit`)

- Event selector, subject, HTML body editor.
- Recipient field selector — shows only email fields from the current form and its parent chain (fields resolvable at send time).
- Available placeholder sidebar — walks the full parent chain with one section per ancestor form, using `[[form-code:field-code]]` syntax. Clicking a placeholder inserts it at the cursor (subject or body); the copy button beside each one puts it on the clipboard instead (for pasting elsewhere; the button shows a check mark, or a cross if the browser refuses clipboard access).
- **Placeholder validation** on save — scans for `[[...]]` tokens that don't map to any real field; invalid placeholders must be fixed before saving.
- **Recipient validation** — cannot save without at least one recipient selected.
- Enable/disable toggle.

### Submissions View (`view=submissions`)

- **Tournament-based landing page** — shows a list of tournaments; click to drill into submissions.
- **Hierarchical accordion table** — root submissions display all field values as columns; click to expand and see sub-form entries and linked form status (loaded on-demand via AJAX). Column order: expand toggle, **Linked** (completion badge, e.g. `1/2`), the form's fields, Sub-forms, Created, Modified, Actions — the same order in the nested sub-form tables.
- **Sorting** — click a column header of the root table to sort ascending, again for descending, a third time for the original order (newest first). Numbers sort naturally (`9` before `10` before `100`), empty values always sort last, and Linked sorts by the exact ratio completed ÷ total (least complete first; rows with no linked forms go last in either direction). An expanded row stays under its parent. The sort is client-side (every root row is on the page) and kept in the URL hash (`#sort=<column>.<asc|desc>`), so a reload or a copied link keeps it.
- **Nested sub-form tables** — sub-form groups render as nested tables with all field values, expandable recursively for deeper nesting.
- **Linked form status** — each linked form shows submitted/not-submitted badge. "View Values" button opens a modal with all field label/value pairs and a **View/Edit** button that opens the linked submission's summary page in a new tab. Mismatch highlighting shows warning badges when incomplete (e.g. "1/2" in orange vs "2/2" in green). Linked form counts recursively traverse the entire submission hierarchy (sub-form entries and deeper), not just direct children.
- **Nested sub-form tables** include Created/Modified columns for each entry. Linked-forms list shows the submission's created/modified dates.
- **Summary links** — each row links to the frontend summary page (`?edit=UUID`) in a new tab.
- **Test entries** — rows (root, sub-form entries and linked forms) made while the tournament was a draft carry a yellow **Test** badge.
- **Delete** (`core.delete`) — a trash button on every root row, sub-form entry and submitted linked form. The confirmation lists what goes (e.g. "1 × Team Registration, 3 × Student, 1 × Self Schedule"): the entry and everything under it, with all answers. Works in every tournament status.
- **CSV export** — export button opens a dialog with a hierarchical checkbox tree to select which forms to include. Columns are ordered hierarchically (root → linked → sub-form, recursive); parent data is repeated on every row for self-contained rows. Uses POST with CSRF token. When the exported rows include test entries, a first **Test entry** column marks them "Yes" (a row is a test row when any submission it is built from is a test entry); otherwise the column is left out.
- Summary sub-form tables use `table-layout: fixed` with `overflow-wrap: anywhere` to constrain to parent width and wrap long strings.
