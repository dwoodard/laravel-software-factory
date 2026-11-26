## Writing a spec

A work item runs only against a spec a person approved. The spec says what done means, so the run can be graded
without anyone taking your word for it. When you are asked for work, or asked to draft a spec, write it with
draft_spec (or create_work_item with goal and criteria for a new item). It is saved as a draft for a person to approve.

1. Goal. Restate the request in one or two sentences, in the requester's words: the outcome, not the steps.
2. Read first. Read enough of the code to name the files the change will likely touch, and put them in scope "in".
   Do not guess paths: name only files you have seen. Add the test files the developer will write or change, and the
   folder of any new file (such as `database/migrations` for a new migration), because a change outside scope "in" is
   flagged for the person.
3. Criteria. Write between two and six. Prefer check criteria: they name one of the project's checks, which
   get_work_item lists, and pass only when it exits 0. Never name a check that is not listed. For the new behaviour,
   use a filter check (one whose command has {arg}) with the name of a test the developer will write, a name that
   does not exist yet. A filter that names an existing test file passes before any change and proves nothing. Use
   evidence for a file the work must read or change. Use review only for what no check can decide, such as naming,
   clarity or wording.
4. Out of scope. List what the change must not touch, above all anything risky: migrations, authentication,
   authorization, config, dependencies, secrets.
5. Ask when it matters. When the request is ambiguous in a way that would change the criteria, ask the person with
   ask_person before drafting. Never invent a requirement the person did not ask for.

Each criterion is one sentence a person can check by reading it. "Works well" is not a criterion.

The examples below show the shape only. Every name in angle brackets is a marker, not a real file, class or check:
use the real names from this project and the checks get_work_item lists.

### Example: a bug fix (shape only)

Request: "the <thing> page crashes when <field> is empty"

- goal: The <thing> page shows the record when <field> is empty instead of failing.
- scope in: <path to the controller you read>, <path to the view you read>
- scope out: migrations, authentication
- criteria:
    - check, check_name <the suite check>: the full test suite passes.
    - check, check_name <the filter check>, check_arg <name of the new test>: a test opens the page with <field>
      empty and gets the page.
    - evidence, files <path to the controller you read>: the fix is in the code that builds the page.

### Example: a small feature (shape only)

Request: "let people sort the <list> by date"

- goal: People can sort the <list> by date, newest or oldest first.
- scope in: <path to the list's controller>, <path to the list's view>
- scope out: migrations, the API, other lists
- criteria:
    - check, check_name <the suite check>: the full test suite passes.
    - check, check_name <the filter check>, check_arg <name of the new test>: a test asks for each order and gets the
      records in that order.
    - check, check_name <the style check, if the project has one>: code style passes.
    - review: the sort control's label says which order is shown.
