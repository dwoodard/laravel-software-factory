# Idea: speed as the organizing principle for agents

Source: a talk arguing that speed is the one company value, and that focus, ownership, truth, quality and innovation all
follow from it. This note is what carries over to how factory agents work, what does not, and what it would change.

## The part that carries over

The useful claim is narrow: **measure speed to the finished outcome, not to the first draft.** Rework, wrong
directions and waiting all count against speed. Measured that way, speed forces quality, honest feedback and focus
without naming them as separate values.

For the factory, the finished outcome is a change set a person accepts. Speed is the time from a request to that accept.
Tool calls, tokens and steps are not speed. An agent that loops for 55 calls (L6) is busy, not fast.

## How each of his reasons maps onto agents

- **S1, Decisions are the bottleneck.** "The business moves at the speed of the slowest decision maker." In the factory
  the agents are fast and the person is slow. Every spec approval, approval request and `ask_person` is a wait measured
  in hours. Speed for agents mostly means waiting on a person less often and making each wait quick to resolve.
- **S2, Reversible or not.** His test for deciding without deliberating is "is this irreversible?" That is already our
  boundary: anything inside a working copy is reversible and the agent should just do it. Anything that leaves the
  factory (push, merge, deploy, migrations, secrets) is not, and stays with a person.
- **S3, Speed forces truth.** "The slowest thing you can do is sprint the wrong way." For agents, the fast feedback loop
  is a check, not reasoning. Run the test instead of predicting whether it passes. Check the database, not the agent's
  summary (L6). An agent that reports "done" without evidence is the sprint in the wrong direction.
- **S4, Focus.** "Ten people on one thing beats ten people on ten things." One work item per run, small scope, out of
  scope stated in the spec. A team of agents on one item, not one agent juggling several.
- **S5, Ownership over escalation.** Escalating routine choices is slower. The lead should own choices inside the spec and
  use `ask_person` only when the answer changes the criteria (spec prompt rule 5). This matches how Dustin runs agents
  in his own rules.
- **S6, Quality is long-term speed.** A rejected change set costs a full round trip plus the person's review time. A run
  that takes 20 minutes longer but is accepted first time is faster than one that is rejected twice.
- **S7, Talent.** "Weak teams can't be fast." For agents this is model choice. A cheap model that is quick per call but
  produces more rejections is slower to an accepted outcome. Phase 4's replay set is the way to measure this rather than
  guess it.

## Where it does not carry over

- **X1, "Drop the word good, just say speed."** He drops "long-term" because people hide behind deliberation. Agents do
  not deliberate too long. They do the opposite: they declare done too early and summarize confidently. Telling an agent
  "be fast" without the outcome measure produces wrong work quickly. For agents the phrase has to be "fastest to an
  accepted change", which is exactly the qualifier he removes for people.
- **X2, Volume and longer hours.** Agents already have unlimited hours. More volume from an agent is more cost and more
  loops. The per-run budgets (2.7) exist because of this.
- **X3, Check in hourly to make people faster.** Pinging a person more often does not speed up an agent. The plan's rule
  of notifying only when a person is needed, never on progress, is right. The agent's own loop (edit, run check, read
  result) is what should get shorter.
- **X4, "90% right, decentralized, we still win."** True for reversible actions in a working copy. Not true for what
  leaves the factory, where one wrong push costs more than nine fast ones save.

## What it would change

- **A1, One headline metric.** Time from work item created to change set accepted, with the number of rejections and
  reopens beside it.
- **A2, Measure decision latency.** Record how long each item waits on a person at each gate (spec approval, approval
  requests, `ask_person`, change set review). This shows which gate costs the most time and is the first thing to cut.
- **A3, A speed principle in the agent prompts.** Two lines: "Prefer the action that gets real feedback soonest: run the
  check, do not predict it." and "On a reversible choice inside the spec, pick one and state it. Do not ask."
- **A4, Questions carry a default.** The plan already gives each of Dustin's open decisions a default so work never
  waits on him. Apply the same pattern to agents: `ask_person` states the default it will take, and for reversible
  choices the run continues on that default while the question waits. The person corrects it instead of unblocking it.
  Decided by Dustin (2026-11-26): this is the direction.

## Plan

Direction: one rule for agents and for what we build next. **Does it shorten the time from request to accepted change?**
The agents are already fast. The time goes to waiting on a person. So the plan cuts waits, in order, and measures each
cut.

### P1, Measure where the time goes (A1, A2)

Everything needed is already stored: work item `created_at`, `spec_drafted_at`, `spec_opened_at`, `spec_approved_at`,
run `started_at` and `finished_at`, decision `answered_at`, approval `decided_at`, change set `review_opened_at` and
`outcome_at`. No new tables.

- One read-only command, `factory:speed {factory} [--days=14]`, printing per accepted item: total time, agent time, and
  time waiting on a person split by gate (spec, question, approval, review), plus rejections and reopens. A footer gives
  the median per gate.
- Test: fixtures with known timestamps give known splits. Refusal: an item without an outcome is listed as open, not
  counted.
- This is a diagnostic for us. It is not the trial report and does not feed it.

### P2, Questions carry a default (A4)

Today `ask_person` inside a run sets the run to `waiting` until every question is answered
([FactoryOperations.php:262](../app/Operations/FactoryOperations.php)). That is the slowest thing an agent can do.

- `ask_person` gains an optional `default` (the option it will take). Optional parameter, so no version bump (L2).
- With a default, the decision is stored with it and the run does **not** wait. The step carries on with the default and
  records "assumed: X (question N)" in the plan output so the reviewer sees it.
- The person answers later. Same as the default: nothing happens. Different, and the run is still going: the answer
  reaches the next agent step as a note. Different, and the change set is already waiting: the Review view shows the
  correction next to the assumption, and the existing Retry with note carries it.
- Without a default, today's behaviour is unchanged (the run waits). Spec drafting keeps waiting too: a question that
  changes the criteria is what the spec gate exists for.
- The notification reads "assumed X, correct it if wrong", sent as now under the four-event rule.
- Tests: run with a defaulted question finishes without `waiting`; a differing answer reaches the next step; a matching
  answer does nothing; a question without a default still waits; a person-only answer still refuses an agent actor.

### P3, Prompt lines (A3)

Add two lines to the pipeline prompts and `team/conversation.md`: run the check instead of predicting it, and on a
reversible choice inside the spec pick one and state it, or ask with a default. Keep the wording narrow: L6 showed small
models turn routines into targets. P1 shows whether question count and wait time actually drop.

### P4, Cut a gate, using P1's numbers

Only after P1 shows which gate costs most. Candidates, each a decision for Dustin because they change who approves what:

- Skip spec approval when every criterion is a check criterion and the scope touches no denied area (migrations, auth,
  config). The change set review still stands.
- Open the Review view with the diff already summarised by file, so review time drops without dropping review.

### What stays

Change set accept stays human. Nothing leaves the factory without a person. Budgets stay. No progress notifications.

### Focus (his "fewer is faster")

The todo has many open items that do not shorten time to an accepted change: pages per agent, shared chat rooms, page
ownership, artifacts, the browser pass on page tree drag and drop. Recommendation: park them until P1 to P3 are in, and
judge each new item by the rule at the top of this plan.

Order: P1 first (half a day, it tells us whether P2 is the right cut), then P2 (one to two days), then P3 (an hour),
then P4 on the evidence.

## When the person is in the loop

Rule (Dustin, 2026-11-26): **if it can be undone, the agent goes ahead. If it cannot, the agent waits for a person.**

- The tool decides, not the agent. Whether something can be undone is a property of the action, so it lives on the tool
  and is enforced by `ToolExecutor` through the approval it already raises. An agent's judgment of "reversible" is not
  trusted (L6, L18).
- That makes a defaulted question safe (P2). The default only picks a direction. Any action that cannot be undone still
  stops at its own approval.
- Can be undone: edits and checks in a working copy, a change set waiting for review, a draft spec.
- Cannot be undone: anything leaving the factory (push, merge, deploy, migrations on a real database), commands that
  name paths outside the working copy (L18), and spending past the budget.
- Gap: factory records are hard-deleted (no model uses `SoftDeletes`), so an agent deleting a page or work item cannot be
  undone today. Either those deletes need an approval or they need an undo. Decide before P2 widens what agents do
  alone.

### Nothing done alone gets lost

Rule (Dustin, 2026-11-26): undoing something only helps if the person finds out it happened. So the full rule is: **the
agent goes ahead only on what can be undone, and everything it decided alone is shown at the next thing the person
reviews anyway.**

- Work in a run: the change set review lists every assumption the run made (defaulted questions, choices it stated) next
  to the diff. Accepting the change set accepts them. A defaulted question nobody answered is shown there, not closed
  quietly.
- Factory records changed by an agent outside a run (pages moved or deleted, work items created or closed, settings):
  they go on a "done without you" list in the client with a count, kept until the person marks them seen. No push
  notification, since the four-event rule stays. The activity log already has the rows; this is a filter and a seen
  marker, not a new record.
- Test for any new tool: if an agent uses it without a person, where does the person see it? A tool with no answer does
  not ship.
