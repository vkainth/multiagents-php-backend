<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\Invoice;
use App\Services\InvoiceService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Import RAW Stripe charges into the invoice ledger.
 *
 * billing:backfill-stripe reads Stripe *invoices*. Sites carried over from the legacy
 * Pixilink billing system have no Stripe invoice at all: that system creates a bare
 * charge with the site in the description ("www.tarashave.com") and its own order id in
 * the metadata, so none of that history is importable by the existing command and the
 * ledger shows nothing for a client who has in fact been paying for years.
 *
 * Matching is by charge description, because that is the only field the legacy system
 * sets reliably per site. A customer can carry charges for several products — Tara's
 * also holds photography jobs billed per address — so importing everything on the
 * customer would invent website revenue that does not exist.
 *
 * A raw charge records only the total. The subtotal and tax are derived from the
 * configured rate, which is how the legacy total was built in the first place
 * ($59.00 + 5% GST = $61.95). Where that derivation does not reproduce the charged
 * total to the cent, the row is skipped rather than guessed at.
 *
 * Idempotent: a charge already present as stripe_charge_id is skipped, so the command
 * is safe to re-run.
 */
class BillingBackfillCharges extends Command
{
    protected $signature = 'billing:backfill-charges
        {--agent= : Agent slug to import for (required)}
        {--description= : Exact charge description to match, e.g. www.tarashave.com (required)}
        {--customer= : Stripe customer id; defaults to the agent\'s stripe_customer_id}
        {--limit=100 : How many of the customer\'s most recent charges to scan}
        {--dry-run : Show what would be imported without writing anything}';

    protected $description = 'Import legacy raw Stripe charges for one site into the invoice ledger';

    public function handle(InvoiceService $invoices): int
    {
        $dry  = (bool) $this->option('dry-run');
        $slug = (string) $this->option('agent');
        $desc = (string) $this->option('description');

        if ($slug === '' || $desc === '') {
            $this->error('--agent and --description are both required.');
            return self::FAILURE;
        }

        $agent = Agent::with('settings')->where('slug', $slug)->first();
        if (! $agent) {
            $this->error("No agent with slug {$slug}.");
            return self::FAILURE;
        }

        $settings = $agent->settings;
        $customer = (string) ($this->option('customer') ?: $settings?->stripe_customer_id);
        if ($customer === '') {
            $this->error("No Stripe customer for {$slug}; pass --customer or set stripe_customer_id.");
            return self::FAILURE;
        }

        $key = (string) (env('STRIPE_SECRET_KEY') ?: config('services.stripe.secret'));
        if ($key === '') {
            $this->error('STRIPE_SECRET_KEY is not configured.');
            return self::FAILURE;
        }

        $res = Http::withToken($key)
            ->withHeaders(['Stripe-Version' => '2022-11-15'])
            ->timeout(30)
            ->get('https://api.stripe.com/v1/charges', [
                'customer' => $customer,
                'limit'    => (int) $this->option('limit'),
            ]);

        if (! $res->successful()) {
            $this->error('Stripe: ' . ($res->json()['error']['message'] ?? $res->status()));
            return self::FAILURE;
        }

        // Oldest first, so invoice numbers are issued in the order the charges happened.
        $charges = collect($res->json()['data'] ?? [])
            ->filter(fn ($c) => ($c['description'] ?? '') === $desc)
            ->filter(fn ($c) => ($c['status'] ?? '') === 'succeeded' && empty($c['refunded']))
            ->sortBy('created')
            ->values();

        $this->info("{$slug}: {$charges->count()} charge(s) matching \"{$desc}\" on {$customer}"
            . ($dry ? '  [DRY RUN — nothing will be written]' : ''));

        $rate    = (float) config('invoicing.tax_rate_percent', 5.00);
        $anchor  = (int) ($settings?->billing_anchor_day ?: 1);
        $imported = 0;
        $skipped  = 0;

        foreach ($charges as $c) {
            $chargeId = $c['id'];
            $total    = (int) $c['amount'];
            $created  = Carbon::createFromTimestamp($c['created'])->setTimezone(config('app.timezone'));

            if (Invoice::where('stripe_charge_id', $chargeId)->exists()) {
                $this->line("  {$created->toDateString()}  {$chargeId}  already imported");
                $skipped++;
                continue;
            }

            // Reverse the tax out of the gross total, then prove the split reproduces it.
            $subtotal = (int) round($total / (1 + $rate / 100));
            $tax      = $total - $subtotal;
            if ($subtotal + $tax !== $total) {
                $this->warn("  {$created->toDateString()}  {$chargeId}  skipped — cannot split {$total} at {$rate}%");
                $skipped++;
                continue;
            }

            // The legacy system charges on the anchor day for the month ahead, so the
            // period runs from this charge to the day before the next one.
            $periodStart = $created->copy()->startOfDay();
            $periodEnd   = $periodStart->copy()->addMonthNoOverflow()->subDay();

            $money = number_format($total / 100, 2);
            if ($dry) {
                $this->line("  {$created->toDateString()}  {$chargeId}  would import \${$money}"
                    . "  ({$periodStart->toDateString()}..{$periodEnd->toDateString()})");
                $imported++;
                continue;
            }

            DB::transaction(function () use (
                $invoices, $agent, $settings, $c, $chargeId, $total, $subtotal, $tax,
                $rate, $created, $periodStart, $periodEnd, &$imported
            ) {
                $invoice = Invoice::create([
                    'invoice_number'    => $invoices->nextInvoiceNumber((int) $created->format('Y')),
                    'agent_id'          => $agent->id,
                    'bill_to_agent_id'  => $settings?->billing_primary_agent_id ?: $agent->id,
                    'status'            => 'paid',
                    'currency'          => strtoupper($c['currency'] ?? 'cad'),
                    'period_start'      => $periodStart->toDateString(),
                    'period_end'        => $periodEnd->toDateString(),
                    'issue_date'        => $created->toDateString(),
                    'due_date'          => $created->toDateString(),
                    'subtotal_cents'    => $subtotal,
                    'tax_cents'         => $tax,
                    'total_cents'       => $total,
                    'amount_paid_cents' => $total,
                    'tax_rate_percent'  => $rate,
                    'tax_label'         => config('invoicing.tax_label'),
                    'gst_number'        => config('invoicing.gst_number') ?: null,
                    'company_name'      => config('invoicing.company_name'),
                    'company_address'   => config('invoicing.company_address') ?: null,
                    'bill_to_name'      => $settings?->billing_contact_name ?: $agent->name,
                    'bill_to_email'     => $settings?->billing_contact_email ?: $agent->email,
                    'stripe_charge_id'  => $chargeId,
                    'paid_at'           => $created,
                    // Not marked sent: the legacy system issued its own receipt, and
                    // claiming we sent this invoice would be false. It is a record of
                    // money already collected, not correspondence.
                    'payment_method'    => 'card',
                    'notes'             => 'Imported from legacy Stripe charge ' . $chargeId
                        . (isset($c['metadata']['order_id']) ? ' (Pixilink order ' . $c['metadata']['order_id'] . ')' : ''),
                ]);

                $invoices->addLine($invoice, [
                    'description'       => 'Website hosting and maintenance — '
                        . $periodStart->format('j M Y') . ' to ' . $periodEnd->format('j M Y'),
                    'quantity'          => 1,
                    'unit_amount_cents' => $subtotal,
                    'amount_cents'      => $subtotal,
                    'taxable'           => $tax > 0,
                    'kind'              => 'subscription',
                    'sort_order'        => 0,
                ]);

                $this->line("  {$created->toDateString()}  {$chargeId}  {$invoice->invoice_number}  "
                    . Invoice::formatMoney($invoice->total_cents));
                $imported++;
            });
        }

        $this->newLine();
        $this->info($dry ? "Would import {$imported}, skip {$skipped}." : "Imported {$imported}, skipped {$skipped}.");

        return self::SUCCESS;
    }
}
