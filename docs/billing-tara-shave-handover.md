# Tara Shave — billing handover from the legacy Pixilink cron

Status as at **2026-11-17**: history imported, forward billing **deliberately OFF**.

## Why it is off

The legacy Pixilink cron (**order 139430**) is still charging her card $61.95 CAD on
the 17th of each month. `billing:run-monthly` runs from cron **daily at 06:00** and it
issues *and charges*, so switching our side on while the old cron runs would take two
payments for the same month from a live client.

Billing is therefore switched off at the single gate that matters:
`BillingRunMonthly::billableAgents()` selects on `billing_monthly_cents > 0` and nothing
else, so `billing_monthly_cents = NULL` makes her categorically unbillable regardless of
any date field. This is not relying on `billing_starts_on`, which only holds while that
date happens to be right.

## Current state

| Field | Value | Why |
|---|---|---|
| `stripe_customer_id` | `cus_61v8ujfrwjtI7L` | Customer carrying the website charge. Her *other* customer, `cus_UsBb0n7GweoD37`, holds booking-engine pre-auths and per-address photography jobs — not the website. |
| `billing_anchor_day` | `17` | Matches the legacy cycle, so periods line up on handover. |
| `billing_contact_name` / `_email` | Tara Shave / tara@tarashave.com | |
| `billing_monthly_cents` | `NULL` | **Off switch.** Agreed rate is **5900** ($59.00 + 5% GST = $61.95). |
| `billing_starts_on` | `NULL` | Set at activation, never before — a null here with a non-null amount would bill the current period immediately. |
| `billing_status` | `none` | |
| `billing_tier` | `NULL` | Only tiers are hub ($2,500) and personal ($150). Tagging $59 as "personal" would overstate MRR by $91 on the billing dashboard. Sharene's $100 is NULL for the same reason. |

## Ledger

46 legacy charges imported as paid invoices, **Jan 2023 – Oct 2026, $2,849.70**, each
carrying its `stripe_charge_id`. Imported with:

```
php artisan billing:backfill-charges --agent=tara-shave \
    --description=www.tarashave.com --limit=100 [--dry-run]
```

Idempotent on `stripe_charge_id`. Re-run it after the handover to pull in any further
legacy charges that land before the old cron is stopped.

Those invoices are intentionally **not** marked `sent_at`: the legacy system issued its
own receipts, and recording that we sent them would be false. They are evidence of money
collected, not correspondence.

## Activation — when the domain goes live

Do these in order. Step 1 is the one that prevents a double charge.

1. **Stop the legacy cron / order 139430** in the Pixilink platform. It is not visible
   from this server — `pixilink_360.order` is a four-column stub and `.subscriptions` is
   a newsletter list, so there is nothing here to disable.
2. Confirm the last legacy charge in Stripe and note the period it covers. A charge on
   the 17th covers the 17th to the 16th of the following month.
3. Set the start date to **the day after that period ends**, so there is neither an
   overlap nor an unbilled gap:

   ```sql
   UPDATE agent_settings
      SET billing_monthly_cents = 5900,
          billing_starts_on     = 'YYYY-MM-DD',   -- day after the last legacy period
          billing_status        = 'active'
    WHERE agent_id = 6;
   ```

4. Prove it before the cron does it for you:

   ```
   php artisan billing:run-monthly --dry-run                      # today: must skip her
   php artisan billing:run-monthly --period=YYYY-MM --agent=tara-shave --dry-run
   ```

   The first must say `skipped — billing starts …`; the second must say
   `would invoice $59.00 + GST`.

5. First live month, consider `--no-charge` so the invoice can be reviewed before her
   card is touched. From activation she starts receiving invoice emails with a PDF and
   payment link, which she has never had from us before — worth telling her.

## Related go-live items (not billing)

- `agent_settings.seo_noindex = 1` — the site is hidden from Google until this is cleared.
- `agent_settings.custom_domain` is NULL — tarashave.com is not attached yet.
