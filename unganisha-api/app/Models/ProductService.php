<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductService extends Model
{
    use HasFactory, HasUuids, SoftDeletes, BelongsToTenant;

    protected $table = 'product_services';

    protected $fillable = [
        'tenant_id', 'type', 'name', 'code', 'description',
        'price', 'cost_price', 'tax_percent', 'unit', 'category', 'billing_cycle', 'invoice_day_of_month', 'is_active', 'legacy_id',
        'provisioning_type', 'server_id', 'cpanel_package', 'auto_provision', 'portal_visible',
        'linode_type', 'linode_region', 'linode_image', 'free_domain',
    ];

    protected $casts = [
        'auto_provision' => 'boolean',
        'portal_visible' => 'boolean',
        'free_domain' => 'boolean',
        'price' => 'decimal:2',
        'cost_price' => 'decimal:2',
        'tax_percent' => 'decimal:2',
        'is_active' => 'boolean',
        'managed_by_platform' => 'boolean',
    ];

    /**
     * Deliberately NOT in $fillable: set only via forceFill() from trusted
     * server-side code (ResellerProvisioningService), never from request
     * input. True for a row duplicated onto a wallet-gated reseller tenant
     * at provisioning — real shared infrastructure wiring they must never
     * edit or delete; see ProductServiceController.
     */

    /** Wholesale cost (reseller wallet gate only) — never client-facing; staff views opt in with makeVisible(). */
    protected $hidden = ['cost_price'];

    public function server()
    {
        return $this->belongsTo(Server::class);
    }

    public function subscriptions()
    {
        return $this->hasMany(ClientSubscription::class);
    }

    public function addons()
    {
        return $this->belongsToMany(
            ProductAddon::class,
            'product_addon_links',
            'product_service_id',
            'product_addon_id'
        );
    }

    public function configGroups()
    {
        return $this->belongsToMany(
            ConfigOptionGroup::class,
            'product_config_group_links',
            'product_service_id',
            'config_option_group_id'
        );
    }

    public function scopeProducts($query)
    {
        return $query->where('type', 'product');
    }

    public function scopeServices($query)
    {
        return $query->where('type', 'service');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
