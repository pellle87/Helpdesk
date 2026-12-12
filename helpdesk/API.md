# Helpdesk REST API

Tokens are created under **Administration → API**. Each token has its own permissions (scopes),
optional allowed IP addresses (IP or CIDR) and an optional last valid day. Behind a reverse proxy, add the
proxy under Administration → System → Reverse proxy so that the client's real address is checked.

## Calling the API

```
GET https://helpdesk.example.com/rest.php?path=<path>
Authorization: Bearer <token>
```

`rest.php/<path>` also works where the web server passes PATH_INFO. A `v1/` prefix is accepted
(`path=v1/tickets`). Requests with a body send JSON (`Content-Type: application/json`).

Responses are JSON:

```json
{ "ok": true, "data": ... }
{ "ok": false, "error": "..." }
```

Lists also return `page`, `per_page` (default 50, max 200) and `total`.

| Status | Meaning |
| --- | --- |
| 401 | Missing, wrong or expired token, or a call from an address the token does not allow |
| 403 | The token lacks the scope named in `error` |
| 404 | Not found |
| 422 | Invalid value; `error` says which field |
| 429 | Too many calls: 1200 requests and 120 changes per token per 10 minutes, or 20 failed logins per address |

## Scopes

| Scope | Gives |
| --- | --- |
| `alerts` | `integration.php`: alerts that create and update tickets (VM Monitor) |
| `tickets.read` | Tickets, comments, attachments, categories |
| `tickets.internal` | Internal notes too (with `tickets.read` / `tickets.write`) |
| `tickets.write` | Create tickets, comment, change status, priority, assignee and categories |
| `inbox.read` | Inbox count and tickets |
| `stats.read` | Ticket statistics |
| `users.read` | Users and agents |
| `kb.read` | Instructions that everyone may read |
| `calendar.read` | Shared calendar events |
| `time.read` | Time entries (when the Time module is on) |

## Endpoints

| Method | Path | Scope | Notes |
| --- | --- | --- | --- |
| GET | `me` | – | Token name, scopes, expiry, app version |
| GET | `tickets` | tickets.read | Filters: `status` (all, active, done, new, open, pending, resolved, closed), `priority`, `type` (incident, order), `assigned_to` (id or `none`), `requester_id`, `category_id`, `in_inbox` (0/1), `external_ref`, `q`, `created_since`, `created_until`, `updated_since`, `sort` (id, created, updated), `dir` (asc, desc), `page`, `per_page` |
| GET | `tickets/{id}` | tickets.read | Ticket with `description`, `comments`, `attachments`, `participants`, `checklist` (and `time_minutes` with time.read) |
| GET | `tickets/{id}/comments` | tickets.read | |
| GET | `tickets/{id}/attachments/{attachmentId}` | tickets.read | Downloads the file |
| GET | `tickets/{id}/time` | time.read | Time entries for the ticket |
| POST | `tickets` | tickets.write | `subject` (required), `body`, `requester_email`, `requester_name`, `priority`, `type`, `category_ids`, `external_ref`, `skip_inbox` |
| PATCH | `tickets/{id}` | tickets.write | `status`, `priority`, `assigned_to` (agent id or null), `category_ids`, `subject`, `accept`. Resolving or closing needs `resolution_code` and `resolution_text` |
| POST | `tickets/{id}/comments` | tickets.write | `body` (required), `internal` (needs tickets.internal) |
| GET | `categories` | tickets.read or tickets.write | |
| GET | `inbox/count` | inbox.read | `{"count": 3, "enabled": true}` |
| GET | `inbox` | inbox.read | Tickets waiting in the inbox |
| GET | `stats` | stats.read | Counts by status, priority and type, active, unassigned, urgent, SLA overdue, inbox, created and resolved today and in the last 7 days |
| GET | `users`, `users/{id}` | users.read | Filters: `q`, `role`, `active` (1, 0, all) |
| GET | `operators` | users.read or tickets.write | Agents that tickets can be assigned to |
| GET | `kb`, `kb/{id}` | kb.read | Filters: `q`, `category` |
| GET | `calendar` | calendar.read | `from`, `to` (YYYY-MM-DD, default today and 90 days ahead) |
| GET | `time` | time.read | `from`, `to`, `user_id`, `invoiced` (0/1) |

Dates are `YYYY-MM-DD` or `YYYY-MM-DD HH:MM:SS`, in the helpdesk's time zone.

### Notes

- Anything the token writes is posted by the token's service account.
- A ticket created with `requester_email` goes through the inbox (when it is on), just like a ticket
  created on the web. Send `"skip_inbox": true` to create it directly.
- Changing status or assignee on a ticket in the inbox accepts it first, so the requester gets the
  confirmation. `"accept": true` accepts without other changes.
- Resolution codes: `solved`, `workaround`, `user_solved`, `duplicate`, `wont_fix`, `no_response`, `not_it`, `not_approved`.

## Examples

```sh
# Number of tickets in the inbox
curl -H "Authorization: Bearer $TOKEN" "https://helpdesk.example.com/rest.php?path=inbox/count"

# All active tickets, 200 at a time
curl -H "Authorization: Bearer $TOKEN" "https://helpdesk.example.com/rest.php?path=tickets&status=active&per_page=200&page=1"

# Create a ticket for a user
curl -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{"subject": "Printer broken", "body": "It beeps.", "requester_email": "anna@example.com", "priority": "high"}' \
     "https://helpdesk.example.com/rest.php?path=tickets"

# Assign and resolve
curl -X PATCH -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{"status": "resolved", "resolution_code": "solved", "resolution_text": "Replaced the toner."}' \
     "https://helpdesk.example.com/rest.php?path=tickets/42"
```
