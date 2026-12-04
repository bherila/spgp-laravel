# Season Pass Group Purchase (SPGP)

A specialized Laravel application for coordinating group purchases of ski passes. This system manages seasons, pass types, and pass requests from users, ensuring everyone gets the group discount.

## Features

- **User Authentication**: Sign-in, passwords and passkeys belong to the identity provider embedded at `/auth` ([docs/embedded-auth.md](docs/embedded-auth.md)). People join by redeeming a season invite code there ([docs/season-codes.md](docs/season-codes.md)).
- **Season Management**: Admin control over pass seasons, deadlines, and pricing.
- **Season Q&A**: Users can ask questions about seasons in Markdown format. Admins can provide answers, and users can upvote helpful questions.
- **Pass Request Workflow**:
  - Users request passes for specific seasons.
  - Support for new requests and renewals.
  - Admin tracking of redemption codes and email notifications.
- **Promo Code Repository**: Admins import promo codes per season and country (USA / Canada). Auto-assign distributes available codes to matching pending pass requests oldest-first. Newly auto-assigned rows are automatically selected after the operation.
- **Dashboard Deadline Countdown**: Each active season card shows a live countdown (days / hours / minutes, updating every minute) to the final deadline. If the deadline is fewer than 3 days away, a warning is shown that promo codes will be fulfilled ASAP but may not arrive in time.
- **Admin Dashboard**: Comprehensive overview of all requests, with tools for bulk operations (assign codes, send emails, copy TSV, delete).
- **Email Logging**: Detailed history of all system-generated emails.

## Tech Stack

- **Backend**: Laravel 13 (PHP 8.5+)
- **Frontend**: React 19 with TypeScript
- **UI Components**: shadcn/ui + Radix UI primitives
- **Styling**: Tailwind CSS v4
- **Build**: Vite
- **Database**: MySQL/SQLite
- **Error Tracking**: Sentry (PHP + browser, enabled when `SENTRY_DSN` is set)

## Getting Started

The [pass request REST API and MCP guide](docs/pass-request-api.md) covers user/admin endpoints, OAuth setup, and client examples.

### Prerequisites

- PHP 8.5 or higher
- Composer
- Node.js 24 and the pnpm version pinned in `package.json`
- MySQL or SQLite

### Installation

1. **Clone the repository**
   ```bash
   git clone <repository-url>
   cd spgp/laravel
   ```

2. **Install dependencies**
   ```bash
   composer install
   pnpm install
   ```

3. **Configure environment**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   
   Update `.env` with your database credentials.

   To enable Sentry error tracking, set `SENTRY_DSN` in your `.env` file.
   When `SENTRY_DSN` is blank or not set, Sentry is disabled (PHP + JS).

4. **Run migrations**
   ```bash
   php artisan migrate --database=sqlite --no-interaction
   ```

   > **Note**: If your `.env` points to a production MySQL host, always pass `--database=sqlite` to avoid running against real data.

5. **Build assets**
   ```bash
   pnpm run build
   ```

### Development

Run the development server:
```bash
# Start Laravel server and Vite dev server concurrently
pnpm run dev
php artisan serve
```

Or use multiple terminals:
- Terminal 1: `php artisan serve`
- Terminal 2: `pnpm run dev`

## CLI Commands

### Add a person without an invite code

Add them in the identity provider's directory administration (`/auth/admin/users`, which `/admin/users`
redirects to) and grant them this application. Their first sign-in here creates the account.

### Application commands

| Command | Purpose |
|---|---|
| `spgp:sync-season-code-redemptions` | Record the seasons people redeemed at the identity provider. Scheduled every five minutes ([docs/season-codes.md](docs/season-codes.md)). |
| `spgp:move-invite-codes-to-provider --actor=<admin id> [--apply]` | One-time move of legacy codes still in use to the provider; a preview without `--apply` ([docs/season-codes.md](docs/season-codes.md)). |
| `spgp:check-auth-deployable` | Fail when the provider's signing keys would not survive a deploy ([docs/embedded-auth.md](docs/embedded-auth.md#deploys)). |
| `api:link-identity <user id> <subject>` | Link an account to a verified subject at the REST/MCP API's OAuth issuer ([docs/pass-request-api.md](docs/pass-request-api.md)). |

## Database Schema

The system uses several core tables:
- `users`: User accounts with `is_admin`, bound to the identity provider by `oauth_provider` and `oauth_subject`, with `agreement_accepted_at` for the confidentiality agreement.
- `seasons`: Definitions for different ski seasons and their deadlines.
- `season_pass_types`: Pricing and name definitions for passes within a season. Includes 6-tier pricing: (Group, Non-Group New, Non-Group Renewal) x (Early Spring, Late Spring/Summer).
- `questions`: User questions for seasons, with optional admin answers.
- `question_upvotes`: Tracks user upvotes on questions.
- `pass_requests`: Individual requests for passes, tracking passholder details and status.
- `promo_code_repository`: Imported promo codes per season and country.
- `invite_codes`, `invite_code_user`: legacy season invite codes from before codes moved to the identity provider, and who redeemed them. They admit nobody now, but the seasons they gave still count.
- `season_code_redemptions`: the seasons people redeemed through the identity provider's invite codes.
- `email_logs`: History of emails sent to users.
- `api_identity_links`: Accounts linked to the REST/MCP API's OAuth issuer.
- `auth_manager_*`: The embedded identity provider's own tables: people, sessions, invite codes and their redemptions.
- `auth_audit_log`: Package-owned audit log of authentication activity.

## Deployment

### Deployment Instructions

Production deploys run from `.github/workflows/deploy.yml` on pushes to `main` ([.github/workflows/README.md](.github/workflows/README.md)). By hand, the steps are:

1. **Upload Project Files**
   - Upload all project files to your server, excluding `node_modules/`, `vendor/`, and `.env`
   - Place files in a directory outside of `public_html`, e.g., `~/spgp/`

2. **Install Dependencies**
   ```bash
   cd ~/spgp
   composer install --no-dev --optimize-autoloader
   pnpm install
   pnpm run build
   ```

3. **Configure Environment**
   - Create `.env` and configure database, `APP_KEY`, and `APP_URL`

4. **Set Up Public Directory**
   - Copy `~/spgp/public/` contents to `~/public_html/`
   - Update `index.php` paths as needed

5. **Database Setup**
   ```bash
   php artisan spgp:check-auth-deployable
   php artisan migrate --force
   php artisan auth-manager:migrate --force --no-interaction
   ```

   The identity provider's signing keys and settings must be in place first ([docs/embedded-auth.md](docs/embedded-auth.md)).

6. **Set Permissions**
   ```bash
   chmod -R 775 storage bootstrap/cache
   ```

7. **Cache Configuration**
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```

8. **Scheduler**: run `php artisan schedule:run` every minute from cron. It reads season-code redemptions from the provider and runs the provider's own scheduled jobs.

## Initial Page Data

Blade shells embed the data needed for the first render with `<x-page-data :data="$pageData" />`. React reads it with `readPageData<T>()` from `@/lib/pageData`; the component also accepts a custom script ID for pages with multiple roots. JSON is escaped for an inert `application/json` script block, without executable inline assignments or changes to CSP.

Page controllers and refresh endpoints reuse the same queries or services. Initialize React state from the embedded payload and reserve AJAX for user actions, filter changes, pagination, and refreshes after mutations. Keep paginated data bounded and load Q&A details only on the selected season's Q&A page.

Use `apiRequest<T>()` from `@/lib/apiClient` for application AJAX calls. It sends JSON and same-origin session credentials, attaches CSRF tokens to mutations, and throws `ApiError` with HTTP status and Laravel validation errors. Pass request payloads through `json`, or use `body` for `FormData`; file uploads keep the browser's multipart boundary. Mutations that require a response payload should set `allowEmpty: false`. Requests are never retried automatically; uncertain mutation results ask users to check the outcome before submitting again. Authentication components retain their package-provided client.

Q&A renders Markdown separately from its editor. The editor loads only when an Ask, Edit, or Answer dialog opens; a controlled textarea keeps the draft editable while the editor loads or if its chunk cannot load.

## Date Handling

All dates are stored as **UTC**. The `SerializesDatesAsLocal` trait serializes every model date as an ISO 8601 string with timezone offset so the browser can convert to local time automatically.

Frontend date display uses shared helpers in `resources/js/lib/dateHelpers.ts`:

| Helper | Use for |
|---|---|
| `formatDateOnly` | `DATE` columns (no time): birth dates, `assign_code_date`, promo code dates |
| `formatDateTime` | `DATETIME`/`TIMESTAMP` columns: deadlines, `created_at`, login times |
| `getCountdown` | Human-readable time-until for deadlines |

Never use `toLocaleDateString()` or `toLocaleString()` directly — always use the shared helpers.

## Testing

See [TESTING.md](TESTING.md) for detailed instructions on running tests and troubleshooting common environment issues.

### Running Tests

```bash
# Run all PHP tests
php artisan test

# Run TypeScript/JavaScript tests
pnpm test
```

### Linting

```bash
# Run oxlint (type-aware)
pnpm lint

# Run oxlint (type-aware) and auto-fix issues
pnpm lint:fix

# Run TypeScript type-check
pnpm type-check
```

## License

Private - All rights reserved
