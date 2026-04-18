# ZVO - Mailchimp Account

Adds a shortcode-based newsletter management panel for logged-in members:

- Shortcode: `[zvo_mailchimp_account]`
- Default audience source: Gravity Form `2`
- Data source for current status and hosted signup URL: Mailchimp audience connected through the existing Gravity Forms Mailchimp add-on

## What it does

- Looks up the logged-in user's WordPress email address in Mailchimp.
- Shows whether that address is currently `subscribed`, `pending`, `unsubscribed`, or missing from the audience.
- Lets subscribed users unsubscribe directly from the account page.
- Starts first-time signup directly from the account page and keeps the confirmation message inside the tab UI.
- Sends true re-subscribe cases to the Mailchimp hosted signup form, which matches Mailchimp's opt-in rules for unsubscribed contacts.

## Why the account tab no longer embeds Gravity Forms

Ultimate Member account tabs are rendered inside account-page markup that is not a stable place for a nested Gravity Forms submission flow. The plugin still reads the existing Gravity Forms Mailchimp connection as its source of truth for audience configuration, but the account tab itself now uses direct Mailchimp actions for safe in-tab subscribe and unsubscribe behavior.

## Setup

1. Activate the plugin.
2. Create a new Ultimate Member account tab, for example `Nieuwsbrief`.
3. Put `[zvo_mailchimp_account]` in that tab's content.
4. Save.

The plugin reads:

- `gravityformsaddon_gravityformsmailchimp_settings` for the Mailchimp access token and server prefix
- `{$wpdb->prefix}gf_addon_feed` for the active Mailchimp feed and audience ID

## Shortcode attributes

- `form_id`
  - Defaults to `2`
  - Used to find the active Gravity Forms Mailchimp feed and audience settings

Example:

```text
[zvo_mailchimp_account form_id="2"]
```

## Filters

- `zvo_mailchimp_account_form_id`
  - Override the default newsletter form ID
- `zvo_mailchimp_account_audience_id`
  - Hard-override the Mailchimp audience ID
- `zvo_mailchimp_account_http_timeout`
  - Override the Mailchimp HTTP timeout
- `zvo_mailchimp_account_cache_ttl`
  - Override the status cache TTL in seconds
- `zvo_mailchimp_account_allow_unsubscribe`
  - Disable the unsubscribe button if needed

## Notes

- The lookup key is the logged-in user's WordPress email address.
- If that email differs from the address subscribed in Mailchimp, the panel will report `not found`.
- This first version does not expose Mailchimp groups or interest categories yet.
