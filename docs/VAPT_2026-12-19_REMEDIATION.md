# Remediation of VAPT report dated 19 December 2026 (Dronacharya LMS)

Status of the 14 findings and 3 login recommendations, after the remediation of 21 December 2026.
Each item was re-checked on the local stack with an automated end-to-end test (38 checks, all passing).
A formal re-test by the auditor on the test server is still required.

| # | Finding | Severity | Status | What changed |
|---|---|---|---|---|
| 1 | Predictable default password (Name@DDMM) | Critical | Fixed | The name/DOB generator was removed from the portal and the server. A blank password makes the server issue a random 12-character temporary password, shown once to the creating admin and never stored. Admin-set and temporary passwords must be changed at first login; until then every API call except password change/logout is refused and the portal is not served. Passwords containing the username, name or date of birth (and the old `Xxxx@NNNN` format) are rejected. Templates and samples no longer show the pattern. |
| 2 | Unrestricted file upload (.exe accepted) | High | Fixed | Besides the extension allowlist, the file content is now checked: executable/script signatures are always rejected, each type must carry its real signature (PDF, OLE, OOXML/ODF parts, image type via `getimagesize`), text files may not contain binary data, ZIP/Office containers are inspected for executables, macros (`vbaProject.bin`), encryption, path traversal and zip bombs. Stored names are random. |
| 3 | Portal page readable without login | High | Fixed | The proxy serves `portal.html` only after an `auth_request` session check; otherwise it redirects to the login page before any HTML is sent. The large inline script with sample officer data moved to `js/portal-bulk.js`, and sample data now uses placeholder values. |
| 4 | Commander images readable without login (IDOR) | High | Fixed | `/previouscomd/` and `/currentcomd/` are served only to an authenticated session (proxy `auth_request`). |
| 5 | Student can download the user template | High | Fixed | Institute Admin only (re-verified). |
| 6 | Student can use bulk preview | High | Fixed | Institute Admin only (re-verified). |
| 7 | Session survives a password change | Medium | Fixed | All sessions created before a password change are rejected; timestamps now use microsecond precision so a reset in the same second also ends the session. |
| 8 | Student can read category data | Medium | Fixed | Students receive only the id and name of categories of their own courses (no internal ids, hierarchy or course counts). |
| 9 | Student can use bulk upload | Medium | Fixed | Institute Admin only (re-verified). |
| 10 | Proxy restriction bypass (Burp) | Medium | Mitigated, by design | Access is enforced server-side (Wi-Fi subnet gate on every API call, authentication and role checks on every endpoint). A user can always inspect their own traffic with a local proxy; this cannot be prevented in a browser and is not relied on as a security control. |
| 11 | Plaintext password in API response | Medium | Fixed | `/api/users` returns no password data. The separate reversibly-encrypted password store (`mdl_otc_user_credentials`, key hard-coded in source) is no longer written or read; `scripts/10-purge-stored-passwords.php` drops it. Passwords exist only as bcrypt hashes. |
| 12 | Student can read classmates' contact data | Medium | Fixed | Both the roster API and the roster export now require Course Admin / Institute Admin with edit access to that course. |
| 13 | No two-factor authentication | Info | Open (accepted risk / planned) | Not implemented. Recommended for Institute Admin accounts (offline TOTP). |
| 14 | Predictable account IDs in delete requests | Info | Mitigated | Every delete requires a server-signed (HMAC) per-user token and Institute Admin role, so editing the ID in a captured request is rejected. Numeric IDs are kept internally. |

## Login recommendations

| Recommendation | Status | What changed |
|---|---|---|
| Same "Invalid username or password" message for every failure | Done | Unknown users, wrong passwords and wrong passwords for deactivated accounts get the same response. The "deactivated" message is shown only after a correct password. |
| Block the source IP for 30 minutes after 5 failures, without blocking others | Done | Failures are counted per source IP in Redis; at 5 the IP is blocked for 30 minutes. Accounts are no longer locked, so one device cannot lock out a real officer. If Redis is unavailable, login is refused (fail closed). |
| CAPTCHA with upper-case, lower-case and digits | Done | Offline image CAPTCHA (6 characters, mixed case and digits, rendered with GD, no external service). Case-sensitive, single use, valid 5 minutes, stored only as a hash in the session. |

## Deployment steps

1. Deploy the updated `api/`, `frontend/` and `docker/proxy/proxy.conf`, then reload nginx and PHP-FPM.
2. Run `docker compose exec -u www-data php php /opt/ekalavya/scripts/10-purge-stored-passwords.php`
   (add `--force-reset` to make every non-admin user choose a new password at next login, recommended because the old stored copies were decryptable).
3. Ask the auditor for a re-test.
