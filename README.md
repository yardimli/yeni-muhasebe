# Cinius Muhasebe Web

PHP 8.1 and Tailwind CSS desktop-style administration interface for the legacy accounting database.

Invoice headers and invoice-linked rows open a composite invoice window containing the joined header summary and its line items, with print/PDF and Excel-compatible export controls.

## Run locally

1. Copy `.env.example` to `.env`, configure the database connection, and replace `APP_LOGIN_USERNAME` and `APP_LOGIN_PASSWORD` with private administrator credentials.
2. Install and build the CSS: `npm install` then `npm run build`.
3. Start PHP: `php -S 127.0.0.1:8080 -t public`.
4. Open `http://127.0.0.1:8080` and sign in using the credentials configured in `.env`.

The environment-backed administrator is used as the default login. Existing administrators stored as password hashes in `storage/users.json` remain valid for backward compatibility. Database writes are recorded in `storage/audit.log`; both storage files are excluded from Git.

Administrators can create and edit accounts under **Kullanıcılar → Kullanıcı Yönetimi**. Passwords require at least 12 characters; leave the password blank when editing to preserve it. The `.env` account and the original local administrator (ID 1) cannot be demoted. The environment account's credentials are edited in `.env`.

For regular users, select both a main menu and its permitted items. Administrators always see all menus. Account roles and permissions are reread on every request, and API access is checked on the server. Related dropdown labels remain available when needed by an authorized editor. Refresh an already open desktop after changing its permissions to update its navigation; restored windows are filtered by the current permissions. The PHP process needs write access to `storage/users.json` and its directory.

**WebCin** is the first menu. **Pencere → Tümünü Kapat** closes all windows, including minimized ones, after a single confirmation if there are unsaved edits. **Raporlar → E-postaları Dışa Aktar** downloads all Cari or WebCup project email addresses as UTF-8 CSV (`Name,Email`). Exports split multiple addresses, deduplicate case-insensitively, skip invalid addresses and the application's known placeholder address, and protect spreadsheet formula-like names.

## WebCin form inboxes

Each form in `cinius_laravel.request_forms` appears directly in **WebCin**, with its unread submission count in parentheses. Each opens a desktop inbox with UTC dates, attachment counts, read/unread checkboxes, filters, and pagination. Double-click a row or choose **Aç** to open its fields and attachments and mark it read. Read status is shared with Laravel; trashed entries are excluded. Imported placeholder files are labeled unavailable.

The connection uses the existing `DB_HOST`, `DB_PORT`, `DB_USERNAME`, and `DB_PASSWORD`, with `DB_DATABASE_SUBMISSIONS=cinius_laravel`. Files are read under `CINIUS_LARAVEL_ROOT=/var/www/cinius-laravel` in `storage/app`. These are defaults; optional overrides are shown in `.env.example`. The database account needs SELECT on `request_forms`, `submissions`, and `submission_files`, plus UPDATE on `submissions.read_at`, `updated_at`, and `deleted_at`, and DELETE on `submissions` and `submission_files`. Laravel's submission review-flags migration must be applied. The PHP process must be able to read attachment files and remove files from submission upload directories for permanent deletion.

Administrators see all form inboxes. Grant regular users **WebCin** and each desired form in **Kullanıcı Yönetimi**. APIs and downloads enforce those permissions. Counts refresh after changes, on focus, and every minute while visible. If the submissions database is unavailable when the desktop loads, its form menus are omitted and the error is logged; reload after restoring connectivity.

Verify with `php tests/submissions_smoke.php` (isolated SQLite write fixtures and read-only checks against the configured submissions database).

The detail view offers **Okunmamış işaretle** and **Çöp kutusuna taşı**. Select **Çöp kutusu** in the inbox status filter to inspect trashed entries, restore them, or permanently delete them after confirmation. Permanent deletion is restricted to trashed entries and removes their database records and owned upload files; imported placeholder/shared files are retained. Marking unread closes the detail window so it stays unread. These actions use the same per-form permissions and are audited.

## Browser caching

Dynamic PHP pages and APIs send `Cache-Control: private, no-store` (APIs may send additional no-cache directives), so session-specific menus and permissions are fetched afresh. CSS and JavaScript URLs contain a SHA-256 content version: unchanged assets keep the same URL and remain cacheable; changed files automatically receive a new URL. Deploy PHP, JavaScript, and the built CSS together, then reload open desktops. A proxy/CDN must respect PHP cache headers and include the `v` query parameter in its static-asset cache key. If a proxy previously cached HTML despite these headers, purge that HTML once after deployment. PHP OPcache deployment/reload settings are separate from browser caching.

## Safety notes

- Legacy databases may use MyISAM. Cleanup tab 9 previews and converts remaining MyISAM base tables to InnoDB; it does not create foreign keys automatically.
- Normal data windows do not expose record deletion. The administrator-only **Pencere → Veri Temizleme** screen provides a narrowly scoped, audited cleanup workflow with separate preview and apply modes.
- Use a cloned database for initial testing and compare accounting totals with the Delphi application before enabling production writes.

## Cleanup workflow

1. Create and verify a full database backup, then stop the Delphi application.
2. Open **Pencere → Veri Temizleme** and review the read-only product, linked-author, address, and legacy-field tabs.
3. Switch to apply mode only after reviewing the counts. A page can display and select up to 5,000 rows per destructive operation. Pressing the delete button executes immediately; eligibility is revalidated on the server and the request remains protected by administrator authentication and CSRF validation.
4. Run product cleanup batches first, address cleanup second, and the legacy-field phase last.

Cleanup DROP/ALTER operations cannot be rolled back. Results are appended to `storage/audit.log`; selected IDs are represented by a SHA-256 digest rather than being logged in full.

## Invoice PDF import

Use **Faturalar → PDF İçe Aktar**, or the same button in a new invoice. Text-based PDFs in the Cinius e-Fatura layout open as editable drafts; saving creates the invoice and retains the original PDF. Products match normalized ISBN/barcode exactly; ambiguous or missing matches remain unlinked. Receivers match tax number first, then normalized exact name, then highest name similarity. The draft shows the matching method and score for review. Invoice totals are checked against the parsed lines; unsupported/scanned layouts and inconsistent amounts are rejected without saving an invoice.

Install the parser on the PHP server with `python3 -m pip install -r scripts/requirements-pdf.txt` and set `INVOICE_PDF_PYTHON` to that interpreter. PHP needs `proc_open` and write access to `storage/invoice-pdfs`. Set PHP `upload_max_filesize` to at least `15M` and `post_max_size` above that limit. Keep `storage` outside the public web root and include `storage/invoice-pdfs` in backups. PDFs are served inline through an authenticated invoice-permission endpoint. Original parsed values and full notes are retained alongside each PDF; the legacy 255-character notes field holds a compatible prefix. The app shows the full notes while that prefix is unchanged. Draft PDFs are private to the uploading session; old abandoned draft files may be removed after their sessions expire.
