<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * LeadPipeline
 *
 * Centralised fire-and-forget CRM push for all lead form types.
 * Failures are caught and logged — they never prevent save or email.
 *
 * Usage:
 *   LeadPipeline::pushToFollowUpBoss($agent, $data);
 *   LeadPipeline::pushToGoHighLevel($agent, $data);
 *   LeadPipeline::pushToLofty($agent, $data);
 *
 * $data keys (all optional unless noted):
 *   name, first_name, last_name, email, phone, form_type,
 *   message, property_address, timeline, budget, preferred_date,
 *   source_url, listing_slug
 */
class LeadPipeline
{
    /**
     * Push lead to Follow Up Boss Events API.
     * Fires only when agent_settings.fub_enabled = true AND fub_api_key is set.
     */
    public static function pushToFollowUpBoss(
        \App\Models\Agent $agent,
        array $data
    ): void {
        $settings = $agent->settings;
        if (!$settings) return;

        $enabled = false;
        $apiKey  = null;
        try {
            $enabled = (bool) $settings->fub_enabled;
            $apiKey  = $settings->fub_api_key;
        } catch (\Throwable $e) {
            Log::warning('LeadPipeline: could not read FUB settings for agent ' . $agent->slug . ': ' . $e->getMessage());
        }

        if (!$enabled || !$apiKey) return;

        $fubTypeMap = [
            'w1'               => 'Showing Request',
            'w2'               => 'Home Evaluation',
            'w3'               => 'Mortgage Pre-Qualification',
            'w4'               => 'Quick Contact',
            'contact'          => 'General Inquiry',
            'ask'              => 'General Inquiry',
            'registration'     => 'New Registration',
            'market_subscribe' => 'General Inquiry',
        ];

        $name      = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));
        if (!$name) $name = $data['name'] ?? '';
        $parts     = explode(' ', trim($name), 2);
        $firstName = $parts[0] ?? '';
        $lastName  = $parts[1] ?? '';

        $email     = $data['email']      ?? null;
        $phone     = $data['phone']      ?? null;
        $formType  = $data['form_type']  ?? 'contact';
        $sourceUrl = $data['source_url'] ?? null;

        $person = [
            'contacted' => false,
            'firstName' => $firstName,
            'lastName'  => $lastName,
            'stage'     => 'Lead',
            'source'    => $agent->name . ' Website',
        ];
        if ($email)     $person['emails']    = [['value' => $email]];
        if ($phone)     $person['phones']    = [['value' => $phone]];
        if ($sourceUrl) $person['sourceUrl'] = $sourceUrl;

        $noteLines = [];
        if (!empty($data['message']))          $noteLines[] = $data['message'];
        if (!empty($data['property_address'])) $noteLines[] = 'Property: ' . $data['property_address'];
        if (!empty($data['timeline']))         $noteLines[] = 'Timeline: ' . $data['timeline'];
        if (!empty($data['budget']))           $noteLines[] = 'Budget: ' . $data['budget'];
        if (!empty($data['preferred_date']))   $noteLines[] = 'Preferred date: ' . $data['preferred_date'];
        if (!empty($data['listing_slug']))     $noteLines[] = 'Listing: /listing/' . $data['listing_slug'];
        if ($sourceUrl)                        $noteLines[] = 'Source: ' . $sourceUrl;

        $payload = [
            'source' => $agent->name . ' Website',
            'system' => 'website_api',
            'type'   => $fubTypeMap[$formType] ?? 'General Inquiry',
            'person' => $person,
        ];
        if (!empty($noteLines)) {
            $payload['note'] = implode("\n", $noteLines);
        }
        if (!empty($data['property_address'])) {
            $payload['property'] = ['street' => $data['property_address']];
        }

        try {
            $response = Http::withBasicAuth($apiKey, '')
                ->timeout(8)
                ->post('https://api.followupboss.com/v1/events', $payload);

            if (!$response->successful()) {
                Log::warning('LeadPipeline FUB push failed [' . $response->status() . '] agent=' . $agent->slug . ': ' . $response->body());
            }
        } catch (\Throwable $e) {
            Log::error('LeadPipeline FUB push error agent=' . $agent->slug . ': ' . $e->getMessage());
        }
    }

    /**
     * Push lead to GoHighLevel Contacts API.
     * Fires only when agent_settings.ghl_enabled = true AND ghl_api_key is set.
     * Guards for column existence — safe to deploy before GHL columns are added.
     */
    public static function pushToGoHighLevel(
        \App\Models\Agent $agent,
        array $data
    ): void {
        try {
            if (!Schema::hasColumn('agent_settings', 'ghl_enabled')
                || !Schema::hasColumn('agent_settings', 'ghl_api_key')
                || !Schema::hasColumn('agent_settings', 'ghl_location_id')) {
                return;
            }

            $selectCols = ['ghl_enabled', 'ghl_api_key', 'ghl_location_id'];
            if (Schema::hasColumn('agent_settings', 'ghl_source_label')) {
                $selectCols[] = 'ghl_source_label';
            }

            $row = \Illuminate\Support\Facades\DB::table('agent_settings')
                ->where('agent_id', $agent->id)
                ->select($selectCols)
                ->first();

            if (!$row || !$row->ghl_enabled || !$row->ghl_api_key || !$row->ghl_location_id) return;

            $sourceLabel = (!empty($row->ghl_source_label))
                ? $row->ghl_source_label
                : $agent->name . ' Website';

            $name      = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));
            if (!$name) $name = $data['name'] ?? '';
            $parts     = explode(' ', trim($name), 2);
            $firstName = $parts[0] ?? '';
            $lastName  = $parts[1] ?? '';
            $formType  = $data['form_type'] ?? 'contact';

            $sourceTypeTag  = !empty($data['source_type']) ? $data['source_type'] . '-gate' : null;
            $contactPayload = [
                'firstName'  => $firstName ?: null,
                'lastName'   => $lastName  ?: null,
                'email'      => $data['email'] ?? null,
                'phone'      => $data['phone'] ?? null,
                'locationId' => $row->ghl_location_id,
                'source'     => $sourceLabel,
                'tags'       => array_values(array_filter([$formType, $sourceTypeTag, 'website-lead'])),
            ];
            $ghlNoteLines = [];
            if (!empty($data['message']))       $ghlNoteLines[] = $data['message'];
            if (!empty($data['listing_id']))    $ghlNoteLines[] = 'Listing ID: ' . $data['listing_id'];
            if (!empty($data['building_slug'])) $ghlNoteLines[] = 'Building: ' . $data['building_slug'];
            if (!empty($data['subarea']))       $ghlNoteLines[] = 'Area: ' . $data['subarea'];
            if (!empty($data['property_type'])) $ghlNoteLines[] = 'Type: ' . $data['property_type'];
            if (!empty($data['min_beds']))      $ghlNoteLines[] = 'Min Beds: ' . $data['min_beds'];
            if (!empty($data['min_price']))     $ghlNoteLines[] = 'Min Price: $' . number_format((int) $data['min_price']);
            if (!empty($data['max_price']))     $ghlNoteLines[] = 'Max Price: $' . number_format((int) $data['max_price']);
            if (!empty($data['source_url']))    $ghlNoteLines[] = 'Source: ' . $data['source_url'];
            if (!empty($ghlNoteLines)) {
                $contactPayload['customField'] = [
                    ['key' => 'message', 'field_value' => substr(implode("\n", $ghlNoteLines), 0, 1000)],
                ];
            }
            $contactPayload = array_filter($contactPayload, fn($v) => $v !== null && $v !== '');

            // Tolerate either storage form. Keys are plaintext today, but a value
            // encrypted by an older cast must not silently break auth - pushToLofty
            // already does this; GHL did not.
            $ghlKey = $row->ghl_api_key;
            try { $ghlKey = decrypt($ghlKey); } catch (\Throwable $ignored) {}

            $response = Http::withToken($ghlKey)
                ->withHeaders(['Version' => '2021-07-28'])
                ->timeout(8)
                ->post('https://services.leadconnectorhq.com/contacts/', $contactPayload);

            if (!$response->successful()) {
                Log::warning('LeadPipeline GHL push failed [' . $response->status() . '] agent=' . $agent->slug . ': ' . $response->body());
            }
        } catch (\Throwable $e) {
            Log::error('LeadPipeline GHL push error agent=' . $agent->slug . ': ' . $e->getMessage());
        }
    }

    /**
     * Push lead to Lofty CRM.
     * Fires only when agent_settings.lofty_enabled = true AND lofty_api_key is set.
     * Guards for column existence — safe to deploy before Lofty columns are added.
     *
     * Docs: https://developer.lofty.com/guides/lead-management
     *
     * Flow:
     *   1. POST /v1.0/leads              — create lead (name, emails, phones, source)
     *   2. POST /v1.0/leads/{id}/inquiry — attach property inquiry (location, price, type)
     *   3. POST /v1.0/notes              — attach free-text note (message, form type, source URL)
     */
    /**
     * Push a lead to the agent's CRM once its phone has been OTP-verified.
     *
     * A lead is already pushed at account creation, BEFORE verification, so this is an
     * update, not a new contact. Both existing pushes are plain creates with no dedupe, so
     * re-using them here would hand the agent two records for one person.
     *
     * GHL: uses /contacts/upsert (not /contacts/) so the existing contact is matched on
     * email/phone within the location, and adds a `phone-verified` tag the agent can filter
     * and automate on.
     *
     * Lofty: /leads has no documented upsert, but it does dedupe. Measured against a
     * throwaway contact on the live account: posting the same person twice returned the
     * same leadId (1148647091080046) both times, so a repeat push updates one contact
     * rather than creating a second. Safe to re-push on verification.
     */
    public static function pushVerifiedLead(
        \App\Models\Agent $agent,
        array $data
    ): void {
        try {
            if (!Schema::hasColumn('agent_settings', 'ghl_enabled')
                || !Schema::hasColumn('agent_settings', 'ghl_api_key')
                || !Schema::hasColumn('agent_settings', 'ghl_location_id')) {
                return;
            }

            $row = \Illuminate\Support\Facades\DB::table('agent_settings')
                ->where('agent_id', $agent->id)
                ->select(['ghl_enabled', 'ghl_api_key', 'ghl_location_id'])
                ->first();

            if (!$row || !$row->ghl_enabled || !$row->ghl_api_key || !$row->ghl_location_id) return;

            $name  = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));
            if (!$name) $name = $data['name'] ?? '';
            $parts = explode(' ', trim($name), 2);

            $payload = [
                'firstName'  => ($parts[0] ?? '') ?: null,
                'lastName'   => ($parts[1] ?? '') ?: null,
                'email'      => $data['email'] ?? null,
                'phone'      => $data['phone'] ?? null,
                'locationId' => $row->ghl_location_id,
                'tags'       => array_values(array_filter([
                    'phone-verified',
                    'website-lead',
                    $data['form_type'] ?? null,
                ])),
            ];

            // Tolerate either storage form. Keys are plaintext today, but a value
            // encrypted by an older cast must not silently break auth - pushToLofty
            // already does this; GHL did not.
            $ghlKey = $row->ghl_api_key;
            try { $ghlKey = decrypt($ghlKey); } catch (\Throwable $ignored) {}

            $response = Http::withToken($ghlKey)
                ->withHeaders(['Version' => '2021-07-28'])
                ->timeout(8)
                ->post('https://services.leadconnectorhq.com/contacts/upsert', $payload);

            if (!$response->successful()) {
                Log::warning('LeadPipeline GHL verified-upsert failed [' . $response->status() . '] agent=' . $agent->slug . ': ' . $response->body());
            }
        } catch (\Throwable $e) {
            Log::error('LeadPipeline GHL verified-upsert error agent=' . $agent->slug . ': ' . $e->getMessage());
        }

        // Lofty: re-push the same person. Verified above to dedupe on the live account.
        // Reuses pushToLofty rather than duplicating its payload-building and its
        // plaintext/encrypted key handling; the source label marks it as the verified pass.
        try {
            self::pushToLofty($agent, array_merge($data, [
                'message' => trim(($data['message'] ?? '') . "\nPhone verified by OTP."),
            ]));
        } catch (\Throwable $e) {
            Log::error('LeadPipeline Lofty verified-push error agent=' . $agent->slug . ': ' . $e->getMessage());
        }
    }

    public static function pushToLofty(
        \App\Models\Agent $agent,
        array $data
    ): void {
        try {
            if (!Schema::hasColumn('agent_settings', 'lofty_enabled')
                || !Schema::hasColumn('agent_settings', 'lofty_api_key')) {
                return;
            }

            $selectCols = ['lofty_enabled', 'lofty_api_key'];
            if (Schema::hasColumn('agent_settings', 'lofty_source_label')) {
                $selectCols[] = 'lofty_source_label';
            }

            $row = \Illuminate\Support\Facades\DB::table('agent_settings')
                ->where('agent_id', $agent->id)
                ->select($selectCols)
                ->first();

            if (!$row || !$row->lofty_enabled) return;

            $apiKey = $row->lofty_api_key;
            if (!$apiKey) return;

            try {
                $apiKey = decrypt($apiKey);
            } catch (\Throwable $ignored) {}
            if (!$apiKey) return;

            $sourceLabel = (!empty($row->lofty_source_label))
                ? $row->lofty_source_label
                : $agent->name . ' Website';

            // Split name
            $firstName = trim($data['first_name'] ?? '');
            $lastName  = trim($data['last_name']  ?? '');
            if (!$firstName && !$lastName) {
                $parts     = explode(' ', trim($data['name'] ?? ''), 2);
                $firstName = $parts[0] ?? '';
                $lastName  = $parts[1] ?? '';
            }

            // Lofty v1.0 uses arrays for emails and phones
            $emailsVal = (!empty($data['email'])) ? [$data['email']] : null;
            $phonesVal = (!empty($data['phone'])) ? [$data['phone']] : null;

            $leadPayload = array_filter([
                'firstName' => $firstName ?: null,
                'lastName'  => $lastName  ?: null,
                'emails'    => $emailsVal,
                'phones'    => $phonesVal,
                'source'    => $sourceLabel,
            ], fn($v) => $v !== null && $v !== '');

            $http = Http::withHeaders([
                'Authorization' => 'token ' . $apiKey,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ])->timeout(8);

            // Step 1: create the lead
            $leadResponse = $http->post('https://api.lofty.com/v1.0/leads', $leadPayload);

            if (!$leadResponse->successful()) {
                Log::warning('LeadPipeline Lofty lead failed [' . $leadResponse->status() . '] agent=' . $agent->slug . ': ' . $leadResponse->body());
                return;
            }

            $leadId = $leadResponse->json('leadId') ?? $leadResponse->json('id') ?? null;

            if ($leadId) {
                // Step 2: attach property inquiry
                // Extract city from property_address (e.g. "123 Main St, Surrey BC")
                $city = null;
                if (!empty($data['property_address'])) {
                    $addrParts = array_map('trim', explode(',', $data['property_address']));
                    if (count($addrParts) >= 2) {
                        $city = trim(preg_replace('/\s+[A-Z]{2}(\s+[A-Z]\d[A-Z]\s*\d[A-Z]\d)?$/i', '', $addrParts[1]));
                    }
                }
                // Fall back to agent's first territory city
                if (!$city) {
                    $territory = \Illuminate\Support\Facades\DB::table('agent_territories')
                        ->where('agent_id', $agent->id)
                        ->value('city');
                    $city = $territory ?: null;
                }

                $inquiryPayload = [];
                if ($city) {
                    $inquiryPayload['locations'] = [['city' => $city, 'stateCode' => 'BC']];
                }
                if (!empty($data['min_beds'])) {
                    $inquiryPayload['minBeds'] = (int) $data['min_beds'];
                }
                if (!empty($data['min_price'])) {
                    $inquiryPayload['minPrice'] = (int) $data['min_price'];
                }
                if (!empty($data['max_price'])) {
                    $inquiryPayload['maxPrice'] = (int) $data['max_price'];
                }

                if (!empty($inquiryPayload)) {
                    $inqResponse = $http->post('https://api.lofty.com/v1.0/leads/' . $leadId . '/inquiry', $inquiryPayload);
                    if (!$inqResponse->successful()) {
                        Log::warning('LeadPipeline Lofty inquiry failed [' . $inqResponse->status() . '] agent=' . $agent->slug . ': ' . $inqResponse->body());
                    }
                }

                // Step 3: attach note with form context
                $noteLines = [];
                if (!empty($data['message']))          $noteLines[] = $data['message'];
                if (!empty($data['form_type']))         $noteLines[] = 'Form: ' . $data['form_type'];
                if (!empty($data['property_address'])) $noteLines[] = 'Property: ' . $data['property_address'];
                if (!empty($data['listing_id']))        $noteLines[] = 'Listing ID: ' . $data['listing_id'];
                if (!empty($data['building_slug']))     $noteLines[] = 'Building: ' . $data['building_slug'];
                if (!empty($data['subarea']))           $noteLines[] = 'Area: ' . $data['subarea'];
                if (!empty($data['property_type']))     $noteLines[] = 'Type: ' . $data['property_type'];
                if (!empty($data['min_beds']))          $noteLines[] = 'Min Beds: ' . $data['min_beds'];
                if (!empty($data['min_price']))         $noteLines[] = 'Min Price: $' . number_format((int) $data['min_price']);
                if (!empty($data['max_price']))         $noteLines[] = 'Max Price: $' . number_format((int) $data['max_price']);
                if (!empty($data['timeline']))          $noteLines[] = 'Timeline: ' . $data['timeline'];
                if (!empty($data['budget']))            $noteLines[] = 'Budget: ' . $data['budget'];
                if (!empty($data['listing_slug']))      $noteLines[] = 'Listing: /listing/' . $data['listing_slug'];
                if (!empty($data['source_url']))        $noteLines[] = 'Source: ' . $data['source_url'];

                if ($noteLines) {
                    $noteResponse = $http->post('https://api.lofty.com/v1.0/notes', [
                        'leadId'  => $leadId,
                        'content' => substr(implode("\n", $noteLines), 0, 2000),
                        'isPin'   => false,
                    ]);
                    if (!$noteResponse->successful()) {
                        Log::warning('LeadPipeline Lofty note failed [' . $noteResponse->status() . '] agent=' . $agent->slug . ': ' . $noteResponse->body());
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('LeadPipeline Lofty push error agent=' . $agent->slug . ': ' . $e->getMessage());
        }
    }

    /**
     * Push a "Property Viewed" activity note to Lofty and/or GHL.
     *
     * Called from AgentDataController::recordPropertyView() when last_crm_push_at
     * is NULL or > 24 h ago — so at most once per day per (user, property).
     *
     * $data keys: email, name, first_name, last_name,
     *             listing_id (nullable), building_slug (nullable),
     *             address_label, view_count.
     */
    public static function pushPropertyViewEvent(
        \App\Models\Agent $agent,
        array $data
    ): void {
        if (empty($data['email'])) return; // no email → can't upsert CRM contact

        $viewCount   = max(1, (int) ($data['view_count'] ?? 1));
        $times       = $viewCount > 1 ? " ({$viewCount}× total)" : '';
        $address     = $data['address_label'] ?? 'a property';

        // Canonical URL — use website.pixilink.com (agent slug) as the public base
        $agentPfx   = 'https://website.pixilink.com/agent/' . $agent->slug;
        if (!empty($data['listing_id'])) {
            $propertyUrl = $agentPfx . '/listing/' . $data['listing_id'];
        } elseif (!empty($data['building_slug'])) {
            $propertyUrl = $agentPfx . '/building/' . $data['building_slug'];
        } else {
            $propertyUrl = null;
        }

        $noteContent  = '🏠 Property Viewed' . $times . ': ' . $address;
        if (!empty($data['listing_id']))    $noteContent .= "\nListing ID: " . $data['listing_id'];
        if (!empty($data['building_slug'])) $noteContent .= "\nBuilding: "   . $data['building_slug'];
        if ($propertyUrl)                   $noteContent .= "\nURL: "         . $propertyUrl;

        // ── Lofty ───────────────────────────────────────────────────────────────
        try {
            if (Schema::hasColumn('agent_settings', 'lofty_enabled') &&
                Schema::hasColumn('agent_settings', 'lofty_api_key')) {

                $row = \Illuminate\Support\Facades\DB::table('agent_settings')
                    ->where('agent_id', $agent->id)
                    ->select(['lofty_enabled', 'lofty_api_key'])
                    ->first();

                if ($row && $row->lofty_enabled && $row->lofty_api_key) {
                    $apiKey = $row->lofty_api_key;
                    try { $apiKey = decrypt($apiKey); } catch (\Throwable $ignored) {}

                    if ($apiKey) {
                        $http = Http::withHeaders([
                            'Authorization' => 'token ' . $apiKey,
                            'Content-Type'  => 'application/json',
                            'Accept'        => 'application/json',
                        ])->timeout(8);

                        // Upsert the contact (Lofty de-dupes by email)
                        $firstName = trim($data['first_name'] ?? '');
                        $lastName  = trim($data['last_name']  ?? '');
                        if (!$firstName && !$lastName) {
                            $parts     = explode(' ', trim($data['name'] ?? ''), 2);
                            $firstName = $parts[0] ?? '';
                            $lastName  = $parts[1] ?? '';
                        }
                        $leadPayload = array_filter([
                            'firstName' => $firstName ?: null,
                            'lastName'  => $lastName  ?: null,
                            'emails'    => [$data['email']],
                            'source'    => $agent->name . ' Website',
                        ], fn ($v) => $v !== null && $v !== '');

                        $leadResp = $http->post('https://api.lofty.com/v1.0/leads', $leadPayload);
                        $leadId   = $leadResp->json('leadId') ?? $leadResp->json('id') ?? null;

                        if ($leadId) {
                            $noteResp = $http->post('https://api.lofty.com/v1.0/notes', [
                                'leadId'  => $leadId,
                                'content' => substr($noteContent, 0, 2000),
                                'isPin'   => false,
                            ]);
                            if (!$noteResp->successful()) {
                                Log::warning('LeadPipeline pushPropertyViewEvent Lofty note [' . $noteResp->status() . '] agent=' . $agent->slug);
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('LeadPipeline pushPropertyViewEvent Lofty error agent=' . $agent->slug . ': ' . $e->getMessage());
        }

        // ── GoHighLevel ─────────────────────────────────────────────────────────
        try {
            if (Schema::hasColumn('agent_settings', 'ghl_enabled') &&
                Schema::hasColumn('agent_settings', 'ghl_api_key') &&
                Schema::hasColumn('agent_settings', 'ghl_location_id')) {

                $row = \Illuminate\Support\Facades\DB::table('agent_settings')
                    ->where('agent_id', $agent->id)
                    ->select(['ghl_enabled', 'ghl_api_key', 'ghl_location_id'])
                    ->first();

                if ($row && $row->ghl_enabled && $row->ghl_api_key && $row->ghl_location_id) {
                    $ghlHttp = Http::withToken($row->ghl_api_key)
                        ->withHeaders(['Version' => '2021-07-28'])
                        ->timeout(8);

                    // Upsert the contact to get/create a contactId
                    $firstName = trim($data['first_name'] ?? '');
                    $lastName  = trim($data['last_name']  ?? '');
                    if (!$firstName && !$lastName) {
                        $parts     = explode(' ', trim($data['name'] ?? ''), 2);
                        $firstName = $parts[0] ?? '';
                        $lastName  = $parts[1] ?? '';
                    }
                    $contactPayload = array_filter([
                        'firstName'  => $firstName ?: null,
                        'lastName'   => $lastName  ?: null,
                        'email'      => $data['email'],
                        'locationId' => $row->ghl_location_id,
                    ], fn ($v) => $v !== null && $v !== '');

                    $contactResp = $ghlHttp->post(
                        'https://services.leadconnectorhq.com/contacts/',
                        $contactPayload
                    );
                    $contactId = $contactResp->json('contact.id')
                        ?? $contactResp->json('id')
                        ?? null;

                    if ($contactId) {
                        $noteResp = $ghlHttp->post(
                            'https://services.leadconnectorhq.com/contacts/' . $contactId . '/notes',
                            ['body' => substr($noteContent, 0, 2000)]
                        );
                        if (!$noteResp->successful()) {
                            Log::warning('LeadPipeline pushPropertyViewEvent GHL note [' . $noteResp->status() . '] agent=' . $agent->slug);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('LeadPipeline pushPropertyViewEvent GHL error agent=' . $agent->slug . ': ' . $e->getMessage());
        }
    }

    /**
     * Push a lead into BoldTrail (kvCORE) and tag it.
     *
     * Fires only when agent_settings.boldtrail_enabled = true AND boldtrail_api_key is set,
     * and guards for column existence so it is safe to deploy ahead of the migration.
     *
     * Three calls, because the API has no single endpoint that does all of it:
     *   POST /contact                      create, returns the contact id
     *   PUT  /contact/{id}/tags            apply the site tag (e.g. FFVH)
     *   PUT  /contact/{id}/action/note     attach the enquiry detail
     *
     * Base URL is https://api.kvcore.com/v2/public with "Authorization: Bearer <token>",
     * established by probing — the published docs are still a stub and carry no base URL
     * or auth example.
     *
     * Tags are sent WITHOUT a leading "#". The hash is how BoldTrail writes tags in its UI;
     * the stored values on this account are plain ("Past-Client", "import20260929-33b10"),
     * and sending "#FFVH" would create a second, visually identical tag.
     *
     * Failures are swallowed and logged, like the other providers: a CRM being down must
     * never cost us the lead, which is already saved to agent_leads before this runs.
     */
    public static function pushToBoldTrail(
        \App\Models\Agent $agent,
        array $data
    ): void {
        try {
            foreach (['boldtrail_enabled', 'boldtrail_api_key'] as $col) {
                if (! Schema::hasColumn('agent_settings', $col)) return;
            }

            $row = \Illuminate\Support\Facades\DB::table('agent_settings')
                ->where('agent_id', $agent->id)
                ->first(['boldtrail_enabled', 'boldtrail_api_key', 'boldtrail_tag']);

            if (! $row || ! $row->boldtrail_enabled || ! $row->boldtrail_api_key) return;

            $token = trim($row->boldtrail_api_key);
            $base  = 'https://api.kvcore.com/v2/public';

            $name  = trim((string) ($data['name'] ?? ''));
            $email = trim((string) ($data['email'] ?? ''));
            $phone = trim((string) ($data['phone'] ?? ''));

            // BoldTrail keys contacts on email or phone; with neither there is nothing to
            // create and nothing to de-duplicate against.
            if ($email === '' && $phone === '') return;

            $formType  = (string) ($data['form_type'] ?? 'contact');
            $sourceUrl = $data['source_url'] ?? null;

            // first_name / last_name, not "name": posting a single name field is accepted
            // but silently leaves both null, so the contact shows up blank in BoldTrail.
            // "status" is omitted entirely — it must be an integer and the API rejects
            // any string with 422; left unset it defaults correctly.
            $parts = preg_split('/\s+/', $name, 2);
            $payload = array_filter([
                'first_name'   => $parts[0] ?? ($email ?: $phone),
                'last_name'    => $parts[1] ?? null,
                'email'        => $email ?: null,
                'cell_phone_1' => $phone ?: null,
                // "source" is what the agent sees in the contact list, so it names the site
                // rather than the form — the tag carries the site code separately.
                'source'       => $agent->name . ' Website',
            ], fn ($v) => $v !== null && $v !== '');

            $create = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->post($base . '/contact', $payload);

            // 409 is BoldTrail de-duplicating an identical payload, which happens on a
            // double-submit or a retry. The contact already exists, so this is a no-op,
            // not a failure — logging it as one would train the agent to ignore the log.
            if ($create->status() === 409) {
                Log::info('BoldTrail duplicate suppressed', ['agent_id' => $agent->id, 'email' => $email]);
                return;
            }

            if (! $create->successful()) {
                Log::warning('BoldTrail contact create failed', [
                    'agent_id' => $agent->id,
                    'status'   => $create->status(),
                    'body'     => substr($create->body(), 0, 400),
                ]);
                return;
            }

            $body      = $create->json();
            $contactId = $body['id'] ?? $body['data']['id'] ?? null;
            if (! $contactId) {
                Log::warning('BoldTrail create returned no contact id', [
                    'agent_id' => $agent->id,
                    'body'     => substr($create->body(), 0, 400),
                ]);
                return;
            }

            // Tag. Non-fatal: a contact that exists untagged is still a lead the agent has.
            $tag = trim((string) ($row->boldtrail_tag ?? ''));
            if ($tag !== '') {
                $tagRes = Http::withToken($token)->acceptJson()->timeout(10)
                    ->put($base . '/contact/' . $contactId . '/tags', [
                        // Objects, not strings: ["FFVH"] is rejected with
                        // "tags.0.name field is required".
                        'tags' => [['name' => ltrim($tag, '#')]],
                    ]);
                if (! $tagRes->successful()) {
                    Log::warning('BoldTrail tag failed', [
                        'agent_id' => $agent->id, 'contact_id' => $contactId,
                        'status' => $tagRes->status(), 'body' => substr($tagRes->body(), 0, 300),
                    ]);
                }
            }

            // Note carrying what the contact record itself cannot hold.
            $noteLines = ['Website enquiry: ' . $formType];
            foreach ([
                'Message'  => $data['message'] ?? null,
                'Property' => $data['listing_address'] ?? $data['property_address'] ?? null,
                'Source'   => $sourceUrl,
            ] as $label => $value) {
                if (! empty($value)) $noteLines[] = $label . ': ' . $value;
            }

            if (count($noteLines) > 1) {
                $noteRes = Http::withToken($token)->acceptJson()->timeout(10)
                    ->put($base . '/contact/' . $contactId . '/action/note', [
                        // The field is "details"; "note" returns 422.
                        'details' => implode("\n", $noteLines),
                    ]);
                if (! $noteRes->successful()) {
                    Log::warning('BoldTrail note failed', [
                        'agent_id' => $agent->id, 'contact_id' => $contactId,
                        'status' => $noteRes->status(), 'body' => substr($noteRes->body(), 0, 300),
                    ]);
                }
            }

            Log::info('BoldTrail lead pushed', [
                'agent_id' => $agent->id, 'contact_id' => $contactId,
                'tag' => $tag, 'form_type' => $formType,
            ]);
        } catch (\Throwable $e) {
            Log::warning('BoldTrail push threw', [
                'agent_id' => $agent->id, 'error' => substr($e->getMessage(), 0, 300),
            ]);
        }
    }

    /**
     * Text the agent when a lead arrives.
     *
     * Added because email alone was not reaching Saeed. Diagnosis on 16 Oct 2026: the
     * notification emails were being generated, accepted by SendGrid and DELIVERED to his
     * Zoho mailbox — SendGrid's activity log shows "delivered" for every one — but across
     * nine messages over six days there were ZERO opens. Mail that is delivered and never
     * read is indistinguishable, from the agent's side, from mail that was never sent. SMS
     * removes that failure mode for the one event that is time-critical.
     *
     * Fires only when agent_settings.notification_phone is set, so it is opt-in per agent
     * and silently inert for anyone without a number.
     *
     * Never throws: a lead is already saved to agent_leads before this runs, and an SMS
     * provider outage must not cost the lead or break the signup response.
     */
    public static function smsAgentOnLead(
        \App\Models\Agent $agent,
        array $data,
        ?int $leadId = null
    ): void {
        try {
            if (! Schema::hasColumn('agent_settings', 'notification_phone')) return;

            $row = \Illuminate\Support\Facades\DB::table('agent_settings')
                ->where('agent_id', $agent->id)
                ->first(['notification_phone']);
            $raw = trim((string) ($row->notification_phone ?? ''));
            if ($raw === '') return;

            // Twilio requires E.164. Numbers are entered locally ("778-883-3264"), so a
            // bare 10-digit NANP number is assumed Canadian/US.
            $digits = preg_replace('/\D+/', '', $raw);
            if (strlen($digits) === 10)                                   $to = '+1' . $digits;
            elseif (strlen($digits) === 11 && str_starts_with($digits, '1')) $to = '+' . $digits;
            elseif (str_starts_with($raw, '+'))                           $to = '+' . $digits;
            else return;   // not a shape we can dial — better silent than wrong

            $sid   = config('services.twilio.sid');
            $token = config('services.twilio.token');
            $from  = config('services.twilio.from');
            if (! $sid || ! $token || ! $from) return;

            $name  = trim((string) ($data['name'] ?? ''));
            $phone = trim((string) ($data['phone'] ?? ''));
            $email = trim((string) ($data['email'] ?? ''));
            $type  = (string) ($data['form_type'] ?? 'enquiry');

            // Kept short and immediately actionable: who, how to reach them, and what they
            // were looking at. Long SMS bodies split into multiple billed segments.
            $who   = $name !== '' ? $name : ($email ?: 'no name');
            $where = $data['listing_address'] ?? $data['property_address'] ?? null;
            $when  = trim((string) ($data['preferred_date'] ?? ''));

            /* A showing request is time-sensitive in a way the other forms are not:
               someone is asking to stand in a specific house on a specific day. It
               leads with what it is, names the property, and carries the requested
               date, so the agent can act on it without opening a laptop. Everything
               else keeps the original compact shape. */
            if ($type === 'showing') {
                $lines = ['SHOWING REQUEST'];
                if ($where) $lines[] = $where;
                if ($when !== '') {
                    try { $lines[] = 'Wants: ' . \Carbon\Carbon::parse($when)->format('D j M'); }
                    catch (\Throwable $ignored) { $lines[] = 'Wants: ' . $when; }
                }
                $lines[] = $who;
                if ($phone !== '') $lines[] = $phone;
                if ($email !== '') $lines[] = $email;
            } else {
                $lines = ['New lead: ' . $who];
                if ($phone !== '') $lines[] = $phone;
                if ($email !== '') $lines[] = $email;
                if ($where) $lines[] = 'Re: ' . $where;
                $lines[] = '(' . $type . ')';
            }
            $body = implode("\n", $lines);

            $client = new \Twilio\Rest\Client($sid, $token);
            $msg = $client->messages->create($to, ['from' => $from, 'body' => $body]);

            if (Schema::hasTable('agent_lead_sms_log')) {
                \Illuminate\Support\Facades\DB::table('agent_lead_sms_log')->insert([
                    'agent_lead_id' => $leadId,
                    'agent_id'      => $agent->id,
                    'to_phone'      => $to,
                    'message'       => $body,
                    'status'        => $msg->status ?? 'queued',
                    'twilio_sid'    => $msg->sid ?? null,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ]);
            }
            Log::info('Lead SMS sent', ['agent_id' => $agent->id, 'to' => $to, 'sid' => $msg->sid ?? null]);
        } catch (\Throwable $e) {
            Log::warning('Lead SMS failed', [
                'agent_id' => $agent->id, 'error' => substr($e->getMessage(), 0, 300),
            ]);
        }
    }
}
