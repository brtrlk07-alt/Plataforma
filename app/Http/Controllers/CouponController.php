<?php

namespace App\Http\Controllers;

use App\Models\Coupon;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CouponController extends Controller
{
    /**
     * Apply a coupon for the authenticated user
     */
    public function applyCoupon(Request $request): JsonResponse
    {
        $request->validate([
            'code' => 'required|string|max:255'
        ]);

        $user = Auth::user();
        $couponCode = strtoupper(trim($request->code));

        // Find the coupon
        $coupon = Coupon::where('code', $couponCode)->first();

        if (!$coupon) {
            return response()->json([
                'success' => false,
                'message' => 'Cupom não encontrado.'
            ], 404);
        }

        // Check if coupon can be used by this user
        if (!$coupon->canBeUsedBy($user)) {
            // Check if user has deposited at least R$ 100.00
        $totalDeposited = \App\Models\Deposit::where('user_id', $user->id)
            ->where('status', 1)
            ->sum('amount');
            
            if ($totalDeposited < 100.00) {
                return response()->json([
                    'success' => false,
                    'message' => 'Você precisa ter depositado no mínimo R$ 100,00 para resgatar um cupom.'
                ], 400);
            }

            // Check if user already used this coupon
            $alreadyUsed = $coupon->usages()->where('user_id', $user->id)->exists();
            if ($alreadyUsed) {
                return response()->json([
                    'success' => false,
                    'message' => 'Você já utilizou este cupom.'
                ], 400);
            }

            if (!$coupon->isValid()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este cupom não está mais disponível.'
                ], 400);
            }
        }

        try {
            DB::beginTransaction();

            // Use the coupon
            $success = $coupon->useForUser($user);

            if ($success) {
                DB::commit();
                
                return response()->json([
                    'success' => true,
                    'message' => "Cupom aplicado com sucesso! R$ {$coupon->bonus_amount} foi creditado em sua conta.",
                    'bonus_amount' => $coupon->bonus_amount,
                    'new_balance' => $user->wallet->fresh()->balance
                ]);
            } else {
                DB::rollBack();
                
                return response()->json([
                    'success' => false,
                    'message' => 'Erro ao aplicar o cupom. Tente novamente.'
                ], 500);
            }
        } catch (\Exception $e) {
            DB::rollBack();
            
            return response()->json([
                'success' => false,
                'message' => 'Erro interno. Tente novamente mais tarde.'
            ], 500);
        }
    }

    /**
     * Get available coupons (for display purposes)
     */
    public function getAvailableCoupons(): JsonResponse
    {
        $coupons = Coupon::active()
            ->where('show_in_popup', true)
            ->select(['code', 'bonus_amount', 'description', 'expires_at'])
            ->get();

        return response()->json([
            'success' => true,
            'coupons' => $coupons
        ]);
    }

    /**
     * Get user's coupon usage history
     */
    public function getUserCouponHistory(): JsonResponse
    {
        $user = Auth::user();
        
        $history = $user->couponUsages()
            ->with('coupon:id,code,bonus_amount')
            ->orderBy('used_at', 'desc')
            ->get()
            ->map(function ($usage) {
                return [
                    'code' => $usage->coupon->code,
                    'bonus_amount' => $usage->coupon->bonus_amount,
                    'used_at' => $usage->used_at->format('d/m/Y H:i')
                ];
            });

        return response()->json([
            'success' => true,
            'history' => $history
        ]);
    }
}