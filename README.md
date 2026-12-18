# Hekta Pay

Central payment API for Hekta ecosystem applications.

## Local setup

1. Create the `hekta_pay` MySQL database.
2. Copy `.env.example` to the runtime environment and set database, Pesapal, and app credentials.
3. Run `php database/migrations/run_all_migrations.php` to apply the core schema and any pending compatibility migrations.
4. Generate an app secret and store its password hash in `hekta_app_credentials`:

```php
password_hash('your-secret', PASSWORD_DEFAULT)
```

5. Serve `public/` as the web root. `public/index.php` uses Composer autoloading when available and the bundled PSR-4 fallback otherwise.

Payment API authentication uses `X-App-ID` and `X-App-Secret`. Gateway IPNs use `/api/ipn/{gateway}`. Outgoing app callbacks include `X-Hekta-Event-Id`, `X-Hekta-Timestamp`, and `X-Hekta-Signature`.

Browser visits to `https://pay.sebuleni.com/` redirect to the Hekta Account Center at `https://account.sebuleni.com/account/`. API, health, IPN, and payment-callback routes remain on Hekta Pay.

PesaPal invoice initialization optionally accepts `Idempotency-Key`. It is scoped per app ID; retries with the same request return the original invoice, while reusing the key with a different request returns HTTP 409. Recover a server-created invoice after a lost response with authenticated `GET /api/payment/lookup?reference=<Idempotency-Key>`. This optional behavior does not change requests that omit the header. Google Play has its own purchase-token replay protection and does not accept this header.

Wallet top-ups are explicitly tagged with `metadata.purpose=wallet_topup`. Only those callbacks include `settled`, `withdrawable`, and `provider_transaction_id`. The app credential field `wallet_withdrawable_confirmed` defaults to false and must not be enabled until the actual merchant funds availability and payout route are verified. Non-Wallet webhook payloads remain unchanged. PesaPal reversal recovery is documented in [wallet_catchups.md](./wallet_catchups.md); the reconciliation command defaults to dry-run and is scoped to Wallet-tagged invoices.

### Webhook retry worker

Failed webhook deliveries are stored in `hekta_webhook_retry_queue`. Run the worker every five minutes from the Hekta Pay project directory:

```bash
*/5 * * * * /usr/bin/php /home/vijiweni/pay.sebuleni.com/bin/process_webhook_retries.php >> /home/vijiweni/pay.sebuleni.com/webhook-retries.log 2>&1
```

The worker retries transport errors and non-2xx responses with bounded exponential backoff. Keep the PHP process configured with the same environment file used by the web application.

### Google Play Billing

The `google_play` gateway verifies Play purchases server-side (`POST /api/payment/{invoice}/google-play/verify`), receives refund notifications (`POST /api/google-play/rtdn`), and is enabled per app with `php bin/allow_gateway.php <app_id> google_play`. Setup, cron jobs, and tests are in `NafDex/lib/docs/Implementations/1_4_9/playBilling/PLAY_BILLING_TESTING_AND_SETUP_GUIDE.md`. Run the tests with `php tests/run.php`.

## Automatic deployment

The workflow at `.github/workflows/deploy.yml` deploys `main` to `https://pay.sebuleni.com` through GitHub Actions and FTP.

Configure these GitHub repository or production-environment secrets:

- `FTP_SERVER`: FTP hostname supplied by the hosting provider.
- `FTP_USERNAME`: deployment FTP user.
- `FTP_PASSWORD`: deployment FTP password.

The workflow assumes the FTP account can see the `pay.sebuleni.com/` directory, matching the Hekta ID deployer convention. If the FTP account logs directly into the subdomain document root, change both `server-dir` values in the workflow from `./pay.sebuleni.com/...` to `./...`.

The upload is intentionally split:

- `public/` -> `pay.sebuleni.com/` document root.
- `src/` -> `pay.sebuleni.com/src/`, required by `index.php` and protected by `.htaccess`.

Database migrations and runtime environment variables are never uploaded automatically. Configure `DB_*`, `PESAPAL_*`, and the Hekta Pay application secrets on the server, then run the migration from the server or database host. The workflow verifies `https://pay.sebuleni.com/health` after upload.

### Required server `.env`

Create this file manually on the server at:

```text
/home/vijiweni/pay.sebuleni.com/.env
```

It is intentionally excluded from FTP deployment and Git. Use the database name, username, and password created by the hosting control panel; do not use `root` in production.

```env
APP_ENV=production
DB_HOST=localhost
DB_PORT=3306
DB_NAME=YOUR_CPANEL_DATABASE_NAME
DB_USER=YOUR_CPANEL_DATABASE_USER
DB_PASS=YOUR_CPANEL_DATABASE_PASSWORD

PESAPAL_BASE_URL_PROD=https://pay.pesapal.com/v3
PESAPAL_CONSUMER_KEY_PROD=YOUR_PRODUCTION_PESAPAL_CONSUMER_KEY
PESAPAL_CONSUMER_SECRET_PROD=YOUR_PRODUCTION_PESAPAL_CONSUMER_SECRET
PESAPAL_IPN_ID_PROD=YOUR_REGISTERED_IPN_ID

# Sandbox credentials are selected independently from production.
PESAPAL_BASE_URL_TEST=https://cybqa.pesapal.com/pesapalv3/api/
PESAPAL_CONSUMER_KEY_TEST=YOUR_TEST_PESAPAL_CONSUMER_KEY
PESAPAL_CONSUMER_SECRET_TEST=YOUR_TEST_PESAPAL_CONSUMER_SECRET
PESAPAL_IPN_ID_TEST=YOUR_SANDBOX_REGISTERED_IPN_ID
PESAPAL_CALLBACK_URL=https://pay.sebuleni.com/payment-callback

HEKTA_PAY_TEST_UI_PASSWORD=YOUR_STRONG_TEST_UI_PASSWORD
TEST_APP_ID=com.sebuleni.nafdex
TEST_APP_SECRET=YOUR_NAFDEX_HEKTA_PAY_APP_SECRET
TEST_CUSTOMER_EMAIL=your-test-email@example.com
```

Set file permissions so the PHP process can read it but visitors cannot download it:

```bash
chmod 600 /home/vijiweni/pay.sebuleni.com/.env
```

The application now loads this file automatically. Hosting-level environment variables take precedence over values in the file.

Environment aliases are supported: `test`, `testing`, and `sandbox` select the `*_TEST` Pesapal settings; `production`, `prod`, and `live` select the `*_PROD` settings. Pesapal URLs may be configured with or without the trailing `/api/`; Hekta Pay normalizes them.

Each consuming app sends its desired payment environment with the initialize request using the canonical values `test` or `prod`. Hekta Pay stores that value on the invoice and reuses it for gateway initialization, status checks, IPN processing, and retries. The app selects the environment; Hekta Pay remains responsible for the matching configured Pesapal credentials.

After creating it, run the Hekta Pay migration against that database and confirm the `hekta_app_credentials` row exists. The previous error `Access denied for user 'root'@'localhost' (using password: NO)` means this file or the hosting environment variables were missing.

## Remote backend test UI

The deployed backend includes a protected diagnostic page:

```text
https://pay.sebuleni.com/remote_test.php
```

It returns `404` unless the server has `HEKTA_PAY_TEST_UI_PASSWORD` configured. Set these values server-side only:

- `HEKTA_PAY_TEST_UI_PASSWORD`: strong password for the browser test page.
- `TEST_APP_ID`: normally `com.sebuleni.nafdex`.
- `TEST_APP_SECRET`: NafDex Hekta Pay app secret used by authenticated checks.
- `TEST_CUSTOMER_EMAIL`: optional sandbox customer email.
- `TEST_GATEWAY_ENVIRONMENT`: use `testing` for the sandbox button; defaults to `testing`.

Run the safe suite first. It checks PHP bootstrap, MySQL, required tables, NafDex app registration, webhook signing, and unauthenticated API rejection. Use the separate sandbox action only after Pesapal sandbox credentials and IPN configuration are ready. Remove `HEKTA_PAY_TEST_UI_PASSWORD` or delete `public/remote_test.php` after backend verification.

Deployment trigger:

```powershell
git add .
git commit -m "Deploy Hekta Pay"
git push origin main
```

For a controlled deployment, use GitHub Actions -> `Deploy Hekta Pay to pay.sebuleni.com` -> `Run workflow`.
