# WhatsApp Template Send (manual)

A single-file WordPress plugin (mu-plugin) that sends **pre-approved WhatsApp template messages** from the WordPress admin panel via the official **WhatsApp Cloud API**.

It exists for the case where your main WhatsApp channel cannot start a conversation. 3CX, for example, is inbound-only — it can answer a customer who wrote first, but it cannot initiate. Business-initiated WhatsApp outside the 24-hour customer-service window is template-only per Meta policy. This plugin fills that gap: **send the template from WordPress, let 3CX keep handling the reply.**

It registers **no webhook**, so an existing WhatsApp integration (3CX, etc.) keeps receiving inbound messages.

## Features

- **Templates come from Meta.** The Send dropdown is populated from `GET /{waba_id}/message_templates?status=APPROVED` — no manual name typing, no typo errors.
- **Variables as fields.** A template with `{{1}}`, `{{2}}`, `{{3}}` renders three input boxes, with a live preview of the rendered message body.
- **Logs tab.** A lifetime counter ("Since install: N sent, M failed") plus a rolling history of the last 50 sends (time, result, phone, template, language, variable values) and a Clear-history button.
- **Pre-flight checks.** Empty `{{n}}` fields and malformed phone numbers are refused locally with a plain message instead of Meta's `(#132000)` JSON error.
- **Hide templates.** Meta seeds every WABA with sample templates (e.g. `hello_world`) that cannot be deleted. The Settings tab has a Hidden-templates list: one name per line, exact match, or a trailing `*` for a prefix match (`sample_*`).
- **Capability split.** `manage_options` (administrators) sees Settings, including the credentials. The grantable capability `wa_ts_send` allows a limited-rights user to reach **Send + Logs only**.
- **Masked token.** The access token is never rendered in full in the Settings form (`••••••••` + last 4 characters). Leaving the field untouched keeps the stored token.
- **Body-only sends.** Sends the `body` component. Templates with an image/document header or buttons will arrive without those populated.

## Requirements

- WordPress 6.0+ (tested on current versions), PHP 7.4+ (linted on 8.4).
- A WhatsApp Business Account (WABA) with at least one **Approved** template.
- A Meta system-user access token with:
  - `whatsapp_business_messaging` — to send
  - `whatsapp_business_management` — to list templates (without it the dropdown comes back empty with HTTP 400)

## Install

1. Copy `wa-template-send.php` to `wp-content/mu-plugins/` (create the folder if it does not exist — mu-plugins load automatically, no activation step). Alternatively `wp-content/plugins/` and activate it.
2. WP admin → **WhatsApp** → **Settings**:
   - **Phone Number ID** — Meta Business → WhatsApp Manager → Phone Numbers → click the number. Not the phone number itself.
   - **WABA ID** — WhatsApp Manager → account name at the top of the sidebar → Settings, or the long number in the WhatsApp Manager URL.
   - **Access token** — Business Settings → Users → System users → your user → Generate new token. Meta shows it once; copy immediately.
   - **Default language** — fallback only; each template carries its own language.
   - **Hidden templates** — optional.
3. **Send** tab: phone number (digits with country code), pick a template, fill the variable fields, Send.

### Verify the credentials before using the plugin

Open this in a browser with your values:

```
https://graph.facebook.com/v21.0/<WABA_ID>/message_templates?fields=name,language,status&access_token=<TOKEN>
```

JSON with templates = all three are right. Error text tells you which one is wrong:

| Error | Meaning |
|---|---|
| `Invalid OAuth access token` | token wrong or expired |
| `(#100) ... does not exist` | WABA ID wrong, or the system user is not assigned to that WhatsApp account |
| `(#200) ... permission` | token lacks `whatsapp_business_management` |

## Sending to a limited-rights user

| Capability | Who | Access |
|---|---|---|
| `manage_options` | administrators | Send, Logs, Settings |
| `wa_ts_send` | granted to a role or user | Send + Logs only; Settings hidden and blocked |

### What “role” and “capability” mean here

`wa_ts_send` is a **capability**, not a role. WordPress has no separate “group” concept — users have a role, and roles hold capabilities. Granting `wa_ts_send` adds it *on top of* whatever role the user already has; nothing is taken away.

A capability only appears in the WordPress UI once something holds it. `wa_ts_send` is not attached to any role by default, so it will not show in the roles list until you grant it — that is expected, not a bug.

### List the roles on your site

With wp-cli:

```
wp role list                       # slug + display name
wp cap list <role>                 # what that role can do
wp cap list <role> | grep -c manage_options   # 0 = cannot reach Settings anyway
wp user list --fields=ID,user_login,roles
wp user get <login> --fields=roles
```

Without shell:

- **Users → All Users** — the Role column shows each user’s role; the filter at the top lists every role.
- **User Role Editor** (plugin) → Users → User Role Editor → the “Select Role” dropdown lists all roles with slugs and user counts.
- **Members** (plugin) → Members → Roles — same list with capability counts.

In PHP:

```php
foreach ( wp_roles()->get_names() as $slug => $name ) {
    echo $slug . ' => ' . $name . "\n";
}
```

Note: the UI shows the label (“Shop Manager”) but the commands need the **slug** (`shop_manager`). `wp role list` prints both.

### Grant the capability

Role-level (everyone with that role, now and in the future):

```
wp cap add <role> wa_ts_send
```

User-level (sticks to that user regardless of role changes):

```
wp user add-cap <login> wa_ts_send
```

Other ways:

- **User Role Editor** → select the role → tick `wa_ts_send` → Update.
- **Members** → Roles → the role → tick `wa_ts_send`.
- One-time PHP (then remove the snippet; the capability persists in the database):

```php
add_action( 'init', function () {
    $role = get_role( 'store_admin' );   // the role slug
    if ( $role && ! $role->has_cap( 'wa_ts_send' ) ) {
        $role->add_cap( 'wa_ts_send' );
    }
} );
```

Do not grant `manage_options` — that exposes the Settings tab and the access token field.

## Template notes

- Template names: lowercase letters, digits, underscores only. They must match Meta exactly.
- The dropdown caches the template list for 10 minutes. After a template is approved in Meta, re-save Settings to force an immediate re-fetch.
- **Time-to-live (TTL)** is a template property (`message_send_ttl_seconds` in Meta's template API), set when the template is created or edited — not at send time. Utility templates allow 30 seconds to 12 hours. Undelivered messages that expire are still billed.
- Utility is the correct category for order-related requests. Promotional wording — "offer", "discount", "buy now" — gets a template reclassified as Marketing (higher price).
- A static text **header** with no variables works fine (it renders without a component being sent). A header with a variable, or a media header, would need the plugin extended.

## Logs semantics — read this

"Sent" in the Logs tab means **Meta accepted the request and returned a message id**. It is **not** delivery confirmation. Delivery and read receipts arrive as webhooks on Meta's side, and this plugin registers no webhook deliberately — so it never sees them. A `sent` row with a `wamid` is "accepted by Meta".

The lifetime counters (`wa_ts_count_sent` / `wa_ts_count_failed`) are separate WordPress options and are **not reset by Clear history**.

## Customising: turning the "no webhook" silence into delivery tracking

If you do want delivery status, registering a webhook is required — and it must point at whichever system should consume the inbound. With this plugin that would be WordPress itself (breaking an existing 3CX integration's inbound), or a separate endpoint that relays to both. Not provided here.

## Changelog

- **2.7** — `wa_ts_send` capability for Send+Logs (limited-rights user), Settings still `manage_options`; access token masked in the form.
- **2.6** — lifetime send counters (sent / failed) on the Logs tab; independent of the 50-entry history trim; Clear history does not reset them.
- **2.5** — pre-flight check: empty `{{n}}` fields refused with a plain message instead of Meta's `(#132000)`; phone length 10–15 digits enforced.
- **2.4** — Hidden templates list accepts a trailing `*` for prefix matching (`sample_*`); bare `*` ignored.
- **2.3** — Hidden templates list (Settings textarea, one name per line).
- **2.2** — header only: author line corrected.
- **2.1** — Logs tab: rolling history of the last 50 sends, Clear history button. Changelog block added to the file header.
- **2.0** — approved templates read from Meta, one input field per `{{n}}` variable, live body preview.

## Licence

MIT — see `LICENSE`.
