# Email delivery design

Status: approved 2026-12-11 (owner chose "build it in" over relying on FluentSMTP; main session approves the design). Ships in Pegwork 0.5.0 and in BarnCRM for WordPress through its merge of Pegwork.

## 1. Goal and what breaks without it

Every Pegwork email (form notifications and confirmations, automation emails, later BarnCRM receipts and acknowledgments) goes through `wp_mail()`. On most hosts that means PHP `mail()` from the web server: the message is not signed for the organization's domain, fails SPF/DKIM/DMARC alignment and lands in spam or is dropped, and nothing in WordPress shows that it failed. Organizations on Google Workspace, Gmail, Microsoft 365 or Outlook.com need mail sent through their own provider, and staff need to see what was sent and what failed.

Baseline rejected: a separate SMTP plugin (FluentSMTP) works with `wp_mail()` unchanged, but is a second plugin to install and keep updated, and Pegwork could not show delivery status in its own screens. Owner decision 2026-12-11: build it in.

## 2. Scope

- One settings screen, Pegwork > Email (`manage_options`), choosing one transport:
  1. WordPress default (no change; current behavior, the default after upgrade).
  2. SMTP, with presets: Gmail or Google Workspace (`smtp.gmail.com`, 587, STARTTLS, app password), Outlook.com or Microsoft 365 (`smtp.office365.com`, 587, STARTTLS), Other (host, port, encryption none/STARTTLS/SSL, authentication on/off, username, password). The Microsoft preset says Microsoft is retiring password sign-in for SMTP and points to Microsoft sign-in.
  3. Google sign-in: Gmail API `users.messages.send`, OAuth 2.0 with scope `https://www.googleapis.com/auth/gmail.send` plus `openid email`.
  4. Microsoft sign-in: Microsoft Graph `POST /me/sendMail`, OAuth 2.0 (v2 endpoint, tenant `common`, `organizations`, `consumers` or a tenant ID) with scopes `offline_access https://graph.microsoft.com/Mail.Send openid email`.
- From name and From address (with "Use for every email"; off keeps a plugin's own From when it sets one). For Google and Microsoft the From address is the connected account (or a send-as alias the provider allows); the screen says so.
- Send a test email (to any address; shows success or the provider's error text).
- Delivery log: last 30 days of sent and failed emails (time, to, subject, transport, result, error), a "Failed" filter, and a dashboard-style notice on Pegwork screens when emails failed in the last 24 hours.
- Site Health: transport configured but unusable (missing secret, connection needs signing in again, last 5 sends failed) is critical; WordPress default with no SPF-friendly setup is a recommendation pointing to Pegwork > Email.
- WP-CLI: `wp pegwork mail test <to>`, `wp pegwork mail status`, `wp pegwork mail log [--failed] [--limit=<n>]`.
- Docs `docs/email.md`: step-by-step setup for each transport, including creating the free Google Cloud OAuth client and the Microsoft Entra app registration, the exact redirect URI to paste, and the Google "Testing" trap (below).

Out: bulk or marketing email, open/click tracking, queueing and automatic retry inside `wp_mail()` (callers that need retry already have it: automation step retries; BarnCRM Jobs), storing message bodies, a "send through WordPress default if the provider fails" fallback (it would send mail that fails alignment without anyone noticing).

## 3. How sending works

- All transports keep `wp_mail()` as the single entry point, so every existing caller, `wp_mail_failed` and `wp_mail_succeeded` work unchanged.
- SMTP: `phpmailer_init` sets `isSMTP()`, host, port, `SMTPSecure`, `SMTPAuth`, username, password, `SMTPAutoTLS`, timeout 15 s.
- Google and Microsoft: on `pre_wp_mail` (runs before `wp_mail()` creates its mailer; return null so `wp_mail()` continues), when the global `$phpmailer` is not already Pegwork's, replace it with `Pegwork\Mail\Mailer`, a subclass of `WP_PHPMailer` when that class exists (WordPress 6.8 and later), else of `PHPMailer\PHPMailer\PHPMailer` (6.7). `phpmailer_init` sets `$phpmailer->Mailer = 'pegworkapi'`; PHPMailer's `postSend()` then calls `pegworkapiSend( $header, $body )`, which builds the full MIME message (headers including To, Cc, Subject, plus a Bcc header added explicitly, since PHPMailer leaves Bcc out of headers for custom mailers) and posts it:
  - Gmail: `POST https://gmail.googleapis.com/gmail/v1/users/me/messages/send`, JSON `{ "raw": base64url(MIME) }`. Gmail delivers to Bcc from the raw header and strips it.
  - Graph: `POST https://graph.microsoft.com/v1.0/me/sendMail`, `Content-Type: text/plain`, body base64(MIME). Verify Bcc delivery with Graph's MIME send during the build (recorded payload test plus the docs); if Graph does not honor a Bcc header in MIME, send the JSON message form for messages with Bcc.
  - Errors throw `PHPMailer\PHPMailer\Exception` with the provider's message, so `wp_mail()` returns false and fires `wp_mail_failed`.
- HTTP through `wp_remote_post()` (timeout 15 s), no SDKs, no new libraries.
- Access tokens: refreshed with the refresh token when missing or within 60 s of expiry, cached in a transient (not autoloaded) for `expires_in - 60` s. Microsoft may return a new refresh token on refresh: store it. `invalid_grant` marks the connection "needs signing in again" (Site Health critical, screen notice) and fails the send.

## 4. Connecting an account (OAuth 2.0 authorization code with PKCE)

- The screen shows the redirect URI to register: `admin-post.php?action=pegwork_mail_oauth` (absolute URL from `admin_url()`), client ID and client secret fields (Microsoft also tenant).
- "Sign in with Google" / "Sign in with Microsoft" (POST with nonce) stores `state` (32 random bytes) and the PKCE verifier in a 10-minute user transient and redirects to the provider (Google adds `access_type=offline&prompt=consent` so a refresh token is always returned).
- The callback checks the nonce-backed `state` and `manage_options`, exchanges the code, reads the account email from the `id_token` payload (received directly from the token endpoint over TLS, so no signature check is needed), stores the refresh token sealed, and redirects to the screen with a notice naming the connected account. "Disconnect" deletes the tokens (and calls Google's revoke endpoint; Microsoft has no per-token revoke, so the screen links to the account's app permissions page).
- Google trap (docs and screen): an OAuth app left in "Testing" issues refresh tokens that expire after 7 days. Publish it "In production" (unverified apps work for the organization's own accounts with a warning screen), or use user type "Internal" on Google Workspace.

## 5. Secrets

- New `Pegwork\Api\Secrets` (API 0.5.0): `available()`, `seal( string $plain, string $context ): string`, `open( string $sealed, string $context ): ?string`. libsodium `crypto_secretbox` (PHP bundles it; WordPress ships `sodium_compat`), per-context key `sodium_crypto_generichash( $context, $master )`.
- Master key: wp-config constant `PEGWORK_SECRETS_KEY` (32 bytes, base64) when defined; otherwise derived from the wp-config salts (`SECURE_AUTH_KEY . SECURE_AUTH_SALT` through `sodium_crypto_generichash`), so a database copy or backup alone never reveals a secret and no wp-config edit is needed to start. Changing the salts or the constant makes stored secrets unreadable: the screen then asks for them again (Site Health says why). This replaces BarnCRM Milestone C's "refuse to save without the constant" rule (same API; C design updated).
- Each secret may instead come from a wp-config constant, which then wins and the field shows "Set in wp-config.php": `PEGWORK_MAIL_SMTP_PASSWORD`, `PEGWORK_MAIL_GOOGLE_CLIENT_SECRET`, `PEGWORK_MAIL_MICROSOFT_CLIENT_SECRET`. Refresh tokens are always sealed options (they come from the sign-in).
- Secrets never reach the browser: password fields render empty with "Saved (replace)" and keep the stored value when left empty.

## 6. Storage

- Option `pegwork_mail` (autoloaded, no secrets): `transport`, `from_email`, `from_name`, `force_from`, `smtp` { `preset`, `host`, `port`, `encryption`, `auth`, `username` }, `google` { `client_id`, `account` }, `microsoft` { `client_id`, `tenant`, `account` }, `status` { `needs_signin`, `last_error`, `last_error_at` }.
- Option `pegwork_mail_secrets` (not autoloaded): sealed `smtp_password`, `google_client_secret`, `google_refresh`, `microsoft_client_secret`, `microsoft_refresh`.
- Table `{prefix}pegwork_mail_log` (dbDelta on `plugins_loaded`, option `pegwork_mail_log_db_version`): `id`, `created_at` (UTC), `to_addresses` (text, comma list incl. Cc and Bcc), `subject` (varchar 255), `transport`, `status` (`sent`, `failed`), `error` (text), `source` (varchar 64, from filter `pegwork_mail_source`, default empty). Written on `wp_mail_succeeded` and `wp_mail_failed`, so it logs every transport including WordPress default. Indexes `created_at`, `status`.
- Retention: daily cron `pegwork_mail_log_prune` deletes rows older than 30 days (filter `pegwork_mail_log_days`; 0 turns logging off). Privacy: personal data exporter and eraser by recipient address; uninstall drops the table and both options.

## 7. Security

- Settings save and every action: nonce plus `manage_options`; the OAuth callback validates `state` against the user transient and rejects reuse.
- Host and URLs: SMTP host is validated as a hostname; provider URLs are fixed constants, never from settings.
- Log screen escapes all output; subjects and addresses are stored raw and escaped on display.
- No secret, token or full error body containing a token is logged; provider error messages are trimmed to the `error_description`/`message` fields.

## 8. Tests

- PHPUnit: settings sanitizing and secret handling (constants win, empty keeps stored, never echoed); Secrets seal/open per context and key change; SMTP `phpmailer_init` configuration; Google and Microsoft sends with recorded responses through `pre_http_request` (success, 401 then refresh then success, `invalid_grant` marks needs sign-in, provider error text reaches `wp_mail_failed`); MIME contains To, Cc, Subject, Bcc as required; mailer swap on 6.7-style and 6.8+ classes; OAuth callback (bad state, reused state, success stores sealed refresh token and account); log rows for sent and failed; prune; privacy export and erase; Site Health results; CLI.
- E2E: Email screen by keyboard (choose SMTP preset, save, fields keep values, secrets not in the page), test email against the e2e mail catcher (`pegwork-e2e-*` mu-plugin that short-circuits `pre_wp_mail` for the test run), log screen filter, axe at 1280 and 782 px.
- The full suite stays green on WordPress 6.7 and latest.

## 9. API and versions

- Pegwork API 0.5.0 adds `Secrets` and `Mail::transport(): string`, `Mail::log( array $args ): array` (read), filter `pegwork_mail_source`, filter `pegwork_mail_log_days`. Plugin 0.5.0.
- BarnCRM for WordPress gets it by merging Pegwork `main` into `develop`; its API 0.5.0 already lists Milestone A additions, and the merge adds these.

## 10. Build plan

One branch `email-delivery`, one pull request (Pegwork's public repo, normal CI):
1. Secrets, settings screen with WordPress default and SMTP, test email, log table and screen, Site Health, CLI, docs.
2. Google and Microsoft transports, OAuth connect and disconnect, docs for app setup.
Release as Pegwork 0.5.0 together with the forms stability work (branch `forms-stability`).
