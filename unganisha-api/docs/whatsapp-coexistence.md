# WhatsApp Business Coexistence

Connects Moinfotech's WhatsApp Business app number (+255 689 011 111) to MoBilling via the
WhatsApp Cloud API in **coexistence** mode: the number stays on the phone app, MoBilling gets a
copy of every message, and (if the owner allows it during onboarding) up to 180 days of past
1:1 chats are imported once.

Built 2026-12-25. API details verified against Meta's current Embedded Signup docs that day;
Meta's docs move, re-check before relying on anything below long after this date.

## 1. Manual steps on the Meta dashboard (the owner does these, not code)

1. **Become a Tech Provider or Solution Partner** (App dashboard > Use cases > Connect on
   WhatsApp > *Become Tech Provider*). Without this, the "connect an existing WhatsApp Business
   app account" option never appears during Embedded Signup.
2. **Facebook Login for Business > Settings > Client OAuth settings**: enable Client OAuth
   login, Web OAuth login, Enforce HTTPS, Embedded Browser OAuth Login, Login with the
   JavaScript SDK. Add `https://mobilling.co.tz` to Allowed domains and Valid OAuth redirect URIs.
3. **Facebook Login for Business > Configurations > Create**: login variation "WhatsApp
   Embedded Signup" (or the "...With 60 Expiration Token" template). WhatsApp assets only,
   permissions `whatsapp_business_management` + `whatsapp_business_messaging`. Save the
   **Configuration ID** -> `META_ES_CONFIG_ID`.
4. **WhatsApp > Configuration > Webhooks**: Callback URL `https://mobilling.co.tz/api/whatsapp/webhook`
   (note the `/api` prefix -- every MoBilling route is under it), Verify token = `WA_WEBHOOK_VERIFY_TOKEN`'s
   value. Subscribe: `messages`, `account_update`, `history`, `smb_app_state_sync`, `smb_message_echoes`.
5. **App settings > Basic**: copy the App Secret -> `META_APP_SECRET`. Never commit it.
6. **Publish the app** (mode: Live) once ready -- an unpublished app only delivers test webhooks.
7. On the phone: back up chats (Settings > Chats > Chat backup), update WhatsApp Business to
   2.24.17+.

## 2. Env vars (unganisha-api/.env)

Already present (generated/placeholders as of 2026-12-25 -- fill in the blanks from step 1):

```
META_APP_ID=1157128927106231
META_APP_SECRET=              # from step 1.5 -- BLANK until the owner fills it in
META_ES_CONFIG_ID=            # from step 1.3 -- BLANK until the owner fills it in
META_GRAPH_VERSION=v27.0
WA_WEBHOOK_VERIFY_TOKEN=      # already generated; also enter this exact value in step 1.4
```

The business access token is encrypted at rest with Laravel's own encrypter (`'encrypted'`
cast on `whatsapp_accounts.access_token`, keyed by `APP_KEY`) -- no separate token-encryption
key to manage.

## 3. What was built

- Migrations/models: `whatsapp_accounts`, `whatsapp_messages`, `whatsapp_webhook_log`,
  `whatsapp_ad_campaign_map` (maps a click-to-WhatsApp ad id to a campaign).
- `GET/POST /api/whatsapp/webhook` (`WhatsappWebhookController`, public): GET answers Meta's
  verification challenge; POST checks `X-Hub-Signature-256` (HMAC-SHA256 of the raw body with
  `META_APP_SECRET`), stores the raw payload in `whatsapp_webhook_log`, and queues
  `App\Jobs\Whatsapp\ProcessWhatsappWebhookPayload` to parse it (a history chunk can hold
  thousands of messages -- never parse inline before answering Meta).
- The job fans out by `changes[].field`: `messages` (inbound + delivery/read statuses),
  `smb_message_echoes` (outbound from the phone app), `smb_app_state_sync` (contacts
  added/edited on the phone -- upserted into the CRM, never deleted from it),
  `history` (imported past chats, `is_history=1`), `account_update` (disconnect/reconnect).
  Every message is matched or linked to a `WhatsappContact` by phone
  (`App\Services\Whatsapp\WhatsappMessageLinker`), creating a new lead if none exists --
  this is what makes a campaign self-populate from real ad traffic.
- `Admin\WhatsappConnectController` (`/api/admin/whatsapp/*`, `super_admin` only): `GET
  connection` (status + the public app_id/config_id the frontend needs), `POST es-log` (logs
  every Embedded Signup postMessage event for support), `POST es-complete` (exchanges the
  signup code for a token, resolves waba_id/phone_number_id for both the v4 `data.waba_id` and
  v5 `data.messaging_account_ids[0]` session shapes, subscribes the app to the WABA, confirms
  `is_on_biz_app`, and runs both one-time syncs -- contacts then history).
- `Admin\WhatsappAdCampaignMapController`: small CRUD for the ad-id -> campaign mapping.
- Frontend: `/admin/whatsapp-connect` (mobilling-ui) -- loads the Facebook JS SDK, a "Connect"
  button that launches `FB.login()` with the Embedded Signup config, and the ad-campaign-map
  table. Linked from the admin sidebar.
- `WhatsappContactController::index()` now also returns `last_inbound_at`/`last_outbound_at`
  per contact (max `wa_timestamp` from `whatsapp_messages`, by direction) -- "who's waiting"
  without opening WhatsApp Web.
- MCP: `get_whatsapp_messages(contact_id|phone, limit)`; `list_whatsapp_contacts` gained
  `awaiting_reply`/`awaiting_reply_only` computed from those two timestamps.

## 4. What is NOT done / can't be tested yet

- `META_APP_SECRET` and `META_ES_CONFIG_ID` are blank -- steps 1.1-1.5 above have to happen
  first. Until then, `/admin/whatsapp-connect` shows "not configured" and the webhook rejects
  every request (no secret = no valid signature, by design).
- The real Embedded Signup flow, the code exchange, the one-time syncs, and real webhook
  delivery all need that Meta-side setup -- none of this could be exercised end-to-end yet.
  The webhook's signature check and the job's payload parsing were verified with synthetic,
  self-signed payloads shaped like Meta's documented examples; real traffic may still reveal
  a field-name surprise (the docs for `account_update`'s exact shape, in particular, were not
  fully confirmed against Meta's current pages).
- No UI message-thread view on the Contacts page yet (deferred -- the MCP tool was the
  stated priority: reading history without WhatsApp Web).
- No backfill: auto-linking/contact-creation only applies to traffic received *after* this was
  deployed, not retroactively to history already in the business's account before today.

## 5. Acceptance checklist (run once steps 1.1-1.7 and the env vars are filled in)

1. Webhook GET verification succeeds in the Meta dashboard.
2. `/admin/whatsapp-connect` shows the "connect an existing WhatsApp Business app account"
   option during signup; completing it stores `waba_id`/`phone_number_id` and both sync
   `request_id`s.
3. `GET /{phone_number_id}?fields=is_on_biz_app,platform_type` (done automatically by
   `es-complete`) returns `true` / `CLOUD_API`.
4. A real customer message creates a `direction=in` row; a reply typed on the office phone
   creates `direction=out, source=biz_app`.
5. A message from a click-to-WhatsApp ad carries `referral_json` and, once its ad id is mapped
   (admin page), attributes a new contact to the right campaign.
6. Replaying the same webhook body does not create duplicate messages (`wa_message_id` unique).
7. The phone app keeps working normally; WhatsApp Web can be re-linked afterward.
