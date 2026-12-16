# SSH catalogue maintenance

Run from the project root with PHP CLI under the web application's operating system user. The script uses the database settings in `.env` and the connected Paraşüt company in `storage/parasut/state.enc` and `storage/parasut/key`. It shares the application's token refresh lock and request pacing. Use a persistent terminal such as tmux for long jobs.

Back up the database and use **one run name for the entire price increase**. The commands without `--apply` only preview changes or retrieve remote data.

## 1. Preview and apply local prices

```sh
run=books-2026-12
php scripts/catalog.php prices --run="$run"
php scripts/catalog.php prices --run="$run" --apply
```

The preview saves `storage/parasut/catalog/<run>/prices.json` with each changed book's ID, original price in kuruş and proposed price in TL. Positive prices below 900 TL increase by 25%, those at or above 900 TL by 20%. Round once to the nearest 10 TL with ties rounded up. Positive prices below 4 TL become zero. Other zero, negative and missing prices stay unchanged.

Applying requires InnoDB. It changes only `asp_urun.eder` in one transaction and checks for conflicting edits. A completed run cannot apply the increase twice. **Applying prices with a new run name increases prices again.**

## 2. Retrieve and review

```sh
php scripts/catalog.php retrieve --run="$run"
php scripts/catalog.php archive --run="$run"
php scripts/catalog.php update --run="$run"
```

Retrieval caches pages of 25 products and publishes `products.json` after validating the count and unique IDs. A completed snapshot stays frozen. To refresh, use a new name for the remote steps only. Avoid concurrent catalogue edits during the job.

Read the JSONL files printed by the previews. Each line contains the original product and a proposal. The separate `review.jsonl` lists unresolved cards. Preview files describe the snapshot including already completed jobs.

- Archive candidates are active records with both code and barcode blank and no saved API mapping. Missing codes do not establish origin. Check for services and newer manual products that should stay active.
- Updates match saved mappings, local IDs in Excel product codes or unique barcode/ISBN matches. Names use the barcode followed by the local title. ISBN is the fallback, then the title alone. The API price excludes the card's VAT and is rounded to kuruş. The script leaves code and barcode fields alone. It skips conflicting matches and non-TL cards. It never creates or deletes remote products.
- Narrow either remote step with `--ids=123,456` or `--exclude=789,790` using Paraşüt IDs. Preview again after changing the selection and keep those arguments for the corresponding apply commands.

## 3. Test and apply

Replace TOKEN with the archive preview's confirmation token. Inspect the first live card in Paraşüt before continuing each batch. The limit counts new jobs in this invocation.

```sh
php scripts/catalog.php archive --run="$run" --apply --confirm=TOKEN --limit=1
php scripts/catalog.php archive --run="$run" --apply --confirm=TOKEN
php scripts/catalog.php update --run="$run" --apply --limit=1
php scripts/catalog.php update --run="$run" --apply
```

After an interruption restore the same shell variable and repeat the command. The script reconciles pending requests and skips confirmed changes. Keep the run directory private and intact. A normal archive uses two requests per candidate because the script rereads each card immediately before archiving. Updates normally use one per changed card. Check monthly quota first. Calls are spaced by 1.1 seconds and persistent rate limits stop the job after bounded retries.

Run `php tests/catalog_cli_smoke.php` with PDO SQLite for isolated tests. No Paraşüt account is required for these tests.
