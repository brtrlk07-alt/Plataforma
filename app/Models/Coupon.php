<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\Carbon;

class Coupon extends Model
{
    use HasFactory;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'coupons';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'code',
        'bonus_amount',
        'usage_limit',
        'used_count',
        'expires_at',
        'is_active',
        'description',
        'show_in_popup'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
        'bonus_amount' => 'decimal:2',
        'usage_limit' => 'integer',
        'used_count' => 'integer',
        'show_in_popup' => 'boolean'
    ];

    /**
     * Get the coupon usages for this coupon.
     */
    public function usages(): HasMany
    {
        return $this->hasMany(CouponUsage::class);
    }

    /**
     * Check if coupon is valid
     */
    public function isValid(): bool
    {
        return $this->is_active && 
               $this->expires_at > now() && 
               $this->used_count < $this->usage_limit;
    }

    /**
     * Check if user can use this coupon
     */
    public function canBeUsedBy(User $user): bool
    {
        // Check if user has deposited at least R$ 100.00
        $totalDeposited = \App\Models\Deposit::where('user_id', $user->id)
            ->where('status', 1)
            ->sum('amount');
            
        if ($totalDeposited < 100.00) {
            return false;
        }

        // Check if user already used this coupon
        $alreadyUsed = $this->usages()->where('user_id', $user->id)->exists();
        if ($alreadyUsed) {
            return false;
        }

        return $this->isValid();
    }

    /**
     * Use the coupon for a user
     */
    public function useForUser(User $user): bool
    {
        if (!$this->canBeUsedBy($user)) {
            return false;
        }

        try {
            // Create usage record
            $this->usages()->create([
                'user_id' => $user->id,
                'used_at' => now()
            ]);

            // Increment used count
            $this->increment('used_count');

            // Add bonus to user wallet
            $wallet = $user->wallet;
            if (!$wallet) {
                return false;
            }
            
            $wallet->increment('balance', $this->bonus_amount);

            // Create transaction record
            Transaction::create([
                'user_id' => $user->id,
                'payment_id' => 'COUPON_' . $this->code,
                'type' => 'coupon',
                'amount' => $this->bonus_amount,
                'currency' => $wallet->currency,
                'status' => 'paid'
            ]);

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Scope for active coupons
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true)
                    ->where('expires_at', '>', now())
                    ->whereColumn('used_count', '<', 'usage_limit');
    }
}