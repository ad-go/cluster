# Security

- Use HTTPS only: requests between nodes are signed, not encrypted.
- `clusterKey` gives full control. If it leaks, change it on all nodes.
- While `controlByKey = true` the empty form of the control page is public. Set it to
  `false` once the administrator exists.
- After too many wrong keys from one address, the control page answers 429 for a minute.
- Do not leave `adminPassword` in `.env` after the account is created.
- `writable/` must not be reachable from the web: copies and saved logs are not encrypted.

## The application's CSRF filter

Requests between nodes and requests with an API token have no form a CSRF token could
come from. The gateway removes the `csrf` filter for the `cluster/*` routes (except the
control page), so you can enable it globally in the application.

How each route is protected is listed under [Routes](../references/routes.md).
