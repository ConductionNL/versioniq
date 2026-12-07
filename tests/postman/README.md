# tests/postman: the collections CI runs

The Code Quality caller runs every `*.postman_collection.json` in this folder
(`enable-newman: true`, `newman-collection-path: tests/postman`).
`newman-seed-command` runs `tests/e2e/fixtures/forge/bootstrap-ci.sh` first,
the same bootstrap as Playwright: it starts the local fixture forge and points
versioniq's App Store and forge bases at it, so no request leaves the runner.
Nothing here depends on demo data.

Versioniq's routes are attributes on the controllers (`#[ApiRoute]` under
`/ocs/v2.php/apps/versioniq/...`, `#[FrontpageRoute]` under
`/index.php/apps/versioniq/...`). Both collections together call all 211 of them
(measured 7 Dec 2026). `00 setup` creates the non-admin user `newman-reach-user`
and an app password per user; `99 teardown` revokes them.

## versioniq-api-read.postman_collection.json

Every GET route:

- the admin call: status and the OCS envelope (`ocs.meta.statuscode`, the shape
  of `ocs.data`). Routes with an id or app id are called with a made-up one
  (`999999999`, `newman-missing-app`), so they assert the error path.
- an anonymous call that must be refused (401/403) and return no data. Only
  `/api/openapi.json` (and `/api/v1/openapi.json`) answers anonymously.
- a non-admin call: versioniq is admin-only, so nearly every route answers 403.

## versioniq-api-write-guards.postman_collection.json

Every POST, PUT, PATCH and DELETE route. It never calls a write that could succeed:

- an anonymous call with an empty JSON body that must be refused (401/403);
- a non-admin call with an empty body that must be refused (403);
- where the route takes an id or app id: the admin call with a made-up one,
  asserting the error path. Each admin call was made twice on the same instance
  and answered the same.

A write without an id is not called as admin: with an empty body it could
install, roll back or reconfigure an app for real.

## What is left

Success paths against the fixture forge (`fixtureapp` resolves to versions
1.0.0 and newer): list versions, pin, a dry-run install, with body assertions.

## Seeded success paths: `versioniq-api-flows`

`versioniq-api-flows.postman_collection.json` (62 requests, 118 assertions) creates its own objects, reads each back
after every write, changes it and removes it again, and leaves the instance as it found it:

- **10 webhook target**: https-only, at least one event kind, the secret is write-only (`hasSecret`, never echoed),
  disable + change events, a test delivery records `last.status: failed` for an unreachable host, delete, 404 after.
- **20 snapshot**: unknown reason 400, a manual snapshot lists every installed app, delete, 404 after.
- **30 per-app settings on Versioniq itself**: pin the installed version (another version 400, an app that is not
  installed 400), skip a version, a patch-level policy held for manual review, the beta channel, follow; each read back
  through `pins`, `skips`, `policies`, `channels` and `release-alerts`, then cleared.

Every refusal is asserted on the real object: non-admin 403 with no data, anonymous 401.

Every Versioniq write is `#[PasswordConfirmationRequired]`. Nextcloud accepts that only from a login with the account
password, never from an app password, so the writes authenticate with `admin_password` / `user_password` and pay the
login password hash per call (450-750 ms here); `tests/performance/budget.json` carries a dated exception per write
route that says so. Reads use the app password.

Found while writing it (7 Dec 2026, NC 34.0.6 + PostgreSQL 16): `PUT /api/app/{appId}/pin` pinned an app that is not
installed, at version "0" (Nextcloud's `getAppVersion()` answers `'0'`, not `''`, for an unknown app). It now answers
400 "App is not installed.".
