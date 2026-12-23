<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Models\OrganizationDomain;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use App\Services\StripeResolverService;

class OrganizationController extends Controller
{
    // List all organizations
    public function index(): JsonResponse
    {
        $user = auth()->user();
        $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;

        // TODO: Hardcoded email check for initial Super Admin. 
        // In the future, this can be expanded for more admins or removed once role-based access is fully stable across environments.
        $isSuperAdmin = ($user instanceof \App\Models\User) && (
            trim(strtolower($user->email)) === 'todd@tojuco.com' ||
            $user->roles()->where(function($q) {
                $q->where('name', 'Super Admin')
                  ->orWhere('name', 'super admin')
                  ->orWhere('name', 'super-admin');
            })->exists()
        );

        $query = Organization::with(['settings', 'domains']);

        // Only filter if NOT a Super Admin OR if a specific org context was resolved
        if (!$isSuperAdmin && $orgId !== null) {
            $query->where('id', $orgId);
        }

        $orgs = $query->get();

        return response()->json([
            'status' => true,
            'data' => $orgs
        ]);
    }

    // Create new organization


    public function store(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'name' => 'required|string|max:255',
                'slug' => 'nullable|string|max:255|unique:organizations,slug',
                'contact_name' => 'nullable|string|max:255',
                'contact_email' => 'nullable|email|max:255',
                'contact_phone' => 'nullable|string|max:20',
                'address_line_1' => 'nullable|string|max:255',
                'address_line_2' => 'nullable|string|max:255',
                'city' => 'nullable|string|max:255',
                'province' => 'nullable|string|max:255',
                'country' => 'nullable|string|max:255',
                'postal_code' => 'nullable|string|max:20',
                'is_active' => 'sometimes|boolean',
                'is_whitelabel' => 'sometimes|boolean',
                'domain' => 'nullable|string|max:255',
                'from_name' => 'nullable|string|max:255',
                'from_email' => 'nullable|email|max:255',
                'trial_ends_at' => 'nullable|date',
                'owner_user_id' => 'nullable|exists:users,id',
                'company_logos' => 'nullable|array',
                'company_logos.*.file' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
                'company_logos.*.type' => 'required_with:company_logos|string|max:50',
                'domains' => 'nullable|array',
                'domains.*.domain' => 'required|string|max:255',
                'domains.*.portal_type' => 'required|string|in:admin,agent,vendor,tours',
                // BYO Stripe — optional at creation time
                'byo_stripe_enabled' => 'nullable|boolean',
                'stripe_publishable_key' => 'nullable|string|max:255',
                'stripe_secret_key' => 'nullable|string|max:500',
                'stripe_webhook_secret' => 'nullable|string|max:500',
            ]);

            if (array_key_exists('byo_stripe_enabled', $data)) {
                if ($data['byo_stripe_enabled'] === false) {
                    $data['stripe_publishable_key'] = null;
                    $data['stripe_secret_key'] = null;
                    $data['stripe_webhook_secret'] = null;
                }
                unset($data['byo_stripe_enabled']);
            }

            $this->validateStripeKeyModePair(
                $data['stripe_publishable_key'] ?? null,
                $data['stripe_secret_key'] ?? null
            );

            if (empty($data['slug'])) {
                $data['slug'] = Str::slug($data['name']) . '-' . Str::random(4);
            }

            $uuid = (string) Str::uuid();
            $data['uuid'] = $uuid;

            // Process multiple logos
            if ($request->has('company_logos')) {
                $logos = [];
                foreach ($request->input('company_logos') as $index => $logoData) {
                    $type = $logoData['type'];
                    $path = null;

                    if ($request->hasFile("company_logos.{$index}.file")) {
                        $file = $request->file("company_logos.{$index}.file");
                        $filename = Str::uuid() . '.' . $file->getClientOriginalExtension();
                        $path = "organizations/{$uuid}/logos/{$filename}";
                        Storage::disk('s3')->put($path, file_get_contents($file), [
                            'visibility' => 'public',
                            'ContentType' => $file->getMimeType() ?: 'image/png'
                        ]);
                        Log::info("Uploaded multiple logo type {$type} to S3 for organization: {$path}");
                    }

                    $logos[] = [
                        'type' => $type,
                        'path' => $path
                    ];
                }
                $data['company_logos'] = $logos;
            }

            $organization = DB::transaction(function () use ($data) {
                $org = Organization::create($data);

                // Initialize default travel settings in portal_settings
                app(\App\Services\SettingsService::class)->set(
                    $org->uuid,
                    'portal_settings',
                    [
                        'allow_vendors_edit_commute_settings' => false,
                        'restrict_home_commute' => true,
                        'default_home_commute_minutes' => 60,
                        'max_home_commute_minutes' => 120,
                        'restrict_booking_commute' => true,
                        'default_commute_minutes' => 60,
                        'max_commute_minutes' => 120,
                    ],
                    auth()->user()?->uuid
                );

                // Link owner user if provided
                if (!empty($data['owner_user_id'])) {
                    User::where('id', $data['owner_user_id'])
                        ->update(['organization_id' => $org->id]);
                }

                // Handle custom domains
                if (!empty($data['domains'])) {
                    foreach ($data['domains'] as $domainData) {
                        // Clean domain before saving
                        $cleanDomain = preg_replace('/^https?:\/\//i', '', $domainData['domain']);
                        $cleanDomain = explode(':', $cleanDomain)[0];
                        $cleanDomain = rtrim($cleanDomain, '/');

                        OrganizationDomain::create([
                            'organization_id' => $org->id,
                            'domain' => $cleanDomain,
                            'portal_type' => $domainData['portal_type'],
                        ]);
                    }
                }

                return $org;
            });

            $organization->load(['settings', 'domains']);

            return response()->json([
                'status' => true,
                'message' => 'Organization created successfully',
                'data' => $organization
            ], 201);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to create organization',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }


    // Show single organization
    public function show($uuid): JsonResponse
    {
        $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
        $query = Organization::where('uuid', $uuid)->with(['settings', 'domains']);

        if ($orgId !== null) {
            $query->where('id', $orgId);
        }

        $org = $query->first();

        if (!$org) {
            return response()->json([
                'status' => false,
                'message' => 'Organization not found'
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data' => $org
        ]);
    }

    // Update organization
    public function update(Request $request, $uuid): JsonResponse
    {
        try {
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            $query = Organization::where('uuid', $uuid);

            if ($orgId !== null) {
                $query->where('id', $orgId);
            }

            $organization = $query->firstOrFail();

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
                'slug' => 'nullable|string|max:255|unique:organizations,slug,' . $organization->id,
                'contact_name' => 'nullable|string|max:255',
                'contact_email' => 'nullable|email|max:255',
                'contact_phone' => 'nullable|string|max:20',
                'address_line_1' => 'nullable|string|max:255',
                'address_line_2' => 'nullable|string|max:255',
                'city' => 'nullable|string|max:255',
                'province' => 'nullable|string|max:255',
                'country' => 'nullable|string|max:255',
                'postal_code' => 'nullable|string|max:20',
                'is_active' => 'sometimes|boolean',
                'is_whitelabel' => 'sometimes|boolean',
                'domain' => 'nullable|string|max:255',
                'from_name' => 'nullable|string|max:255',
                'from_email' => 'nullable|email|max:255',
                'trial_ends_at' => 'nullable|date',
                'owner_user_id' => 'nullable|exists:users,id',
                'company_logos' => 'nullable|array',
                'company_logos.*.file' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
                'company_logos.*.type' => 'required_with:company_logos|string|max:50',
                'company_logos.*.path' => 'nullable|string',
                'domains' => 'nullable|array',
                'domains.*.domain' => 'required|string|max:255',
                'domains.*.portal_type' => 'required|string|in:admin,agent,vendor,tours',
                // BYO Stripe — allow updating keys here too
                'byo_stripe_enabled' => 'nullable|boolean',
                'stripe_publishable_key' => 'nullable|string|max:255',
                'stripe_secret_key' => 'nullable|string|max:500',
                'stripe_webhook_secret' => 'nullable|string|max:500',
            ]);

            if (array_key_exists('byo_stripe_enabled', $data)) {
                if ($data['byo_stripe_enabled'] === false) {
                    $data['stripe_publishable_key'] = null;
                    $data['stripe_secret_key'] = null;
                    $data['stripe_webhook_secret'] = null;
                }
                unset($data['byo_stripe_enabled']);
            }

            $effectivePk = array_key_exists('stripe_publishable_key', $data)
                ? ($data['stripe_publishable_key'] === '' ? null : $data['stripe_publishable_key'])
                : $organization->stripe_publishable_key;
            $effectiveSk = (array_key_exists('stripe_secret_key', $data) && $data['stripe_secret_key'] !== null)
                ? ($data['stripe_secret_key'] === '' ? null : $data['stripe_secret_key'])
                : $organization->stripe_secret_key;
            $this->validateStripeKeyModePair($effectivePk, $effectiveSk);

            if (empty($data['slug']) && isset($data['name'])) {
                $data['slug'] = Str::slug($data['name']) . '-' . Str::random(4);
            }

            // Process multiple logos
            if ($request->has('company_logos')) {
                $existingLogos = $organization->company_logos ?: [];
                $newLogos = [];
                $requestedLogos = $request->input('company_logos');

                foreach ($requestedLogos as $index => $logoData) {
                    $type = $logoData['type'];
                    $path = $logoData['path'] ?? null;

                    if ($request->hasFile("company_logos.{$index}.file")) {
                        // Delete old file if path exists
                        if ($path) {
                            Storage::disk('s3')->delete($path);
                        }
                        $file = $request->file("company_logos.{$index}.file");
                        $filename = Str::uuid() . '.' . $file->getClientOriginalExtension();
                        $path = "organizations/{$organization->uuid}/logos/{$filename}";
                        Storage::disk('s3')->put($path, file_get_contents($file), [
                            'visibility' => 'public',
                            'ContentType' => $file->getMimeType() ?: 'image/png'
                        ]);
                    }

                    $newLogos[] = [
                        'type' => $type,
                        'path' => $path
                    ];
                }

                // Cleanup deleted logos from S3
                $newPaths = collect($newLogos)->pluck('path')->filter()->toArray();
                foreach ($existingLogos as $oldLogo) {
                    if (isset($oldLogo['path']) && !in_array($oldLogo['path'], $newPaths)) {
                        Storage::disk('s3')->delete($oldLogo['path']);
                    }
                }

                $data['company_logos'] = $newLogos;
            }

            $organization = DB::transaction(function () use ($organization, $data) {
                $organization->update($data);

                if (!empty($data['owner_user_id'])) {
                    User::where('id', $data['owner_user_id'])
                        ->update(['organization_id' => $organization->id]);
                }

                // Sync custom domains
                if (isset($data['domains'])) {
                    // Simple sync: delete all and recreate
                    OrganizationDomain::where('organization_id', $organization->id)->delete();
                    
                    foreach ($data['domains'] as $domainData) {
                        // Clean domain before saving
                        $cleanDomain = preg_replace('/^https?:\/\//i', '', $domainData['domain']);
                        $cleanDomain = explode(':', $cleanDomain)[0];
                        $cleanDomain = rtrim($cleanDomain, '/');

                        OrganizationDomain::create([
                            'organization_id' => $organization->id,
                            'domain' => $cleanDomain,
                            'portal_type' => $domainData['portal_type'],
                        ]);
                    }
                }

                return $organization;
            });

            $organization->load(['settings', 'domains']);

            return response()->json([
                'status' => true,
                'message' => 'Organization updated successfully',
                'data' => $organization
            ], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to update organization',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }


    // Delete organization
    public function destroy($uuid): JsonResponse
    {
        $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
        $query = Organization::where('uuid', $uuid);

        if ($orgId !== null) {
            $query->where('id', $orgId);
        }

        $org = $query->first();

        if (!$org) {
            return response()->json([
                'status' => false,
                'message' => 'Organization not found'
            ], 404);
        }

        $org->delete();

        return response()->json([
            'status' => true,
            'message' => 'Organization deleted successfully'
        ]);
    }

    // List active organizations for public signup
    public function publicIndex(): JsonResponse
    {
        $organizations = Organization::where('is_active', true)
            ->select('id', 'uuid', 'name', 'slug')
            ->get();

        return response()->json([
            'status' => true,
            'data' => $organizations
        ]);
    }

    /**
     * Get organization public details and branding by slug (or uuid).
     */
    public function publicShowBySlug(string $slug): JsonResponse
    {
        $organization = Organization::with(['settings'])
            ->where(function ($query) use ($slug) {
                $query->where('slug', $slug);
                if (Str::isUuid($slug)) {
                    $query->orWhere('uuid', $slug);
                }
            })
            ->where('is_active', true)
            ->first();

        if (!$organization) {
            return response()->json([
                'status' => false,
                'message' => 'Organization not found'
            ], 404);
        }

        // Parse settings into a key-value array with global fallback
        $settingsDict = [];

        $globalSettings = \App\Models\Setting::whereNull('org_id')->get();
        foreach ($globalSettings as $setting) {
            $val = $setting->value;
            if (is_array($val) && isset($val['value'])) {
                $val = $val['value'];
            }
            $settingsDict[$setting->key] = $val;
        }

        if ($organization->settings) {
            foreach ($organization->settings as $setting) {
                $val = $setting->value;
                if (is_array($val) && isset($val['value'])) {
                    $val = $val['value'];
                }
                $settingsDict[$setting->key] = $val;
            }
        }

        $logoUrl = null;
        if (!empty($organization->company_logos_urls)) {
            $logos = collect($organization->company_logos_urls);
            $primary = $logos->firstWhere('type', 'primary_logo') ?? $logos->first();
            $logoUrl = $primary['url'] ?? null;
        }

        return response()->json([
            'status' => true,
            'data' => [
                'id' => $organization->id,
                'org_id' => $organization->id,
                'uuid' => $organization->uuid,
                'name' => $organization->name,
                'slug' => $organization->slug,
                'from_name' => $organization->from_name,
                'from_email' => $organization->from_email,
                'is_whitelabel' => (bool)$organization->is_whitelabel,
                'branding' => [
                    'primary_color' => $settingsDict['primary_color'] ?? '#6BAE41',
                    'secondary_color' => $settingsDict['secondary_color'] ?? '#DC9600',
                    'logo' => $logoUrl,
                    'white_label_styles' => isset($settingsDict['white_label_styles']) ?
                        (is_string($settingsDict['white_label_styles']) ? json_decode($settingsDict['white_label_styles'], true) : $settingsDict['white_label_styles'])
                        : null
                ]
            ]
        ], 200);
    }

    // -------------------------------------------------------------------------
    // BYO Stripe — dedicated endpoint to set/update Stripe keys for an org
    // -------------------------------------------------------------------------

    /**
     * Update the Stripe credentials for an organization.
     *
     * Only returns whether keys are configured (not the keys themselves)
     * so secrets are never echoed back in responses.
     *
     * PATCH /api/organizations/{uuid}/stripe-keys
     */
    public function updateStripeKeys(Request $request, string $uuid): JsonResponse
    {
        try {
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            $query = Organization::where('uuid', $uuid);

            if ($orgId !== null) {
                $query->where('id', $orgId);
            }

            $organization = $query->firstOrFail();

            $data = $request->validate([
                'byo_stripe_enabled'     => 'nullable|boolean',
                'stripe_publishable_key' => 'nullable|string|max:255',
                'stripe_secret_key'      => 'nullable|string|max:500',
                'stripe_webhook_secret'  => 'nullable|string|max:500',
            ]);

            // Only update fields that were explicitly provided
            $updatePayload = array_filter($data, fn ($v) => $v !== null);

            // Support clearing keys by passing an empty string
            foreach ($data as $key => $value) {
                if ($value === '') {
                    $updatePayload[$key] = null;
                }
            }

            if (array_key_exists('byo_stripe_enabled', $updatePayload)) {
                if ($updatePayload['byo_stripe_enabled'] === false) {
                    $updatePayload['stripe_publishable_key'] = null;
                    $updatePayload['stripe_secret_key'] = null;
                    $updatePayload['stripe_webhook_secret'] = null;
                }
                unset($updatePayload['byo_stripe_enabled']);
            }

            $effectivePk = array_key_exists('stripe_publishable_key', $updatePayload)
                ? $updatePayload['stripe_publishable_key']
                : $organization->stripe_publishable_key;
            $effectiveSk = array_key_exists('stripe_secret_key', $updatePayload)
                ? $updatePayload['stripe_secret_key']
                : $organization->stripe_secret_key;
            $this->validateStripeKeyModePair($effectivePk, $effectiveSk);

            $organization->update($updatePayload);

            $freshOrg = $organization->fresh();

            Log::info('BYO Stripe keys updated for organization', [
                'organization_id' => $organization->id,
                'organization_slug' => $organization->slug,
                'fields_updated' => array_keys($updatePayload),
                'byo_mode' => $freshOrg->isUsingOwnStripe(),
                'stripe_mode' => $freshOrg->stripe_mode,
            ]);

            return response()->json([
                'status'  => true,
                'message' => 'Stripe keys updated successfully.',
                'data'    => [
                    'uuid'                       => $organization->uuid,
                    'has_stripe_publishable_key' => !empty($freshOrg->stripe_publishable_key),
                    'has_stripe_secret_key'      => !empty($freshOrg->stripe_secret_key),
                    'has_stripe_webhook_secret'  => !empty($freshOrg->stripe_webhook_secret),
                    'byo_stripe_enabled'         => $freshOrg->isUsingOwnStripe(),
                    'stripe_mode'                => $freshOrg->stripe_mode,
                    'stripe_setup_complete'      => $freshOrg->stripe_setup_complete,
                    'missing_stripe_fields'      => StripeResolverService::missingSetupFields($freshOrg),
                ],
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Failed to update Stripe keys',
                'error'   => config('app.env') === 'production' ? null : $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Return the active Stripe mode (sandbox/live/unconfigured) for the current
     * or requested organization so the UI can warn staff before transactions.
     */
    public function stripeMode(Request $request)
    {
        $organization = null;

        if ($request->filled('organization_uuid')) {
            $organization = Organization::where('uuid', $request->query('organization_uuid'))->first();
        } elseif (app()->bound('current_organization_id') && app('current_organization_id')) {
            $organization = Organization::find(app('current_organization_id'));
        } elseif (auth()->user() && !empty(auth()->user()->organization_id)) {
            $organization = Organization::find(auth()->user()->organization_id);
        }

        $user = auth()->user();
        $isGlobalSuperAdmin = $organization === null && ($user instanceof User) && $user->organization_id === null;

        return response()->json([
            'status' => true,
            'data' => [
                'stripe_mode' => StripeResolverService::modeForOrganization($organization),
                'byo_stripe_enabled' => StripeResolverService::isUsingOwnStripe($organization),
                'stripe_setup_complete' => StripeResolverService::isSetupComplete($organization),
                'missing_stripe_fields' => StripeResolverService::missingSetupFields($organization),
                'has_stripe_publishable_key' => !empty($organization?->stripe_publishable_key),
                'has_stripe_secret_key' => !empty($organization?->stripe_secret_key),
                'has_stripe_webhook_secret' => !empty($organization?->stripe_webhook_secret),
                'is_global_super_admin' => $isGlobalSuperAdmin,
                'organization_uuid' => $organization?->uuid,
                'organization_name' => $organization?->name,
            ],
        ]);
    }

    /**
     * Prevent mixing Test (sandbox) and Live Stripe keys on the same organization.
     */
    private function validateStripeKeyModePair(?string $publishableKey, ?string $secretKey): void
    {
        if (StripeResolverService::hasKeyModeMismatch($publishableKey, $secretKey)) {
            throw ValidationException::withMessages([
                'stripe_secret_key' => [
                    'Stripe key mode mismatch: Publishable Key and Secret Key must both be Test (sandbox) keys or both be Live keys.',
                ],
            ]);
        }
    }
}
