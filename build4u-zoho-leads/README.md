# Build4U Zoho Leads

An independent WordPress plugin (no theme dependency) that renders a common lead form, stores every lead in wp-admin, and syncs it to **Zoho CRM API v8**.

## Shortcode

```
[build4u_lead_form]
```

Optional attributes: `title`, `intro`, `button`, `class`, `id`.
Example: `[build4u_lead_form title="Start a project enquiry" button="Submit Now"]`

Aliases also work: `[b4u_lead_form]`, `[b4lz_lead_form]`.

## Form fields

| Field | Required |
| --- | --- |
| Full Name | ✅ Yes |
| Phone / WhatsApp Number | ✅ Yes |
| Email Address | Optional |
| Business / Company Name | Optional |
| Which services are you interested in? (Website Development, WhatsApp Business API, SEO, Social Media Marketing, Email Marketing, Not Sure Yet) | ✅ Yes — select all that apply |
| Tell Us Your Requirements | Optional |
| **Submit Now** | — |

Styling mirrors the Build4U theme Contact page form card (white soft-3D card, `#EEF4FA` inset fields, blue chip selectors, gradient submit button, 10px radius) but is fully self-contained — the plugin works with any theme.

## How a submission flows

1. Visitor submits (AJAX, or a plain POST if JavaScript is off).
2. Server checks the nonce, honeypot field, per-IP rate limit, then validates and sanitises every field (service values are whitelisted).
3. reCAPTCHA is verified server-side when enabled.
4. The lead is **always saved first** in wp-admin under **Build4U Leads** (a private post type — not public, not in REST, not searchable). Visitor IPs are stored only as a salted hash.
5. The lead is synced to Zoho CRM. If Zoho is down or credentials changed, the lead stays `Pending`/`Failed` in wp-admin, retries automatically every 10 minutes (up to 10 automatic attempts), and can be resent manually from the lead screen.
6. Optional email notification to the admin for each new lead. CSV export is available from the settings screen.

## Installing

1. Zip the `build4u-zoho-leads` folder (or use the provided `build4u-zoho-leads.zip`).
2. **Plugins → Add New → Upload Plugin** → install → activate.
3. Go to **Build4U Leads → Settings & Zoho** and add the shortcode to your page.

Requires WordPress 6.0+ and PHP 7.4+.

## Zoho setup — Connect with Zoho (recommended)

The manual Refresh Token field has been replaced by a **Connect with Zoho** button. This uses Zoho's **Server-based Application** authorization-code flow; the Refresh Token is saved on the server automatically and is never shown in the browser.

1. Open the Zoho API Console for your data centre (India: `accounts.zoho.in`) and create a **Server-based Application**. Do not use only a Self Client for this one-click flow.
2. In **Build4U Leads → Settings & Zoho → 3 · Zoho CRM connection**, choose the matching data centre and save the application's **Client ID** and **Client Secret**.
3. Copy the **One-click Redirect URI** shown in the connection panel and register that exact URL (including its query parameters) in the Server-based Application.
4. Click **Connect with Zoho**, approve the Zoho consent screen, and return to the settings page. The panel should show **Connected**.
5. Request these scopes when prompted:
   - `ZohoCRM.modules.ALL` (create records in Leads/Contacts/Accounts/Deals/custom modules), plus
   - `ZohoCRM.settings.fields.READ` (powers the *Fetch fields from Zoho* helper).
6. In **4 · Module & field mapping**, select the module, click **Fetch fields from Zoho**, adjust the mapping, **Save settings**, then **Test Zoho connection**.

Access tokens expire after 1 hour; the plugin refreshes them automatically using the stored Refresh Token and caches the access token only in a short-lived server-side transient. **Disconnect** clears the plugin's saved Refresh/Access Tokens but does not revoke the grant in Zoho.

### Legacy Self Client helper

The existing grant-code exchanger and optional Access Token field remain available for backwards compatibility. They are not needed for the one-click Server-based Application flow. If you use the legacy helper, register its separate Redirect URI in your Self Client and generate a fresh authorization code immediately before exchanging it. Authorization codes are single-use; Zoho's CRM redirection-based flow documents a one-minute validity, while Self Client grant tokens can have a configured validity.

## Field mapping notes

- **Leads**: `First_Name` + `Last_Name` (the full name is split — a one-word name is sent whole as `Last_Name`, which Zoho requires), `Phone`, `Email`, `Company`, requirements → `Description`.
- **Contacts**: same as Leads, but no `Company` by default (Zoho Contacts links companies via the `Account_Name` lookup, which needs a record ID — map `map_company` only to a plain text/custom field).
- **Accounts**: company name (or full name) → `Account_Name`.
- **Deals**: `Company — Full Name` (or full name) → `Deal_Name`.
- **Services**: leave the services mapping blank (recommended) and the selected services are appended to the Requirements/Description text, so nothing is ever lost. Map services to your own field only if that field is a multi-select whose picklist values **exactly** match: `Website Development`, `WhatsApp Business API`, `SEO`, `Social Media Marketing`, `Email Marketing`, `Not Sure Yet`.
- **Lead Source / Lead Status / extra static fields**: sent only when you set both the Zoho field API name and value. Picklist values must exist in your Zoho organisation or Zoho rejects the record (`INVALID_DATA`).
- Mandatory layout fields in Zoho: if Zoho returns `MANDATORY_NOT_FOUND`, map the extra mandatory field (e.g. a required custom picklist via *Extra static fields*).

## reCAPTCHA

In **2 · reCAPTCHA**, enable v2 (checkbox) or v3 (invisible, score-based; default minimum score 0.5) and add matching keys from google.com/recaptcha/admin. The secret key is used only in the server-side verification request.

## Security

- Credentials (Client Secret, Refresh/Access Tokens, reCAPTCHA secret) live only in the server-side WordPress options, require `manage_options`, are never printed into any page (secret fields render blank with a “Saved” pill), never sent to the visitor’s browser, and are stripped from stored Zoho error messages.
- Forms are protected by a nonce, a honeypot field, per-IP rate limiting (10/hour), a 30-second duplicate guard, and strict server-side validation/sanitisation with length caps.
- Leads are private posts (`show_in_rest=false`, no archive, excluded from search). CSV export escapes spreadsheet formula injection.
- Uninstall removes credentials, settings, transients and the cron job. Stored leads are kept intentionally so lead data is never deleted by accident.

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| `401 / INVALID_TOKEN` | Data centre does not match where the Client/Refresh Token was created — pick the right data centre (or set the custom Accounts/API URLs), then Test connection. |
| `MANDATORY_NOT_FOUND` | A field your Zoho layout requires is not mapped — map it in section 4 (check the field’s *mandatory* marker after Fetch fields). |
| `INVALID_DATA` on a picklist | The static value (Lead Source/Status/extra fields) or mapped services value does not exist in your Zoho picklist — correct the value or leave services unmapped (they will go into Description). |
| Connect with Zoho fails | Check that you are using a Server-based Application, the matching data centre/Client Secret, and the exact One-click Redirect URI shown in the panel. |
| Legacy grant exchange fails | Grant codes are single-use — generate a fresh code in Zoho and exchange it immediately. The CRM redirection flow documents a one-minute validity; Self Client codes can have a configured validity. Make sure the legacy Redirect URI matches exactly. |
| Lead shows `Failed` | Open the lead in wp-admin to read the exact (sanitised) Zoho error, fix settings/mapping, then click **Resend to Zoho**. |

## Files

```
build4u-zoho-leads/
├── build4u-zoho-leads.php      bootstrap, activation, cron schedule
├── uninstall.php               removes credentials/settings/cron (keeps leads)
├── includes/
│   ├── class-settings.php      settings storage, sanitiser, admin screen, admin AJAX
│   ├── class-captcha.php       reCAPTCHA v2/v3 render + siteverify
│   ├── class-leads.php         private lead storage, admin list/meta boxes, CSV, retry cron
│   ├── class-zoho.php          Zoho CRM v8 OAuth + record create + payload builder
│   ├── class-zoho-connect.php  one-click Server-based OAuth connect/callback/disconnect
│   └── class-form.php          shortcode, validation, AJAX + no-JS submission
└── assets/
    ├── css/b4lz-lead-form.css  contact-form styling (self-contained)
    ├── css/b4lz-admin.css      admin styles + one-click connection panel
    ├── js/b4lz-lead-form.js    AJAX submit with graceful fallback
    └── js/b4lz-admin.js        presets, field fetcher, test, legacy grant exchanger
```
