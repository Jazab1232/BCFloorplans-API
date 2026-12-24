<?php
namespace App\Models;

use Laravel\Passport\HasApiTokens;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Relations\{HasOne, HasMany};
use Illuminate\Support\Facades\Storage;
use App\Traits\BelongsToOrganization;

class Vendor extends Authenticatable
{
    use HasApiTokens, Notifiable, BelongsToOrganization;

    protected $fillable = [
        'uuid', 'first_name', 'last_name', 'email', 'secondary_email', 'password',
        'notification_email', 'email_type', 'primary_phone', 'secondary_phone',
        'name_on_booking', 'review_files', 'sync_google_calendar', 'sync_google',
        'sync_email', 'avatar', 'status', 'coordinates',
        'stripe_account_id', 'stripe_connect','pay_outside','google_access_token',
        'google_refresh_token', 'google_token_expires_at', 'google_calendar_id',
        'organization_id', 'quickbooks_vendor_id', 'quickbooks_synced_at',
        'is_legacy_migrated', 'requires_password_setup', 'first_login_at', 'legacy_id',
    ];

    protected $casts = [
        'quickbooks_synced_at' => 'datetime',
        'google_token_expires_at' => 'datetime',
        'sync_google_calendar' => 'boolean',
        'notification_email' => 'boolean',
        'status' => 'boolean',
        'is_legacy_migrated' => 'boolean',
        'requires_password_setup' => 'boolean',
        'first_login_at' => 'datetime',
    ];

    protected $attributes = [
        'status' => true,
        'sync_google_calendar' => true,
        'notification_email' => true,
    ];


    protected $hidden = [
        'id',
        'password',
        'google_access_token',
        'google_refresh_token',
    ];
    
    protected $appends = ['avatar_url', 'calendar_connected'];

    public function company(): HasOne { 
        return $this->hasOne(VendorCompany::class);
    }

    public function addresses(): HasMany {
        return $this->hasMany(VendorAddress::class);
    }

    public function workHours(): HasOne {
        return $this->hasOne(VendorWorkHour::class);
    }

    public function settings(): HasOne {
        return $this->hasOne(VendorSetting::class);
    }

    public function vendorServices(): HasMany {
        return $this->hasMany(VendorService::class);
    }

    public function orderServices(): HasMany {
        return $this->hasMany(OrderService::class, 'vendor_id', 'uuid');
    }

    public function getAvatarUrlAttribute()
    {
        return $this->avatar ? Storage::disk('s3')->url('vendors/' . $this->uuid . '/' . $this->avatar) : null;
    }

    protected static function booted()
    {
        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = Str::uuid()->toString();
            }
        });
    }

    public function getRouteKeyName()
    {
        return 'uuid';
    }

    public function homebaseAddress(): HasOne
    {
        return $this->hasOne(VendorAddress::class, 'vendor_id')
            ->where('type', 'start_location');
    }

    public function orderSlots(): HasMany {
        return $this->hasMany(OrderSlot::class);
    }

    public function additionalBreaks(): HasMany {
        return $this->hasMany(VendorBreak::class);
    }

    public function getAuthProvider()
    {
        return 'vendors';
    }

    public function getCalendarConnectedAttribute(): bool
    {
        return !empty($this->google_access_token) || !empty($this->google_refresh_token);
    }
    // app/Models/Vendor.php
    // VendorPortfolioImage
    public function portfolioImages()
    {
        return $this->hasMany(VendorPortfolioImage::class);
    }

    /**
     * Route legacy password reset calls through EmailDispatchService
     * so they use the verified Resend sender and whitelabel branding.
     */
    public function sendPasswordResetNotification($token)
    {
        app(\App\Services\EmailDispatchService::class)->dispatch('password_reset', $this, [
            'organization' => $this->organization,
            'recipients' => [[
                'email' => $this->email,
                'name'  => trim($this->first_name . ' ' . $this->last_name),
                'role'  => 'vendor',
                'model' => $this,
            ]],
            'data' => [
                'token'     => $token,
                'user_type' => 'vendor',
                'role'      => 'vendor',
                'origin'    => request()?->header('Origin') ?: request()?->header('Referer'),
            ],
        ]);
    }
}