<?php

namespace App\Utils;

use App\Models\Payment;
use App\Models\Purchase;
use Illuminate\Support\Facades\DB;

/**
 * Maintains the invariant that active purchase payments debiting 1.1.03.01 total Purchase::total.
 */
class PurchasePaymentSync
{
    /**
     * Sum active payments with jenis_transaksi=purchase and inventory debit account 1.1.03.01.
     */
    public static function inventoryDebitTotal(Purchase $purchase): float
    {
        return (float) Payment::where('business_id', $purchase->business_id)
            ->where('jenis_transaksi', 'purchase')
            ->where('transaction_id', $purchase->id)
            ->where('rekening_debit', '1.1.03.01')
            ->sum('total_harga');
    }

    public static function shortfall(Purchase $purchase): float
    {
        return round((float) $purchase->total - self::inventoryDebitTotal($purchase), 2);
    }

    /**
     * Generate a payment number that is unique even among soft-deleted payments.
     */
    public static function uniquePaymentNumber(string $base): string
    {
        $number = $base;
        $suffix = 0;
        while (Payment::withTrashed()->where('no_pembayaran', $number)->exists()) {
            $number = $base.'-'.++$suffix;
        }

        return $number;
    }

    /**
     * Record an inventory debit shortfall as a piutang payment: debit 1.1.03.01, credit 2.1.01.01.
     */
    public static function ensureInventoryDebit(Purchase $purchase): void
    {
        DB::transaction(function () use ($purchase) {
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $shortfall = self::shortfall($purchase);
            if ($shortfall <= 0.01) {
                return;
            }

            Payment::create([
                'business_id' => $purchase->business_id,
                'user_id' => $purchase->user_id,
                'no_pembayaran' => self::uniquePaymentNumber($purchase->no_pembelian.'-CR'),
                'tanggal_pembayaran' => $purchase->tanggal_pembelian,
                'jenis_transaksi' => 'purchase',
                'transaction_id' => $purchase->id,
                'total_harga' => $shortfall,
                'metode_pembayaran' => 'piutang',
                'rekening_debit' => '1.1.03.01',
                'rekening_kredit' => '2.1.01.01',
            ]);
        });
    }

    /**
     * Recalculate paid totals and status from active payments excluding piutang, diskon and cashback.
     */
    public static function refreshPaymentStatus(Purchase $purchase): void
    {
        $paid = (float) Payment::where('business_id', $purchase->business_id)
            ->where('jenis_transaksi', 'purchase')
            ->where('transaction_id', $purchase->id)
            ->whereNotIn('metode_pembayaran', ['piutang', 'diskon', 'cashback'])
            ->sum('total_harga');

        $purchase->update([
            'dibayar' => $paid,
            'jumlah_utang' => max(0, $purchase->total - $paid),
            'kembalian' => 0,
            'status' => $paid >= $purchase->total ? 'completed' : ($paid > 0 ? 'partial' : 'utang'),
        ]);
    }
}
