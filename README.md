# Cinius Muhasebe Web

PHP 8.1 and Tailwind CSS desktop-style administration interface for the legacy accounting database.

Invoice headers and invoice-linked rows open a composite invoice window containing the joined header summary and its line items, with print/PDF and Excel-compatible export controls.

## Cari Kartlar and sales history

Under **Cari → Cari Kartlar**, click a balance to open **Cari Hesap Ekstresi**. Positive balances mean the customer owes money. Negative balances mean the customer has credit. The balance filter and sorting apply across all pages. Searching the statement narrows the visible rows while preserving the running balance and full statement totals.

Balances and statements require access to Cari Kartlar, Faturalar, Kasa Hareketleri, Banka Hareketleri, Çek / Senet and Cari Düzeltmeleri. The statement uses SQL window functions. It computes balances from transactions in the configured currency. It ignores the legacy stored balance.

Sales and purchase returns debit the customer. Purchases and sales returns credit the customer. Receipts and incoming checks reduce the balance. Payments, outgoing checks and endorsements increase it. Returned checks are excluded. Signed corrections apply from the latest reset, including its opening adjustment. If a paid invoice has no matching cash or bank payment, the statement shows an offset on the invoice date marked **Ödendi (fatura durumu)**. This date is inferred. The statement creates no payment records.

Product and author histories include dated **Yazara Verilen** and **Yazardan İade** entries. Both are excluded from net sales quantity and revenue. The account statement uses invoiced amounts even when the customer is the author.

## Accounting database Unicode conversion

Run `php scripts/unicode.php --check` as the application user. It inspects all base tables and their text columns in the configured database. It creates and drops working copies named `__unicode_check_...` one at a time to support InnoDB full-text indexes. Allow disk space for a copy and index rebuild of the largest table. The rehearsal compares row counts and SHA-256 hashes of complete rows read over UTF-8 in primary key order.

Pause all writers and keep a tested restore point. Use the exact name printed by the check, for example `php scripts/unicode.php --apply --database=cinius_nakitakis`. This repeats the rehearsal and saves an SQL dump in `storage/database-backups/` using mariadb-dump or mysqldump before altering originals. The database user must be able to create, copy, alter and drop working tables and alter the database default. DDL commits per table. If interrupted, inspect the error and backup before resuming. A new check detects remaining tables. Existing corrupt text cannot be reconstructed from collation alone. Sorting and uniqueness rules can change.

## Run locally

1. Copy `.env.example` to `.env`, configure the database connection, and replace `APP_LOGIN_USERNAME` and `APP_LOGIN_PASSWORD` with private administrator credentials.
2. Install and build the CSS: `npm install` then `npm run build`.
3. Start PHP: `php -S 127.0.0.1:8080 -t public`.
4. Open `http://127.0.0.1:8080` and sign in using the credentials configured in `.env`.

The environment-backed administrator is used as the default login. Existing administrators stored as password hashes in `storage/users.json` remain valid for backward compatibility. Database writes are recorded in `storage/audit.log`; both storage files are excluded from Git.

Administrators can create and edit accounts under **Admin → Kullanıcı Yönetimi**. Passwords require at least 12 characters; leave the password blank when editing to preserve it. The `.env` account and the original local administrator (ID 1) cannot be demoted. The environment account's credentials are edited in `.env`.

For regular users, select both a main menu and its permitted items. Administrators always see all menus. Account roles and permissions are reread on every request, and API access is checked on the server. Related dropdown labels remain available when needed by an authorized editor. Refresh an already open desktop after changing its permissions to update its navigation; restored windows are filtered by the current permissions. The PHP process needs write access to `storage/users.json` and its directory.

**WebCin** is the first menu. **Pencere → Tümünü Kapat** closes all windows, including minimized ones, after a single confirmation if there are unsaved edits. **Raporlar → E-postaları Dışa Aktar** downloads all Cari or WebCup project email addresses as UTF-8 CSV (`Name,Email`). Exports split multiple addresses, deduplicate case-insensitively, skip invalid addresses and the application's known placeholder address, and protect spreadsheet formula-like names.

## Administrator backups

Choose **Admin → Yedek Oluştur ve İndir**. The unencrypted ZIP contains the accounting schema and rows (including app settings), `.env`, local users, Paraşüt state and key when configured, and saved invoice PDFs and metadata. Select WebCin to include its separate database. The external Laravel submissions database, application source, logs and draft PDFs are excluded.

The PHP server needs `proc_open`, PHP ZipArchive, and either `mariadb-dump` or `mysqldump`. Set `MYSQL_DUMP_PATH` in `.env` to an absolute executable path if automatic detection fails. Allow enough free space under private `storage` for the SQL files and ZIP. Each database uses its own single-transaction snapshot. Pause writes during backup for legacy MyISAM tables and for consistency across databases and files.

To restore, extract the ZIP. Import `mysql/accounting.sql` and, if present, `mysql/webcin.sql` into separate empty databases. Restore `.env` and the matching `storage` paths outside the public web root, review deployment credentials, then verify login and invoice access. Keep the Paraşüt key and state together.

Run `php tests/backup_smoke.php` for an isolated file selection and extraction test or add `--local-mysql` to include a read-only dump of the configured accounting database.

## WebCin form inboxes

Each form in `cinius_laravel.request_forms` appears directly in **WebCin**, with its unread submission count in parentheses. Each opens a desktop inbox with UTC dates, attachment counts, read/unread checkboxes, filters, and pagination. Double-click a row or choose **Aç** to open its fields and attachments and mark it read. Read status is shared with Laravel; trashed entries are excluded. Imported placeholder files are labeled unavailable.

The connection uses the existing `DB_HOST`, `DB_PORT`, `DB_USERNAME`, and `DB_PASSWORD`, with `DB_DATABASE_SUBMISSIONS=cinius_laravel`. Files are read under `CINIUS_LARAVEL_ROOT=/var/www/cinius-laravel` in `storage/app`. These are defaults; optional overrides are shown in `.env.example`. The database account needs SELECT on `request_forms`, `submissions`, and `submission_files`, plus UPDATE on `submissions.read_at`, `updated_at`, and `deleted_at`, and DELETE on `submissions` and `submission_files`. Laravel's submission review-flags migration must be applied. The PHP process must be able to read attachment files and remove files from submission upload directories for permanent deletion.

Administrators see all form inboxes. Grant regular users **WebCin** and each desired form in **Kullanıcı Yönetimi**. APIs and downloads enforce those permissions. Counts refresh after changes, on focus, and every minute while visible. If the submissions database is unavailable when the desktop loads, its form menus are omitted and the error is logged; reload after restoring connectivity.

Verify with `php tests/submissions_smoke.php` (isolated SQLite write fixtures and read-only checks against the configured submissions database).

The detail view offers **Okunmamış işaretle** and **Çöp kutusuna taşı**. Select **Çöp kutusu** in the inbox status filter to inspect trashed entries, restore them, or permanently delete them after confirmation. Permanent deletion is restricted to trashed entries and removes their database records and owned upload files; imported placeholder/shared files are retained. Marking unread closes the detail window so it stays unread. These actions use the same per-form permissions and are audited.

## Paraşüt product export

After importing a workbook into Paraşüt, select it under **Ürünleri Excel’e Aktar** and click **İndirilen Ürünleri Eklendi Olarak İşaretle**. The app keeps the 10 most recent pending workbook snapshots per user and company. This requires a configured company and both Excel and API product permissions. Marking records the downloaded product IDs and normalized codes in encrypted integration storage. It makes no API calls and does not verify that Paraşüt accepted the workbook. Standard sync skips those products. **Tam aktarım** includes them and checks the Excel ID-based code and barcode when no API code or mapping matches. Downloads remain independent of this history.

The top-level **Paraşüt** menu also provides a direct API integration:

- **Bağlantı / API Ayarları** (administrators): enter Client ID, Client Secret, registered callback URL and company ID. Select **DevHub — Authorization Code + PKCE** for current clients, or legacy OAuth for older `api.parasut.com/oauth` clients. Save and connect, approve access in Paraşüt, then use **Firmaları Getir** to find the company ID if needed. Changing saved connection settings requires reconnecting. Blank secret preserves the existing value.
- Register `https://your-host/oauth/callback` as the callback URL and enter the same URL in Paraşüt settings. It routes internally to `public/parasut_callback.php`, preserving OAuth query parameters. The PHP built-in server handles it through `index.php`; Apache requires `mod_rewrite` and `AllowOverride FileInfo` for `public/.htaccess`. For Nginx, add `location = /oauth/callback { rewrite ^ /parasut_callback.php last; }` inside the site's server block (using the existing PHP handler). The callback uses the same authenticated administrator session as the connect action and returns to `/`. Production callbacks require HTTPS. Previously saved callback URLs are preserved; change the setting and reconnect when switching routes.
- **Stok Kartlarını Aktar / Eşitle**: select producer IDs, optionally exclude zero-price products, and choose one KDV rate and unit for the entire batch (defaults 0 / Adet). The API code and barcode use `barkod1`, falling back to ISBN; whitespace and hyphens are removed. Missing/all-zero codes and duplicate barcode/ISBN values anywhere in the local catalogue are skipped, with reasons shown in the preview. Duplicate remote codes are also skipped. Existing codes are updated; missing ones are created. Previously linked ID-based cards are migrated to the barcode code. Returned remote IDs are saved per company.
- API sync defaults to newest first and skips successful product mappings for the current company, even when prices or discounts change. Select **Tam aktarım** to update previously sent products. Both modes validate codes before sending. Producers need at least 10 catalogue records to appear in this window.
- Each company keeps its most recently started batch in encrypted integration storage. **Kaldığım Yerden Devam Et** reopens its saved prices and progress after a pause, failure or browser restart. **Yeniden Başlat** rebuilds a preview using the previous producers and price settings, current catalogue and current full-export checkbox. Previews expire after 24 hours. Only starting a new batch replaces saved progress. Previously successful mappings survive replacement. Completed batches remain available via **Sonuçları Gör** until replaced.
- Product sync treats `eder` as KDV-inclusive and sends the tax-exclusive base price as `list_price`. Buying price is zero. Stock quantities and inventory-tracking settings are not sent. Category synchronization is not part of the API product update. Review the preview's API price before starting.
- **Faturalar → Paraşüt Faturalarını Aktar**: retrieves 25 remote sales invoices per page, showing all sales invoices by default, with e-Fatura/e-Arşiv filters and a page-local match filter. Comparison uses normalized invoice number and sales/return type, then checks date, total, currency and available tax number. Duplicate local numbers and differing fields show **Kontrol gerekli**; matching records show **Bizde var**, absent numbers show **Bizde yok**. Users with invoice permission can select unmatched e-Fatura and e-Arşiv documents and click **Seçilen Faturaları İçe Aktar**. Selection applies to the current page and clears on filtering/paging.
- e-Arşiv accepts sent, printed, legalized and reporting documents. The import result flags reporting as still in progress. Each invoice uses one shared cari named `e-Arşiv <tag>`. Untagged invoices use `e-Arşiv Trendyol`. For multiple tags, select the intended tag before ticking the invoice. Import checks the selected tag against the fresh invoice. New accounts require customer-card permission and receive only the prefixed name.
- e-Arşiv Açıklama starts with `Parasut e-Arsiv <company>/<id>` followed by a newline and JSON with fields `ad`, `adres`, `ilce`, `il`, `vergi_dairesi`, `vkn_tckn`. Split once at the first newline, then decode JSON. For notes longer than 255 characters the invoice endpoint restores the full text from `storage/invoice-pdfs/<local-id>.json` (saved_notes). Back up this directory with the database.
- Outbound e-Fatura customers match by tax number or exact name when the number is absent. Multiple matches open a dropdown. Successful imports remember the local ID in encrypted Paraşüt state by company, contact and tax number or by shared e-Arşiv account. Future imports recheck the saved choice against current candidates. A missing customer requires customer-card permission and a valid-length tax number.
- For both document types, lines link to unique local barcode/ISBN matches; otherwise the invoice line is retained without a stock-card link and reported. Totals must reconcile. Foreign currencies, extra taxes/withholding, invoice-wide discounts, and precision that the legacy integer quantity/percentage fields cannot represent are rejected with an explanation. Payment ledger entries and electronic document files are not imported. Each invoice saves atomically, with replay protection by invoice number, source marker and stored mapping. No new tables are needed; `adresdefteri`, `faturabaslik` and `faturadetay` must use InnoDB (the existing data-cleanup screen offers engine conversion).

For invoice comparison, grant **Faturalar → Paraşüt Faturalarını Aktar**. Import also requires **Faturalar → Faturalar**. Existing invoice grants carry over automatically. Product sync and Excel export remain under **Paraşüt**. API settings remain administrator-only. The backend rechecks permissions and CSRF on every write. Production API hosts are fixed; requests are paced, token expiry is read from the token response, and refreshes/writes are serialized. Write requests are not automatically retried after uncertain network outcomes; a later retry searches the exact product code before creating again.

The PHP server requires cURL, OpenSSL and mbstring. Credentials, tokens and product mappings are encrypted in `storage/parasut/state.enc` using `storage/parasut/key`; keep the entire directory outside the public root, writable only by the PHP service account, and back up the key together with the encrypted data. This directory is excluded from Git. Disconnect removes locally stored tokens; revoke the application's access in Paraşüt if remote revocation is also required.

Verification: `php tests/parasut_integration_smoke.php`, `php tests/parasut_invoice_import_smoke.php`, `php tests/parasut_export_smoke.php`, and `php tests/user_access_email_smoke.php`. These use isolated fixtures and mocked Paraşüt responses; no remote product or invoice is changed. Live authorization and account-specific API behavior must be verified after configuration.

API references: [OAuth guide](https://devhub.parasut.com/oauth-rehberi), [product/invoice guide](https://devhub.parasut.com/fatura-irsaliye-rehberi), and [API schema](https://parasut.apidocumentation.com/version-0/reference).

**Paraşüt → Ürünleri Excel’e Aktar** opens a searchable producer checkbox list (name and `ureticiID`). Select producers and optionally exclude zero-priced products; blank prices count as zero. Export includes every product for those producers, independently of table search and pagination. The Excel export is available through the Paraşüt menu, with its own `parasut:export` permission, and does not require an API connection.

The `.xlsx` download uses the supplied template in `resources/templates`, preserving help text, row-3 headers and formatting. Product ID maps to code, `barkod1` (or ISBN when empty) to barcode, and `eder` to the original sale price. Both exports apply the selected percentage discount (default 0%) and round half up to whole currency units. Excel retains VAT and ignores API export history. The API removes VAT before rounding. Export-wide KDV and unit controls default to 0 and Adet and apply to every row. KDV dahil is always E and purchase price is always numeric zero. Currency comes from the application setting; category comes from the related record. Stock quantities and warehouse fields remain blank. PHP `zip` and `dom` extensions are required. Downloads enforce product access and CSRF validation. Verify with `php tests/parasut_export_smoke.php` (isolated fixtures; no application database writes).

## Browser caching

Dynamic PHP pages and APIs send `Cache-Control: private, no-store` so session-specific menus and permissions are fetched afresh. CSS and JavaScript URLs include a SHA-256 content version. Deploy PHP, JavaScript and built CSS together. A proxy/CDN must respect PHP cache headers and include the `v` query parameter in its static-asset cache key. If a proxy previously cached HTML despite these headers, purge that HTML once after deployment. PHP OPcache deployment/reload settings are separate from browser caching.

The desktop header shows the latest application file date in UTC and a short build ID. The ID changes automatically with the contents of PHP files in `app/`, `public/` and `public/partials/`, or with the built `app.js` or `app.css`. Visible desktops check `version.php` once a minute without opening a session. A changed ID requires a refresh. Users can finish tracked edits or transfers before reloading. Window layout restoration does not save drafts. Desktops opened before this feature was deployed need one manual refresh to start checking.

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
