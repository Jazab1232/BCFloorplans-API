<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Agent;
use App\Models\SubAccount;
use App\Models\Vendor;
use App\Models\Organization;
use App\Models\OrganizationDomain;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|string|email|max:255|unique:users,email',
                'password' => 'required|string|min:8|confirmed',
            ]);

            $data['password'] = bcrypt($data['password']);
            $user = User::create($data);

            return response()->json([
                'status' => true,
                'message' => 'User registered successfully',
                'data' => $user
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            Log::error('Registration error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Registration failed',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function loginForm(): JsonResponse
    {
        return response()->json([
            'status' => true,
            'expired' => true,
            'message' => 'Invalid token'
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        try {
            $credentials = $request->validate([
                'email' => 'required|string|email',
                'password' => 'required|string',
                'role' => 'nullable|in:admin,agent,vendor',
                'organization_id' => 'nullable',
                'domain' => 'nullable|string'
            ]);

            // Try User (admin) login first
            if ($credentials['role'] === 'admin' || !isset($credentials['role'])) {
                $email = strtolower(trim($credentials['email']));
                $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
                if ($user && Hash::check($credentials['password'], $user->password)) {
                    if (!$this->validateOrganizationAccess($user, $request)) {
                        return response()->json([
                            'status' => false,
                            'message' => 'Unauthorized: You do not have access to this portal.'
                        ], 401);
                    }

                    $token = $user->createToken('user_auth_token')->accessToken;

                    return response()->json([
                        'status' => true,
                        'message' => 'User login successful',
                        'data' => [
                            'token' => $token,
                            'user' => $user->load('organization'),
                            'type' => 'user'
                        ]
                    ]);
                }
            }

            // Try Agent / SubAccount (co-agent, assistant, agent_admin) login
            if ($credentials['role'] === 'agent' || !isset($credentials['role'])) {
                $email = strtolower(trim($credentials['email']));

                // 1. Check Primary Agent
                $agent = Agent::whereRaw('LOWER(email) = ?', [$email])->first();
                if ($agent) {
                    if ($agent->requires_password_setup) {
                        return response()->json([
                            'status' => false,
                            'code' => 'LEGACY_PASSWORD_SETUP_REQUIRED',
                            'email' => $agent->email,
                            'role' => 'agent',
                            'message' => 'Welcome to the upgraded portal! Click below to receive a 1-click link to set your password and sign right in.',
                        ], 403);
                    }
                    if (Hash::check($credentials['password'], $agent->password)) {
                        if (!$this->validateOrganizationAccess($agent, $request)) {
                            return response()->json([
                                'status' => false,
                                'message' => 'Unauthorized: You do not have access to this portal.'
                            ], 401);
                        }

                        if ($agent->is_legacy_migrated && $agent->first_login_at === null) {
                            \Illuminate\Support\Facades\DB::table('agents')
                                ->where('id', $agent->id)
                                ->update(['first_login_at' => now()]);
                            $agent->first_login_at = now();
                        }

                        $token = $agent->createToken('agent_auth_token')->accessToken;

                        return response()->json([
                            'status' => true,
                            'message' => 'Agent login successful',
                            'data' => [
                                'token' => $token,
                                'user' => $agent->load('organization'),
                                'type' => 'agent'
                            ]
                        ]);
                    }
                    if ($agent->is_legacy_migrated && $agent->first_login_at === null) {
                        return response()->json([
                            'status' => false,
                            'code' => 'LEGACY_FIRST_LOGIN_FAILED',
                            'email' => $agent->email,
                            'role' => 'agent',
                            'message' => 'Invalid credentials. If you forgot your previous portal password, request a 1-click setup link below.',
                        ], 401);
                    }
                }

                // 2. Check SubAccount (co_agent, assistant, agent_admin)
                $subAccount = SubAccount::whereRaw('LOWER(primary_email) = ?', [$email])
                    ->orWhereRaw('LOWER(secondary_email) = ?', [$email])
                    ->first();

                if ($subAccount && Hash::check($credentials['password'], $subAccount->password)) {
                    if (!$this->validateOrganizationAccess($subAccount, $request)) {
                        return response()->json([
                            'status' => false,
                            'message' => 'Unauthorized: You do not have access to this portal.'
                        ], 401);
                    }

                    $token = $subAccount->createToken('agent_auth_token')->accessToken;

                    $userData = $subAccount->load(['organization', 'role']);

                    // Determine subaccount type
                    $roleName = strtolower($subAccount->role?->name ?? '');
                    $subAccountType = 'co_agent';
                    if (str_contains($roleName, 'admin') || str_contains($roleName, 'assistant')) {
                        $subAccountType = 'agent_admin';
                    }

                    return response()->json([
                        'status' => true,
                        'message' => 'Sub-Account login successful',
                        'data' => [
                            'token' => $token,
                            'user' => $userData,
                            'type' => $subAccountType
                        ]
                    ]);
                }
            }

            // Try Vendor login
            if ($credentials['role'] === 'vendor' || !isset($credentials['role'])) {
                $email = strtolower(trim($credentials['email']));
                $vendor = Vendor::whereRaw('LOWER(email) = ?', [$email])->first();
                if ($vendor) {
                    if ($vendor->requires_password_setup) {
                        return response()->json([
                            'status' => false,
                            'code' => 'LEGACY_PASSWORD_SETUP_REQUIRED',
                            'email' => $vendor->email,
                            'role' => 'vendor',
                            'message' => 'Welcome to the upgraded portal! Click below to receive a 1-click link to set your password and sign right in.',
                        ], 403);
                    }
                    if (Hash::check($credentials['password'], $vendor->password)) {
                        if (!$this->validateOrganizationAccess($vendor, $request)) {
                            return response()->json([
                                'status' => false,
                                'message' => 'Unauthorized: You do not have access to this portal.'
                            ], 401);
                        }

                        if ($vendor->is_legacy_migrated && $vendor->first_login_at === null) {
                            \Illuminate\Support\Facades\DB::table('vendors')
                                ->where('id', $vendor->id)
                                ->update(['first_login_at' => now()]);
                            $vendor->first_login_at = now();
                        }

                        $token = $vendor->createToken('vendor_auth_token')->accessToken;

                        return response()->json([
                            'status' => true,
                            'message' => 'Vendor login successful',
                            'data' => [
                                'token' => $token,
                                'user' => $vendor->load('organization'),
                                'type' => 'vendor'
                            ]
                        ]);
                    }
                    if ($vendor->is_legacy_migrated && $vendor->first_login_at === null) {
                        return response()->json([
                            'status' => false,
                            'code' => 'LEGACY_FIRST_LOGIN_FAILED',
                            'email' => $vendor->email,
                            'role' => 'vendor',
                            'message' => 'Invalid credentials. If you forgot your previous portal password, request a 1-click setup link below.',
                        ], 401);
                    }
                }
            }
            // If no match
            return response()->json([
                'status' => false,
                'message' => 'Invalid credentials'
            ], 401);


        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            Log::error('Login error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Login failed',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'email' => 'required|email',
                'role' => 'nullable|in:admin,agent,vendor',
                'organization_id' => 'nullable',
                'organization_slug' => 'nullable|string',
            ]);

            $email = $request->email;
            $role = $request->role;
            $orgId = $request->organization_id;
            $orgSlug = $request->organization_slug;
            $org = null;

            if ($orgSlug) {
                $org = Organization::where('slug', $orgSlug)->first();
                if ($org) {
                    $orgId = $org->id;
                }
            } elseif ($orgId) {
                $org = is_numeric($orgId) ? Organization::find($orgId) : Organization::where('uuid', $orgId)->first();
            }

            $user = null;
            $userType = null;

            // Try to find user in different tables based on role or search all
            if ($role === 'admin' || !$role) {
                $user = User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
                if ($user) {
                    $userType = 'admin';
                }
            }

            if (!$user && ($role === 'agent' || !$role)) {
                $agentQuery = Agent::whereRaw('LOWER(email) = ?', [strtolower(trim($email))]);
                if ($orgId) {
                    $agentQuery->where('organization_id', $orgId);
                }
                $user = $agentQuery->first();

                if (!$user) {
                    $subQuery = SubAccount::where(function ($q) use ($email) {
                        $q->whereRaw('LOWER(primary_email) = ?', [strtolower(trim($email))])
                          ->orWhereRaw('LOWER(secondary_email) = ?', [strtolower(trim($email))]);
                    });
                    if ($orgId) {
                        $subQuery->where('organization_id', $orgId);
                    }
                    $user = $subQuery->first();
                }

                // If not found with org filter, fallback to search across any organization
                if (!$user && $orgId) {
                    $user = Agent::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first()
                        ?? SubAccount::where(function ($q) use ($email) {
                            $q->whereRaw('LOWER(primary_email) = ?', [strtolower(trim($email))])
                              ->orWhereRaw('LOWER(secondary_email) = ?', [strtolower(trim($email))]);
                        })->first();
                }

                if ($user) {
                    $userType = 'agent';
                    if (!$org && isset($user->organization_id)) {
                        $org = Organization::find($user->organization_id);
                    }
                }
            }

            if (!$user && ($role === 'vendor' || !$role)) {
                $user = Vendor::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
                if ($user) {
                    $userType = 'vendor';
                }
            }

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => $role
                        ? "No {$role} account found with this email address."
                        : 'User not found with this email address',
                ], 404);
            }

            // Generate token and send notification with user type
            $token = Password::createToken($user);

            // Dispatch through unified EmailDispatchService so it uses the verified
            // Resend sender, respects whitelabel branding, and is logged in email_logs.
            app(\App\Services\EmailDispatchService::class)->dispatch('password_reset', $user, [
                'organization' => $org,
                'recipients' => [[
                    'email' => method_exists($user, 'getEmailForPasswordReset')
                        ? $user->getEmailForPasswordReset()
                        : ($user->email ?? ''),
                    'name'  => trim(($user->first_name ?? $user->name ?? '') . ' ' . ($user->last_name ?? '')),
                    'role'  => $userType,
                    'model' => $user,
                ]],
                'data' => [
                    'token'             => $token,
                    'user_type'         => $userType,
                    'role'              => $userType,
                    'origin'            => $request->header('Origin') ?: $request->header('Referer'),
                    'organization_slug' => $org?->slug ?? $orgSlug,
                    'organization_id'   => $org?->id ?? $orgId,
                ],
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Password reset link sent to your email',
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $e->errors()
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Forgot password error: ' . $e->getMessage(), [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'status' => false,
                'message' => 'Failed to send reset link',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function resetPassword(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'email' => 'required|string|email',
                'password' => 'required|string|min:8|confirmed',
                'token' => 'required|string',
                'role' => 'nullable|in:admin,agent,vendor',
                'organization_id' => 'nullable',
                'organization_slug' => 'nullable|string',
            ]);

            $email = strtolower(trim($data['email']));
            $password = $data['password'];
            $token = $data['token'];
            $role = $data['role'] ?? null;
            $orgId = $data['organization_id'] ?? null;
            $orgSlug = $data['organization_slug'] ?? null;

            if (!$orgId && $orgSlug) {
                $org = Organization::where('slug', $orgSlug)->first();
                $orgId = $org?->id;
            }

            $user = null;

            // Find user in appropriate table based on role
            if ($role === 'admin') {
                $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
            } elseif ($role === 'agent') {
                if ($orgId) {
                    $user = Agent::where('organization_id', $orgId)->whereRaw('LOWER(email) = ?', [$email])->first()
                        ?? SubAccount::where('organization_id', $orgId)->where(function ($q) use ($email) {
                            $q->whereRaw('LOWER(primary_email) = ?', [$email])
                              ->orWhereRaw('LOWER(secondary_email) = ?', [$email]);
                        })->first();
                }
                if (!$user) {
                    $user = Agent::whereRaw('LOWER(email) = ?', [$email])->first() 
                        ?? SubAccount::where(function ($q) use ($email) {
                            $q->whereRaw('LOWER(primary_email) = ?', [$email])
                              ->orWhereRaw('LOWER(secondary_email) = ?', [$email]);
                        })->first();
                }
            } elseif ($role === 'vendor') {
                $user = Vendor::whereRaw('LOWER(email) = ?', [$email])->first();
            } else {
                // If no role provided, search all tables in sequence
                $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
                if (!$user) {
                    if ($orgId) {
                        $user = Agent::where('organization_id', $orgId)->whereRaw('LOWER(email) = ?', [$email])->first()
                            ?? SubAccount::where('organization_id', $orgId)->where(function ($q) use ($email) {
                                $q->whereRaw('LOWER(primary_email) = ?', [$email])
                                  ->orWhereRaw('LOWER(secondary_email) = ?', [$email]);
                            })->first();
                    }
                    if (!$user) {
                        $user = Agent::whereRaw('LOWER(email) = ?', [$email])->first() 
                            ?? SubAccount::where(function ($q) use ($email) {
                                $q->whereRaw('LOWER(primary_email) = ?', [$email])
                                  ->orWhereRaw('LOWER(secondary_email) = ?', [$email]);
                            })->first();
                    }
                }
                if (!$user) {
                    $user = Vendor::whereRaw('LOWER(email) = ?', [$email])->first();
                }
            }

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found',
                ], 404);
            }

            // Verify token and reset password
            $tokenValid = Password::getRepository()->exists($user, $token);

            if (!$tokenValid) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid or expired token',
                ], 400);
            }

            // Update password
            $user->password = bcrypt($password);
            if ($user instanceof Agent || $user instanceof Vendor) {
                $user->requires_password_setup = false;
                if ($user->first_login_at === null) {
                    $user->first_login_at = now();
                }
            }
            $user->save();

            // Delete the token
            Password::getRepository()->delete($user);

            $token = $user->createToken('auth_token')->accessToken;

            return response()->json([
                'status' => true,
                'message' => 'Password reset successfully',
                'token' => $token,
                'data' => [
                    'token' => $token,
                    'user' => $user->load('organization'),
                    'type' => $role ?? (($user instanceof Agent || $user instanceof SubAccount) ? 'agent' : ($user instanceof Vendor ? 'vendor' : 'user'))
                ]
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $e->errors()
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Reset password error: ' . $e->getMessage(), [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'status' => false,
                'message' => 'Password reset failed',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function profile(): JsonResponse
    {
        try {
            $user = auth()->user();
            return response()->json([
                'status' => true,
                'message' => 'Profile retrieved successfully',
                'data' => $user
            ]);
        } catch (\Exception $e) {
            Log::error('Profile error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve profile',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function refreshToken(): JsonResponse
    {
        try {
            $user = auth()->user();
            $user->tokens()->delete();
            $token = $user->createToken('auth_token')->accessToken;

            return response()->json([
                'status' => true,
                'message' => 'Token refreshed successfully',
                'data' => [
                    'token' => $token,
                    'user' => $user
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Refresh token error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Token refresh failed',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function logout(): JsonResponse
    {
        try {
            auth()->user()->tokens()->delete();
            return response()->json([
                'status' => true,
                'message' => 'User logged out successfully'
            ]);
        } catch (\Exception $e) {
            Log::error('Logout error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Logout failed',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    /**
     * Validate if the user has access to the requested organization and domain.
     */
    private function validateOrganizationAccess($user, Request $request): bool
    {
        // Exception for Super Admin
        if ($user->organization_id === null) {
            return true;
        }

        $requestedOrgId = $request->input('organization_id');
        $requestedDomain = $request->input('domain');

        // FALLBACK: If no organization or domain is specified in the request,
        // allow the login to proceed through the default/system portal.
        // This provides a resilient fallback path if their whitelabel portal domain routing fails.
        if (!$requestedOrgId && !$requestedDomain) {
            return true;
        }

        // If it's not a super admin, they MUST provide an organization_id if logging in through an org portal
        if (!$requestedOrgId) {
            return false;
        }

        $requestedSlug = $request->input('organization_slug');

        // Find the requested organization
        $organization = null;
        if ($requestedSlug) {
            $organization = Organization::where('slug', $requestedSlug)->first();
        }

        if (!$organization && $requestedOrgId) {
            $organization = Organization::when(is_numeric($requestedOrgId), function ($q) use ($requestedOrgId) {
                return $q->where('id', $requestedOrgId);
            }, function ($q) use ($requestedOrgId) {
                if (is_string($requestedOrgId) && \Illuminate\Support\Str::isUuid($requestedOrgId)) {
                    return $q->where('uuid', $requestedOrgId);
                }
                return $q->where('slug', $requestedOrgId);
            })->first();
        }

        if (!$organization) {
            return false;
        }

        // Verify the user belongs to the requested organization
        if ($user->organization_id != $organization->id) {
            return false;
        }

        // Verify domain if provided (optional for non-whitelabel orgs as per feedback)
        if ($requestedDomain) {
            $domainExists = OrganizationDomain::where('organization_id', $organization->id)
                ->where('domain', $requestedDomain)
                ->exists();

            if (!$domainExists) {
                // Also check if it's the organization's main domain field
                if ($organization->domain !== $requestedDomain) {
                    // Extract host if it's a full URL
                    $parsedUrl = parse_url($requestedDomain);
                    $host = $parsedUrl['host'] ?? $requestedDomain;

                    if ($organization->domain !== $host) {
                        // One last check in organization_domains with host
                        $domainExistsWithHost = OrganizationDomain::where('organization_id', $organization->id)
                            ->where('domain', $host)
                            ->exists();

                        if (!$domainExistsWithHost) {
                            return false;
                        }
                    }
                }
            }
        }

        return true;
    }
}