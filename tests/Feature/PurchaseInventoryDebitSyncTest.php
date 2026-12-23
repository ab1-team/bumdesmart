<?php

namespace Tests\Feature;

use App\Console\Commands\AuditPurchaseInventoryDebit;
use App\Livewire\DaftarPembelian;
use App\Livewire\TambahPembelian;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\User;
use App\Utils\PurchasePaymentSync;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class PurchaseInventoryDebitSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
        ]);
        DB::purge('sqlite');

        $definitions = [
            'purchases' => [
                'strings' => 'no_pembelian tanggal_pembelian jenis_pembayaran jenis_diskon jenis_cashback status keterangan',
                'numbers' => 'business_id user_id supplier_id subtotal jumlah_diskon jumlah_cashback jumlah_pajak total dibayar kembalian jumlah_utang',
            ],
            'payments' => [
                'strings' => 'tanggal_pembayaran jenis_transaksi metode_pembayaran no_referensi catatan rekening_debit rekening_kredit',
                'numbers' => 'business_id user_id transaction_id total_harga',
            ],
            'purchase_details' => [
                'strings' => 'jenis_diskon jenis_cashback',
                'numbers' => 'purchase_id product_id jumlah harga_satuan jumlah_diskon jumlah_cashback subtotal',
            ],
            'products' => [
                'strings' => 'nama_produk sku gambar',
                'numbers' => 'business_id unit_id harga_beli harga_jual stok_aktual',
            ],
            'product_batches' => [
                'strings' => 'no_batch tanggal_pembelian tanggal_kadaluarsa status',
                'numbers' => 'business_id product_id purchase_detail_id harga_satuan jumlah_awal jumlah_saat_ini',
            ],
            'stock_movements' => [
                'strings' => 'tanggal_perubahan_stok jenis_perubahan reference_type catatan',
                'numbers' => 'business_id product_id jumlah_perubahan reference_id',
            ],
            'batch_movements' => [
                'strings' => 'tanggal_perubahan jenis_transaksi',
                'numbers' => 'business_id batch_id stock_movement_id transaction_detail_id jumlah harga_satuan',
            ],
            'suppliers' => ['strings' => 'nama_supplier', 'numbers' => 'business_id'],
            'accounts' => [
                'strings' => 'nama kode no_rek_bank',
                'numbers' => 'business_id parent_id is_default_transfer is_default_qris',
            ],
        ];

        foreach ($definitions as $name => $definition) {
            Schema::create($name, function ($table) use ($name, $definition) {
                $table->bigIncrements('id');
                foreach (explode(' ', $definition['strings']) as $column) {
                    $table->string($column)->nullable();
                }
                foreach (explode(' ', $definition['numbers']) as $column) {
                    $table->decimal($column, 20, 2)->nullable();
                }
                if ($name === 'payments') {
                    $table->string('no_pembayaran')->unique();
                }
                $table->timestamps();
                $table->softDeletes();
            });
        }

        $user = new User;
        $user->forceFill(['id' => 1, 'business_id' => 1]);
        $this->actingAs($user);
        DB::table('products')->insert([
            ['id' => 1, 'business_id' => 1, 'nama_produk' => 'Obat A', 'stok_aktual' => 0],
            ['id' => 2, 'business_id' => 1, 'nama_produk' => 'Obat B', 'stok_aktual' => 0],
        ]);
        DB::table('accounts')->insert([
            'id' => 10, 'business_id' => 1, 'nama' => 'Bank', 'kode' => '1.1.01.03',
            'no_rek_bank' => '123456', 'is_default_transfer' => 1, 'is_default_qris' => 1,
        ]);
    }

    private function purchase(int $id, float $total): Purchase
    {
        return Purchase::forceCreate([
            'id' => $id, 'business_id' => 1, 'user_id' => 1,
            'no_pembelian' => 'PO-'.$id, 'tanggal_pembelian' => $id === 225 ? '2026-10-27' : '2026-09-15',
            'total' => $total, 'dibayar' => $total, 'jumlah_utang' => 0,
            'status' => 'completed', 'jenis_pembayaran' => 'cash',
        ]);
    }

    private function payment(Purchase $purchase, float $amount, array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'business_id' => $purchase->business_id, 'user_id' => 1,
            'transaction_id' => $purchase->id, 'jenis_transaksi' => 'purchase',
            'no_pembayaran' => 'PAY-'.Payment::withTrashed()->count(),
            'tanggal_pembayaran' => $purchase->tanggal_pembelian,
            'total_harga' => $amount, 'metode_pembayaran' => 'tunai',
            'rekening_debit' => '1.1.03.01', 'rekening_kredit' => '1.1.01.01',
        ], $overrides));
    }

    private function daftar(Purchase $purchase): DaftarPembelian
    {
        $component = new DaftarPembelian;
        $component->businessId = 1;
        $component->detailPurchase = $purchase;

        return $component;
    }

    private function inventoryTotal(Purchase $purchase): float
    {
        return (float) $purchase->payments()->where('rekening_debit', '1.1.03.01')->sum('total_harga');
    }

    private function settle(DaftarPembelian $component, float $amount): void
    {
        $component->jumlahPembayaran = $amount;
        $component->tanggalPembayaran = '2026-10-28';
        $component->sisaTagihan = $amount;
        $component->nomorPembayaran = 'SETTLEMENT';
        $component->simpanPembayaran();
    }

    private function save(?Purchase $purchase, array $amounts, float $paid, string $method = 'tunai'): Purchase
    {
        $component = new TambahPembelian;
        $component->businessId = 1;
        $component->purchaseId = $purchase?->id;
        $products = [];
        foreach ($amounts as $productId => $amount) {
            $products[] = [
                'id' => $productId, 'jumlah_beli' => 1, 'harga_beli' => $amount, 'subtotal' => $amount,
                'diskon' => ['jenis' => 'nominal', 'jumlah' => 0, 'nominal' => 0],
                'cashback' => ['jenis' => 'nominal', 'jumlah' => 0],
            ];
        }
        $number = $purchase?->no_pembelian ?? 'PO-NEW';
        $component->saveAll([
            'nomorPembelian' => $number, 'tanggalPembelian' => $purchase?->tanggal_pembelian ?? '2026-09-15',
            'supplier' => null, 'catatan' => '', 'products' => $products,
            'jenisPembayaran' => 'cash', 'status' => 'completed', 'bayar' => $paid, 'kembalian' => 0,
            'jenisPajak' => 'tidak ada', 'metodeBayar' => $method,
            'noRekening' => $method === 'tunai' ? null : 10,
            'globalDiskon' => ['jenis' => 'nominal', 'jumlah' => 0],
            'globalCashback' => ['jenis' => 'nominal', 'jumlah' => 0],
        ]);

        $saved = Purchase::where('no_pembelian', $number)->firstOrFail();
        $this->assertEqualsWithDelta(array_sum($amounts), $saved->total, 0.001);
        $this->assertEqualsWithDelta($saved->total, $this->inventoryTotal($saved), 0.001);
        $this->assertSame(count($amounts), $saved->purchaseDetails()->count());

        return $saved;
    }

    private function audit(): array
    {
        $command = new AuditPurchaseInventoryDebit;
        $command->setLaravel($this->app);
        $input = new ArrayInput([], $command->getDefinition());
        $output = new BufferedOutput;
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $output));
        $method = new \ReflectionMethod($command, 'auditPurchases');
        $method->setAccessible(true);

        return [$method->invoke($command), $output->fetch()];
    }

    public function test_purchase_63_replacing_acquisition_with_settlement_keeps_inventory_debit(): void
    {
        $purchase = $this->purchase(63, 38900);
        $acquisition = $this->payment($purchase, 38900);
        $component = $this->daftar($purchase);
        $component->deletePayment($acquisition->id);
        $this->assertEquals(38900, $this->inventoryTotal($purchase));
        $this->assertEquals(0, $purchase->fresh()->dibayar);
        $this->settle($component, 38900);

        $this->assertEquals(38900, $this->inventoryTotal($purchase));
        $this->assertEquals(38900, $purchase->payments()->where('rekening_debit', '2.1.01.01')->sum('total_harga'));
        $this->assertSame('completed', $purchase->fresh()->status);
        $this->assertEquals(0, $purchase->fresh()->jumlah_utang);
        $this->assertSoftDeleted('payments', ['id' => $acquisition->id]);
    }

    public function test_audit_respects_one_cent_tolerance_in_both_directions(): void
    {
        $withinShortfall = $this->purchase(901, 100);
        $withinExcess = $this->purchase(902, 100);
        $outsideShortfall = $this->purchase(903, 100);
        $outsideExcess = $this->purchase(904, 100);
        $this->payment($withinShortfall, 99.99);
        $this->payment($withinExcess, 100.01);
        $this->payment($outsideShortfall, 99.98);
        $this->payment($outsideExcess, 100.02);

        [$count, $output] = $this->audit();

        $this->assertSame(2, $count);
        $this->assertStringNotContainsString('ID=901 ', $output);
        $this->assertStringNotContainsString('ID=902 ', $output);
        $this->assertStringContainsString('ID=903 ', $output);
        $this->assertStringContainsString('ID=904 ', $output);
        $this->assertStringContainsString('selisih=0.02', $output);
        $this->assertStringContainsString('selisih=-0.02', $output);
    }

    public function test_purchase_225_deleting_acquisition_without_replacement_keeps_inventory_debit(): void
    {
        $purchase = $this->purchase(225, 2450000);
        $acquisition = $this->payment($purchase, 2450000);
        $this->daftar($purchase)->deletePayment($acquisition->id);

        $this->assertEquals(2450000, $this->inventoryTotal($purchase));
        $this->assertSame('utang', $purchase->fresh()->status);
        $this->assertEquals(2450000, $purchase->fresh()->jumlah_utang);
        $credit = $purchase->payments()->firstOrFail();
        $this->assertSame('piutang', $credit->metode_pembayaran);
        $this->assertSame('2.1.01.01', $credit->rekening_kredit);
        $this->assertSame('2026-10-27', $credit->tanggal_pembayaran);
        PurchasePaymentSync::ensureInventoryDebit($purchase);
        $this->assertSame(1, $purchase->payments()->count());
    }

    public function test_purchase_15_audit_reports_36000_drift_and_edit_synchronizes_it(): void
    {
        $purchase = $this->purchase(15, 1346000.09);
        $purchase->update(['dibayar' => 0, 'jumlah_utang' => $purchase->total]);
        $this->payment($purchase, 1310000.09, [
            'no_pembayaran' => 'PO-15-CR', 'metode_pembayaran' => 'piutang', 'rekening_kredit' => '2.1.01.01',
        ]);
        [$count, $output] = $this->audit();
        $this->assertSame(1, $count);
        $this->assertStringContainsString('selisih=36000.00', $output);

        $this->save($purchase, [1 => 1310000.09, 2 => 36000], 0);
        $this->assertSame(0, $this->audit()[0]);
        $this->save($purchase, [1 => 1310000.09], 0);
        $this->assertSame(0, $this->audit()[0]);
    }

    public function test_edit_preserves_settlements_and_does_not_double_count_cash(): void
    {
        $purchase = $this->save(null, [1 => 1000], 200);
        $settlement = $this->payment($purchase, 300, [
            'rekening_debit' => '2.1.01.01', 'no_pembayaran' => $purchase->no_pembelian.'-DISC',
        ]);
        $before = $settlement->fresh()->getAttributes();
        $unrelated = $this->payment($purchase, 99, [
            'jenis_transaksi' => 'sale', 'no_pembayaran' => $purchase->no_pembelian.'-CSHBK',
        ]);
        $purchase = $this->save($purchase, [1 => 1000, 2 => 250], 500, 'transfer');

        $this->assertSame($before, $settlement->fresh()->getAttributes());
        $this->assertNotNull($unrelated->fresh());
        $this->assertEquals(200, $purchase->payments()->where('rekening_kredit', '1.1.01.03')->sum('total_harga'));
        $this->assertEquals(1050, $purchase->payments()->where('metode_pembayaran', 'piutang')->sum('total_harga'));
        $this->assertEquals(500, $purchase->dibayar);
        $this->save($purchase, [1 => 1000], 500, 'qris');
        $this->assertSame($before, $settlement->fresh()->getAttributes());

        $editor = new TambahPembelian;
        $editor->businessId = 1;
        $editor->loadPurchaseData($purchase->id);
        $this->assertSame('qris', $editor->existingData['metodeBayar']);
        $this->assertEquals(10, $editor->existingData['noRekening']);
    }

    public function test_deleting_one_payment_on_completed_purchase_preserves_other_paid_amounts(): void
    {
        $purchase = $this->purchase(63, 1000);
        $acquisition = $this->payment($purchase, 400);
        $this->payment($purchase, 600, ['rekening_debit' => '2.1.01.01']);
        $this->daftar($purchase)->deletePayment($acquisition->id);

        $this->assertEquals(1000, $this->inventoryTotal($purchase));
        $this->assertEquals(600, $purchase->fresh()->dibayar);
        $this->assertEquals(400, $purchase->fresh()->jumlah_utang);
        $this->assertSame('partial', $purchase->fresh()->status);
    }

    public function test_cash_create_and_payment_method_edit_do_not_duplicate_inventory(): void
    {
        $purchase = $this->save(null, [1 => 1000], 1500);
        $this->assertEquals(1000, $purchase->payments()->sum('total_harga'));
        $purchase = $this->save($purchase, [1 => 1000], 1000, 'transfer');
        $this->assertEquals(1000, $purchase->payments()->where('rekening_kredit', '1.1.01.03')->sum('total_harga'));
        $this->assertSame(1, $purchase->payments()->count());
        $before = $purchase->payments()->get()->toArray();
        PurchasePaymentSync::ensureInventoryDebit($purchase);
        $this->assertSame($before, $purchase->payments()->get()->toArray());
    }

    public function test_settlement_of_legacy_missing_acquisition_repairs_only_inventory_shortfall(): void
    {
        $purchase = $this->purchase(225, 2450000);
        $this->settle($this->daftar($purchase), 2450000);

        $this->assertEquals(2450000, $this->inventoryTotal($purchase));
        $this->assertEquals(2450000, $purchase->payments()->where('rekening_debit', '2.1.01.01')->sum('total_harga'));
        $this->assertEquals(2450000, $purchase->fresh()->dibayar);
    }

    public function test_sync_is_idempotent_and_reserves_soft_deleted_payment_numbers(): void
    {
        $purchase = $this->purchase(15, 1346000.09);
        $this->payment($purchase, 1310000.09, ['metode_pembayaran' => 'piutang']);
        $this->payment($purchase, 36000, ['no_pembayaran' => 'PO-15-CR'])->delete();
        $settlement = $this->payment($purchase, 500, ['rekening_debit' => '2.1.01.01']);
        $before = $settlement->fresh()->getAttributes();
        PurchasePaymentSync::ensureInventoryDebit($purchase);
        $payments = Payment::withTrashed()->get()->toArray();
        PurchasePaymentSync::ensureInventoryDebit($purchase);

        $this->assertEquals(1346000.09, $this->inventoryTotal($purchase));
        $this->assertSame($payments, Payment::withTrashed()->get()->toArray());
        $this->assertSame($before, $settlement->fresh()->getAttributes());
        $this->assertDatabaseHas('payments', ['no_pembayaran' => 'PO-15-CR-1', 'total_harga' => 36000]);
    }

    public function test_mixed_audit_is_read_only_and_scopes_active_purchase_payments(): void
    {
        $missing = $this->purchase(225, 2450000);
        $this->payment($missing, 2450000)->delete();
        $drift = $this->purchase(15, 1346000.09);
        $this->payment($drift, 1310000.09);
        $excess = $this->purchase(63, 100);
        $this->payment($excess, 200);
        $correct = $this->purchase(64, 500);
        $this->payment($correct, 500);
        $this->payment($correct, 500, ['jenis_transaksi' => 'sale']);
        $this->payment($correct, 500, ['business_id' => 2]);
        $this->payment($correct, 500, ['rekening_debit' => '2.1.01.01']);
        $deleted = $this->purchase(65, 800);
        $deleted->delete();
        $beforePurchases = DB::table('purchases')->orderBy('id')->get()->toJson();
        $beforePayments = DB::table('payments')->orderBy('id')->get()->toJson();

        [$count, $output] = $this->audit();

        $this->assertSame(3, $count);
        $this->assertStringContainsString('ID=225 ', $output);
        $this->assertStringContainsString('selisih=36000.00', $output);
        $this->assertStringContainsString('selisih=-100.00', $output);
        $this->assertStringNotContainsString('ID=64 ', $output);
        $this->assertStringNotContainsString('ID=65 ', $output);
        $this->assertSame($beforePurchases, DB::table('purchases')->orderBy('id')->get()->toJson());
        $this->assertSame($beforePayments, DB::table('payments')->orderBy('id')->get()->toJson());
    }
}
