# Why this fork

`rpmalouin/invoiceninja` is a fork of [`invoiceninja/invoiceninja`](https://github.com/invoiceninja/invoiceninja)
that tracks **`v5-stable`** and carries security backports that the upstream stable branch does not
have yet. Nothing here is a feature fork: every commit is either a port of an upstream fix or a
small hardening patch for the self-hosted mode (`NINJA_ENVIRONMENT=selfhost`).

Upstream repository: <https://github.com/invoiceninja/invoiceninja> (`upstream`, branch `v5-stable`).

## Backports on `v5-stable` (2026-12-17)

| Commit | Subject | Reference |
|---|---|---|
| `595756c477` | Build password reset links from the configured app URL | CVE-2026-150223 (port of upstream `6717a4cb3b`, currently only on `v5-develop`) |
| `c290bc42e5` | Sanitize portal HTML output (terms, portal custom CSS/JS) | CVE-2026-71233, CVE-2026-150422 (upstream 5.14.1 renders raw) |
| `4ec14598a4` | Scope contact lookup; harden `/update`; restore auth throttles on self-host | IDOR in `ClientContactRepository`, `UPDATE_SECRET` default, self-host rate limiters were `Limit::none()` |
| `99a63c4752` | Harden PDF/CSS URL filtering against SSRF | `Purify` CSS `url()`/scheme handling, `SafeExternalUrl` self-host short-circuit |
| `2d31ab7c8d` | nesbot/carbon 3.15.1 -> 3.15.2 | GHSA-2v85-79j8-g549, GHSA-5m4p-gmwq-gpww |
| `2a13bc1d38` | Resolve the 2026-12-17 advisory batch for runtime packages | laravel 12.77, symfony 7.4.27, guzzle 7.19.1, predis ^3.6.1 (3.8.1), xmlseclibs ^3.1.6; `composer.json` policy unblocks the 7 xmlseclibs IDs (4.x needs phpseclib 3, socialite needs phpseclib 4) but keeps them in `composer audit` |

Dependency policy note: `composer.json` `config.policy.advisories.ignore-id` holds `on-block` /
`on-audit` flags for the seven `robrichards/xmlseclibs` advisories. `on-block` true unblocks
`composer update`; `on-audit` false keeps `composer audit` reporting them (exit code non-zero by
design until a fixed release becomes installable).

Notes for the portal fixes: `portal_custom_js` is no longer rendered on self-hosted installs (hosted
already did not render it); the setting is kept in storage. Two upstream unit tests that asserted
the old self-host pass-through were updated to assert sanitisation.

Checks run when the backports were written: `php -l` clean on every changed PHP file, and PHPUnit
(`tests/Unit` — Purify*, XssSanitizationTest, PortalStyleAttributePassTest, SafeExternalUrlTest,
Json* non-DB) 227 tests / 921 assertions passing on PHP 8.4.28.

## Syncing with upstream

```bash
git fetch upstream v5-stable v5-develop
git checkout v5-stable
git merge upstream/v5-stable        # merge, never rebase: the backport commits are published
git push origin v5-stable
```

When upstream ships the same fixes on `v5-stable`, drop the local commit in favour of upstream's
(the reset-link commit is already upstream's own hunk, so it disappears cleanly in the merge).

## Running the checks

This host has no PHP runtime; lint and tests run in throwaway containers:

```bash
docker run --rm --network none -v "$PWD:/app" -w /app php:8.4-cli php -l <file.php>
docker run --rm -v "$PWD:/app" -v <empty-dir>:/admin-api -w /app composer:2 \
  composer install --no-scripts --ignore-platform-reqs --prefer-dist   # composer.json has a vestigial ../admin-api path repo
docker run --rm -v "$PWD:/app" -w /app php:8.4-cli php vendor/bin/phpunit tests/Unit/<Test>.php
```
