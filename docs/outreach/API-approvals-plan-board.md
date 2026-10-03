# Outreach API — daily approval plan, due-only queue, lead board

Addendum to `API-contract.md` (2026-09-28). Base: `/api/advisor/outreach`, Sanctum SPA auth.
All texts shown to users are Cyrillic Uzbek; codes below are stable machine values.

## Why

The owner approves letters by hand. The queue used to list every draft, so
"select all" also picked letters 2 and 3 of a series that are not due for days.
Now the queue shows only what should be approved **today**, and the server says
**how many** to approve today.

## Due rules (Tashkent day, `cap_timezone`)

A draft letter is in exactly one bucket:

| Bucket | Rule |
|---|---|
| `today` — follow-up | step > 1, previous step `sent`, company stage `sent`, `scheduled_for` < end of today (overdue included) |
| `today` — first letter | step 1 |
| `upcoming` | step > 1 and previous step still pending (`draft`/`approved`/`sending`/`rejected`), or `scheduled_for` ≥ end of today |
| `blocked` | cannot be approved now (see `check` codes) |

`blocked` check codes (first match wins). First the approve endpoint's refusals, in its order:
`contact_inactive`, `sanctions` (hit), `lead_closed`, `low_tier` (tier not A/B), `country_excluded`.
Then what the sender (SendGuard) would hold or cancel, with its reason names:
`sanctions_unchecked` (only leads checked `clear` are mailed; new leads start `unchecked`),
`stage_not_ready` (lead is still `found`/`verified`), `series_stopped` (the lead is already past
`sent`, e.g. replied, or an earlier letter bounced/was cancelled), `series_broken` (a follow-up
without its earlier letter).

`scheduled_for` of letters 2 and 3 is set when letter 1 is actually sent (+4 and +10 days).

**Priority order of `today`** (this is the order "select today's plan" takes):
1. follow-ups, oldest `scheduled_for` first (they are time-sensitive);
2. first letters: tier A before B, then higher `icp_score`, then oldest draft.

## GET /approvals/plan

```json
{
  "day": "2026-09-28",
  "timezone": "Asia/Tashkent",
  "mode": "off",
  "capacity": { "total": 0, "sent_today": 0, "queued_today": 0, "free": 0 },
  "due": { "total": 145, "follow_ups": 5, "first_letters": 140 },
  "upcoming": { "total": 20, "next_due_at": "2026-10-02T12:44:00+05:00" },
  "blocked": { "total": 3, "by_check": { "low_tier": 2, "sanctions": 1 } },
  "suggested": 50,
  "suggested_basis": "default"
}
```

- `capacity.total` = sum of today's warm-up caps of usable mailboxes; `sent_today` = letters
  already taken today; `queued_today` = approved letters that will go today; `free` =
  max(0, Σ per mailbox max(0, cap − sent) − queued_today) — a mailbox that went over its cap
  does not eat into the others' room. Clients show `free` as returned.
- `suggested` = min(`free`, `due.total`) when `capacity.total` > 0 (`suggested_basis: "capacity"`),
  otherwise min(`outreach.send.default_daily_approvals` (default 50), `due.total`)
  (`suggested_basis: "default"`). The UI lets the approver change the number.
- `upcoming.next_due_at` is null when no upcoming letter has a date yet.
- Scoped like the queue: tuman advisors see only their leads.

## GET /approvals — new `view` parameter

`view=today` (default) | `upcoming` | `blocked`, plus the existing `country`, `tier`, `owner`, `page`.
`per_page` max is now **200** (= bulk approve max).

Each item keeps the current message shape and adds:

```json
{ "bucket": "today", "kind": "follow_up", "due_at": "2026-09-28T12:44:00+05:00", "overdue_days": 0, "rank": 7, "check": null }
```

- `kind`: `first_letter` | `follow_up`.
- `due_at`: `scheduled_for` (null for first letters and for follow-ups still waiting for letter 1).
- `overdue_days`: whole days past `due_at` (0 when due today or not dated).
- `rank`: 1-based position in the whole `today` list (across pages); null in other views.
- `check`: blocked code in `view=blocked`, else null.

Order: `today` → priority order above; `upcoming` → `due_at` ascending (undated last), then oldest;
`blocked` → oldest first.

Approving still works per letter (`POST /approvals/bulk-approve`, ≤200, with `body_hash`).
Approving letter 1 no longer implies letters 2–3: they appear in `today` on their day.

## GET /stats — new `by_tier`

`by_tier: [{ "tier": "A" | "B" | "C" | "unknown", ...StatRow }]` next to `by_country` and `by_industry`.

## GET /companies — new `industry` filter

`industry=<Industry>` (same enum as the company form). Also accepted by `/companies/board`.

## GET /companies/board

Query: `country`, `wave`, `industry`, `tier`, `owner`, `source`, `q` (same as `/companies`),
`per_stage` (1–50, default 20).

```json
{
  "columns": [
    { "stage": "found", "count": 120, "next_stages": ["verified", "closed_declined"], "items": [ /* CompanyRow */ ] }
  ]
}
```

- One column per stage in pipeline order: found, verified, sanctions_review, awaiting_approval, sent, replied,
  meeting_booked, meeting_done, visit_or_mou, resident_or_office, closed_declined, closed_no_contact,
  closed_restricted, closed_unsubscribed, blocked_sanctions. Empty stages are included with `count: 0`.
- `items`: the first `per_stage` leads of the column, ordered by `icp_score` desc (the tier
  follows the score: A ≥ 70, B ≥ 50), then most recently moved (`stage_changed_at` desc),
  then newest. `GET /companies` uses the same order.
- `next_stages`: stages a person may move a lead of this column to from the UI (drag and drop
  targets). Moving uses the existing `POST /companies/{id}/stage` `{ "to": "<stage>", "reason"?: "..." }`;
  the server re-validates and answers 422 `transition_not_allowed` (or `transition_precondition`)
  when not allowed, with a readable `message`.
- More cards of one column: existing `GET /companies?stage=<stage>&page=N&per_page=20`
  (same order as the board).
