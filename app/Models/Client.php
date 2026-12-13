<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_name',
        'primary_contact_name',
        'email',
        'phone',
        'address',
        'city',
        'state',
        'postcode',
        'country',
        'abn',
        'halopsa_reference',  // Changed from halopsa_id
        'halo_recurring_invoice_id',
        'halo_recurring_invoice_name',
        'itglue_org_id',
        'itglue_org_name',    // Added
        'microsoft_tenant_id',
        'login_method',
        'active',
        'internet_diagnostics_enabled',
    ];

    protected $casts = [
        'internet_diagnostics_enabled' => 'boolean',
        'halo_synced_at' => 'datetime',
        'itglue_synced_at' => 'datetime',
    ];

    /** The Microsoft partner customer tenant mapped to this client (Settings > Microsoft Partner). */
    public function partnerTenant()
    {
        return $this->hasOne(PartnerCustomerTenant::class, 'tenant_id', 'microsoft_tenant_id');
    }

    public function m365Subscriptions()
    {
        return $this->hasMany(M365Subscription::class);
    }

    public function m365UserLicenses()
    {
        return $this->hasMany(M365UserLicense::class);
    }

    public function barracudaAccount()
    {
        return $this->hasOne(BarracudaAccount::class);
    }

    public function m365State()
    {
        return $this->hasOne(M365TenantState::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'client_user');
    }

    public function domains()
    {
        return $this->hasMany(Domain::class);
    }

    public function hostingServices()
    {
        return $this->hasMany(HostingService::class);
    }

    public function sslCertificates()
    {
        return $this->hasMany(SslCertificate::class);
    }
    
    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }
}