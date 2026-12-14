# Security policy

## Supported versions

| Version | Supported |
| --- | --- |
| 1.x | Yes |
| 0.x | No, upgrade to 1.x |

## Reporting a vulnerability

Please do not open a public issue. Report it privately through [GitHub security advisories](https://github.com/vherbaut/laravel-deja/security/advisories/new), with a description of the issue, the affected versions and, if you can, a way to reproduce it.

Once the issue is confirmed, a fix is released as soon as possible and credited to you in the CHANGELOG, unless you prefer to stay anonymous.

## Using laravel-deja safely

* Keys in the `global` scope, used by `Idempotent::webhook()`, are shared by every client. Anyone who knows such a key can read its stored response. Use them only with keys nobody can guess, and verify webhook signatures before the idempotency middleware.
* Stored responses, and cookies when `replay_cookies` is on, are kept unencrypted in your database or Redis. Do not protect routes that return secrets, or keep their `ttl` short.
* Leases and expiry use the application clock. Keep your servers synchronised.
