# Activity Log

The Activity Log records MCP activity so an administrator can see which product tool ran, who ran it, and how it ended.

## What is recorded

Each row contains:

- UTC timestamp.
- WordPress user ID.
- Application Password name or OAuth client label.
- Product slug and fully qualified tool name.
- Outcome.
- Error identifier, when one exists.
- Duration in milliseconds.
- Argument names only.

Argument values, customer text, API keys, licence keys, and other tool payload values are not stored in the log. Argument names are bounded and truncated before insertion.

## Outcomes

The log recognizes these tool outcomes:

- `ok` — the tool completed successfully.
- `error` — the tool returned an execution error.
- `denied` — permission or policy prevented the call.
- `confirmation_required` — a destructive action needs its second confirmation call.
- `confirmed` — a previously previewed action was executed.

OAuth security events such as an approved connection, refused connection, reused code, reused refresh token, or disconnection are also recorded with an OAuth label.

## Filters and pagination

The dashboard can filter by product, outcome, and user. The log REST endpoint also supports page and page-size parameters; page size is limited to 100 rows.

## Retention

The Kit schedules daily pruning. Rows older than 90 days are removed, and the table is capped at 100,000 rows by removing the oldest surplus records.

If scheduled tasks are unavailable, the admin dashboard performs a throttled opportunistic prune, at most once every six hours.

## Privacy boundary

The log is an operational audit trail, not a complete copy of tool requests. Product modules report safe telemetry through the `shaped_kit/mcp_tool_called` action, and a logging failure is contained so it does not crash or change the tool response.
