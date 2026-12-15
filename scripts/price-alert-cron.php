#!/usr/bin/env php
<?php
/**
 * Price Alert Cron — runs daily at 6 AM server time.
 * Scheduled in routes/console.php (daily 06:00 America/Vancouver).
 *
 * Bootstrap Laravel so we can use DB, Mail, config, etc.
 */

define('LARAVEL_START', microtime(true));

require __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';

$kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

$started = microtime(true);
echo "[price-alert-cron] Started at " . date('Y-m-d H:i:s') . "\n";

// ──────────────────────────────────────────────────────────────────────────────
// PASS 1: Detect price drops and clean up sold/terminated/expired alerts
// ──────────────────────────────────────────────────────────────────────────────

try {
    // Fetch all active alerts grouped by agent
    $alerts = DB::table('listing_alerts')
        ->where('active', 1)
        ->get();

    if ($alerts->isEmpty()) {
        echo "[price-alert-cron] No active alerts — done.\n";
        exit(0);
    }

    // Group alerts by agent_id for batched MLS queries
    $byAgent = [];
    foreach ($alerts as $alert) {
        $byAgent[$alert->agent_id][] = $alert;
    }

    $emailsQueued = 0;
    $alertsDeactivated = 0;

    foreach ($byAgent as $agentId => $agentAlerts) {
        $mlsNums = array_map(fn($a) => $a->mls_num, $agentAlerts);

        // Single batch query per agent — never one query per alert
        $listings = DB::connection('mysql_mlsr')
            ->table('mlsr_listings_master')
            ->whereIn('mlsnum', $mlsNums)
            ->select('mlsnum', 'status', 'listprice_2', 'address', 'subarea', 'city', 'mlsnum as mls_key')
            ->get()
            ->keyBy('mlsnum');

        // Fetch agent info (for building listing URLs and notification email)
        $agent = DB::table('agents')
            ->join('agent_settings', 'agents.id', '=', 'agent_settings.agent_id')
            ->where('agents.id', $agentId)
            ->select('agents.id', 'agents.slug', 'agent_settings.custom_domain', 'agent_settings.notification_email')
            ->first();

        if (!$agent) {
            echo "[price-alert-cron] Agent {$agentId} not found — skipping\n";
            continue;
        }

        // Build canonical listing URL base — mirrors agentCanonicalBase() in api.ts:
        //   1. custom_domain (non-empty)            → https://{custom_domain}/listing/{mls}
        //   2. slug in region-preview map            → https://website.pixilink.com/{region}/listing/{mls}
        //   3. default (e.g. randy)                  → https://southsurreywhiterock.com/listing/{mls}
        static $regionSlugMap = [
            'tricity'            => 'tricity',
            'saeed-farhani-ppqu' => 'burnaby',
            'sharene'            => 'sharene',
        ];
        $customDomain = !empty($agent->custom_domain) ? trim($agent->custom_domain) : null;
        if ($customDomain) {
            $listingBase = "https://{$customDomain}/listing";
        } elseif (isset($regionSlugMap[$agent->slug])) {
            $region      = $regionSlugMap[$agent->slug];
            $listingBase = "https://website.pixilink.com/{$region}/listing";
        } else {
            $listingBase = 'https://southsurreywhiterock.com/listing';
        }

        // Fetch user emails in one query for this agent's alert batch
        $userIds = array_unique(array_map(fn($a) => $a->user_id, $agentAlerts));
        $users = DB::table('users')
            ->whereIn('id', $userIds)
            ->select('id', 'email', 'first_name')
            ->get()
            ->keyBy('id');

        foreach ($agentAlerts as $alert) {
            $listing = $listings->get($alert->mls_num);

            // Listing missing from MLS entirely — orphan cleanup
            if (!$listing) {
                DB::table('listing_alerts')
                    ->where('id', $alert->id)
                    ->update(['active' => 0, 'updated_at' => now()]);
                $alertsDeactivated++;
                echo "[price-alert-cron] Orphan alert deactivated: mls={$alert->mls_num} user={$alert->user_id}\n";
                continue;
            }

            $status = strtolower(trim($listing->status ?? ''));

            // Sold, Terminated, or Expired — deactivate silently (no email)
            if (in_array($status, ['sold', 'terminated', 'expired', 'cancelled'])) {
                DB::table('listing_alerts')
                    ->where('id', $alert->id)
                    ->update(['active' => 0, 'updated_at' => now()]);
                $alertsDeactivated++;
                echo "[price-alert-cron] Listing {$alert->mls_num} is {$status} — deactivated alert {$alert->id}\n";
                continue;
            }

            // Price drop detection: compare numeric listprice_2 to alerted_at_price
            $currentPrice = (float)($listing->listprice_2 ?? 0);
            $alertedPrice = (float)($alert->alerted_at_price ?? 0);

            if ($currentPrice <= 0 || $alertedPrice <= 0) {
                continue; // Skip if price data is missing
            }

            if ($currentPrice < $alertedPrice) {
                $user = $users->get($alert->user_id);
                if (!$user || !$user->email) {
                    continue;
                }

                $dropAmount = $alertedPrice - $currentPrice;
                $dropPct    = round(($dropAmount / $alertedPrice) * 100, 1);
                $address    = trim(($listing->address ?? '') . ', ' . ($listing->city ?? ''));
                $listingUrl = "{$listingBase}/{$alert->mls_num}";
                $firstName  = $user->first_name ? " {$user->first_name}" : '';

                $oldFmt = '$' . number_format($alertedPrice, 0);
                $newFmt = '$' . number_format($currentPrice, 0);
                $dropFmt = '$' . number_format($dropAmount, 0);

                $subject  = "Price drop alert: {$address} reduced to {$newFmt}";
                $bodyHtml = buildPriceDropEmail(
                    name:       $firstName,
                    address:    $address,
                    oldPrice:   $oldFmt,
                    newPrice:   $newFmt,
                    dropAmount: $dropFmt,
                    dropPct:    $dropPct,
                    listingUrl: $listingUrl
                );

                // Queue the email
                DB::table('pending_emails')->insert([
                    'agent_id'   => $agentId,
                    'to_email'   => $user->email,
                    'subject'    => $subject,
                    'body_html'  => $bodyHtml,
                    'status'     => 'queued',
                    'attempts'   => 0,
                    'created_at' => now(),
                    'sent_at'    => null,
                ]);
                $emailsQueued++;

                // Update alerted_at_price so next run won't re-alert for same price
                DB::table('listing_alerts')
                    ->where('id', $alert->id)
                    ->update([
                        'alerted_at_price' => $currentPrice,
                        'updated_at'       => now(),
                    ]);

                echo "[price-alert-cron] Queued email: mls={$alert->mls_num} user={$alert->user_id} drop={$dropPct}%\n";
            }
        }
    }

    echo "[price-alert-cron] Pass 1 complete — emails_queued={$emailsQueued}, alerts_deactivated={$alertsDeactivated}\n";

} catch (\Throwable $e) {
    echo "[price-alert-cron] PASS 1 ERROR: " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
}

// ──────────────────────────────────────────────────────────────────────────────
// PASS 2: Drain pending_emails queue (cap at 30 per run)
// ──────────────────────────────────────────────────────────────────────────────

try {
    $pending = DB::table('pending_emails')
        ->where('status', 'queued')
        ->where('attempts', '<', 3)
        ->orderBy('created_at')
        ->limit(30)
        ->get();

    $sent  = 0;
    $failed = 0;

    // Get sender name/email from mail config
    $fromEmail = config('mail.from.address', 'noreply@pixilink.com');
    $fromName  = config('mail.from.name', 'Pixilink');

    foreach ($pending as $email) {
        DB::table('pending_emails')
            ->where('id', $email->id)
            ->increment('attempts');

        // Use PHP mail() with MIME headers — works with the server's exim/sendmail
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-type: text/html; charset=UTF-8\r\n";
        $headers .= "From: {$fromName} <{$fromEmail}>\r\n";
        $headers .= "Reply-To: {$fromEmail}\r\n";
        $headers .= "X-Mailer: Pixilink-PriceAlert/1.0\r\n";

        $ok = @mail($email->to_email, $email->subject, $email->body_html, $headers);

        if ($ok) {
            DB::table('pending_emails')
                ->where('id', $email->id)
                ->update(['status' => 'sent', 'sent_at' => now()]);
            $sent++;
            echo "[price-alert-cron] Sent to {$email->to_email}: {$email->subject}\n";
        } else {
            $attempts = $email->attempts + 1; // already incremented above
            $newStatus = $attempts >= 3 ? 'failed' : 'queued';
            DB::table('pending_emails')
                ->where('id', $email->id)
                ->update(['status' => $newStatus]);
            $failed++;
            echo "[price-alert-cron] Failed (attempt {$attempts}): {$email->to_email}\n";
        }
    }

    echo "[price-alert-cron] Pass 2 complete — sent={$sent}, failed={$failed}\n";

} catch (\Throwable $e) {
    echo "[price-alert-cron] PASS 2 ERROR: " . $e->getMessage() . "\n";
}

$elapsed = round(microtime(true) - $started, 2);
echo "[price-alert-cron] Finished in {$elapsed}s at " . date('Y-m-d H:i:s') . "\n";

// ──────────────────────────────────────────────────────────────────────────────
// Email template
// ──────────────────────────────────────────────────────────────────────────────

function buildPriceDropEmail(
    string $name,
    string $address,
    string $oldPrice,
    string $newPrice,
    string $dropAmount,
    float  $dropPct,
    string $listingUrl
): string {
    $nameHtml = htmlspecialchars($name);
    $addrHtml = htmlspecialchars($address);
    $year = date('Y');
    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f5f5f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f5;padding:32px 16px">
    <tr><td align="center">
      <table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,0.08)">
        <!-- Header -->
        <tr>
          <td style="background:#14213d;padding:28px 36px">
            <div style="font-size:20px;font-weight:800;color:#fff;letter-spacing:-0.5px">
              🔔 Price Drop Alert
            </div>
            <div style="font-size:13px;color:rgba(255,255,255,0.6);margin-top:4px">
              A listing you're watching just dropped in price
            </div>
          </td>
        </tr>
        <!-- Body -->
        <tr>
          <td style="padding:32px 36px">
            <p style="margin:0 0 20px;font-size:15px;color:#374151;line-height:1.6">
              Hi{$nameHtml},
            </p>
            <p style="margin:0 0 24px;font-size:15px;color:#374151;line-height:1.6">
              Good news — a listing on your watchlist just had its price reduced:
            </p>

            <!-- Listing card -->
            <div style="background:#f9fafb;border:1px solid #e5e7eb;border-radius:10px;padding:24px;margin-bottom:28px">
              <div style="font-size:17px;font-weight:700;color:#111827;margin-bottom:16px">
                {$addrHtml}
              </div>
              <table width="100%" cellpadding="0" cellspacing="0">
                <tr>
                  <td style="padding:8px 0;border-bottom:1px solid #e5e7eb">
                    <span style="font-size:13px;color:#6b7280">Previous Price</span>
                  </td>
                  <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;text-align:right">
                    <span style="font-size:13px;color:#6b7280;text-decoration:line-through">{$oldPrice}</span>
                  </td>
                </tr>
                <tr>
                  <td style="padding:12px 0;border-bottom:1px solid #e5e7eb">
                    <span style="font-size:15px;font-weight:800;color:#111827">New Price</span>
                  </td>
                  <td style="padding:12px 0;border-bottom:1px solid #e5e7eb;text-align:right">
                    <span style="font-size:20px;font-weight:900;color:#15803d">{$newPrice}</span>
                  </td>
                </tr>
                <tr>
                  <td style="padding:10px 0">
                    <span style="font-size:13px;color:#6b7280">You save</span>
                  </td>
                  <td style="padding:10px 0;text-align:right">
                    <span style="font-size:14px;font-weight:700;color:#dc2626">{$dropAmount} ({$dropPct}% off)</span>
                  </td>
                </tr>
              </table>
            </div>

            <!-- CTA -->
            <div style="text-align:center;margin-bottom:28px">
              <a href="{$listingUrl}"
                style="display:inline-block;background:#14213d;color:#fff;text-decoration:none;padding:14px 36px;border-radius:8px;font-size:15px;font-weight:700;letter-spacing:0.2px">
                View Listing →
              </a>
            </div>

            <p style="margin:0;font-size:13px;color:#9ca3af;line-height:1.7">
              You're receiving this because you saved a price alert for this listing.
              To stop alerts, visit the listing page and click "Alerts on" to turn them off.
            </p>
          </td>
        </tr>
        <!-- Footer -->
        <tr>
          <td style="background:#f9fafb;border-top:1px solid #e5e7eb;padding:20px 36px;text-align:center">
            <p style="margin:0;font-size:12px;color:#9ca3af">
              &copy; {$year} Pixilink. All rights reserved.
            </p>
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
}
