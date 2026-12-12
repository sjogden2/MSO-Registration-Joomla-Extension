# Data Flow

---

## New Submission

```
Browser                          FormController              FormModel                    Database
  │                                   │                          │                           │
  ├─ collectResponses() ──────────────┤                          │                           │
  │  POST form.submit (JSON)          │                          │                           │
  │                                   ├─ throttle (per IP) ──────┤                           │
  │                                   ├─ submitForm($data) ──────┤                           │
  │                                   │                          ├─ verify tournament=open ──┤
  │                                   │                          ├─ captcha (root forms) ────┤
  │                                   │                          ├─ GET_LOCK(tournament) ────┤
  │                                   │                          ├─ BEGIN TRANSACTION ───────┤
  │                                   │                          │  foreach section:          │
  │                                   │                          │    form ∈ tournament       │
  │                                   │                          │    parent ∈ parent form    │
  │                                   │                          │    linked once / max inst. │
  │                                   │                          │    validate answers        │
  │                                   │                          │    option + slot capacity  │
  │                                   │                          │    INSERT submission ──────┤
  │                                   │                          │    INSERT values ──────────┤ (own answers only)
  │                                   │                          │    write back (#80) ───────┤ answers of the entries
  │                                   │                          │      (see Write back)      │ above; rules there
  │                                   │                          ├─ COMMIT, RELEASE_LOCK ───→┤
  │                                   │                          ├─ sendSubmissionEmails() ──┤
  │                                   │                          │    on_submit templates     │
  │                                   │                          │    → Joomla mailer         │
  │← JSON { status, submissions[], warnings[] } ──┤              │                           │
```

## Edit Submission

```
Browser                          FormController              FormModel                    Database
  │                                   │                          │                           │
  ├─ POST form.update (JSON) ─────────┤                          │                           │
  │                                   ├─ updateSubmission() ─────┤                           │
  │                                   │                          ├─ verify tournament=open ──┤
  │                                   │                          ├─ GET_LOCK, BEGIN ─────────┤
  │                                   │                          │  validate answers (fields  │
  │                                   │                          │  of this form only),       │
  │                                   │                          │  capacity excl. self       │
  │                                   │                          │  show rules: hidden =      │
  │                                   │                          │  not required, dropped     │
  │                                   │                          │  ValueWriter::change():    │
  │                                   │                          │    UPSERT changed values ──┤
  │                                   │                          │    INSERT value_history ───┤ (if track_history)
  │                                   │                          │  ValueWriter::clear(): ────┤ hidden answers, here
  │                                   │                          │    and in entries below    │ and below (source rule)
  │                                   │                          │  write back (#80) ─────────┤ (see Write back)
  │                                   │                          │  UPDATE status=edited ─────┤
  │                                   │                          ├─ COMMIT ─────────────────→┤
  │                                   │                          ├─ sendEditEmails() ────────┤
  │← JSON { status, uuid, warnings[] } ┤                         │                           │
```

## Write back

A question with *Fill from* in mode **Write back** (#80, 1.27.0) has no answer of its own: its answer is the one of
the question it fills from, in the entry above (one copy). In the same lock and transaction as the save above:

1. `SubmissionValidator::normaliseAnswers()` checks the answer as that question (its choices, format rules); the
   rules of this form see the new answer there. `splitWriteBack()` takes it out of the entry's own answers.
2. `FormModel::writeBack()` finds the entry above whose form holds the question (`Answers::entryAbove()`), drops an
   answer a rule hides there (with the new answers), checks that question's option limits for that entry, and
   writes through `ValueWriter::change()` with source `write_back` and the family's entry in `via_submission_id`.
3. `applyRulesAt()` applies the rules of that entry and the entries below it (an answer they now hide is removed,
   source `rule`).

The earlier form's edit emails are not sent; this form's emails are. Any refusal fails the whole save.

## Delete Sub-form Entry

```
Browser (summary page)           FormController              FormModel                    Database
  │                                   │                          │                           │
  ├─ POST form.delete ────────────────┤                          │                           │
  │  (submission_uuid)                ├─ deleteSubmission() ─────┤                           │
  │                                   │                          ├─ verify tournament=open ──┤
  │                                   │                          ├─ verify sub_form entry ───┤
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
