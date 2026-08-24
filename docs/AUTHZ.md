# Authorization model — crew vs shore

The API has exactly two kinds of account, distinguished by the `users.role`
column (varchar, `NOT NULL`, default `'user'`).

| role value      | meaning | vessel access |
| --------------- | ------- | ------------- |
| `admin`         | **SHORE** / reviewer (the portal login) | unrestricted — every vessel |
| anything else (`'user'`, …) | **CREW** (the mobile app) | scoped to the account's own `users.vessel_name` |

The single source of truth for this distinction is `User::isShore()`
(`$this->role === 'admin'`), used through `App\Support\VesselScope`.

## Rules

- **Crew** always operate on **their own** `users.vessel_name`. Any
  client-supplied `vessel_name` is ignored and overridden with the account's own
  — the mobile client happens to send its own vessel (which matches), but the
  value is never trusted. A crew account whose `vessel_name` is null/empty gets
  a `403` (uniform envelope). Cross-vessel access to a specific row (exam or
  image id belonging to another vessel) returns **`404`**, not `403`, so the
  existence of the row is not leaked.
- **Shore** (`role = 'admin'`) may pass an explicit `vessel_name` and see all
  vessels; omit it and no vessel filter is applied. Shore-only actions (exam
  review, drill-question writes) refuse a crew token with `403`.

## Where it is enforced

- `App\Support\VesselScope` — `isShore()`, `crewVessel()` (403 when unassigned),
  `bindRequiredVessel()`.
- `App\Http\Requests\Concerns\BindsVesselToUser` — pins `vessel_name` to the
  account before validation on the VIQ requests.
- `App\Http\Requests\Concerns\RequiresShore` — shore-only FormRequest gate
  (exam review, drill-question store/update), 403 in the uniform envelope.
- Controllers (`TbExamController`, `InspectionImageController`) scope list
  queries and return `404` on cross-vessel row access for crew.

## Promoting an account to shore

There is no API endpoint that grants shore access. The database owner runs, on
`db_swan`, exactly:

```sql
UPDATE users SET role = 'admin' WHERE username = '<portal_login_username>';
```

Every other account stays crew. To demote, set `role = 'user'`.

## Exam list filtering (portal)

`GET /api/exams` filters server-side (all params optional, combined with AND):

| param | effect |
| ----- | ------ |
| `search` | case-insensitive (ILIKE on Postgres) match on `exam_id` OR `vessel_name` OR `person_in_charge`; `%`/`_` in the term are escaped and matched literally |
| `vessel_name` | exact match; **ignored for crew** (forced to their own vessel) |
| `review_status` | one of `pending`, `approved`, `rejected` |
| `date_from` / `date_to` | inclusive bounds on `submitted_date` (date-only comparison); `date_to` must be `>= date_from` |

Response keeps the `{success, data, meta}` shape, ordered by `id`.

`GET /api/exams/vessels` returns the distinct `vessel_name` list the caller may
see (crew → just theirs; shore → all vessels that have exams) so the portal's
vessel dropdown reflects the full set rather than one page of results.
