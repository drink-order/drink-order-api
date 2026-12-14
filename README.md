# Drink Order API

The Laravel 12 backend for the Drink Ordering System. It serves the REST API under `/api` that the customer, staff and owner screens use: sign-in (email and password, phone OTP, Google), menu (categories, products, sizes, toppings), QR table invitations and guest sessions, orders, notifications and dashboards.

## Requirements

- PHP 8.4 (the Dockerfile uses `php:8.4-cli`; the code uses PHP 8.4 syntax, so PHP 8.3 will not run it)
- Composer 2
- PostgreSQL (some migrations use PostgreSQL-only SQL, so `migrate` does not run on SQLite or MySQL)
- PHP extensions: `pdo_pgsql` for the app, `pdo_sqlite` for the tests

## Local setup

1. Install PHP dependencies:
    ```sh
    composer install
    ```
2. Create a `.env` file in the project root. There is no `.env.example` in this repo, and `.gitignore` ignores every `.env*` file on purpose, so never commit one. Add the variables from the [Environment variables](#environment-variables) section that you need. To start, `APP_KEY=` (left empty) and the `DB_*` settings for your local PostgreSQL database are enough.
3. Generate the application key, which fills in `APP_KEY` in `.env`:
    ```sh
    php artisan key:generate
    ```
4. Create the tables and load demo data:
    ```sh
    php artisan migrate --seed
    ```
    The seeders add categories, toppings, products, sample orders and demo admin, owner and staff accounts. See `database/seeders/UserSeeder.php` for the accounts.
5. Start the server:
    ```sh
    php artisan serve
    ```
    The API is then at `http://localhost:8000/api`. `GET /health` and `GET /up` answer when the app is running.

## Environment variables

Set these in `.env` locally, or in your host's settings in production. Never commit real values.

### App

| Variable | Purpose |
| --- | --- |
| `APP_KEY` | Encryption key; set by `php artisan key:generate`. |
| `APP_ENV` | Environment name, such as `local` or `production`. |
| `APP_DEBUG` | Shows detailed error pages when `true`; keep it `false` in production. |
| `APP_URL` | The API's own public URL; also added to Sanctum's stateful domains. |

### Database

| Variable | Purpose |
| --- | --- |
| `DB_CONNECTION` | Database driver; use `pgsql`. |
| `DB_URL` | Full connection URL; can be used in place of the separate settings below. |
| `DB_HOST` | Database server host. |
| `DB_PORT` | Database server port. |
| `DB_DATABASE` | Database name. |
| `DB_USERNAME` | Database user. |
| `DB_PASSWORD` | Database user's password. |
| `DB_CHARSET` | Connection character set. |

### Frontend

| Variable | Purpose |
| --- | --- |
| `FRONTEND_URL` | The frontend's URL; allowed by CORS and added to Sanctum's stateful domains. |
| `SPA_URL` | Where the Google sign-in callback sends the user back to, with their token or an error. |

### Google sign-in

| Variable | Purpose |
| --- | --- |
| `GOOGLE_CLIENT_ID` | OAuth client ID for Google sign-in. |
| `GOOGLE_CLIENT_SECRET` | OAuth client secret for Google sign-in. |
| `GOOGLE_REDIRECT_URI` | Callback URL Google redirects to (`/api/auth/google/callback` on this API). |

### Twilio (SMS one-time codes)

SMS sending is switched off unless all three are set.

| Variable | Purpose |
| --- | --- |
| `TWILIO_SID` | Twilio account SID. |
| `TWILIO_AUTH_TOKEN` | Twilio auth token. |
| `TWILIO_PHONE_NUMBER` | The Twilio number that sends the SMS. |

### Supabase (image storage)

| Variable | Purpose |
| --- | --- |
| `SUPABASE_URL` | Supabase project URL for storage uploads. |
| `SUPABASE_SERVICE_KEY` | Supabase service key the API uses to upload images. |
| `SUPABASE_BUCKET` | Storage bucket for images (defaults to `images`). |

### Mail

| Variable | Purpose |
| --- | --- |
| `RESEND_KEY` | API key for the Resend mail transport, used when `MAIL_MAILER` is `resend`. |

### Sanctum (API tokens)

| Variable | Purpose |
| --- | --- |
| `SANCTUM_STATEFUL_DOMAINS` | Comma-separated domains that get cookie-based auth; overrides the built-in list. |
| `SANCTUM_TOKEN_EXPIRATION` | Token lifetime in minutes (defaults to one week). |

### Docker start

| Variable | Purpose |
| --- | --- |
| `PORT` | Port the container listens on (defaults to `10000`). |
| `RUN_SEEDERS` | Set to `true` for one deploy to load demo data, then remove it. |

The app also reads Laravel's standard settings (`LOG_*`, `MAIL_*`, `CACHE_*`, `SESSION_*`, `QUEUE_*` and others in `config/`); their defaults work for local development.

## Running the tests

```sh
php artisan test
```

The tests run against an in-memory SQLite database (set in `phpunit.xml`), so they need no PostgreSQL server and never touch your real data. They do need an `APP_KEY`, so run `php artisan key:generate` first (step 3 above).

## Postman collection

`postman/drink-order-api.postman_collection.json` covers every endpoint group, from health and auth through orders, notifications and dashboards. Import it with an environment from `postman/environments/` (`local` or `production`) and set `baseUrl` to the API you are testing.

## Deployment

The `Dockerfile` builds a production image with PHP 8.4 and `pdo_pgsql`. On every container start it runs `php artisan migrate --force` before starting the server, so pending migrations are applied to the production database automatically. If `RUN_SEEDERS` is `true`, it also runs `php artisan db:seed --force`.

The image does not run `php artisan config:cache`, because some app code calls `env()` directly, and those calls return nothing once the config is cached.
