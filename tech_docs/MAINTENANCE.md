# Maintenance Notes

---

## Adding a new field type

1. Add the type string to `field_type` usage (no ENUM constraint in DB — it's a VARCHAR).
2. Create a PHP template partial in `site/tmpl/form/fields/` (e.g. `mytype.php`).
3. Add a case for the new type in `site/tmpl/form/fields/_render.php`.
4. Add value extraction in `media/js/submit-responses.js` → `getAnswer()`.
5. Add validation rules in `media/js/validation.js` if needed.
6. Update the field type dropdown in `admin/forms/formfield.xml`.

## Adding a new email event

1. Alter the `event` ENUM on `#__regforms_email_templates` to include the new value.
2. Add the trigger call in the appropriate location in `FormModel`.
3. Update the event dropdown in `admin/forms/emailtemplate.xml`.

## Multi-value storage

Checkbox, grid, and rank field values are stored as pipe-delimited strings (`a | b | c`) in `submission_values.value`. When reading these values back, split on ` | `. This is handled in `submit-responses.js` on the frontend. For RANK fields, the pipe-delimited order represents the user's preference ranking (first = highest).

## Option capacity limits

Choice fields (MULTIPLE_CHOICE, CHECKBOX, LIST) can have per-option capacity limits stored in `field_config.optionLimits`. This is an object keyed by option text with integer max counts (0 = unlimited). Capacity is checked server-side during submission to prevent race conditions. The frontend shows remaining counts and disables full options.

## Parent chain resolution

`buildReplacementMap()` is recursive — it walks up `parent_submission_id` until it hits NULL. In deeply nested form hierarchies, this means every ancestor's field values are available as email placeholders. Child values take priority over parent values when field codes collide.

## Tournament duplication

`TournamentModel::duplicate()` deep-copies:
- The tournament record (new slug with `-copy` suffix)
- All form definitions (preserving parent-child relationships)
- All form fields
- All email templates

It remaps `parent_form_id` references to the newly created form definition IDs.

## Tournament export/import

**Export** (`TournamentModel::exportTournament()`): Downloads the full tournament definition as JSON — tournament settings, all form definitions, fields, and email templates. Preserves form tree hierarchy via index references. Submissions are not included.

**Import** (`TournamentModel::importTournament()`): Uploads a previously exported JSON file and creates a new tournament in `draft` status. Reconstructs all form definitions (remapping parent-child relationships), fields, and email templates. Auto-appends "(Import)" to the title and ensures a unique slug.

## Linked form auto-fill

Linked forms auto-fill fields whose field codes (`name` column) match fields in the parent submission chain. The matching walks the full parent chain (parent, grandparent, etc.). Auto-filled fields remain fully editable. Only applies to new linked form submissions — edit mode uses saved values.

## CSV export

`SubmissionsModel::getExportData()` exports selected forms from the submission hierarchy. The admin export dialog shows a hierarchical checkbox tree to select which forms to include. Columns are ordered hierarchically (root → linked → sub-form, recursive). Parent data is repeated on every row for self-contained rows.

## CSRF protection

Admin AJAX POST endpoints require Joomla's CSRF token. The token field name is dynamic per Joomla's `Session::getFormToken()`.

Public frontend endpoints (`form.submit`, `form.update`, `form.deleteSubmission`, `form.resendEmail`) do **not** require CSRF tokens. This was removed in v1.7.2 to prevent "Unexpected token '<'" JSON parse errors when users submit after their session expires. The CSV export endpoint uses POST with a CSRF token (switched from GET in v1.4.0 for security).

## Setting up a self-schedule form

1. **Create the linked form**: In the tournament's form definitions, create a new form with `relationship_type = linked`, parented to the root form (team registration). Title it something like "Self-Schedule".

2. **Enable schedule config**: On the form definition edit page, check "Enable schedule configuration".

3. **Configure the schedule**:
   - Set the **variant** (Single Timeslot Selection or Availability Marking).
   - Select **field references** from grouped dropdowns (shows all tournament fields by form): team number field, student name field, and student events field.
   - Add **block schedule events**: each with a full name (must match checkbox option text), abbreviation, length (default 30 min), passing time (default 10 min), and timeslots with team number assignments.

4. **Add SCHEDULE fields**: For each self-schedule event, add a field with type SCHEDULE. Configure its full name (must match the checkbox option in the student events field), abbreviation, length (default 30 min), passing time (default 10 min), and available timeslots.

5. **Timeslot entry**: Timeslots are entered as individual rows with Time, Teams/Capacity, and Day fields (Day at end). Paste from Spreadsheet expects columns in order: Time, Teams/Capacity, Day. Paste supports 1 or 2 columns, leaving missing columns blank. Both field-level and block event timeslots support paste-from-spreadsheet with Replace/Append modes.

6. **Send invitations**: Add an email template on the root form with an `on_submit` event that includes `[[#linkedFormURL:self-schedule]]` (using the linked form's code) to generate the scheduling URL for coaches.

7. **Testing**: Submit a team registration with students assigned to events, then open the self-schedule linked form to verify timelines and conflicts render correctly.

## Adding a custom admin controller action (AJAX pattern)

Joomla's admin views wrap page content in a single `<form id="adminForm">`. You **cannot** nest a second `<form>` inside it — browsers ignore inner forms, so submitting one silently submits the outer `adminForm` instead (typically causing a redirect to the list view with no action taken and no error).

For any action that isn't a standard FormController save/cancel, use the AJAX pattern:

1. **Button in the template** — use a plain `<button type="button">` with a `data-` attribute for the record ID. Do **not** wrap it in a `<form>`.
   ```html
   <button type="button" class="btn btn-sm btn-secondary my-action-btn"
           data-record-id="<?php echo $item->id; ?>">
       My Action
   </button>
   ```

2. **Controller method** — add a public method to the relevant `FormController`. It should:
   - Call `$this->checkToken()` for CSRF protection.
   - Read parameters from input.
   - Return a `JsonResponse` (both success and error cases).
   - Call `$app->close()` to prevent Joomla from rendering HTML.
   ```php
   public function myAction(): void
   {
       $this->checkToken();
       $app = Factory::getApplication();
       $id = $app->getInput()->getInt('record_id', 0);

       // ... perform action via model ...

       echo new \Joomla\CMS\Response\JsonResponse($data, 'Done.');
       $app->close();
   }
   ```

3. **JavaScript handler** in `form-builder.js` — attach a click listener that POSTs via `fetch` to `index.php?option=com_regforms&task={controller}.{method}&format=json`, including the CSRF token. Handle the JSON response to update the DOM or redirect.

See `EmailTemplateController::deleteTemplate()` and `duplicateTemplate()` for working examples of this pattern.

## Service extraction pattern

`FormModel` delegates to service classes via lazy instantiation:
- **`EmailService`** (`site/src/Service/EmailService.php`) — all email template sending, placeholder resolution, and replacement maps. Extracted ~400 lines from `FormModel`.
- **`ScheduleValidator`** (`site/src/Service/ScheduleValidator.php`) — schedule field validation (timeslot existence, capacity, availability format). Extracted ~400 lines from `FormModel`.

`FormModel` creates these services on first use and passes them the database connection and any needed context. To add a new service, follow this pattern: create a class in `site/src/Service/`, instantiate it lazily in `FormModel`, and delegate the relevant method calls.

## Assets

JavaScript and CSS are registered in `media/joomla.asset.json` and loaded via Joomla's WebAssetManager. Admin and site views declare their dependencies in their respective `HtmlView` classes.

All stylesheets depend on `vars.css` for CSS custom properties (colour tokens, light/dark mode). DayPilot vendor assets are registered separately and loaded only when SCHEDULE fields are present.
