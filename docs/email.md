# Email delivery

Pegwork > Email (administrators, `manage_options`) chooses how the site sends every email that goes through `wp_mail()`: Pegwork's form notifications and confirmations, automation emails, and other plugins' mail. Design: `docs/email-delivery-design.md`.

Out of the box nothing changes: **WordPress default** sends through the web server. That mail is not signed for your organization's domain, so it often fails SPF, DKIM and DMARC checks and lands in spam or disappears. Pick one of the other methods to send through your own email account.

| Method | Best for | What you need |
|---|---|---|
| SMTP | Any provider with SMTP; Gmail with an app password | Server, username, password |
| Google sign-in | Google Workspace or Gmail | A free Google Cloud OAuth client (15 minutes, once) |
| Microsoft sign-in | Microsoft 365 or Outlook.com | A free Microsoft Entra app registration (15 minutes, once) |

After choosing, press **Save Changes**, then use **Send a test email** on the same screen. The result shows the provider's own error text when something is wrong. `wp pegwork mail test you@example.org` does the same from the command line.

## Sender

- **From address**: leave empty to keep WordPress's default (`wordpress@your-site`). With SMTP, use an address your server may send as. With Google and Microsoft, leave it empty to send as the connected account, or enter a send-as alias the account is allowed to use (Gmail: Settings > Accounts > Send mail as; Microsoft 365: Send As permission). Anything else fails (Microsoft) or is replaced by the account address (Google).
- **From name**: replaces WordPress's default name `WordPress`.
- **Use this sender for every email**: off, a plugin that sets its own From keeps it and only WordPress's default sender is replaced; on, every email uses the sender above. Google and Microsoft always use it.

## SMTP

Choose **Provider**:

- **Gmail or Google Workspace** (`smtp.gmail.com`, port 587, STARTTLS). The username is the full address. The password is an **app password**: Google Account > Security > 2-Step Verification (must be on) > App passwords, create one named "Website" and paste the 16 characters. Workspace administrators can turn app passwords off; then use Google sign-in.
- **Outlook.com or Microsoft 365** (`smtp.office365.com`, port 587, STARTTLS). Microsoft is retiring password sign-in (Basic authentication) for SMTP, and many Microsoft 365 organizations already have SMTP AUTH turned off. Use Microsoft sign-in instead whenever you can.
- **Other SMTP server**: host, port, encryption (STARTTLS on 587 is usual; SSL/TLS on 465; None only for a trusted local relay), and whether to sign in.

## Google sign-in (Gmail API)

Pegwork sends with the Gmail API (`users.messages.send`, scope `gmail.send`: it can send as the account and do nothing else, such as read mail). You create the OAuth client in your own Google Cloud project, free.

The screen shows these steps as a checklist with the same links when **Google** is chosen.

1. Open Pegwork > Email, choose **Google**, and copy the **Redirect URI** shown with its Copy button (`https://your-site/wp-admin/admin-post.php`). The site must use https, or `http://localhost` for a test site.
2. [Create a project](https://console.cloud.google.com/projectcreate), such as "Website email", and make sure it is the selected project afterwards.
3. Open the [Gmail API page](https://console.cloud.google.com/apis/library/gmail.googleapis.com) and press **Enable**.
4. Open [Google Auth Platform](https://console.cloud.google.com/auth/overview) and press **Get started**. Audience: **Internal** if the sending account is in Google Workspace (no review, no expiry), otherwise **External**.
5. **External only**: on the [Audience page](https://console.cloud.google.com/auth/audience), set the publishing status to **In production**. See the trap below.
6. [Create the client](https://console.cloud.google.com/auth/clients/create): type **Web application**, and paste the Redirect URI under Authorized redirect URIs.
7. Copy the **Client ID** and **Client secret** (Google may show the secret only once) into Pegwork > Email, and press **Save Changes**.
8. Press **Sign in with Google**, choose the sending account and allow access. An unverified External app first shows "Google hasn't verified this app": choose Advanced > Go to (your app). That is expected for your own organization's accounts. If Google refuses the permission, add `https://www.googleapis.com/auth/gmail.send` on the [Data access page](https://console.cloud.google.com/auth/scopes) and sign in again.
9. The screen shows "Connected as ...". Send a test email.

**The Testing trap.** An External app left in **Testing** issues refresh tokens that expire after 7 days: sending stops a week later and the screen and Site Health say the connection needs signing in again. Publish the app (step 5) or use Internal (step 4). Publishing an unverified app is fine for your own accounts; Google limits unverified apps to 100 users, far more than one website needs.

Gmail sending limits apply (about 500 recipients a day for Gmail, 2,000 for Workspace).

Disconnect deletes the connection from the site and revokes it at Google.

## Microsoft sign-in (Microsoft Graph)

Pegwork sends with Microsoft Graph (`/me/sendMail`, delegated permission `Mail.Send`: it can send as the account and nothing else). You register the app in a Microsoft Entra directory, free. A Microsoft 365 organization already has one; for an Outlook.com account, a free Azure account provides one.

1. Open Pegwork > Email, choose **Microsoft**, and copy the **Redirect URI** (`https://your-site/wp-admin/admin-post.php`). The site must use https.
2. Go to <https://entra.microsoft.com/> > Applications (Identity > Applications) > App registrations > **New registration**:
   - Name: "Website email".
   - Supported account types: **Accounts in this organizational directory only** for a Microsoft 365 account in your organization; **Accounts in any organizational directory and personal Microsoft accounts** for Outlook.com (or a mix).
   - Redirect URI: platform **Web**, paste the Redirect URI from step 1.
   - Register.
3. On the app's Overview, copy the **Application (client) ID** and, for a single-organization app, the **Directory (tenant) ID**.
4. Certificates & secrets > Client secrets > **New client secret**, description "WordPress", expiry up to 24 months. Copy the secret's **Value** (not the Secret ID) now; it is shown only once. Note the expiry date: when it passes, sending fails until you create a new secret and paste it into Pegwork > Email.
5. API permissions > Add a permission > Microsoft Graph > **Delegated permissions**: tick `Mail.Send`, `offline_access`, `openid` and `email`. Add permissions. If your organization does not let users consent to apps, an administrator presses **Grant admin consent**.
6. In Pegwork > Email, paste the **Application (client) ID** and the **Client secret**, and set **Tenant**:
   - your Directory (tenant) ID for a single-organization app (step 2, first choice);
   - `common` for an app that accepts both work and personal accounts; `consumers` for Outlook.com accounts only; `organizations` for any work or school account.
   Press **Save Changes**.
7. Press **Sign in with Microsoft**, sign in as the sending account and accept.
8. The screen shows "Connected as ...". Send a test email.

Emails sent this way are saved in the account's Sent Items. Disconnect deletes the connection from the site; Microsoft has no way for a site to revoke it, so also remove the app at <https://account.microsoft.com/privacy/app-access> (Outlook.com) or <https://myapps.microsoft.com/> (work accounts).

Bcc: Graph's MIME send does not document Bcc delivery, so Pegwork sends messages that have Bcc recipients in Graph's JSON form (`bccRecipients`).

## Secrets

Passwords, client secrets and refresh tokens are encrypted in the database (`Pegwork\Api\Secrets`), with a key derived from the wp-config salts, so a database copy or backup alone does not reveal them. They are never sent back to the browser: a saved password field shows empty with "Saved (replace)"; leave it empty to keep the saved value.

- To use your own key instead of the salts, add `define( 'PEGWORK_SECRETS_KEY', '...' );` to wp-config.php with 32 random bytes in base64 (`php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`).
- Changing the salts or `PEGWORK_SECRETS_KEY` makes saved secrets unreadable. The screen and Site Health then ask you to enter them again (and to sign in again for Google or Microsoft).
- A secret can live in wp-config.php instead, which wins over a saved one; the field then shows "Set in wp-config.php": `PEGWORK_MAIL_SMTP_PASSWORD`, `PEGWORK_MAIL_GOOGLE_CLIENT_SECRET`, `PEGWORK_MAIL_MICROSOFT_CLIENT_SECRET`. Refresh tokens always come from signing in.

## Delivery log

The **Delivery log** tab lists every email from the last 30 days, newest first: time, recipients (To, Cc and Bcc), subject, method, result and error. The **Failed** filter shows only failures. Message text is never stored. When emails failed in the last 24 hours, Pegwork screens show a notice linking to the failed list.

- `wp pegwork mail log [--failed] [--limit=<n>]` lists the same rows; `wp pegwork mail status` shows the method, sender, connection, problems and 24-hour counts.
- The `pegwork_mail_log_days` filter changes retention; 0 turns logging off. A daily cron (`pegwork_mail_log_prune`) deletes older rows.
- Tools > Export Personal Data and Erase Personal Data include the log rows sent to the person's address.
- Uninstalling Pegwork drops the log table and deletes the settings and secrets.

## Site Health

Tools > Site Health shows **Pegwork email delivery**:

- critical when the chosen method cannot send (a missing or unreadable secret, a Google or Microsoft connection that needs signing in again) or the last 5 emails all failed;
- recommended when the site uses WordPress default and no other plugin configures email;
- good otherwise.

There is no automatic fallback to WordPress default when a provider fails: that mail would fail alignment without anyone noticing. Failed emails are logged and `wp_mail()` returns false, so callers with retries (automation email steps) retry them.
