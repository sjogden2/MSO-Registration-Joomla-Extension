# Data Flow

---

## New Submission

```
Browser                          FormController              FormModel                    Database
  │                                   │                          │                           │
  ├─ collectResponses() ──────────────┤                          │                           │
  │  POST form.submit (JSON)          │                          │                           │
  │                                   ├─ submitForm($data) ──────┤                           │
  │                                   │                          ├─ verify tournament=open ──┤
  │                                   │                          ├─ BEGIN TRANSACTION ───────┤
  │                                   │                          │  foreach section:          │
  │                                   │                          │    resolve parent UUID→ID  │
  │                                   │                          │    INSERT submission ──────┤
  │                                   │                          │    INSERT values ──────────┤
  │                                   │                          ├─ COMMIT ─────────────────→┤
  │                                   │                          ├─ sendSubmissionEmails() ──┤
  │                                   │                          │    on_submit templates     │
  │                                   │                          │    → Joomla mailer         │
  │← JSON { status, submissions[] } ──┤                          │                           │
```

## Edit Submission

```
Browser                          FormController              FormModel                    Database
  │                                   │                          │                           │
  ├─ POST form.update (JSON) ─────────┤                          │                           │
  │                                   ├─ updateSubmission() ─────┤                           │
  │                                   │                          ├─ verify tournament≠closed ┤
  │                                   │                          ├─ BEGIN TRANSACTION ───────┤
  │                                   │                          │  foreach field:            │
  │                                   │                          │    UPSERT value ───────────┤
  │                                   │                          │  UPDATE status=edited ─────┤
  │                                   │                          ├─ COMMIT ─────────────────→┤
  │                                   │                          ├─ sendEditEmails() ────────┤
  │← JSON { status, uuid } ───────────┤                          │                           │
```

## Delete Sub-form Entry

```
Browser (summary page)           FormController              FormModel                    Database
  │                                   │                          │                           │
  ├─ POST form.deleteSubmission ──────┤                          │                           │
  │  (uuid)                           ├─ deleteSubmission() ─────┤                           │
  │                                   │                          ├─ verify tournament=open ──┤
  │                                   │                          ├─ DELETE submission ────────┤
  │                                   │                          │  (CASCADE deletes values   │
  │                                   │                          │   and child submissions)   │
  │← JSON { status } ────────────────┤                          │                           │
```

## Linked Form Load (Already-Submitted Redirect)

```
Browser                          HtmlView                    FormModel                    Database
  │                                   │                          │                           │
  ├─ GET ?linked_to=UUID&form=ID ─────┤                          │                           │
  │                                   ├─ getExistingLinked       │                           │
  │                                   │  SubmissionUuid() ───────┤                           │
  │                                   │                          ├─ SELECT uuid WHERE         │
  │                                   │                          │  parent+formDef match ─────┤
  │                                   │                          │                           │
  │                                   │  (if submission exists)  │                           │
  │← 303 Redirect → ?edit=UUID ───────┤                          │                           │
  │                                   │  (if no submission)      │                           │
  │← Render linked form ──────────────┤                          │                           │
```

## Tournament Export

```
Admin Browser                    TournamentController        TournamentModel              Database
  │                                   │                          │                           │
  ├─ GET exportTournament (id) ───────┤                          │                           │
  │                                   ├─ exportTournament() ─────┤                           │
  │                                   │                          ├─ SELECT tournament ────────┤
  │                                   │                          ├─ SELECT form_definitions ──┤
  │                                   │                          ├─ SELECT form_fields ───────┤
  │                                   │                          ├─ SELECT email_templates ───┤
  │                                   │                          │  Build JSON with index     │
  │                                   │                          │  references for parent     │
  │                                   │                          │  form relationships        │
  │← JSON file download ─────────────┤                          │                           │
```

## Tournament Import

```
Admin Browser                    TournamentController        TournamentModel              Database
  │                                   │                          │                           │
  ├─ POST importTournament (JSON) ────┤                          │                           │
  │                                   ├─ importTournament() ─────┤                           │
  │                                   │                          ├─ INSERT tournament ────────┤
  │                                   │                          │  (draft, unique slug)      │
  │                                   │                          ├─ foreach form_definition:  │
  │                                   │                          │    INSERT + remap parent ──┤
  │                                   │                          ├─ foreach field:            │
  │                                   │                          │    INSERT + remap formDef ─┤
  │                                   │                          ├─ foreach email_template:   │
  │                                   │                          │    INSERT + remap formDef ─┤
  │← Redirect to tournament list ─────┤                          │                           │
```
