# Changelog

All notable changes to YSG Singapore are documented in this file.

Versions match the deployment tags (`vX.Y.Z`). The branch each release was cut
from is noted next to the version.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [v2.4.3] - 2026-10-27

Branch: `fix/github-vulnerabilities`

Security release. Upgrades dompdf out of the font-cache remote-code-execution
range and moves the font cache off the webroot. **This release has mandatory
deployment steps — see "Deployment notes" below. Skipping them causes a fatal
error on every PDF route.**

### Security

- **Upgraded `barryvdh/laravel-dompdf` from `^0.8.2` to `^2.2`**, which installs
  dompdf 2.0.8 in place of 0.8.6. This closes:
  - **CVE-2022-28368** (CVSS 9.8, critical) — dompdf kept the remote file
    extension when caching a font fetched through an `@font-face` rule, so a
    `.php` file carrying a valid TrueType header was written into the font
    directory and could be executed if that directory was web-served. Every PDF
    call site in this application sets `isRemoteEnabled => true`, so the
    precondition for this issue was met. Fixed in dompdf 1.2.1.
  - **CVE-2022-41343** — incomplete patch for the above; still permitted the
    upload. Fixed in dompdf 2.0.1.
  - **CVE-2023-23924** — font-cache path handling. Fixed in dompdf 2.0.3.

  Verified against both versions with a proof of concept reproducing the
  advisory's exploit shape (a remote `@font-face` whose `src` is a `.php` file
  with a valid TTF header): dompdf 0.8.6 wrote the payload into the font cache
  as `evil-normal_<hash>.php` with the webshell intact; dompdf 2.0.8 stores it
  as `.ttf` and writes font metrics as `.json`, so no `.php` file is produced.

- **Moved the dompdf font directory and font cache to `storage/fonts`**, outside
  the document root and outside `vendor/`. Previously these fell back to
  `vendor/dompdf/dompdf/lib/fonts`, the directory named in the advisory.

- **Tightened dompdf's `chroot` to `public_path()`** (the package default is
  `base_path()`), which puts `.env`, `storage/` and `vendor/` out of reach of
  any local-file-read issue in dompdf. All nine PDF views load their assets over
  http(s) or as base64 data URIs, so no PDF needs to read a local file outside
  the webroot.

### Added

- `config/dompdf.php` — published from the package so `font_dir`, `font_cache`
  and `chroot` are set explicitly rather than inherited from library defaults.
- `php artisan dompdf:audit-font-cache` — scans the configured font directories
  and the old library default for unexpected `.php` files, matching on filename,
  font magic headers (the CVE-2022-28368 payload shape) and webshell tokens, and
  warns if a font directory sits inside the document root. Exits `1` when
  anything needs review. Intended to be run once per environment.
- `storage/fonts/` with a `.gitignore`, so the directory is created on deploy.

### Changed

- `config/app.php` — the `PDF` alias now points at
  `Barryvdh\DomPDF\Facade\Pdf::class`. The old `Barryvdh\DomPDF\Facade` class was
  removed in laravel-dompdf 2.0; leaving the alias unchanged is a fatal error on
  every PDF route.
- All 11 `PDF::setOptions([...])` call sites now pass `mergeWithDefaults = true`.
  In laravel-dompdf 2.x, `setOptions()` **replaces** the whole option set instead
  of merging, so without this the per-call options would reset `font_dir`,
  `font_cache` and `chroot` back to the library defaults inside `vendor/` —
  re-creating exactly the configuration this release is meant to remove, and
  breaking on hosts where `vendor/` is not writable. Affected:
  - `app/Http/Controllers/InvoiceController.php` (3)
  - `app/Http/Controllers/ProductBulkUploadController.php` (5)
  - `app/Http/Controllers/CustomerBulkUploadController.php` (1)
  - `app/Http/Controllers/Api/SellerCenter/SplitOrderController.php` (1)
  - `app/Services/CheckoutService.php` (1)

### Dependencies

Only the dompdf dependency chain moved; no other package changed.

| Package | From | To |
| --- | --- | --- |
| `barryvdh/laravel-dompdf` | v0.8.7 | v2.2.0 |
| `dompdf/dompdf` | v0.8.6 | v2.0.8 |
| `phenx/php-font-lib` | 0.5.2 | 0.5.6 |
| `phenx/php-svg-lib` | v0.3.3 | 0.5.4 |
| `sabberworm/php-css-parser` | 8.3.1 | v8.9.0 |
| `masterminds/html5` | — | 2.10.1 (new, required by dompdf 2.x) |

### Deployment notes

Run in this order:

```bash
composer install                      # vendor/ still holds dompdf 0.8.6
chmod -R 775 storage/fonts            # dompdf must be able to write the font cache
php artisan config:clear              # cached config keeps the removed facade class
php artisan dompdf:audit-font-cache   # expect exit 0
php artisan queue:restart             # workers hold the old dompdf in memory
```

Then verify PDF generation on UAT. Every route below renders through dompdf;
pay particular attention to **embedded fonts** and **shop logos**, which are the
two assets fetched over the network:

- `customer.invoice.download` — `invoice/customer/{order_id}`
- `seller.invoice.download` — `invoice/seller/{order_id}`
- `admin.invoice.download` — `invoice/admin/{order_id}`
- `GET /api/v1/orders/{order}/invoice` on the `seller.` subdomain (split order)
- `pdf.download_category`, `pdf.download_sub_category`,
  `pdf.download_sub_sub_category`, `pdf.download_brand`, `pdf.download_seller`
- `pdf.download_user`
- Checkout — `CheckoutService` writes the customer invoice to `invoices/`

### Known issues

- dompdf 2.0.8 is the highest release reachable on this stack (Laravel 7.30 /
  PHP 7.3); laravel-dompdf 3.x requires PHP 8.1 and Laravel 9+. Five lower-rated
  advisories remain open against 2.0.8 and are only fixed in dompdf 3.1.6:
  CVE-2026-59943, CVE-2026-59942, CVE-2026-59941 and CVE-2026-56722 (medium) and
  CVE-2026-55555 (low) — SVG/BMP resource exhaustion, and file-existence and
  local-file-read oracles. The tightened `chroot` mitigates the file-read group.
  Clearing these needs a framework upgrade and should be tracked separately.
- `app/Http/Controllers/OrderController.php:331` contains a commented-out
  `PDF::setOptions` block still using the pre-2.x form. It was left as-is; add
  `, true` if it is ever uncommented.
