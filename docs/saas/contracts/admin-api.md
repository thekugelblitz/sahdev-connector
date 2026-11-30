# Sahdev Cloud Admin API v1 (vendor billing)

Called only by the vendor's WHMCS, through the `sahdevlicense` provisioning module in
`integrations/whmcs-sahdevlicense/`. Connectors never call it.

- **Base URL:** `https://<cloud>/api/admin/v1/`
- **Auth:** `Authorization: Bearer <SAHDEV_ADMIN_API_KEY>`. The key must be at least 32
  characters. Without a key the API answers 503 `admin_api_disabled`; a wrong key gets 401
  `unauthorized`.
- **Rate limit:** 120 requests per minute.
- **Errors:** `{status:"error", code, message}`. A validation error is a 422 with Laravel's
  `{message, errors}`.
- **References:**
  - `client_ref` is one WHMCS client, which maps to one tenant. The module sends
    `whmcs-client-<userid>`.
  - `service_ref` is one WHMCS service, which maps to one license. The module sends
    `whmcs-service-<serviceid>`.
  - Both must match `[A-Za-z0-9:._-]{1,64}`.

| Call | Request | 2xx response | Errors |
|---|---|---|---|
| `GET ping` | — | `{status, plans:[…]}` | 401, 503 |
| `POST accounts` | `{client_ref, service_ref, company, owner_name, owner_email, plan, max_domains 1–100, domains?[], credits?}` | **201** `{status, tenant_id, new_tenant, key_id, secret, portal_url}`: see note 1 | 409 `already_provisioned` (+`key_id`), 422 `email_in_use` or validation |
| `GET licenses/{service_ref}` | — | `{status, license{key_id,status,plan,max_domains,domains,expires_at}, installations[{domain,status,connector_version,last_heartbeat_at}], credits{balance,used_30d,requests_30d}, portal_url}`; never the secret | 404 `license_not_found` |
| `PUT licenses/{service_ref}` | `{plan, max_domains}` | `{status, key_id, plan, max_domains}` | 404, 422 `too_many_domains` (more domains in use than the new limit) |
| `POST licenses/{service_ref}/suspend` \| `unsuspend` \| `terminate` | — | `{status, key_id, license_status}`: see note 2 | 404, 409 `license_revoked` |
| `POST credits/grant` | `{client_ref, credits, reference}` | `{status, granted, balance}`: see note 3 | 404 `tenant_not_found` (the client has no license yet) |

Notes:
1. **`POST accounts`:**
   - The first purchase by a client creates the tenant and its owner login. The owner is emailed a
     link to set a password.
   - Every purchase issues a license. The `secret` is returned only in this response.
   - `credits` are granted as starting credits.
2. **Status changes:** `terminate` means revoked, which is final. Revoked and suspended licenses
   get 403 `license_inactive` on the connector API.
3. **`credits/grant`:** a credit pack is booked once per `reference`. The module sends
   `whmcs-invoice-<id>-item-<itemid>`. A repeat call returns `granted:false` and changes nothing.
