<?php

namespace App\Livewire;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Traits\WithTable;
use App\Utils\PaymentUtil;
use App\Utils\PurchasePaymentSync;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;

class TambahPembelian extends Component
{
    use WithTable;

    public $title;

    public $businessId;

    public $bankAccounts = [];

    public $defaultTransferAccount = null;

    public $defaultQrisAccount = null;

    // Form Fields (Livewire still tracks these for initial binding/validation if needed,
    // but primary interaction is client-side)
    public $nomorPembelian;

    public $tanggalPembelian;

    public $supplier;

    public $catatan;

    // Payment Fields
    public $jenisPembayaran = 'cash';

    public $noRekening;

    // Search Fields (Livewire handles the search queries)
    public $searchTerm = '';

    public $searchProduct = '';

    public $purchaseId;

    public $existingData = null;

    #[Renderless]
    public function scanProduct($barcode)
    {
        $product = Product::where('business_id', $this->businessId)
            ->where(function ($q) use ($barcode) {
                $q->where('sku', $barcode)
                    ->orWhere('barcode', $barcode);
            })
            ->with(['unit', 'category', 'brand'])
            ->first();

        if ($product) {
            return [
                'success' => true,
                'product' => [
                    'id' => $product->id,
                    'nama_produk' => $product->nama_produk,
                    'sku' => $product->sku,
                    'harga_beli' => $product->harga_beli,
                    'gambar' => $product->gambar,
                    'unit' => $product->unit ? $product->unit->nama_satuan : '-',
                    'category' => $product->category ? $product->category->nama_kategori : '-',
                    'brand' => $product->brand ? $product->brand->nama_merek : '-',
                    'allow_decimal' => $product->unit ? (bool) $product->unit->desimal : false,
                    'harga_jual' => $product->harga_jual,
                ],
            ];
        }

        return ['success' => false, 'message' => 'Produk tidak ditemukan'];
    }

    public function mount($id = null)
    {
        $this->title = $id ? 'Edit Pembelian' : 'Tambah Pembelian';
        $this->businessId = auth()->user()->business_id;

        if ($id) {
            $this->purchaseId = $id;
            $this->loadPurchaseData($id);
        } else {
            $this->tanggalPembelian = date('Y-m-d');
            $this->nomorPembelian = $this->generatePurchaseNumber();

            // Find default supplier "umum"
            $defaultSupplier = Supplier::where('business_id', $this->businessId)
                ->where('nama_supplier', 'LIKE', '%umum%')
                ->first();

            $this->existingData = [
                'nomorPembelian' => $this->nomorPembelian,
                'tanggalPembelian' => $this->tanggalPembelian,
                'jenisPembayaran' => 'cash',
                'supplier' => $defaultSupplier ? $defaultSupplier->id : null,
                'supplier_name' => $defaultSupplier ? $defaultSupplier->nama_supplier : '',
            ];

            if ($defaultSupplier) {
                $this->supplier = $defaultSupplier->id;
            }
        }

        $this->bankAccounts = \App\Models\Account::where('business_id', $this->businessId)
            ->where('parent_id', 111)
            ->where('nama', 'like', 'Bank%')
            ->get();

        $this->defaultTransferAccount = $this->bankAccounts->where('is_default_transfer', true)->first()?->id;
        $this->defaultQrisAccount = $this->bankAccounts->where('is_default_qris', true)->first()?->id;
    }

    public function loadPurchaseData($id)
    {
        $purchase = Purchase::with(['purchaseDetails.product', 'supplier'])->find($id);

        if (! $purchase) {
            return redirect()->to('/pembelian/daftar');
        }

        $this->nomorPembelian = $purchase->no_pembelian;
        $this->tanggalPembelian = $purchase->tanggal_pembelian;
        $this->supplier = $purchase->supplier_id;
        $this->catatan = $purchase->keterangan; // Note: 'keterangan' usually stores notes, sometimes formatted
        // If keterangan has "[Transfer: ...]", we might want to strip it or keep it?
        // Current save logic appends transfer info. For editing, let's keep it simple or try to clean it if needed.
        // For now, raw load.

        $this->jenisPembayaran = $purchase->jenis_pembayaran;
        // Determine metodeBayar from payments? Or just default/guess?
        // Since we don't strictly track "metodeBayar" in purchase table (it's in payments),
        // we might leave it as 'tunai' or try to fetch from latest payment.
        // For simplicity in this iteration, we focus on the products and main info.

        $products = [];
        foreach ($purchase->purchaseDetails as $detail) {
            $batch = $detail->productBatch;
            $product = $detail->product;
            $qty = $detail->jumlah;
            $hargaBeli = (float) $detail->harga_satuan;
            $diskonNominal = (float) $detail->jumlah_diskon;
            $diskonPerUnit = $qty > 0 ? ($diskonNominal / $qty) : 0;
            $hargaBersih = max(0, $hargaBeli - $diskonPerUnit);
            $hargaJual = $product ? (float) $product->harga_jual : 0;
            $marginLaba = ($hargaBersih > 0 && $hargaJual > 0) ? round((($hargaJual - $hargaBersih) / $hargaBersih) * 100, 2) : 0;

            $products[$detail->product_id] = [
                'id' => $detail->product_id,
                'nama_produk' => $detail->product->nama_produk,
                'gambar' => $detail->product->gambar,
                'sku' => $detail->product->sku,
                'harga_beli' => (string) $detail->harga_satuan,
                'harga_bersih' => (string) $hargaBersih,
                'margin_laba' => (string) $marginLaba,
                'harga_jual' => (string) $hargaJual,
                'jumlah_beli' => $detail->jumlah,
                'unit' => $detail->product->unit ? $detail->product->unit->nama_satuan : '-',
                'allow_decimal' => $detail->product->unit ? (bool) $detail->product->unit->desimal : false,
                'tanggal_kadaluarsa' => $batch ? ($batch->tanggal_kadaluarsa ? $batch->tanggal_kadaluarsa->format('Y-m-d') : '') : '',
                'diskon' => [
                    'jenis' => $detail->jenis_diskon,
                    'jumlah' => $detail->jumlah_diskon,
                    'nominal' => $detail->jumlah_diskon,
                ],
                'cashback' => [
                    'jenis' => $detail->jenis_cashback,
                    'jumlah' => $detail->jumlah_cashback,
                    'nominal' => $detail->jumlah_cashback,
                ],
                'subtotal' => (string) $detail->subtotal,
            ];
        }

        $this->existingData = [
            'nomorPembelian' => $purchase->no_pembelian,
            'tanggalPembelian' => $purchase->tanggal_pembelian,
            'supplier' => $purchase->supplier_id,
            'supplier_name' => $purchase->supplier ? $purchase->supplier->nama_supplier : '',
            'catatan' => $purchase->keterangan,
            'products' => $products,
            'jenisPajak' => $purchase->jumlah_pajak > 0 ? 'PPN' : 'tidak ada',
            'globalDiskon' => [
                'jenis' => $purchase->jenis_diskon,
                'jumlah' => $purchase->jumlah_diskon,
            ],
            'globalCashback' => [
                'jenis' => $purchase->jenis_cashback,
                'jumlah' => $purchase->jumlah_cashback,
            ],
            'jenisPembayaran' => $purchase->jenis_pembayaran,
            'bayar' => $purchase->dibayar,
            'kembalian' => $purchase->kembalian,
            'status' => $purchase->status,
        ];

        $payment = \App\Models\Payment::where('transaction_id', $purchase->id)
            ->where('business_id', $purchase->business_id)
            ->where('jenis_transaksi', 'purchase')
            ->where('rekening_debit', '1.1.03.01')
            ->whereNotIn('metode_pembayaran', ['piutang', 'diskon', 'cashback'])
            ->orderBy('id', 'desc')
            ->first();

        if ($payment) {
            $this->existingData['metodeBayar'] = $payment->metode_pembayaran === 'cash' ? 'tunai' : $payment->metode_pembayaran;
            $this->existingData['noRekening'] = $payment->no_referensi;
        }
    }

    #[Renderless]
    public function loadSuppliers($query, $offset = 0)
    {
        $perPage = 50;

        $suppliers = Supplier::select('id', 'nama_supplier')
            ->where('business_id', $this->businessId) // Ensure business scope
            ->where('nama_supplier', 'LIKE', "%{$query}%")
            ->offset($offset)
            ->limit($perPage)
            ->get();

        $total = Supplier::where('business_id', $this->businessId)
            ->where('nama_supplier', 'LIKE', "%{$query}%")
            ->count();

        $hasMore = ($offset + $perPage) < $total;

        return [
            'data' => $suppliers,
            'after' => $hasMore ? ($offset + $perPage) : null,
        ];
    }

    #[Renderless]
    public function loadSearchProducts($query, $offset = 0)
    {
        $perPage = 20;

        $productsQuery = Product::with(['unit', 'category', 'brand'])
            ->where('business_id', $this->businessId)
            ->where(function ($q) use ($query) {
                $q->where('nama_produk', 'LIKE', "%{$query}%")
                    ->orWhere('sku', 'LIKE', "%{$query}%")
                    ->orWhere('barcode', 'LIKE', "%{$query}%");
            })
            ->offset($offset)
            ->limit($perPage)
            ->get();

        $total = Product::where('business_id', $this->businessId)
            ->where(function ($q) use ($query) {
                $q->where('nama_produk', 'LIKE', "%{$query}%")
                    ->orWhere('sku', 'LIKE', "%{$query}%")
                    ->orWhere('barcode', 'LIKE', "%{$query}%");
            })
            ->count();

        $hasMore = ($offset + $perPage) < $total;

        $products = [];
        foreach ($productsQuery as $product) {
            $products[] = [
                'id' => $product->id,
                'nama_produk' => $product->nama_produk,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'harga_beli' => $product->harga_beli,
                'gambar' => $product->gambar,
                'unit' => $product->unit ? $product->unit->nama_satuan : '-',
                'category' => $product->category ? $product->category->nama_kategori : '-',
                'brand' => $product->brand ? $product->brand->nama_merek : '-',
                'allow_decimal' => $product->unit ? (bool) $product->unit->desimal : false,
                'harga_jual' => $product->harga_jual,
            ];
        }

        return [
            'data' => $products,
            'after' => $hasMore ? ($offset + $perPage) : null,
        ];
    }

    #[On('save-all')]
    #[Renderless]
    public function saveAll($data)
    {
        if (empty($data['products'])) {
            $this->dispatch('error', 'Belum ada produk yang dipilih');

            return;
        }

        $bayar = \App\Utils\NumberUtil::parse($data['bayar']);

        // Always (re)calculate the header subtotal from the actual item details,
        // so the master header can never drift from the line items.
        $sumSubtotal = collect($data['products'])->sum(function ($item) {
            return \App\Utils\NumberUtil::parse($item['subtotal'] ?? 0);
        });
        $subtotal = $sumSubtotal;

        // Derive the grand total from the (re)calculated subtotal plus taxes,
        // then subtract global discount and cashback, so header total stays in sync.
        $globalDiskonVal = \App\Utils\NumberUtil::parse($data['globalDiskon']['jumlah'] ?? 0);
        $globalDiskonAmt = (($data['globalDiskon']['jenis'] ?? 'nominal') === 'nominal')
            ? $globalDiskonVal
            : ($subtotal * $globalDiskonVal / 100);

        $globalCashbackVal = \App\Utils\NumberUtil::parse($data['globalCashback']['jumlah'] ?? 0);
        $globalCashbackAmt = (($data['globalCashback']['jenis'] ?? 'nominal') === 'nominal')
            ? $globalCashbackVal
            : ($subtotal * $globalCashbackVal / 100);

        $total = max(0, $subtotal - $globalDiskonAmt - $globalCashbackAmt);

        $jenisPembayaran = $data['jenisPembayaran'];
        $status = $data['status'] ?? 'pending';

        // Enforce Server-Side Logic
        if ($bayar < $total) {
            // If underpaid, force credit unless it's a preorder
            if ($jenisPembayaran !== 'preorder') {
                $jenisPembayaran = 'credit';
            }
            $status = 'utang';
        } else {
            // If fully paid, force cash if it was credit
            if ($jenisPembayaran === 'credit') {
                $jenisPembayaran = 'cash';
            }

            if ($jenisPembayaran === 'preorder') {
                $status = 'paid';
            } else {
                $status = 'completed';
            }
        }

        DB::beginTransaction();
        try {
            $taxable = max(0, $subtotal - $globalDiskonAmt);
            $taxAmount = ($data['jenisPajak'] === 'PPN') ? $taxable * 0.11 : 0;

            $keterangan = $data['catatan'] ?? '';
            if (! empty($data['noRekening'])) {
                $bankAcc = \App\Models\Account::find($data['noRekening']);
                if ($bankAcc) {
                    $keterangan .= ' [Bank: '.$bankAcc->nama.']';
                }
            }

            // 1. Determine Purchase Number
            if (!empty($data['nomorPembelian'])) {
                // Use manual input if provided (allows fixing duplicates)
                $no_pembelian = $data['nomorPembelian'];
            } else if (!$this->purchaseId) {
                // For new purchases without manual input, generate a fresh number
                $no_pembelian = \App\Utils\ReferenceUtil::generate(\App\Models\Purchase::class, 'PO', 'no_pembelian', 'tanggal_pembelian', $data['tanggalPembelian']);
            } else {
                // Fallback for edit without change (shouldn't really happen with empty check above)
                $no_pembelian = $data['nomorPembelian'];
            }

            $settlementTotal = 0;

            // Handle Update vs Create
            if ($this->purchaseId) {
                // UPDATE: Update existing records and handle stock changes
                $purchase = Purchase::where('business_id', $this->businessId)
                    ->lockForUpdate()->findOrFail($this->purchaseId);
                $settlementTotal = (float) $purchase->payments()
                    ->where('business_id', $this->businessId)
                    ->where('rekening_debit', '2.1.01.01')
                    ->whereNotIn('metode_pembayaran', ['piutang', 'diskon', 'cashback'])
                    ->sum('total_harga');

                // 1. Reverse Stock for existing details
                foreach ($purchase->purchaseDetails as $oldDetail) {
                    Product::where('id', $oldDetail->product_id)->decrement('stok_aktual', $oldDetail->jumlah);
                }

                // 2. Delete related records that are safe to delete (Movements & Payments)
                // We delete StockMovements & BatchMovements (Incoming) because we will regenerate them.
                $stockMovements = \App\Models\StockMovement::where('reference_id', $purchase->id)
                    ->where('reference_type', 'purchase')
                    ->get();
                $stockMovementIds = $stockMovements->pluck('id');

                \App\Models\BatchMovement::whereIn('stock_movement_id', $stockMovementIds)->delete();
                \App\Models\StockMovement::whereIn('id', $stockMovementIds)->delete();

                \App\Models\Payment::withTrashed()->where('transaction_id', $purchase->id)
                    ->where('business_id', $this->businessId)
                    ->where('jenis_transaksi', 'purchase')
                    ->where(function ($query) {
                        $query->where('rekening_debit', '1.1.03.01')
                            ->orWhereIn('metode_pembayaran', ['diskon', 'cashback']);
                    })
                    ->forceDelete();

                // 3. Update Purchase Header
                $purchase->update([
                    'no_pembelian' => $no_pembelian,
                    'tanggal_pembelian' => $data['tanggalPembelian'],
                    'supplier_id' => $data['supplier'],
                    'jenis_pembayaran' => $jenisPembayaran,
                    'subtotal' => $subtotal,
                    'jenis_diskon' => $data['globalDiskon']['jenis'],
                    'jumlah_diskon' => $globalDiskonVal,
                    'jenis_cashback' => $data['globalCashback']['jenis'],
                    'jumlah_cashback' => \App\Utils\NumberUtil::parse($data['globalCashback']['jumlah']),
                    'jumlah_pajak' => $taxAmount,
                    'total' => $total,
                    'dibayar' => $bayar,
                    'kembalian' => \App\Utils\NumberUtil::parse($data['kembalian']),
                    'jumlah_utang' => max(0, $total - $bayar),
                    'status' => $status,
                    'keterangan' => $keterangan,
                ]);

                // 4. Handle Details and Batches (The tricky part)
                $existingDetails = $purchase->purchaseDetails->keyBy('product_id');
                $processedDetailIds = [];

                $batchMovementData = [];
                $timestamp = now();

                foreach ($data['products'] as $item) {
                    $productId = $item['id'];
                    $newQty = (float) $item['jumlah_beli'];
                    $newPrice = \App\Utils\NumberUtil::parse($item['harga_beli']);
                    $diskonNominal = \App\Utils\NumberUtil::parse($item['diskon']['nominal'] ?? ($item['diskon']['jumlah'] ?? 0));
                    $itemSubtotal = \App\Utils\NumberUtil::parse($item['subtotal'] ?? 0);
                    $expectedSubtotal = ($newPrice * $newQty) - $diskonNominal;
                    if ($newQty > 0 && $itemSubtotal > 0 && abs($itemSubtotal - $expectedSubtotal) > 1.0 && $newPrice > ($itemSubtotal / $newQty) * 1.5) {
                        $newPrice = round(($itemSubtotal + $diskonNominal) / $newQty, 2);
                    }
                    $qtyBeli = $newQty > 0 ? $newQty : 1;
                    $hargaBersihPerUnit = isset($item['harga_bersih']) && \App\Utils\NumberUtil::parse($item['harga_bersih']) > 0
                        ? \App\Utils\NumberUtil::parse($item['harga_bersih'])
                        : max(0, $newPrice - ($diskonNominal / $qtyBeli));
                    if ($hargaBersihPerUnit > $newPrice * 1.5 || $hargaBersihPerUnit <= 0) {
                        $hargaBersihPerUnit = max(0, $newPrice - ($diskonNominal / $qtyBeli));
                    }
                    $batchCostPerUnit = $hargaBersihPerUnit > 0 ? $hargaBersihPerUnit : $newPrice;

                    if (isset($existingDetails[$productId])) {
                        // UPDATE Existing Detail
                        $detail = $existingDetails[$productId];
                        $oldQty = $detail->jumlah;

                        $detail->update([
                            'jumlah' => $newQty,
                            'harga_satuan' => $newPrice,
                            'jenis_diskon' => $item['diskon']['jenis'] ?? 'nominal',
                            'jumlah_diskon' => $diskonNominal,
                            'jenis_cashback' => $item['cashback']['jenis'] ?? 'nominal',
                            'jumlah_cashback' => \App\Utils\NumberUtil::parse($item['cashback']['jumlah'] ?? 0),
                            'subtotal' => \App\Utils\NumberUtil::parse($item['subtotal']),
                        ]);

                        $processedDetailIds[] = $detail->id;

                        // Update Batch
                        $batch = \App\Models\ProductBatch::where('purchase_detail_id', $detail->id)->first();
                        if ($batch) {
                            $qtyDiff = $newQty - $oldQty;
                            $batch->update([
                                'jumlah_awal' => $newQty,
                                'jumlah_saat_ini' => $batch->jumlah_saat_ini + $qtyDiff, // Adjust current stock by delta
                                'harga_satuan' => $batchCostPerUnit,
                                'tanggal_pembelian' => $data['tanggalPembelian'],
                                'tanggal_kadaluarsa' => $item['tanggal_kadaluarsa'] ?? null,
                            ]);
                        }

                    } else {
                        // CREATE New Detail & Batch
                        $detail = $purchase->purchaseDetails()->create([
                            'product_id' => $item['id'],
                            'jumlah' => $newQty,
                            'harga_satuan' => $newPrice,
                            'jenis_diskon' => $item['diskon']['jenis'] ?? 'nominal',
                            'jumlah_diskon' => $diskonNominal,
                            'jenis_cashback' => $item['cashback']['jenis'] ?? 'nominal',
                            'jumlah_cashback' => \App\Utils\NumberUtil::parse($item['cashback']['jumlah'] ?? 0),
                            'subtotal' => \App\Utils\NumberUtil::parse($item['subtotal']),
                        ]);

                        $batch = \App\Models\ProductBatch::create([
                            'business_id' => $this->businessId,
                            'product_id' => $item['id'],
                            'purchase_detail_id' => $detail->id,
                            'no_batch' => 'BATCH-'.$purchase->id.'-'.time().'-'.$item['id'],
                            'tanggal_pembelian' => $data['tanggalPembelian'],
                            'harga_satuan' => $batchCostPerUnit,
                            'jumlah_awal' => $newQty,
                            'jumlah_saat_ini' => $newQty,
                            'tanggal_kadaluarsa' => $item['tanggal_kadaluarsa'] ?? null,
                            'status' => 'ACTIVE',
                        ]);
                    }

                    // Re-create Stock Movement & Batch Movement (Incoming)
                    $stockMovement = \App\Models\StockMovement::create([
                        'business_id' => $this->businessId,
                        'product_id' => $item['id'],
                        'tanggal_perubahan_stok' => $data['tanggalPembelian'],
                        'jenis_perubahan' => 'purchase',
                        'jumlah_perubahan' => $newQty,
                        'reference_id' => $purchase->id,
                        'reference_type' => 'purchase',
                        'catatan' => 'Pembelian via PO '.($no_pembelian ?? ''),
                    ]);

                    $batchMovementData[] = [
                        'business_id' => $this->businessId,
                        'batch_id' => isset($batch) ? $batch->id : null,
                        'stock_movement_id' => $stockMovement->id,
                        'tanggal_perubahan' => $data['tanggalPembelian'],
                        'jenis_transaksi' => 'purchase',
                        'transaction_detail_id' => $detail->id,
                        'jumlah' => $newQty,
                        'harga_satuan' => $newPrice,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ];

                    // Increment Stock (We already decremented OLD stock at start, now we add NEW stock) and update prices
                    $productUpdates = ['harga_beli' => $newPrice];
                    if (! empty($item['harga_jual'])) {
                        $newHargaJual = \App\Utils\NumberUtil::parse($item['harga_jual']);
                        if ($newHargaJual > 0) {
                            $productUpdates['harga_jual'] = $newHargaJual;
                        }
                    }
                    Product::where('id', $item['id'])->update($productUpdates);
                    Product::where('id', $item['id'])->increment('stok_aktual', $newQty);
                }

                // 5. Delete details that are no longer in the list
                $detailsToDelete = array_diff($existingDetails->pluck('id')->toArray(), $processedDetailIds);
                if (! empty($detailsToDelete)) {
                    // Try to delete. If batch is used, this might fail unless we check first.
                    // Ideally we check if batch has other movements.
                    // But for now, let's try. if integrity error, it means we can't delete it.
                    // Constraint is on batch link.
                    // Check if associated batches have outgoing movements?
                    $batchesToDelete = \App\Models\ProductBatch::whereIn('purchase_detail_id', $detailsToDelete)->pluck('id');
                    $usedBatches = \App\Models\BatchMovement::whereIn('batch_id', $batchesToDelete)
                        ->where('jenis_transaksi', '!=', 'purchase') // Assume anything not purchase is usage
                        ->exists();

                    if ($usedBatches) {
                        throw new \Exception('Tidak dapat menghapus produk yang sudah terjual/digunakan (Batch Constraint).');
                    }

                    \App\Models\BatchMovement::whereIn('batch_id', $batchesToDelete)->delete();
                    \App\Models\ProductBatch::whereIn('purchase_detail_id', $detailsToDelete)->delete();
                    $purchase->purchaseDetails()->whereIn('id', $detailsToDelete)->delete();
                }

            } else {
                // CREATE
                $purchase = Purchase::create([
                    'no_pembelian' => $no_pembelian,
                    'tanggal_pembelian' => $data['tanggalPembelian'],
                    'business_id' => $this->businessId,
                    'supplier_id' => $data['supplier'],
                    'user_id' => auth()->id(),
                    'jenis_pembayaran' => $jenisPembayaran,
                    'subtotal' => $subtotal,
                    'jenis_diskon' => $data['globalDiskon']['jenis'],
                    'jumlah_diskon' => $globalDiskonVal,
                    'jenis_cashback' => $data['globalCashback']['jenis'],
                    'jumlah_cashback' => \App\Utils\NumberUtil::parse($data['globalCashback']['jumlah']),
                    'jumlah_pajak' => $taxAmount,
                    'total' => $total,
                    'dibayar' => $bayar,
                    'kembalian' => \App\Utils\NumberUtil::parse($data['kembalian']),
                    'jumlah_utang' => max(0, $total - $bayar),
                    'status' => $status,
                    'keterangan' => $keterangan,
                ]);

                // Standard Create Logic for Details
                $batchMovementData = [];
                $timestamp = now();

                foreach ($data['products'] as $item) {
                    $itemHargaBeli = \App\Utils\NumberUtil::parse($item['harga_beli']);
                    $itemQty = (float) $item['jumlah_beli'];
                    $itemDiskon = \App\Utils\NumberUtil::parse($item['diskon']['nominal'] ?? ($item['diskon']['jumlah'] ?? 0));
                    $itemSubtotal = \App\Utils\NumberUtil::parse($item['subtotal'] ?? 0);
                    $expectedSubtotal = ($itemHargaBeli * $itemQty) - $itemDiskon;
                    if ($itemQty > 0 && $itemSubtotal > 0 && abs($itemSubtotal - $expectedSubtotal) > 1.0 && $itemHargaBeli > ($itemSubtotal / $itemQty) * 1.5) {
                        $itemHargaBeli = round(($itemSubtotal + $itemDiskon) / $itemQty, 2);
                    }
                    $itemQtyBeli = $itemQty > 0 ? $itemQty : 1;
                    $itemHargaBersih = isset($item['harga_bersih']) && \App\Utils\NumberUtil::parse($item['harga_bersih']) > 0
                        ? \App\Utils\NumberUtil::parse($item['harga_bersih'])
                        : max(0, $itemHargaBeli - ($itemDiskon / $itemQtyBeli));
                    if ($itemHargaBersih > $itemHargaBeli * 1.5 || $itemHargaBersih <= 0) {
                        $itemHargaBersih = max(0, $itemHargaBeli - ($itemDiskon / $itemQtyBeli));
                    }
                    $itemBatchCost = $itemHargaBersih > 0 ? $itemHargaBersih : $itemHargaBeli;

                    // 1. Create Purchase Detail (We need ID for the batch linkage)
                    $detail = $purchase->purchaseDetails()->create([
                        'product_id' => $item['id'],
                        'jumlah' => $itemQty,
                        'harga_satuan' => $itemHargaBeli,
                        'jenis_diskon' => $item['diskon']['jenis'] ?? 'nominal',
                        'jumlah_diskon' => $itemDiskon,
                        'jenis_cashback' => $item['cashback']['jenis'] ?? 'nominal',
                        'jumlah_cashback' => \App\Utils\NumberUtil::parse($item['cashback']['jumlah'] ?? 0),
                        'subtotal' => \App\Utils\NumberUtil::parse($item['subtotal']),
                    ]);

                    // 2. Create Product Batch (One by one to get ID)
                    $batch = \App\Models\ProductBatch::create([
                        'business_id' => $this->businessId,
                        'product_id' => $item['id'],
                        'purchase_detail_id' => $detail->id,
                        'no_batch' => 'BATCH-'.$purchase->id.'-'.time().'-'.$item['id'],
                        'tanggal_pembelian' => $data['tanggalPembelian'],
                        'harga_satuan' => $itemBatchCost,
                        'jumlah_awal' => $itemQty,
                        'jumlah_saat_ini' => $itemQty,
                        'tanggal_kadaluarsa' => $item['tanggal_kadaluarsa'] ?? null,
                        'status' => 'ACTIVE',
                    ]);

                    // 3. Create Stock Movement
                    $stockMovement = \App\Models\StockMovement::create([
                        'business_id' => $this->businessId,
                        'product_id' => $item['id'],
                        'tanggal_perubahan_stok' => $data['tanggalPembelian'],
                        'jenis_perubahan' => 'purchase',
                        'jumlah_perubahan' => $item['jumlah_beli'],
                        'reference_id' => $purchase->id,
                        'reference_type' => 'purchase',
                        'catatan' => 'Pembelian via PO '.($no_pembelian ?? ''),
                    ]);

                    // 4. Create Batch Movement (Linkage)
                    $batchMovementData[] = [
                        'business_id' => $this->businessId,
                        'batch_id' => $batch->id,
                        'stock_movement_id' => $stockMovement->id,
                        'tanggal_perubahan' => $data['tanggalPembelian'],
                        'jenis_transaksi' => 'purchase',
                        'transaction_detail_id' => $detail->id,
                        'jumlah' => $item['jumlah_beli'],
                        'harga_satuan' => \App\Utils\NumberUtil::parse($item['harga_beli']),
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ];

                    // 5. Update Actual Stock & prices
                    $productUpdates = ['harga_beli' => \App\Utils\NumberUtil::parse($item['harga_beli'])];
                    if (! empty($item['harga_jual'])) {
                        $newHargaJual = \App\Utils\NumberUtil::parse($item['harga_jual']);
                        if ($newHargaJual > 0) {
                            $productUpdates['harga_jual'] = $newHargaJual;
                        }
                    }
                    Product::where('id', $item['id'])->update($productUpdates);
                    Product::where('id', $item['id'])->increment('stok_aktual', $item['jumlah_beli']);
                }
            } // END ELSE (CREATE)

            // Bulk Insert Batch Movements
            if (! empty($batchMovementData)) {
                \App\Models\BatchMovement::insert($batchMovementData);
            }

            // 5. Create Payment Records (Double-Entry Accounting) - OPTIMIZED
            $kodeRekening = PaymentUtil::ambilRekening('purchase', 'cash', $data['metodeBayar'], $data['noRekening']);

            // Discount and cashback amounts (GLOBAL ONLY) were already computed from
            // the sum-based subtotal above, keeping them in sync with the line items.
            $totalDiskonAll = $globalDiskonAmt;
            $totalCashbackAll = $globalCashbackAmt;

            // Collect all payment data for bulk insert
            $payments = [];
            $timestamp = now();

            // 5a. Main Purchase Payment (Inventory Acquisition) - Cash Part
            $cashAmount = max(0, min($total, $bayar - $settlementTotal));
            if ($cashAmount > 0) {
                $payments[] = [
                    'business_id' => $this->businessId,
                    'user_id' => auth()->user()->id,
                    'no_pembayaran' => PurchasePaymentSync::uniquePaymentNumber($no_pembelian),
                    'tanggal_pembayaran' => $data['tanggalPembelian'],
                    'jenis_transaksi' => 'purchase',
                    'transaction_id' => $purchase->id,
                    'total_harga' => $cashAmount,
                    'metode_pembayaran' => $data['metodeBayar'],
                    'no_referensi' => $data['noRekening'],
                    'catatan' => 'Pembayaran Pembelian '.$no_pembelian,
                    'rekening_debit' => '1.1.03.01', // Persediaan
                    'rekening_kredit' => $kodeRekening['purchase']['rekening_kredit'], // Kas/Bank
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }

            // 5a-2. Main Purchase Payment - Credit Part (Hutang)
            $creditAmount = $total - $cashAmount;
            if ($creditAmount > 0) {
                $payments[] = [
                    'business_id' => $this->businessId,
                    'user_id' => auth()->user()->id,
                    'no_pembayaran' => PurchasePaymentSync::uniquePaymentNumber($no_pembelian.'-CR'),
                    'tanggal_pembayaran' => $data['tanggalPembelian'],
                    'jenis_transaksi' => 'purchase',
                    'transaction_id' => $purchase->id,
                    'total_harga' => $creditAmount,
                    'metode_pembayaran' => 'piutang',
                    'no_referensi' => null,
                    'catatan' => 'Hutang Pembelian '.$no_pembelian,
                    'rekening_debit' => '1.1.03.01', // Persediaan
                    'rekening_kredit' => '2.1.01.01', // Hutang (Tercatat sebagai Hutang, bukan Piutang)
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }

            // 5b. Purchase Discount Received (Reduces Cost)
            if ($totalDiskonAll > 0) {
                $payments[] = [
                    'business_id' => $this->businessId,
                    'user_id' => auth()->user()->id,
                    'no_pembayaran' => PurchasePaymentSync::uniquePaymentNumber($no_pembelian.'-DISC'),
                    'tanggal_pembayaran' => $data['tanggalPembelian'],
                    'jenis_transaksi' => 'purchase',
                    'transaction_id' => $purchase->id,
                    'total_harga' => $totalDiskonAll,
                    'metode_pembayaran' => 'diskon',
                    'no_referensi' => $data['noRekening'],
                    'catatan' => 'Diskon Pembelian Diterima',
                    'rekening_debit' => $kodeRekening['purchase-diskon']['rekening_debit'],
                    'rekening_kredit' => $kodeRekening['purchase-diskon']['rekening_kredit'],
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }

            // 5c. Cashback Received (Other Income)
            if ($totalCashbackAll > 0) {
                $payments[] = [
                    'business_id' => $this->businessId,
                    'user_id' => auth()->user()->id,
                    'no_pembayaran' => PurchasePaymentSync::uniquePaymentNumber($no_pembelian.'-CSHBK'),
                    'tanggal_pembayaran' => $data['tanggalPembelian'],
                    'jenis_transaksi' => 'purchase',
                    'transaction_id' => $purchase->id,
                    'total_harga' => $totalCashbackAll,
                    'metode_pembayaran' => 'cashback',
                    'no_referensi' => $data['noRekening'],
                    'catatan' => 'Cashback Pembelian Diterima',
                    'rekening_debit' => $kodeRekening['purchase-cashback']['rekening_debit'],
                    'rekening_kredit' => $kodeRekening['purchase-cashback']['rekening_kredit'],
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }

            // Bulk insert all payments (OPTIMIZATION: 3 queries → 1 query)
            if (! empty($payments)) {
                \App\Models\Payment::insert($payments);
            }

            PurchasePaymentSync::ensureInventoryDebit($purchase);

            DB::commit();
            $this->dispatch('alert', type: 'success', message: 'Transaksi berhasil disimpan');
            $this->dispatch('reset-form');
            $this->dispatch('redirect', url: '/pembelian/daftar', timeout: 1000);

        } catch (\Exception $e) {
            DB::rollBack();
            $this->dispatch('alert', type: 'error', message: $e->getMessage());
        }
    }

    #[Renderless]
    public function updateNomorPembelian($date)
    {
        return \App\Utils\ReferenceUtil::generate(\App\Models\Purchase::class, 'PO', 'no_pembelian', 'tanggal_pembelian', $date);
    }

    private function generatePurchaseNumber()
    {
        return \App\Utils\ReferenceUtil::generate(\App\Models\Purchase::class, 'PO', 'no_pembelian', 'tanggal_pembelian', $this->tanggalPembelian);
    }

    public function render()
    {
        return view('livewire.tambah-pembelian')->layout('layouts.app', ['title' => $this->title]);
    }
}
