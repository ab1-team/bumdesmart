<?php

namespace App\Console\Commands;

use App\Models\Owner;
use App\Models\Payment;
use App\Models\Purchase;
use Illuminate\Console\Command;

class AuditPurchaseInventoryDebit extends Command
{
    protected $signature = 'app:audit-debit-persediaan-pembelian {--tenant= : ID Owner tenant}';

    protected $description = 'Audit read-only selisih debit persediaan terhadap total pembelian';

    public function handle(): int
    {
        $owners = $this->option('tenant')
            ? Owner::where('id', $this->option('tenant'))->get()
            : Owner::all();

        if ($owners->isEmpty()) {
            $this->warn('Tenant tidak ditemukan.');

            return $this->option('tenant') ? 1 : 0;
        }

        $failed = false;
        foreach ($owners as $owner) {
            $this->info("Tenant: {$owner->nama_usaha} (ID: {$owner->id})");
            try {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }
                tenancy()->initialize($owner);
                $count = $this->auditPurchases();
                $this->info("Pembelian berselisih: {$count}");
                $failed = $count > 0 || $failed;
            } catch (\Throwable $exception) {
                $this->error("Gagal audit tenant {$owner->id}: ".$exception->getMessage());
                $failed = true;
            } finally {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }
            }
        }

        return $failed ? 1 : 0;
    }

    protected function auditPurchases(): int
    {
        $debits = Payment::selectRaw('business_id, transaction_id, SUM(total_harga) AS inventory_debit')
            ->where('jenis_transaksi', 'purchase')
            ->where('rekening_debit', '1.1.03.01')
            ->groupBy('business_id', 'transaction_id');

        $count = 0;
        Purchase::query()
            ->leftJoinSub($debits, 'debits', function ($join) {
                $join->on('debits.transaction_id', '=', 'purchases.id')
                    ->on('debits.business_id', '=', 'purchases.business_id');
            })
            ->select('purchases.*')
            ->selectRaw('COALESCE(debits.inventory_debit, 0) AS inventory_debit')
            ->chunkById(500, function ($purchases) use (&$count) {
                foreach ($purchases as $purchase) {
                    $difference = round((float) $purchase->total - (float) $purchase->inventory_debit, 2);
                    if (abs($difference) <= 0.01) {
                        continue;
                    }
                    $count++;
                    $this->line(sprintf(
                        'ID=%s business=%s no=%s tanggal=%s total=%.2f debit=%.2f selisih=%.2f',
                        $purchase->id,
                        $purchase->business_id,
                        $purchase->no_pembelian,
                        $purchase->tanggal_pembelian,
                        $purchase->total,
                        $purchase->inventory_debit,
                        $difference
                    ));
                }
            }, 'purchases.id', 'id');

        return $count;
    }
}
