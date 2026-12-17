# Restrict API access by tenant network

`allowedClientNetworks` in `tenants/<slug>/tenant.json` controls access to that
tenant's entire API. It is checked after tenant resolution and before login,
JWT/CSRF handling, rate limiting or database access. Public tenant/session reads,
refresh, logout, writes and OPTIONS requests all use the same check. Normal
admin authentication remains required on protected endpoints.

Deploy `clientAccess.php` together with `config.php`. Deploying the code does
not enable restrictions. Do not add placeholder addresses to a real tenant.
Once the actual public addresses are confirmed, add the property, for example:

```json
"allowedClientNetworks": [
  "203.0.113.25",
  "2001:db8:1234::/48"
]
```

These are DOCUMENTATION addresses, not the municipality's addresses. Individual
IPv4/IPv6 addresses and CIDR ranges are supported. Confirm an IPv6 prefix with
municipal IT; do not infer a broad allowed range from one workstation's address.
Matching normalizes IPv4-mapped IPv6 peers to IPv4.

- Property absent: no network restriction for that tenant (current behavior).
- Nonempty list: allow only matching source addresses.
- Empty list `[]`: block all clients for that tenant.
- Invalid list/rule: fail closed with 503; no partially valid list is accepted.
- A blocked client receives HTTP 403 with code `NETWORK_NOT_ALLOWED`.

The list is not included in the public tenant API response. No headers grant
special access. Client addresses come exclusively from web PHP's `REMOTE_ADDR`.
`X-Forwarded-For`, `Forwarded` and `X-Real-IP` are ignored by this gate, even when
the tenant's separate rate-limit configuration trusts X-Forwarded-For.

## Activation checklist

1. Keep the property absent until the actual network information is available.
2. Determine the public source address used by requests from each required
   location. Check what the API web server actually sees in its access logs or
   request logs. A lookup made from the hosting SSH server shows the hosting
   server's address, not a workstation's address. A generic IP lookup site may
   use IPv4 while this API uses IPv6, or vice versa.
3. Confirm IPv4 and any IPv6 addresses/prefixes with municipal IT. If multiple
   buildings exit through different addresses, include each required address.
   If the fixed IP covers the entire municipality, any device using that same
   public address passes this network gate; it does not identify individual PCs.
4. Determine whether Døli has its own tenant. Its policy is independent if so.
   If Døli uses the same tenant as the library, include Døli's addresses before
   restricting that tenant. Later access from home or Kløfta can be added as
   further entries, or provided through an already allowed municipal VPN exit.
5. Add the actual entries and verify the JSON before saving. Keep SSH/file access
   available to fix the list if browser access is denied. Check candidate
   addresses without sending any HTTP requests:

   ```sh
   php tools/check-client-access.php ullbib ACTUAL_PUBLIC_IP
   ```

   The tool reads only local config and prints ALLOWED/DENIED. Exit codes are
   0=allowed, 2=denied, 1=invalid input/configuration. If the property is absent,
   it explicitly reports that restriction is OFF. It does not discover public IPs.
6. From each location, test desk login/save, the gaming-room display and all
   gaming agents. Confirm access is refused from an outside network. Adding a
   future location uses the same list. Static admin/display HTML, JS and images
   may still load; all API actions/data are protected by this check.

If the provider puts a reverse proxy in front of PHP, first confirm that
`REMOTE_ADDR` is the real client address or is securely rewritten by the host.
Do not allow a shared hosting proxy address: doing so could admit all visitors.
Do not enable trust of arbitrary forwarding headers to work around it. If real
client addressing is unavailable, enforce the policy at a trusted proxy/web
server with the hosting provider's support.

To remove restrictions, remove the property (not just its entries). Any existing
JWT or refresh cookie still fails the network check from a blocked location.
This gate prevents unauthorized API operations but does not stop traffic from
reaching the hosting server; a provider/firewall gate can filter it earlier.

## Validation

```sh
php tests/client-access.php
PHP_BIN=/path/to/php python3 tests/auth-sessions.py
```

Unit checks cover IPv4/IPv6 boundaries, mapped addresses, spoofed forwarding
headers, multiple networks and malformed configuration. Isolated HTTP checks
verify every API endpoint is blocked before processing, OPTIONS cannot bypass
the gate, other tenants remain accessible and settings stay out of public JSON.
