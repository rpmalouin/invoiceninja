# rpmalouin/invoiceninja — fork notes

## Why this fork

`rpmalouin/invoiceninja` is a fork of [`invoiceninja/invoiceninja`](https://github.com/invoiceninja/invoiceninja)
that tracks **`v5-stable`** and carries security backports and self-hosted hardening fixes that the
upstream stable branch does not have yet. Nothing here is a feature fork: every commit is either a
port of an upstream fix, a small hardening patch for the self-hosted mode
(`NINJA_ENVIRONMENT=selfhost`), or a dependency update for a published advisory.

- Upstream repository: <https://github.com/invoiceninja/invoiceninja> (`upstream`, branch `v5-stable`)
- Fork branch: `v5-stable` (`origin` = `git@github.com:rpmalouin/invoiceninja.git`)
- Baseline at the last check (2026-12-17): ahead of `upstream/v5-stable` by the commits listed
  below, not behind

The same summary sits at the top of [`README.md`](README.md), which is the only upstream file the
fork edits for documentation (expect a conflict there on every upstream sync).

## Commits on `v5-stable`

| Commit | Subject | Reference |
|---|---|---|
| `595756c477` | Build password reset links from the configured app URL | CVE-2026-150223 (port of upstream `6717a4cb3b`, currently only on `v5-develop`) |
| `c290bc42e5` | Sanitize portal HTML output (terms, portal custom CSS/JS) | CVE-2026-71233, CVE-2026-150422 (upstream 5.14.1 renders raw) |
| `4ec14598a4` | Scope contact lookup; harden `/update`; restore auth throttles on self-host | IDOR in `ClientContactRepository`, `UPDATE_SECRET` default, self-host rate limiters were `Limit::none()` |
| `99a63c4752` | Harden PDF/CSS URL filtering against SSRF | `Purify` CSS `url()`/scheme handling, `SafeExternalUrl` self-host short-circuit |
| `6992238250` | Embed the company logo inline (CID) in client emails | self-hosted logo URL `/storage/...` is relative/unreachable from external mail clients; inline MIME part renders everywhere |
| `2d31ab7c8d` | nesbot/carbon 3.15.1 -> 3.15.2 | GHSA-2v85-79j8-g549, GHSA-5m4p-gmwq-gpww |
| `2a13bc1d38` | Resolve the 2026-12-17 advisory batch for runtime packages | laravel 12.77, symfony 7.4.27, guzzle 7.19.1, predis ^3.6.1 (3.8.1), xmlseclibs ^3.1.6; see the dependency notes below |

Documentation-only commits (`FORK.md`, the README notice) do not appear in the table.

### What the fork touches

- Mail reset links: `app/Mail/Admin/ResetPasswordObject.php`,
  `app/Mail/ClientContact/ClientContactResetPasswordObject.php` — links built from
  `config('ninja.app_url')` (or the company portal domain) with relative routes, not the request
  `Host` header.
- Portal HTML: `app/Services/ClientPortal/PortalHtmlSanitizer.php` and the portal Blade views
  (`terms.blade.php`, `components/livewire/terms.blade.php`,
  `components/livewire/required-client-info.blade.php`, `html-viewer.blade.php`,
  `layout/app.blade.php`, `layout/clean.blade.php`, `layout/vendor_app.blade.php`). Terms are
  purified at render (`cleanUntrustedDocument`, independent of `DISABLE_PURIFY_HTML`), and
  `portal_custom_js` is no longer rendered on self-hosted installs (hosted already did not render
  it); the setting is kept in storage. Two upstream tests that asserted the old self-host
  pass-through now assert sanitisation.
- Tenancy and setup: `app/Repositories/ClientContactRepository.php` (contact ids scoped to the
  company), `app/Http/Controllers/SetupController.php` (the `/update` endpoint requires a
  non-empty `UPDATE_SECRET` and compares with `hash_equals`), `.env.example`
  (`UPDATE_SECRET=` empty by default), `app/Providers/RouteServiceProvider.php` (auth-sensitive
  throttles restored on self-host; `api`, `refresh`, `404`, `signup` unchanged).
- URL safety: `app/Services/Pdf/Purify.php` (`isHostSafe()`, `sanitizeCssUrls()`),
  `app/Rules/SafeExternalUrl.php` (no self-host short-circuit).
- Client emails: `app/Services/Email/EmailMailable.php` embeds the company logo as an inline CID MIME
  part (bytes read from the default file disk) and rewrites its `src` to
  `cid:company-logo@invoices.home`, so the header logo renders in external mail clients even though the
  self-hosted `/storage/...` URL is not publicly reachable.
- Tests: `tests/Unit/PortalStyleAttributePassTest.php`, `tests/Unit/Rules/SafeExternalUrlTest.php`.
- Dependencies: `composer.json`, `composer.lock` (below).

### Dependency notes (2026-12-17)

The runtime packages flagged by `composer audit` on 2026-12-17 (72 advisories across 20 packages)
were bumped to fixed versions inside the PHP 8.2 platform the application targets: laravel/framework
12.77.0, the Symfony 7.4.26/7.4.27 patch series (cache, config, console, dependency-injection,
error-handler, framework-bundle, http-client, http-foundation, http-kernel, mailer, mime, process,
psr-http-message-bridge, routing, serializer, string, translation, validator, …), guzzle 7.19.1,
guzzlehttp/psr7 2.13.8, laminas-diactoros 3.9.2, setasign/fpdi 2.6.12, smalot/pdfparser 2.15.0,
laravel/octane 2.28.0, league/commonmark 2.10.14. Constraints: `predis/predis ^2 -> ^3.6.1`
(installed 3.8.1; Laravel 12 supports predis ^3 and the `client => predis` config is unchanged) and
`robrichards/xmlseclibs ^3.1 -> ^3.1.6`.

`robrichards/xmlseclibs` is an accepted exception. GitHub marks every release `<4.0.0` as affected,
but 4.x requires `phpseclib ~3` while `laravel/socialite` requires `phpseclib ^4`, so no installable
fixed release exists. `composer.json` `config.policy.advisories.ignore-id` therefore lists the seven
xmlseclibs advisory IDs with `on-block: true` (unblocks `composer update`) and `on-audit: false`
(keeps `composer audit` reporting them — its exit code stays non-zero by design) plus a reason. The
package is used only for Verifactu XML signing/verification, not for decrypting untrusted XML.
Remove the exception when a release compatible with `phpseclib ^4` exists.

## Syncing with upstream

```bash
git fetch upstream v5-stable v5-develop
git checkout v5-stable
git merge upstream/v5-stable        # merge, never rebase: the backport commits are published
git push origin v5-stable
```

Expected conflict points: `README.md` (the fork notice at the top), and `composer.json` /
`composer.lock` when upstream updates dependencies in the same range. When upstream ships one of
the fixes on `v5-stable`, drop the local commit in favour of upstream's (the reset-link commit is
upstream's own hunk, so it disappears cleanly in the merge).

## Running the checks

Lint and tests run in throwaway containers (no PHP runtime on the host):

```bash
docker run --rm --network none -v "$PWD:/app" -w /app php:8.4-cli php -l <file.php>

# composer.json has a vestigial ../admin-api path repo: mount an empty dir there.
# Do NOT use --ignore-platform-reqs: it ignores the config.platform php 8.2.0 pin and lets in
# Symfony 8.x packages (PHP >= 8.4.1). Ignore only the extension requirements instead.
mkdir -p /tmp/admin-api
docker run --rm -v "$PWD:/app" -v /tmp/admin-api:/admin-api -w /app composer:2 \
  composer install --no-scripts --ignore-platform-req='ext-*' --prefer-dist

docker run --rm -v "$PWD:/app" -w /app php:8.4-cli php vendor/bin/phpunit --no-coverage \
  tests/Unit/PortalStyleAttributePassTest.php tests/Unit/PurifyHostSafetyTest.php \
  tests/Unit/PurifyStyleAttributesTest.php tests/Unit/PurifyStyleEscapeTest.php \
  tests/Unit/XssSanitizationTest.php tests/Unit/Rules/SafeExternalUrlTest.php
```

The non-DB unit subset above passes on PHP 8.4.28 (200 tests / 860 assertions) with the current
lock. DB-backed suites need the MySQL test connection (`db-ninja-03`) and are not run here;
`phpunit.xml` stops on the first error, so a full `tests/Unit` run aborts on its first DB test.

`composer.json` needs GitHub API access for its two VCS repositories; unauthenticated runs hit the
60 requests/hour limit. Provide a token through `COMPOSER_AUTH` (do not commit it).
